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

namespace Turmite\PrestaShop;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Applies the payment of an IPN to the orders of its cart.
 */
final class OrderUpdater
{
    public function __construct(private readonly \Turmite $module, private readonly int $idShop)
    {
    }

    /**
     * @return bool false when this shop has no such order
     */
    public function apply(Payment $payment): bool
    {
        $idCart = ctype_digit($payment->orderId) ? Store::getCartIdOfOrder((int) $payment->orderId, $this->idShop) : 0;
        if ($idCart === 0) {
            return false;
        }
        Store::locked($idCart, function () use ($payment, $idCart): void {
            $this->applyLocked($payment, $idCart);
        });

        return true;
    }

    /**
     * Cancels the orders of a cart that still wait for the payment. A payment that arrives later makes them paid.
     */
    public static function cancel(int $idCart): void
    {
        Store::locked($idCart, static function () use ($idCart): void {
            foreach (Store::getOrderIds($idCart) as $idOrder) {
                $order = new \Order($idOrder);
                if (self::state($order) === Decision::STATE_WAITING) {
                    $order->setCurrentState((int) \Configuration::get('PS_OS_CANCELED'));
                }
            }
        });
    }

    private function applyLocked(Payment $payment, int $idCart): void
    {
        // PrestaShop caches loaded objects, so load the orders only inside the lock.
        $orders = array_map(static fn (int $id): \Order => new \Order($id), Store::getOrderIds($idCart));
        $events = Store::getEvents($idCart);
        foreach ($events as $event) {
            if ($event['payment_id'] === $payment->id && $event['status'] === $payment->status && $event['actually_paid'] === $payment->actuallyPaid) {
                if (!$event['applied']) {
                    // An error stopped this change the first time. Each step of it can run again.
                    $this->change($event['action'], $orders, $payment);
                    Store::setApplied((int) $event['id_turmite_event']);
                }

                return;
            }
        }

        $decision = $this->decide($payment, $orders, $events);
        $idEvent = Store::addEvent($idCart, $payment, $decision);
        $this->change($decision->action, $orders, $payment);
        Store::setApplied($idEvent);
    }

    /**
     * @param \Order[] $orders
     * @param array<int, array<string, string>> $events
     */
    private function decide(Payment $payment, array $orders, array $events): Decision
    {
        $seen = [];
        foreach ($events as $event) {
            $seen[$event['payment_id']] = max($seen[$event['payment_id']] ?? '', $event['payment_updated_at']);
        }
        $first = $orders[0];
        $unpaid = array_filter($orders, static fn (\Order $order): bool => !$order->hasBeenPaid());

        return Decision::make(
            $payment,
            self::total($first),
            (new \Currency((int) $first->id_currency))->iso_code,
            array_column(Store::getInvoices((int) $first->id_cart), 'invoice_id'),
            self::state($first),
            $unpaid === [],
            Store::hasTransaction($first->reference, $payment->id),
            $seen
        );
    }

    /**
     * The total of all orders of the cart, as a decimal string in the order currency.
     */
    public static function total(\Order $order): string
    {
        return number_format($order->getOrdersTotalPaid(), (int) (new \Currency((int) $order->id_currency))->precision, '.', '');
    }

    private static function state(\Order $order): string
    {
        return match ((int) $order->current_state) {
            (int) \Configuration::getGlobalValue(\Turmite::CONFIG_STATE_WAITING) => Decision::STATE_WAITING,
            (int) \Configuration::getGlobalValue(\Turmite::CONFIG_STATE_HOLD) => Decision::STATE_HOLD,
            default => Decision::STATE_OTHER,
        };
    }

    /**
     * @param \Order[] $orders
     */
    private function change(string $action, array $orders, Payment $payment): void
    {
        $key = match ($action) {
            Decision::PAY => \Turmite::CONFIG_STATE_PAID,
            Decision::HOLD => \Turmite::CONFIG_STATE_HOLD,
            Decision::CANCEL => 'PS_OS_CANCELED',
            Decision::FAIL => 'PS_OS_ERROR',
            Decision::REFUND => 'PS_OS_REFUND',
            default => null,
        };
        if ($key === null) {
            return;
        }

        // The payment comes first: PrestaShop links it to the invoice that the paid status makes.
        if ($action === Decision::PAY && !Store::hasTransaction($orders[0]->reference, $payment->id)) {
            $this->addPayment($orders[0], $payment);
        }
        foreach ($orders as $order) {
            $order->setCurrentState((int) \Configuration::get($key));
        }
        $this->module->log(sprintf('Payment %s is %s. Action on the order: %s.', $payment->id, $payment->status, $action), 1, (int) $orders[0]->id);
    }

    private function addPayment(\Order $order, Payment $payment): void
    {
        $invoice = $order->getInvoicesCollection()->getFirst();
        if (!$order->addOrderPayment(self::total($order), null, $payment->id, null, null, $invoice instanceof \OrderInvoice ? $invoice : null)) {
            throw new \RuntimeException('The payment was not saved on order ' . $order->id . '.');
        }
    }
}
