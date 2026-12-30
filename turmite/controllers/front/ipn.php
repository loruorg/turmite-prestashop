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
use Turmite\PrestaShop\Payment;
use Turmite\PrestaShop\Signature;

/**
 * Receives the payment updates (IPN) of the Turmite server. The signature is the only access control.
 *
 * @property Turmite $module
 */
class TurmiteIpnModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function postProcess()
    {
        $body = (string) file_get_contents('php://input');
        $timestamp = (string) ($_SERVER['HTTP_X_TURMITE_TIMESTAMP'] ?? '');
        $signature = (string) ($_SERVER['HTTP_X_TURMITE_SIGNATURE'] ?? '');
        if (!Signature::verify($body, $timestamp, $signature, (string) Configuration::get(Turmite::CONFIG_IPN_SECRET))) {
            PrestaShopLogger::addLog('Turmite: refused an IPN. The signature is missing or wrong, or the clock of a server is wrong.', 2, null, 'Turmite');
            $this->reply(401, 'bad signature');
        }
        if (!is_array(json_decode($body, true))) {
            $this->reply(400, 'bad json');
        }
        $payment = Payment::fromJson($body);
        if ($payment === null) {
            // A test event has no payment.
            $this->reply(200);
        }

        try {
            $found = (new OrderUpdater($this->module, (int) $this->context->shop->id))->apply($payment);
        } catch (Throwable $e) {
            $this->module->log(sprintf('IPN for payment %s failed: %s', $payment->id, $e->getMessage()), 3);
            $this->reply(500, 'internal error');
        }
        $found ? $this->reply(200) : $this->reply(404, 'order not found');
    }

    private function reply(int $status, string $error = ''): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        exit(json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error]));
    }

    /**
     * Payments of placed orders must arrive during maintenance.
     */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    protected function geolocationManagement($defaultCountry)
    {
        return false;
    }

    protected function sslRedirection()
    {
    }

    protected function canonicalRedirection($canonical_url = '')
    {
    }
}
