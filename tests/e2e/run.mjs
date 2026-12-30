// End-to-end tests against a real shop and a real Turmite server in demo mode.
//
//   node run.mjs 8|9 [name filter]
//
// The tests that change shop settings ("settings page" and those that start with "setting:") cannot run next to others.
//
// Start both first: turmite-testbed up, shop.sh up, shop.sh deploy. Use the same TESTBED_NAME, TESTBED_PORT, SHOP_NAME and
// SHOP_PORT for each command. Screenshots go to SCREENSHOTS (default: no screenshots).
import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const [version = '9', filter = ''] = process.argv.slice(2);
const here = dirname(fileURLToPath(import.meta.url));
const name = process.env.SHOP_NAME ?? 'tm-prestashop';
const dbPort = Number(process.env.SHOP_PORT ?? 18210);
const shop = `http://localhost:${dbPort + (version === '8' ? 1 : 2)}`;
const shots = process.env.SCREENSHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const run = (file, ...args) => execFileSync(file, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();
const testbed = (...args) => run(join(here, 'turmite-testbed'), ...args);
const sql = (query) =>
  run('docker', 'exec', `${name}-db`, 'mariadb', '-h127.0.0.1', `-P${dbPort}`, '-uroot', '-pshop', '-N', `ps${version}`, '-e', query);
const env = Object.fromEntries(testbed('env').split('\n').map((line) => line.split(/=(.*)/s).slice(0, 2)));
const config = (key) => sql(`select value from ps_configuration where name='${key}' order by id_configuration limit 1`);
const setConfig = (key, value) => sql(`update ps_configuration set value='${value}' where name='${key}'`);

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const assert = (ok, message) => {
  if (!ok) throw new Error(message);
};
const equal = (got, want, what) => assert(String(got) === String(want), `${what}: want ${want}, got ${got}`);
async function until(read, want, what) {
  let got;
  for (let i = 0; i < 60; i++) {
    got = read();
    if (String(got) === String(want)) return;
    await sleep(500);
  }
  equal(got, want, what);
}

const browser = await chromium.launch();
let page;
let email;
async function open(width, height) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'en-US' });
  // The shops load fonts and news from the internet. The tests do not need them.
  await context.route((url) => url.hostname !== 'localhost', (route) => route.abort());
  page = await context.newPage();
  page.setDefaultTimeout(15000);
}
const shot = (file) => shots && page.screenshot({ path: join(shots, `ps${version}-${file}.png`), fullPage: true });

let password = '';
/** Fills a cart and goes to the payment step, as a guest or with a new account when a password is set. */
async function checkout(...products) {
  await open(1280, 1000);
  for (const product of products.length ? products : [8]) {
    await page.goto(`${shop}/index.php?controller=product&id_product=${product}`);
    await Promise.all([
      page.waitForResponse((r) => r.url().includes('/cart') && r.request().method() === 'POST'),
      page.locator('[data-button-action="add-to-cart"]').first().click(),
    ]);
  }
  await page.goto(`${shop}/index.php?controller=order`);
  const personal = page.locator('#checkout-guest-form, #customer-form').first();
  await personal.locator('[name=firstname]').fill('Ada');
  await personal.locator('[name=lastname]').fill('Miller');
  email = `ada-${process.pid}-${Date.now()}@example.com`;
  await personal.locator('[name=email]').fill(email);
  if (password) await personal.locator('[name=password]').evaluate((input, value) => (input.value = value), password);
  for (const box of await personal.locator('input[type=checkbox][required]').all()) await box.check({ force: true });
  await personal.locator('[data-link-action=register-new-customer], button[type=submit]').first().click();
  const address = page.locator('#delivery-address, .js-address-form').first();
  await address.locator('[name=address1]').fill('1 Main Street');
  await address.locator('[name=city]').fill('Sheridan');
  await address.locator('[name=id_state]').selectOption({ label: 'Wyoming' });
  await address.locator('[name=postcode]').fill('82801');
  await page.locator('[name=confirm-addresses]').click();
  await page.locator('[name=confirmDeliveryOption]').click();
  await page.locator('[data-module-name=ps_wirepayment]').first().waitFor({ state: 'attached' });
}

