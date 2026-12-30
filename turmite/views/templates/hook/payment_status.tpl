{**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License that is bundled with this package in the file LICENSE.
 * It is also available at this URL: https://opensource.org/licenses/MIT
 *
 * @author    Turmite <contact@turmite.com>
 * @copyright Turmite
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
{if $turmite_pending}
  <p>{l s='The payment is not confirmed yet. The order status changes when the network confirms the payment.' d='Modules.Turmite.Shop'}</p>
  {if $turmite_invoice_url}
    <p><a class="btn btn-primary" href="{$turmite_invoice_url|escape:'htmlall':'UTF-8'}">{l s='Open the payment page' d='Modules.Turmite.Shop'}</a></p>
  {/if}
{else}
  <p>{l s='We received your crypto payment.' d='Modules.Turmite.Shop'}</p>
{/if}
