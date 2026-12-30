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
if (!defined('_PS_VERSION_')) {
    exit;
}

use Turmite\PrestaShop\Api;
use Turmite\PrestaShop\ApiException;
use Turmite\PrestaShop\OrderUpdater;
use Turmite\PrestaShop\Store;

/**
 * Places the order and sends the customer to the Turmite invoice.
 *
 * @property Turmite $module
 */
class TurmitePaymentModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $cart = $this->context->cart;
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Validate::isLoadedObject($cart) || !$cart->id_customer
            || !$cart->id_address_delivery || !$cart->id_address_invoice || !$this->isAvailable()
        ) {
            $this->backToCheckout();
        }

        // A double click sends two requests. The second one gets the order of the first.
        $url = Store::locked((int) $cart->id, fn (): ?string => $cart->orderExists() ? $this->findInvoice() : $this->placeOrder());
        if ($url === null) {
            $this->errors[] = $this->trans('The crypto payment could not start. Try again, or select a different payment method.', [], 'Modules.Turmite.Shop');
            $this->backToCheckout();
        }
        Tools::redirect($url);
    }

    private function isAvailable(): bool
    {
        // The address can change after the payment step, so check the country and group restrictions again.
        return $this->module->isConfigured()
            && $this->module->acceptsCurrency((int) $this->context->cart->id_currency)
            && in_array($this->module->name, array_column(Module::getPaymentModules(), 'name'), true);
    }

    private function findInvoice(): ?string
    {
        return Store::getLatestInvoice((int) $this->context->cart->id)['invoice_url'] ?? null;
    }

    /**
     * @return string|null the invoice URL, or null when Turmite made no invoice
     */
    private function placeOrder(): ?string
    {
        $cart = $this->context->cart;
        $customer = new Customer((int) $cart->id_customer);
        $this->module->validateOrder(
            (int) $cart->id,
            (int) Configuration::getGlobalValue(Turmite::CONFIG_STATE_WAITING),
            (float) $cart->getOrderTotal(),
            $this->module->getTitle((int) $cart->id_lang),
            null,
            [],
            (int) $cart->id_currency,
            false,
            $customer->secure_key
        );

        $order = new Order(Store::getOrderIds((int) $cart->id)[0]);
        try {
            $invoice = $this->createInvoice($order);
        } catch (ApiException $e) {
            $this->module->log(sprintf('No invoice for the order: %s (HTTP %d %s)', $e->getMessage(), $e->getCode(), $e->errorCode), 3, (int) $order->id);
            foreach (Store::getOrderIds((int) $cart->id) as $idOrder) {
                (new Order($idOrder))->setCurrentState((int) Configuration::get('PS_OS_ERROR'));
            }
            $this->module->restoreCart((int) $cart->id);

            return null;
        }
        Store::addInvoice((int) $cart->id, $invoice['id'], $invoice['url']);

        return $invoice['url'];
    }

    /**
     * @return array{id: string, url: string}
     *
     * @throws ApiException
     */
    private function createInvoice(Order $order): array
    {
        $currency = new Currency((int) $order->id_currency);
        $link = $this->context->link;
        $api = new Api(
            (string) Configuration::get(Turmite::CONFIG_URL),
            (string) Configuration::get(Turmite::CONFIG_API_KEY),
            $this->module->version
        );

        return $api->createInvoice([
            'price_amount' => OrderUpdater::total($order),
            'price_currency' => strtolower($currency->iso_code),
            'order_id' => (string) $order->id,
            'order_description' => $this->trans('Order #%reference%', ['%reference%' => $order->reference], 'Modules.Turmite.Shop'),
            'ipn_callback_url' => $this->module->getIpnUrl((int) $order->id_shop),
            'success_url' => $link->getPageLink('order-confirmation', true, null, [
                'id_cart' => (int) $order->id_cart,
                'id_module' => (int) $this->module->id,
                'id_order' => (int) $order->id,
                'key' => $order->secure_key,
            ]),
            'cancel_url' => $link->getModuleLink($this->module->name, 'cancel', ['id_order' => (int) $order->id, 'key' => $order->secure_key], true),
        ]);
    }

    private function backToCheckout(): void
    {
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
