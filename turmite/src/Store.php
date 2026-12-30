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
 * The tables of the module, and the locks. The orders of one cart have one Turmite invoice, so the key is the cart.
 */
final class Store
{
    private const LOCK_TIMEOUT = 15;

    public static function createTables(): bool
    {
        return \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'turmite_invoice` (
                `invoice_id` VARCHAR(20) NOT NULL,
                `id_cart` INT UNSIGNED NOT NULL,
                `invoice_url` VARCHAR(512) NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`invoice_id`),
                KEY `id_cart` (`id_cart`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        ) && \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'turmite_event` (
                `id_turmite_event` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_cart` INT UNSIGNED NOT NULL,
                `payment_id` VARCHAR(20) NOT NULL,
                `status` VARCHAR(32) NOT NULL,
                `actually_paid` VARCHAR(80) NOT NULL,
                `pay_amount` VARCHAR(80) NOT NULL,
                `pay_currency` VARCHAR(32) NOT NULL,
                `network` VARCHAR(32) NOT NULL,
                `payin_hash` VARCHAR(128) NOT NULL,
                `payment_updated_at` VARCHAR(32) NOT NULL,
                `action` VARCHAR(16) NOT NULL,
                `note` VARCHAR(16) NOT NULL,
                `mismatch` VARCHAR(64) NOT NULL,
                `applied` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_turmite_event`),
                UNIQUE KEY `event` (`id_cart`, `payment_id`, `status`, `actually_paid`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    public static function dropTables(): bool
    {
        return \Db::getInstance()->execute(
            'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'turmite_invoice`, `' . _DB_PREFIX_ . 'turmite_event`'
        );
    }

    public static function addInvoice(int $idCart, string $invoiceId, string $invoiceUrl): void
    {
        self::insert('turmite_invoice', ['invoice_id' => $invoiceId, 'id_cart' => $idCart, 'invoice_url' => $invoiceUrl]);
    }

    /**
     * @return array<int, array<string, string>> newest first
     */
    public static function getInvoices(int $idCart): array
    {
        return self::select('SELECT * FROM `' . _DB_PREFIX_ . 'turmite_invoice` WHERE `id_cart` = ' . $idCart . ' ORDER BY `date_add` DESC, `invoice_id` DESC');
    }

    /**
     * @return array<string, string>|null
     */
    public static function getLatestInvoice(int $idCart): ?array
    {
        return self::getInvoices($idCart)[0] ?? null;
    }

    /**
     * Saves an event before its change on the orders. Call setApplied() after the change.
     */
    public static function addEvent(int $idCart, Payment $payment, Decision $decision): int
    {
        self::insert('turmite_event', [
            'id_cart' => $idCart,
            'payment_id' => $payment->id,
            'status' => $payment->status,
            'actually_paid' => $payment->actuallyPaid,
            'pay_amount' => $payment->payAmount,
            'pay_currency' => $payment->payCurrency,
            'network' => $payment->network,
            'payin_hash' => $payment->payinHash,
            'payment_updated_at' => $payment->updatedAt,
            'action' => $decision->action,
            'note' => $decision->note,
            'mismatch' => implode(', ', $decision->mismatch),
        ]);

        return (int) \Db::getInstance()->Insert_ID();
    }

    public static function setApplied(int $idEvent): void
    {
        if (!\Db::getInstance()->update('turmite_event', ['applied' => 1], '`id_turmite_event` = ' . $idEvent)) {
            throw new \RuntimeException('Database error: ' . \Db::getInstance()->getMsgError());
        }
    }

    /**
     * @return array<int, array<string, string>> oldest first
     */
    public static function getEvents(int $idCart): array
    {
        return self::select('SELECT * FROM `' . _DB_PREFIX_ . 'turmite_event` WHERE `id_cart` = ' . $idCart . ' ORDER BY `id_turmite_event`');
    }

    public static function getCartIdOfOrder(int $idOrder, int $idShop): int
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT `id_cart` FROM `' . _DB_PREFIX_ . 'orders`
            WHERE `id_order` = ' . $idOrder . ' AND `id_shop` = ' . $idShop . ' AND `module` = \'turmite\'',
            false
        );
    }

    /**
     * One cart makes more than one order when its products ship apart.
     *
     * @return int[]
     */
    public static function getOrderIds(int $idCart): array
    {
        return array_map('intval', array_column(
            self::select('SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . $idCart . ' ORDER BY `id_order`'),
            'id_order'
        ));
    }

    public static function hasTransaction(string $orderReference, string $transactionId): bool
    {
        return (bool) \Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'order_payment`
            WHERE `order_reference` = \'' . pSQL($orderReference) . '\' AND `transaction_id` = \'' . pSQL($transactionId) . '\'',
            false
        );
    }

    /**
     * Runs the task while no other request works on the same cart.
     *
     * @template T
     *
     * @param callable(): T $task
     *
     * @return T
     */
    public static function locked(int $idCart, callable $task): mixed
    {
        // MySQL locks have one name space for all databases of the server.
        $name = 'turmite_' . md5(_DB_NAME_ . _DB_PREFIX_) . '_' . $idCart;
        if ((int) \Db::getInstance()->getValue('SELECT GET_LOCK(\'' . pSQL($name) . '\', ' . self::LOCK_TIMEOUT . ')', false) !== 1) {
            throw new \RuntimeException('Cart ' . $idCart . ' is locked by another request.');
        }
        try {
            return $task();
        } finally {
            \Db::getInstance()->getValue('SELECT RELEASE_LOCK(\'' . pSQL($name) . '\')', false);
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    private static function select(string $sql): array
    {
        $rows = \Db::getInstance()->executeS($sql, true, false);
        if (!is_array($rows)) {
            throw new \RuntimeException('Database error: ' . \Db::getInstance()->getMsgError());
        }

        return $rows;
    }

    /**
     * @param array<string, string|int> $row
     */
    private static function insert(string $table, array $row): void
    {
        $row['date_add'] = date('Y-m-d H:i:s');
        if (!\Db::getInstance()->insert($table, array_map(static fn ($value) => pSQL((string) $value), $row))) {
            throw new \RuntimeException('Database error: ' . \Db::getInstance()->getMsgError());
        }
    }
}
