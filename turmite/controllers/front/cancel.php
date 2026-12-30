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

use Turmite\PrestaShop\OrderUpdater;

/**
 * The customer comes back from the invoice without a payment. Cancels the order and gives the customer the cart back.
 *
 * @property Turmite $module
 */
class TurmiteCancelModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $order = new Order((int) Tools::getValue('id_order'));
        if (Validate::isLoadedObject($order)
            && $order->module === $this->module->name
            && (int) $order->id_customer === (int) $this->context->customer->id
            && hash_equals((string) $order->secure_key, (string) Tools::getValue('key'))
            && !$order->hasBeenPaid()
        ) {
            // The order holds the stock, so cancel it before the products go into a new cart.
            OrderUpdater::cancel((int) $order->id_cart);
            $cart = $this->context->cart;
            if (!(Validate::isLoadedObject($cart) && $cart->nbProducts() > 0) && $this->module->restoreCart((int) $order->id_cart)) {
                $this->warning[] = $this->trans('The payment was not completed. You can place the order again.', [], 'Modules.Turmite.Shop');
            }
        }
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