async function pay() {
  // The checkout script of the theme must be ready before it sees the click.
  await page.waitForLoadState('load');
  await page.locator('input[data-module-name=turmite]').check({ force: true });
  await page.locator('#conditions-to-approve input').check({ force: true });
  await shot('checkout');
  await page.locator('#payment-confirmation button').click();
}

/** Places an order with the checkout of the shop. Returns the order as the database has it. */
async function order(...products) {
  await checkout(...products);
  await pay();
  await page.waitForURL(`${env.TURMITE_URL}/i/**`);
  const [id, cart, reference, total] = sql(`select id_order,id_cart,reference,total_paid_tax_incl from ps_orders join ps_customer using (id_customer) where email='${email}'`).split('\t');
  const invoice = sql(`select invoice_id from ps_turmite_invoice where id_cart=${cart}`);
  equal(state(id), config('TURMITE_OS_WAITING'), 'state of the new order');
  return { id, cart, reference, total: Number(total), invoice };
}
const state = (id) => sql(`select current_state from ps_orders where id_order=${id}`);
const payments = (o) => sql(`select transaction_id from ps_order_payment where order_reference='${o.reference}'`);
const confirmationUrl = (o) =>
  `${shop}/order-confirmation?id_cart=${o.cart}&id_module=${sql("select id_module from ps_module where name='turmite'")}&id_order=${o.id}&key=${sql(`select secure_key from ps_orders where id_order=${o.id}`)}`;
const notes = (o) => sql(`select group_concat(status,':',note order by id_turmite_event) from ps_turmite_event where id_cart=${o.cart}`);

const ipnUrl = `${shop}/index.php?fc=module&module=turmite&controller=ipn`;
function ipn(body, { secret = env.TURMITE_IPN_SECRET, time = Math.floor(Date.now() / 1000), headers, url = ipnUrl } = {}) {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  return fetch(url, {
    method: 'POST',
    redirect: 'manual',
    body: raw,
    headers: headers ?? {
      'content-type': 'application/json',
      'x-turmite-timestamp': String(time),
      'x-turmite-signature': `v1=${createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex')}`,
    },
  }).then(async (r) => {
    // A PHP notice in the answer is an error too.
    equal(JSON.parse(await r.text()).ok, r.status === 200, 'answer body');
    return r.status;
  });
}
const currency = sql(`select lower(iso_code) from ps_currency where id_currency=${config('PS_CURRENCY_DEFAULT')}`);
let nextPayment = Date.now() * 1000;
const payment = (o, status, change = {}) => ({
  payment_id: nextPayment++, payment_status: status, order_id: o.id, invoice_id: Number(o.invoice), price_amount: o.total, price_currency: currency,
  pay_amount: 0.001, actually_paid: 0.001, pay_currency: 'btc', network: 'btc', payin_hash: null, updated_at: new Date().toISOString(), ...change,
});

const PAID = config('PS_OS_PAYMENT');
const CANCELED = config('PS_OS_CANCELED');
const REFUNDED = config('PS_OS_REFUND');
const ERROR = config('PS_OS_ERROR');
const HOLD = () => config('TURMITE_OS_HOLD');

