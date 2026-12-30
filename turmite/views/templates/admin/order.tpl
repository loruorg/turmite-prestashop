{**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License that is bundled with this package in the file LICENSE.
 * It is also available at this URL: https://opensource.org/licenses/MIT
 *
 * @author    Turmite <contact@turmite.com>
 * @copyright Turmite
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="card mt-2" id="turmite-payments">
  <div class="card-header">
    <h3 class="card-header-title">{l s='Turmite payments' d='Modules.Turmite.Admin'}</h3>
  </div>
  <div class="card-body">
    {foreach $turmite_invoices as $invoice}
      <p>
        <a href="{$invoice.invoice_url|escape:'htmlall':'UTF-8'}" target="_blank" rel="noopener noreferrer">{l s='Invoice %id%' sprintf=['%id%' => $invoice.invoice_id] d='Modules.Turmite.Admin'}</a>
      </p>
    {foreachelse}
      <p>{l s='This order has no Turmite invoice. Read the reason in Advanced Parameters > Logs.' d='Modules.Turmite.Admin'}</p>
    {/foreach}
    {if $turmite_events}
      <div class="table-responsive">
        <table class="table">
          <thead>
            <tr>
              <th>{l s='Date' d='Admin.Global'}</th>
              <th>{l s='Payment ID' d='Modules.Turmite.Admin'}</th>
              <th>{l s='Status' d='Admin.Global'}</th>
              <th>{l s='Received' d='Modules.Turmite.Admin'}</th>
              <th style="min-width: 12rem;">{l s='Note' d='Modules.Turmite.Admin'}</th>
            </tr>
          </thead>
          <tbody>
            {foreach $turmite_events as $event}
              <tr>
                <td>{$event.date|escape:'htmlall':'UTF-8'}</td>
                <td>{$event.payment_id|escape:'htmlall':'UTF-8'}</td>
                <td>{$event.status|escape:'htmlall':'UTF-8'}</td>
                <td>{l s='%paid% of %amount% %currency%' sprintf=['%paid%' => $event.actually_paid, '%amount%' => $event.pay_amount, '%currency%' => $event.pay_currency|upper] d='Modules.Turmite.Admin'}</td>
                <td>
                  {$event.text|escape:'htmlall':'UTF-8'}
                  {if $event.payin_hash}<div class="text-break">{l s='Transaction: %hash%' sprintf=['%hash%' => $event.payin_hash] d='Modules.Turmite.Admin'}</div>{/if}
                </td>
              </tr>
            {/foreach}
          </tbody>
        </table>
      </div>
    {/if}
  </div>
</div>
