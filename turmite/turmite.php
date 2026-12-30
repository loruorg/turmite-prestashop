<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License that is bundled with this package in the file LICENSE.
 * It is also available at this URL: https://opensource.org/licenses/MIT
 *
 * @author    Turmite <contact@turmite.com>
 * @copyright Turmite
 * @license   https://opensource.org/licenses/MIT MIT License
 */

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

if (!defined('_PS_VERSION_')) {
    exit;
}

// Old PHP versions must be able to parse this file, so that PrestaShop can show why the module does not install.
if (PHP_VERSION_ID >= 80100) {
    require_once __DIR__ . '/src/ApiException.php';
    require_once __DIR__ . '/src/Api.php';
    require_once __DIR__ . '/src/Signature.php';
    require_once __DIR__ . '/src/Payment.php';
    require_once __DIR__ . '/src/Decision.php';
    require_once __DIR__ . '/src/Store.php';
    require_once __DIR__ . '/src/OrderUpdater.php';
}

class Turmite extends PaymentModule
{
    public const CONFIG_URL = 'TURMITE_URL';
    public const CONFIG_API_KEY = 'TURMITE_API_KEY';
    public const CONFIG_IPN_SECRET = 'TURMITE_IPN_SECRET';
    public const CONFIG_TITLE = 'TURMITE_TITLE';
    public const CONFIG_DESCRIPTION = 'TURMITE_DESCRIPTION';
    public const CONFIG_STATE_PAID = 'TURMITE_OS_PAID';
    public const CONFIG_STATE_WAITING = 'TURMITE_OS_WAITING';
    public const CONFIG_STATE_HOLD = 'TURMITE_OS_HOLD';

    public const HOOKS = ['paymentOptions', 'displayPaymentReturn', 'displayOrderDetail', 'displayAdminOrderMainBottom'];

    public function __construct()
    {
        $this->name = 'turmite';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.0';
        $this->author = 'Turmite';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];
        $this->controllers = ['payment', 'cancel', 'ipn'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->trans('Turmite crypto payments', [], 'Modules.Turmite.Admin');
        $this->description = $this->trans('Accept Bitcoin, Monero, USDT, USDC and other coins through your own Turmite server.', [], 'Modules.Turmite.Admin');
        $this->confirmUninstall = $this->trans('This deletes the settings and the payment history of the module. Continue?', [], 'Modules.Turmite.Admin');
        if ($this->active && !$this->isConfigured()) {
            $this->warning = $this->trans('Enter the Turmite URL, the API key and the IPN secret. Until then, customers do not see the payment method.', [], 'Modules.Turmite.Admin');
        }
    }

    public function isUsingNewTranslationSystem()
    {
        return true;
    }

    public function install()
    {
        if (PHP_VERSION_ID < 80100 || !extension_loaded('curl')) {
            $this->_errors[] = $this->trans('This module needs PHP 8.1 or later with the curl extension.', [], 'Modules.Turmite.Admin');

            return false;
        }
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        return parent::install()
            && $this->registerHook(self::HOOKS)
            && Turmite\PrestaShop\Store::createTables()
            && $this->installState(self::CONFIG_STATE_WAITING, 'Waiting for crypto payment', '#34209E')
            && $this->installState(self::CONFIG_STATE_HOLD, 'Crypto payment on hold', '#C45500')
            && Configuration::updateGlobalValue(self::CONFIG_STATE_PAID, (int) Configuration::get('PS_OS_PAYMENT'));
    }

