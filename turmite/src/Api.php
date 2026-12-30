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
 * Client for the merchant API of a Turmite server.
 */
final class Api
{
    private const TIMEOUT = 20;

    public function __construct(private readonly string $url, private readonly string $apiKey, private readonly string $version)
    {
    }

    /**
     * POST /v1/invoice.
     *
     * @param array<string, string> $fields
     *
     * @return array{id: string, url: string}
     *
     * @throws ApiException when the request fails or the answer is not an invoice
     */
    public function createInvoice(array $fields): array
    {
        $invoice = $this->post('/v1/invoice', $fields);
        $id = $invoice['id'] ?? null;
        $url = $invoice['invoice_url'] ?? null;
        if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id)
            || !is_string($url) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
        ) {
            throw new ApiException('The answer has no invoice ID or invoice URL.');
        }

        return ['id' => (string) $id, 'url' => $url];
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $fields): array
    {
        $curl = curl_init($this->url . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['x-api-key: ' . $this->apiKey, 'content-type: application/json', 'accept: application/json'],
            CURLOPT_USERAGENT => 'turmite-prestashop/' . $this->version,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::TIMEOUT,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($body)) {
            throw new ApiException('No answer: ' . curl_error($curl));
        }

        $data = json_decode($body, true, 64, JSON_BIGINT_AS_STRING);
        if ($status < 200 || $status > 299) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'The answer is not from the Turmite API.';
            throw new ApiException($message, $status, is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : '');
        }
        if (!is_array($data)) {
            throw new ApiException('The answer is not JSON.', $status);
        }

        return $data;
    }
}
