# Turmite for PrestaShop

Accept Bitcoin, Monero, USDT, USDC and other coins in PrestaShop through your own [Turmite](https://turmite.com) server. Turmite is a free, open source crypto payment gateway that you host yourself.

The customer selects "Crypto" at checkout and pays on the invoice page of your server. Turmite sends signed payment updates (IPN) to the shop, and the module changes the order status.

The module holds no keys and no funds. It sends requests only to your Turmite server, and it has no tracking.

## Requirements

- PrestaShop 8 or 9
- PHP 8.1 or later with the curl extension
- A Turmite server, an API key and the IPN secret of a Turmite project

## Install

1. Download `turmite.zip` from the [latest release](https://github.com/turmitehq/turmite-prestashop/releases).
2. In the back office, open Modules > Module Manager > Upload a module and select the zip.
3. Click Configure and fill in the settings.

## Settings

| Setting | Value |
|---|---|
| Turmite URL | The site URL of your Turmite server, for example `https://pay.example.com`. It can have a path |
| API key | An API key of your project. It starts with `tm_` |
| IPN secret | The IPN secret of the same project |
| Title, Description | The texts at checkout, in each language of the shop |
| Order status on payment | The status of a paid order. The default is "Payment accepted" |

Customers see the payment method when the URL, the key and the secret are set. In a multistore, each shop can have its own settings.

The settings page shows the IPN URL of the shop. Your Turmite server must be able to reach it.

## Order status

| Turmite status | PrestaShop order |
|---|---|
| Order placed, no payment yet | Waiting for crypto payment |
| `waiting`, `confirming`, `confirmed` | No change |
| `partially_paid` | Crypto payment on hold |
| `finished` | The status in "Order status on payment". The Turmite payment ID is the transaction ID |
| `expired` | Canceled |
| `refunded` | Refunded |

A payment that does not agree with the order (amount, currency or invoice) puts the order on hold. The order page in the back office shows each payment update.

The [documentation](https://turmite.com/docs/prestashop/) has the details and help for problems.

## Test

Connect the shop to a Turmite server with `TURMITE_MODE=testnet` and pay an order with testnet coins. To run the tests of the module, see [AGENTS.md](AGENTS.md).

## License

[MIT](LICENSE). The source of the server is in [turmitehq/turmite](https://github.com/turmitehq/turmite).