async function backOffice() {
  await open(1440, 1100);
  await page.goto(`${shop}/backoffice/`);
  await page.fill('#email', 'demo@example.com');
  await page.fill('#passwd', 'turmite-testbed-only');
  // The first page of a new back office fills its cache. The dashboard also loads news from the internet: do not wait for it.
  await page.click('#submit_login', { timeout: 60000, noWaitAfter: true });
  await page.waitForURL((url) => !/login/i.test(url.href), { timeout: 60000, waitUntil: 'domcontentloaded' });
}
async function openBackOffice(path) {
  // The dashboard can still hold the session on the server.
  await page.goto(`${shop}/backoffice/${path}`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  const proceed = page.getByRole('link', { name: /understand the risks|yes/i });
  if (await proceed.count()) await proceed.first().click();
}

const tests = {
  async 'settings page'() {
    await backOffice();
    await openBackOffice('index.php?controller=AdminModules&configure=turmite');
    await page.fill('#TURMITE_URL', 'ftp://nope');
    await page.click('button[name=submitTurmite]');
    assert((await page.locator('.alert-danger').innerText()).includes('must look like'), 'a wrong URL is refused');
    await page.fill('#TURMITE_URL', `${env.TURMITE_URL}/`);
    await page.fill('#TURMITE_API_KEY', env.TURMITE_API_KEY);
    await page.fill('#TURMITE_IPN_SECRET', env.TURMITE_IPN_SECRET);
    await page.click('button[name=submitTurmite]');
    await page.locator('.alert-success').first().waitFor();
    equal(config('TURMITE_URL'), env.TURMITE_URL, 'saved URL');
    equal(await page.inputValue('#TURMITE_URL'), env.TURMITE_URL, 'URL in the form');
    assert(!(await page.content()).includes(env.TURMITE_API_KEY) && !(await page.content()).includes(env.TURMITE_IPN_SECRET), 'the page shows no secret');
    await page.click('button[name=submitTurmite]');
    await page.locator('.alert-success').first().waitFor();
    equal(config('TURMITE_API_KEY'), env.TURMITE_API_KEY, 'an empty field keeps the key');
    await shot('settings');
  },

  async 'paid, and the same IPN again'() {
    const o = await order();
    const paid = JSON.parse(testbed('pay', o.id));
    await until(() => state(o.id), PAID, 'state');
    equal(payments(o), paid.payment_id, 'transaction ID');
    await page.goto(confirmationUrl(o));
    assert((await page.locator('body').innerText()).includes('We received your crypto payment.'), 'the confirmation page says paid');
    const again = payment(o, 'finished', { payment_id: Number(paid.payment_id), actually_paid: paid.actually_paid, updated_at: paid.updated_at });
    const before = notes(o);
    equal(await ipn(again), 200, 'repeat');
    equal(notes(o), before, 'events after the repeat');
    equal(payments(o), paid.payment_id, 'payments after the repeat');
  },

  async 'two IPNs at the same moment'() {
    const o = await order();
    const body = payment(o, 'finished');
    equal(await Promise.all([1, 2, 3, 4].map(() => ipn(body))), '200,200,200,200', 'answers');
    equal(state(o.id), PAID, 'state');
    equal(payments(o), body.payment_id, 'payments');
    equal(sql(`select count(*) from ps_order_history where id_order=${o.id} and id_order_state=${PAID}`), 1, 'changes to paid');
    equal(await ipn(payment(o, 'finished')), 200, 'a second payment');
    equal(payments(o), body.payment_id, 'payments after the second payment');
    assert(notes(o).endsWith('finished:double'), 'the second payment has a note');
  },

  async 'success page before the payment, half paid, then the rest'() {
    const o = await order();
    const invoiceUrl = page.url();
    await page.goto(confirmationUrl(o));
    assert((await page.locator('body').innerText()).includes('The payment is not confirmed yet.'), 'the confirmation page says not confirmed');
    equal(await page.getByRole('link', { name: 'Open the payment page' }).getAttribute('href'), invoiceUrl, 'payment link');
    await shot('confirmation');
    equal(state(o.id), config('TURMITE_OS_WAITING'), 'state after the success page');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => state(o.id), HOLD(), 'state after half');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => state(o.id), PAID, 'state after the rest');
  },

  async 'order page in the back office'() {
    const o = await order();
    equal(await ipn(payment(o, 'partially_paid', { actually_paid: 0.0004, updated_at: '2026-01-01T00:00:01.000Z' })), 200, 'part');
    equal(await ipn(payment(o, 'finished', { payin_hash: '4a5e1e4baab89f3a32518a88c31bc87f618f76673e2cc77ab2127b7afdeda33b' })), 200, 'rest');
    equal(await ipn(payment(o, 'finished', { price_amount: 1 })), 200, 'wrong amount after the payment');
    equal(state(o.id), PAID, 'state');
    await page.context().close();
    await backOffice();
    await openBackOffice(`index.php?controller=AdminOrders&vieworder&id_order=${o.id}`);
    const panel = page.locator('#turmite-payments');
    const text = await panel.innerText();
    for (const want of [`Invoice ${o.invoice}`, 'The customer can send the rest', '0.0004 of 0.001 BTC', 'Transaction: 4a5e', 'Does not agree with the order: price_amount']) {
      assert(text.includes(want), `the panel has "${want}"`);
    }
    await panel.scrollIntoViewIfNeeded();
    await shot('order');
  },

  async 'order page of a customer'() {
    password = 'Turmite-testbed-only-1';
    const o = await order().finally(() => (password = ''));
    const invoiceUrl = page.url();
    await page.goto(`${shop}/order-history`);
    await page.goto(await page.locator(`a[href*="order-detail"][href*="id_order=${o.id}"]`).first().getAttribute('href'));
    equal(await page.getByRole('link', { name: 'Open the payment page' }).getAttribute('href'), invoiceUrl, 'payment link');
    await shot('customer-order');
    equal(await ipn(payment(o, 'finished')), 200, 'payment');
    await page.reload();
    equal(await page.getByRole('link', { name: 'Open the payment page' }).count(), 0, 'payment links after the payment');
  },

  async 'a change that failed runs again'() {
    const o = await order();
    const body = payment(o, 'finished');
    // The state after an error between the event and the change of the order.
    sql(`insert into ps_turmite_event set id_cart=${o.cart}, payment_id='${body.payment_id}', status='finished', actually_paid='0.001', pay_amount='0.001', pay_currency='btc', network='btc', payin_hash='', payment_updated_at='${body.updated_at}', action='pay', note='', mismatch='', applied=0, date_add=now()`);
    for (const from of ['the event', 'the change']) {
      equal(await ipn(body), 200, `answer after an error in ${from}`);
      equal(state(o.id), PAID, 'state');
      equal(payments(o), body.payment_id, 'payments');
      equal(sql(`select count(*), min(applied) from ps_turmite_event where id_cart=${o.cart}`), '1\t1', 'events');
      sql(`update ps_turmite_event set applied=0 where id_cart=${o.cart}`);
    }
    equal(sql(`select count(*) from ps_order_history where id_order=${o.id} and id_order_state=${PAID}`), 1, 'changes to paid');
  },

  async 'double click'() {
    await checkout();
    const action = await page.locator('form[action*="module/turmite/payment"]').getAttribute('action');
    // The invoice page is on another origin, so the browser hides the answer. The number of orders tells the result.
    await page.evaluate((url) => Promise.allSettled([1, 2].map(() => fetch(url, { method: 'POST', redirect: 'manual' }))), action);
    const orders = sql(`select count(*), min(id_cart) from ps_orders join ps_customer using (id_customer) where email='${email}'`).split('\t');
    equal(orders[0], 1, 'orders');
    equal(sql(`select count(*) from ps_turmite_invoice where id_cart=${orders[1]}`), 1, 'invoices');
  },

  async 'refunded'() {
    const o = await order();
    testbed('pay', o.id);
    await until(() => state(o.id), PAID, 'state');
    testbed('action', o.id, 'refunded');
    await until(() => state(o.id), REFUNDED, 'state after the refund');
  },

  async 'expired, then a late payment'() {
    // No other test buys this product, so the stock count is exact.
    const o = await order(7);
    const stock = () => sql('select quantity from ps_stock_available where id_product=7 and id_product_attribute=0');
    const before = Number(stock());
    const old = payment(o, 'waiting');
    equal(await ipn(old), 200, 'first coin');
    const current = payment(o, 'waiting');
    equal(await ipn(current), 200, 'second coin');
    equal(await ipn({ ...old, payment_status: 'expired' }), 200, 'the first coin expires');
    equal(state(o.id), config('TURMITE_OS_WAITING'), 'state after the older payment expired');
    equal(await ipn({ ...current, payment_status: 'expired' }), 200, 'the second coin expires');
    equal(state(o.id), CANCELED, 'state');
    equal(stock(), before + 1, 'stock');
    const cancelUrl = `${shop}/index.php?fc=module&module=turmite&controller=cancel&id_order=${o.id}`;
    await page.goto(cancelUrl);
    assert(!(await page.locator('body').innerText()).includes('You can place the order again.'), 'the link needs the key');
    await page.goto(`${cancelUrl}&key=${sql(`select secure_key from ps_orders where id_order=${o.id}`)}`);
    assert((await page.locator('body').innerText()).includes('You can place the order again.'), 'the cart is back');
    equal(await ipn({ ...current, payment_status: 'finished', updated_at: new Date().toISOString() }), 200, 'late payment');
    equal(state(o.id), PAID, 'state after the late payment');
    equal(await ipn({ ...current, payment_status: 'partially_paid', updated_at: '2020-01-01T00:00:00.000Z' }), 200, 'an old update');
    equal(state(o.id), PAID, 'state after an old update');
    equal(stock(), before, 'stock after the late payment');
  },

  async 'back to the shop without a payment'() {
    // No other test buys this product, so the stock count is exact.
    const stock = () => Number(sql('select quantity from ps_stock_available where id_product=6 and id_product_attribute=0'));
    const before = stock();
    const o = await order(6);
    equal(stock(), before - 1, 'stock of the order');
    await page.getByRole('link', { name: /return to/i }).click();
    await page.waitForURL(`${shop}/**`);
    assert((await page.locator('body').innerText()).includes('You can place the order again.'), 'the cart is back');
    equal(state(o.id), CANCELED, 'state');
    equal(stock(), before, 'stock after the return');
    equal(await ipn(payment(o, 'finished')), 200, 'late payment');
    equal(state(o.id), PAID, 'state after the late payment');
  },

  async 'refused IPNs'() {
    const o = await order();
    const body = payment(o, 'finished');
    equal(await ipn(body, { secret: 'wrong' }), 401, 'wrong signature');
    equal(await ipn(body, { headers: { 'content-type': 'application/json' } }), 401, 'no signature');
    equal(await ipn(body, { time: Math.floor(Date.now() / 1000) - 301 }), 401, 'old timestamp');
    equal(await ipn('nope'), 400, 'not JSON');
    equal(await ipn({ message: 'Test event from Turmite.' }), 200, 'test event');
    equal(await ipn({ ...body, order_id: '99999999' }), 404, 'unknown order');
    equal(await ipn({ ...body, order_id: 'x' }), 404, 'order ID that is not a number');
    equal(state(o.id), config('TURMITE_OS_WAITING'), 'state');
  },

  async 'wrong amount, currency and invoice'() {
    for (const [change, field] of [[{ price_amount: 1 }, 'price_amount'], [{ price_currency: 'xau' }, 'price_currency'], [{ invoice_id: 1 }, 'invoice_id']]) {
      const o = await order();
      equal(await ipn(payment(o, 'finished', change)), 200, field);
      equal(state(o.id), HOLD(), `state with a wrong ${field}`);
      equal(sql(`select mismatch from ps_turmite_event where id_cart=${o.cart}`), field, 'note');
      equal(payments(o), '', 'payments');
    }
  },

  async 'setting: Turmite refuses the invoice'() {
    setConfig('TURMITE_API_KEY', 'tm_wrong');
    try {
      await checkout();
      await pay();
      await page.locator('.alert-danger, .notification-error').first().waitFor();
      assert((await page.locator('body').innerText()).includes('The crypto payment could not start.'), 'the customer sees the message');
      await shot('error');
      equal(state(sql('select max(id_order) from ps_orders')), ERROR, 'state');
      assert(sql("select message from ps_log where message like 'Turmite: No invoice%' order by id_log desc limit 1").includes('HTTP 401'), 'the log has the reason');
      await page.goto(`${shop}/index.php?controller=cart&action=show`);
      equal(await page.locator('.cart-item, .cart__item').count(), 1, 'products in the cart');
    } finally {
      setConfig('TURMITE_API_KEY', env.TURMITE_API_KEY);
    }
  },

  async 'setting: products that ship apart make two orders'() {
    // Product 7 ships only with carrier 1, product 8 only with carrier 2. Zone 2 has the United States.
    sql('insert ignore into ps_carrier_zone values (1,2)');
    sql('insert into ps_product_carrier select id_product, if(id_product=7,1,2), 1 from ps_product where id_product in (7,8)');
    try {
      await checkout(8, 7);
      await pay();
      await page.waitForURL(`${env.TURMITE_URL}/i/**`);
      const ids = sql(`select id_order from ps_orders join ps_customer using (id_customer) where email='${email}' order by id_order`).split('\n');
      equal(ids.length, 2, 'orders');
      testbed('pay', ids[0]);
      await until(() => ids.map(state).join(), `${PAID},${PAID}`, 'states');
      equal(sql(`select count(*) from ps_order_payment p join ps_orders o on o.reference=p.order_reference where o.id_order=${ids[0]}`), 1, 'payments');
      equal(sql(`select round(sum(total_paid_tax_incl),2) = (select round(sum(amount),2) from ps_order_payment where order_reference=o.reference) from ps_orders o where id_order in (${ids})`), 1, 'the payment has the total of both orders');
    } finally {
      sql('delete from ps_product_carrier where id_product in (7,8); delete from ps_carrier_zone where id_carrier=1 and id_zone=2');
    }
  },

  async 'setting: a second shop with its own settings'() {
    const o = await order();
    const php = (...args) => run('docker', 'exec', '-u', 'www-data', `${name}-${version}`, 'php', '-d', 'memory_limit=-1', ...args);
    run('docker', 'cp', '-q', join(here, 'second-shop.php'), `${name}-${version}:/tmp/second-shop.php`);
    php('/tmp/second-shop.php');
    const second = php('/tmp/second-shop.php').split('\n').at(-1);
    try {
      const url = `${shop}/two/module/turmite/ipn`;
      const body = payment(o, 'finished');
      equal(await ipn(body, { url, secret: 'second-secret' }), 404, 'an order of the first shop at the second shop');
      equal(await ipn(body, { url }), 401, 'the secret of the first shop at the second shop');
      equal(await ipn(body, { secret: 'second-secret' }), 401, 'the secret of the second shop at the first shop');
      equal(state(o.id), config('TURMITE_OS_WAITING'), 'state');
      await page.context().close();
      await backOffice();
      await openBackOffice(`index.php?controller=AdminModules&configure=turmite&setShopContext=s-${second}`);
      await page.fill('#TURMITE_URL', 'https://second.example.com');
      await page.click('button[name=submitTurmite]');
      await page.locator('.alert-success').first().waitFor();
      const url2 = (where) => sql(`select value from ps_configuration where name='TURMITE_URL' and ${where}`);
      equal(url2(`id_shop=${second}`), 'https://second.example.com', 'URL of the second shop');
      equal(url2('id_shop is null'), env.TURMITE_URL, 'URL of the first shop');
      await openBackOffice('index.php?controller=AdminModules&configure=turmite&setShopContext=');
      equal(await ipn(body), 200, 'the first shop');
      equal(state(o.id), PAID, 'state');
    } finally {
      sql(`update ps_configuration set value=0 where name='PS_MULTISHOP_FEATURE_ACTIVE'; delete from ps_configuration where name like 'TURMITE%' and id_shop=${second}`);
    }
  },

  async 'setting: maintenance mode'() {
    const o = await order();
    setConfig('PS_SHOP_ENABLE', 0);
    try {
      equal(await ipn(payment(o, 'finished')), 200, 'answer');
      equal(state(o.id), PAID, 'state');
    } finally {
      setConfig('PS_SHOP_ENABLE', 1);
    }
  },

  async 'setting: not configured'() {
    setConfig('TURMITE_URL', '');
    try {
      await checkout();
      equal(await page.locator('[data-module-name=turmite]').count(), 0, 'payment options');
    } finally {
      setConfig('TURMITE_URL', env.TURMITE_URL);
    }
  },
};

let failed = 0;
for (const [title, test] of Object.entries(tests)) {
  if (!title.includes(filter)) continue;
  const start = Date.now();
  try {
    await test();
    console.log(`ok    ${title} (${((Date.now() - start) / 1000).toFixed(1)} s)`);
  } catch (e) {
    failed++;
    console.log(`FAIL  ${title}: ${e.message}\n      at ${page?.url()}`);
    await Promise.resolve(shot(`failed-${title.replace(/\W+/g, '-')}`)).catch(() => {});
  }
  await page?.context().close();
  page = undefined;
}
await browser.close();
process.exit(failed ? 1 : 0);
