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

/**
 * The return button of an expired payment. Gives the customer the cart back.
 *
 * @property Turmite $module
 */
class TurmiteCancelModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $order = new Order((int) Tools::getValue('id_order'));
        $cart = $this->context->cart;
        if (Validate::isLoadedObject($order)
            && $order->module === $this->module->name
            && (int) $order->id_customer === (int) $this->context->customer->id
            && !$order->hasBeenPaid()
            && !(Validate::isLoadedObject($cart) && $cart->nbProducts() > 0)
            && $this->module->restoreCart((int) $order->id_cart)
        ) {
            $this->warning[] = $this->trans('The payment was not completed. You can place the order again.', [], 'Modules.Turmite.Shop');
        }
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
