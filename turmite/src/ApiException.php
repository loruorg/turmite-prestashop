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
 * A request to the Turmite server that failed. The code is the HTTP status, or 0 without an answer.
 */
final class ApiException extends \Exception
{
    public function __construct(string $message, int $status = 0, public readonly string $errorCode = '')
    {
        parent::__construct($message, $status);
    }
}