    public function uninstall()
    {
        foreach ([self::CONFIG_STATE_WAITING, self::CONFIG_STATE_HOLD] as $key) {
            $state = new OrderState((int) Configuration::getGlobalValue($key));
            if (Validate::isLoadedObject($state)) {
                // Old orders still use the state, so it is hidden and not removed.
                $state->deleted = true;
                $state->update();
            }
        }
        $keys = [
            self::CONFIG_URL, self::CONFIG_API_KEY, self::CONFIG_IPN_SECRET, self::CONFIG_TITLE,
            self::CONFIG_DESCRIPTION, self::CONFIG_STATE_PAID, self::CONFIG_STATE_WAITING, self::CONFIG_STATE_HOLD,
        ];
        foreach ($keys as $key) {
            Configuration::deleteByName($key);
        }

        return Turmite\PrestaShop\Store::dropTables() && parent::uninstall();
    }

    /**
     * Creates an order state of this module, or takes back the one that an earlier install left.
     *
     * @param string $key
     * @param string $name
     * @param string $color
     *
     * @return bool
     */
    private function installState($key, $name, $color)
    {
        $names = [];
        foreach (Language::getLanguages(false) as $language) {
            $names[(int) $language['id_lang']] = $name === 'Waiting for crypto payment'
                ? $this->trans('Waiting for crypto payment', [], 'Modules.Turmite.Admin', $language['locale'])
                : $this->trans('Crypto payment on hold', [], 'Modules.Turmite.Admin', $language['locale']);
        }

        $id = (int) Db::getInstance()->getValue(
            'SELECT `id_order_state` FROM `' . _DB_PREFIX_ . 'order_state`
            WHERE `module_name` = \'' . pSQL($this->name) . '\' AND `color` = \'' . pSQL($color) . '\''
        );
        $state = new OrderState($id ?: null);
        $state->name = $names;
        $state->module_name = $this->name;
        $state->color = $color;
        $state->deleted = false;
        $state->hidden = false;
        $state->invoice = false;
        $state->logable = false;
        $state->paid = false;
        $state->delivery = false;
        $state->shipped = false;
        $state->send_email = false;
        $state->unremovable = true;

        return $state->save() && Configuration::updateGlobalValue($key, (int) $state->id);
    }

    /**
     * @return bool
     */
    public function isConfigured()
    {
        return PHP_VERSION_ID >= 80100
            && Configuration::get(self::CONFIG_URL)
            && Configuration::get(self::CONFIG_API_KEY)
            && Configuration::get(self::CONFIG_IPN_SECRET);
    }

    /**
     * @param int $idLang
     *
     * @return string
     */
    public function getTitle($idLang)
    {
        return (string) (Configuration::get(self::CONFIG_TITLE, (int) $idLang)
            ?: $this->trans('Crypto', [], 'Modules.Turmite.Shop', $this->getLocale($idLang)));
    }

    /**
     * @param int $idLang
     *
     * @return string
     */
    public function getDescription($idLang)
    {
        return (string) (Configuration::get(self::CONFIG_DESCRIPTION, (int) $idLang)
            ?: $this->trans('Pay with cryptocurrency. The next page shows the amount and the address.', [], 'Modules.Turmite.Shop', $this->getLocale($idLang)));
    }

    /**
     * @param int $idLang
     *
     * @return string|null
     */
    private function getLocale($idLang)
    {
        $language = Language::getLanguage((int) $idLang);

        return $language ? $language['locale'] : null;
    }

    /**
     * @param int|null $idShop
     *
     * @return string
     */
    public function getIpnUrl($idShop = null)
    {
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);

