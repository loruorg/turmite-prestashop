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
 * What an IPN changes on an order. This class reads and writes nothing.
 */
final class Decision
{
    public const NONE = 'none';
    public const PAY = 'pay';
    public const HOLD = 'hold';
    public const CANCEL = 'cancel';
    public const FAIL = 'fail';
    public const REFUND = 'refund';

    public const STATE_WAITING = 'waiting';
    public const STATE_HOLD = 'hold';
    public const STATE_OTHER = 'other';

    /**
     * @param string $action one of the action constants
     * @param string $note why, for the merchant: mismatch, double, more, older, late, partial or empty
     * @param string[] $mismatch fields of the IPN that do not agree with the order
     */
    private function __construct(
        public readonly string $action,
        public readonly string $note = '',
        public readonly array $mismatch = [],
    ) {
    }

    /**
     * @param string $total order total as a decimal string
     * @param string $currency ISO code of the order currency
     * @param string[] $invoiceIds Turmite invoices of the order
     * @param string $state one of the state constants
     * @param bool $wasPaid the order is paid, or was paid at one time
     * @param bool $paidByThis this payment paid the order
     * @param array<string|int, string> $seen latest updated_at of each payment of the order, by payment ID
     */
    public static function make(
        Payment $payment,
        string $total,
        string $currency,
        array $invoiceIds,
        string $state,
        bool $wasPaid,
        bool $paidByThis,
        array $seen,
    ): self {
        $mismatch = [];
        if (!in_array($payment->invoiceId, $invoiceIds, true)) {
            $mismatch[] = 'invoice_id';
        }
        if (strtolower($payment->priceCurrency) !== strtolower($currency)) {
            $mismatch[] = 'price_currency';
        }
        if (!is_numeric($payment->priceAmount) || (float) $payment->priceAmount !== (float) $total) {
            $mismatch[] = 'price_amount';
        }
        if ($mismatch) {
            return new self($wasPaid || $state === self::STATE_HOLD ? self::NONE : self::HOLD, 'mismatch', $mismatch);
        }

        if (in_array($payment->status, ['waiting', 'confirming', 'confirmed'], true)) {
            return new self(self::NONE);
        }

        // Turmite repeats a failed IPN for two days, so an old status can arrive after a newer one.
        if (isset($seen[$payment->id]) && strcmp($payment->updatedAt, $seen[$payment->id]) < 0) {
            return new self(self::NONE, 'late');
        }

        if ($payment->status === 'finished') {
            if (!$wasPaid) {
                return new self(self::PAY);
            }

            return new self(self::NONE, $paidByThis ? 'more' : 'double');
        }
        if ($payment->status === 'refunded' && $wasPaid) {
            return new self($paidByThis ? self::REFUND : self::NONE);
        }

        // The customer can change the coin, which makes a new payment. The old one then expires.
        foreach (array_keys($seen) as $id) {
            if (self::compareIds((string) $id, $payment->id) > 0) {
                return new self(self::NONE, 'older');
            }
        }

        return match (true) {
            $payment->status === 'partially_paid' && !$wasPaid => new self($state === self::STATE_HOLD ? self::NONE : self::HOLD, 'partial'),
            $payment->status === 'refunded' && $state === self::STATE_HOLD => new self(self::REFUND),
            $payment->status === 'expired' && $state === self::STATE_WAITING => new self(self::CANCEL),
            $payment->status === 'failed' && $state === self::STATE_WAITING => new self(self::FAIL),
            default => new self(self::NONE),
        };
    }

    /**
     * Compares two decimal IDs that can be larger than an integer.
     */
    private static function compareIds(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