        return $this->context->link->getModuleLink($this->name, 'ipn', [], true, $idLang, $idShop);
    }

    public function getContent()
    {
        if (!Tools::isSubmit('submitTurmite')) {
            return $this->renderForm(false);
        }
        $errors = $this->saveSettings();

        return $errors
            ? $this->displayError($errors) . $this->renderForm(true)
            : $this->displayConfirmation($this->trans('Settings updated', [], 'Admin.Global')) . $this->renderForm(false);
    }

    /**
     * Saves the form for the shops that are selected in the back office.
     *
     * @return string[] errors, empty when the settings are saved
     */
    private function saveSettings()
    {
        $errors = [];
        $url = rtrim(trim((string) Tools::getValue(self::CONFIG_URL)), '/');
        $parts = $url === '' ? [] : parse_url($url);
        if ($url !== '' && (!Validate::isAbsoluteUrl($url) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment']))
        ) {
            $errors[] = $this->trans('The Turmite URL must look like https://pay.example.com. It can have a path.', [], 'Modules.Turmite.Admin');
        }

        $statePaid = (int) Tools::getValue(self::CONFIG_STATE_PAID);
        if (!in_array($statePaid, array_column($this->getPaidStates(), 'id_order_state'))) {
            $errors[] = $this->trans('Select an order status that marks the order as paid.', [], 'Modules.Turmite.Admin');
        }

        $titles = [];
        $descriptions = [];
        foreach (Language::getLanguages(false) as $language) {
            $idLang = (int) $language['id_lang'];
            $titles[$idLang] = trim((string) Tools::getValue(self::CONFIG_TITLE . '_' . $idLang));
            $descriptions[$idLang] = trim((string) Tools::getValue(self::CONFIG_DESCRIPTION . '_' . $idLang));
            if (!Validate::isGenericName($titles[$idLang]) || !Validate::isGenericName($descriptions[$idLang])) {
                $errors[] = $this->trans('The title and the description cannot contain the characters < > = { }.', [], 'Modules.Turmite.Admin');
                break;
            }
        }
        if ($errors) {
            return $errors;
        }

        Configuration::updateValue(self::CONFIG_URL, $url);
        Configuration::updateValue(self::CONFIG_TITLE, $titles);
        Configuration::updateValue(self::CONFIG_DESCRIPTION, $descriptions);
        Configuration::updateValue(self::CONFIG_STATE_PAID, $statePaid);
        foreach ([self::CONFIG_API_KEY, self::CONFIG_IPN_SECRET] as $key) {
            // The form never shows a saved secret, so an empty field means "no change".
            $secret = trim((string) Tools::getValue($key));
            if ($secret !== '') {
                Configuration::updateValue($key, $secret);
            }
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getPaidStates()
    {
        return array_values(array_filter(
            OrderState::getOrderStates((int) $this->context->language->id),
            static function (array $state) {
                return (bool) $state['paid'];
            }
        ));
    }

    /**
     * @param bool $posted show the posted values, because they have an error
     *
     * @return string
     */
    private function renderForm($posted)
    {
        $value = static function ($name, $saved) use ($posted) {
            return $posted ? Tools::getValue($name, $saved) : $saved;
        };
        $saved = $this->trans('A value is saved. Leave the field empty to keep it.', [], 'Modules.Turmite.Admin') . ' ';
        $form = [
            'legend' => ['title' => $this->trans('Settings', [], 'Admin.Global'), 'icon' => 'icon-cogs'],
            'description' => $this->trans('Turmite sends payment updates to %url%. Your Turmite server must be able to reach this URL.', ['%url%' => $this->getIpnUrl((int) $this->context->shop->id)], 'Modules.Turmite.Admin'),
            'input' => [
                [
                    'type' => 'text',
                    'name' => self::CONFIG_URL,
                    'label' => $this->trans('Turmite URL', [], 'Modules.Turmite.Admin'),
                    'desc' => $this->trans('The site URL of your Turmite server, for example https://pay.example.com. It can have a path.', [], 'Modules.Turmite.Admin'),
                    'required' => true,
                ],
                [
                    'type' => 'password',
                    'name' => self::CONFIG_API_KEY,
                    'label' => $this->trans('API key', [], 'Modules.Turmite.Admin'),
                    'desc' => (Configuration::get(self::CONFIG_API_KEY) ? $saved : '')
                        . $this->trans('An API key of your project in the Turmite dashboard. It starts with tm_.', [], 'Modules.Turmite.Admin'),
                    'autocomplete' => false,
                    'required' => true,
                ],
                [
                    'type' => 'password',
                    'name' => self::CONFIG_IPN_SECRET,
                    'label' => $this->trans('IPN secret', [], 'Modules.Turmite.Admin'),
                    'desc' => (Configuration::get(self::CONFIG_IPN_SECRET) ? $saved : '')
                        . $this->trans('The IPN secret of the same project. The module checks each payment update with it.', [], 'Modules.Turmite.Admin'),
                    'autocomplete' => false,
                    'required' => true,
                ],
                [
                    'type' => 'text',
                    'name' => self::CONFIG_TITLE,
                    'label' => $this->trans('Title', [], 'Modules.Turmite.Admin'),
                    'desc' => $this->trans('The name of the payment method at checkout.', [], 'Modules.Turmite.Admin'),
                    'lang' => true,
                ],
                [
                    'type' => 'textarea',
                    'name' => self::CONFIG_DESCRIPTION,
                    'label' => $this->trans('Description', [], 'Modules.Turmite.Admin'),
                    'desc' => $this->trans('The text below the payment method at checkout.', [], 'Modules.Turmite.Admin'),
                    'lang' => true,
                ],
                [
                    'type' => 'select',
                    'name' => self::CONFIG_STATE_PAID,
                    'label' => $this->trans('Order status on payment', [], 'Modules.Turmite.Admin'),
                    'desc' => $this->trans('The order gets this status when the payment is finished.', [], 'Modules.Turmite.Admin'),
                    'options' => ['query' => $this->getPaidStates(), 'id' => 'id_order_state', 'name' => 'name'],
                ],
            ],
            'submit' => ['title' => $this->trans('Save', [], 'Admin.Actions')],
        ];

        $values = [
            self::CONFIG_URL => $value(self::CONFIG_URL, Configuration::get(self::CONFIG_URL)),
            self::CONFIG_API_KEY => '',
            self::CONFIG_IPN_SECRET => '',
            self::CONFIG_STATE_PAID => (int) $value(self::CONFIG_STATE_PAID, Configuration::get(self::CONFIG_STATE_PAID)),
        ];
        foreach (Language::getLanguages(false) as $language) {
            $idLang = (int) $language['id_lang'];
            $values[self::CONFIG_TITLE][$idLang] = $value(self::CONFIG_TITLE . '_' . $idLang, $this->getTitle($idLang));
            $values[self::CONFIG_DESCRIPTION][$idLang] = $value(self::CONFIG_DESCRIPTION . '_' . $idLang, $this->getDescription($idLang));
        }

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->table = $this->table;
        $helper->identifier = $this->identifier;
        $helper->show_toolbar = false;
        $helper->submit_action = 'submitTurmite';
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false, [], ['configure' => $this->name]);
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => $values,
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => (int) $this->context->language->id,
        ];

        return $helper->generateForm([['form' => $form]]);
    }

    /**
     * @param array{cart: Cart} $params
     *
     * @return PaymentOption[]
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active || !$this->isConfigured() || !$this->acceptsCurrency((int) $params['cart']->id_currency)) {
            return [];
        }
        $idLang = (int) $this->context->language->id;
        $this->context->smarty->assign('turmite_description', $this->getDescription($idLang));

        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->getTitle($idLang))
            ->setAction($this->context->link->getModuleLink($this->name, 'payment', [], true))
            ->setAdditionalInformation($this->fetch('module:turmite/views/templates/hook/payment_option.tpl'));

        return [$option];
    }

    /**
     * @param int $idCurrency
     *
     * @return bool
     */
    public function acceptsCurrency($idCurrency)
    {
        $currencies = $this->getCurrency($idCurrency);

        return is_array($currencies) && in_array($idCurrency, array_map('intval', array_column($currencies, 'id_currency')), true);
    }

    /**
     * @param array{order: Order} $params
     *
     * @return string
     */
    public function hookDisplayPaymentReturn($params)
    {
        return $this->renderPaymentStatus($params['order'], true);
    }

    /**
     * @param array{order: Order} $params
     *
     * @return string
     */
    public function hookDisplayOrderDetail($params)
    {
        return $this->renderPaymentStatus($params['order'], false);
    }

    /**
     * @param Order $order
     * @param bool $showPaid
     *
     * @return string
     */
    private function renderPaymentStatus($order, $showPaid)
    {
        if (!$this->active || $order->module !== $this->name) {
            return '';
        }
        $open = [(int) Configuration::getGlobalValue(self::CONFIG_STATE_WAITING), (int) Configuration::getGlobalValue(self::CONFIG_STATE_HOLD)];
        $pending = in_array((int) $order->current_state, $open, true);
        if (!$pending && !($showPaid && $order->hasBeenPaid())) {
            return '';
        }
        $invoice = Turmite\PrestaShop\Store::getLatestInvoice((int) $order->id_cart);
        $this->context->smarty->assign([
            'turmite_pending' => $pending,
            'turmite_invoice_url' => $invoice ? $invoice['invoice_url'] : '',
        ]);

        return $this->fetch('module:turmite/views/templates/hook/payment_status.tpl');
    }

    /**
     * @param array{id_order: int} $params
     *
     * @return string
     */
    public function hookDisplayAdminOrderMainBottom($params)
    {
        $order = new Order((int) $params['id_order']);
        if ($order->module !== $this->name) {
            return '';
        }
        $events = [];
        foreach (Turmite\PrestaShop\Store::getEvents((int) $order->id_cart) as $event) {
            $event['text'] = $this->describeEvent($event);
            $event['date'] = Tools::displayDate($event['date_add'], true);
            $events[] = $event;
        }
        $this->context->smarty->assign([
            'turmite_invoices' => Turmite\PrestaShop\Store::getInvoices((int) $order->id_cart),
            'turmite_events' => $events,
        ]);

        return $this->fetch('module:turmite/views/templates/admin/order.tpl');
    }

    /**
     * @param array<string, string> $event
     *
     * @return string
     */
    private function describeEvent(array $event)
    {
        switch ($event['note']) {
            case 'mismatch':
                return $this->trans('Does not agree with the order: %fields%. Examine the payment in the Turmite dashboard.', ['%fields%' => $event['mismatch']], 'Modules.Turmite.Admin');
            case 'double':
                return $this->trans('The order was already paid. Examine this payment for a double payment.', [], 'Modules.Turmite.Admin');
            case 'more':
                return $this->trans('More funds arrived after the payment was finished.', [], 'Modules.Turmite.Admin');
            case 'older':
                return $this->trans('An older payment of the same order. No change.', [], 'Modules.Turmite.Admin');
            case 'late':
                return $this->trans('This update arrived after a newer one. No change.', [], 'Modules.Turmite.Admin');
            case 'partial':
                return $this->trans('The customer can send the rest to the same address.', [], 'Modules.Turmite.Admin');
            default:
                return '';
        }
    }

    /**
     * Gives the customer a new cart with the products of an order that is not paid.
     *
     * @param int $idCart
     *
     * @return bool
     */
    public function restoreCart($idCart)
    {
        $copy = (new Cart((int) $idCart))->duplicate();
        if (!$copy || !Validate::isLoadedObject($copy['cart']) || !$copy['success']) {
            return false;
        }
        $this->context->cart = $copy['cart'];
        $this->context->cookie->id_cart = (int) $copy['cart']->id;
        $this->context->cookie->write();
        CartRule::autoAddToCart($this->context);

        return true;
    }

    /**
     * @param string $message
     * @param int $severity 1 information, 2 warning, 3 error
     * @param int|null $idOrder
     */
    public function log($message, $severity, $idOrder = null)
    {
        PrestaShopLogger::addLog('Turmite: ' . strip_tags($message), $severity, null, $idOrder ? 'Order' : 'Turmite', $idOrder, true);
    }
}
