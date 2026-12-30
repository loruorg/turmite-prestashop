# Turmite for PrestaShop

Payment module for PrestaShop 8 and 9. It sends the customer to an invoice of a Turmite server and changes the order when a signed
IPN arrives. `turmite/` is the module as it goes into the zip.

- `controllers/front/payment.php` places the order and makes the invoice. `ipn.php` receives the payment updates. `cancel.php` gives
  the cart back after an expired payment.
- `src/Decision.php` decides what an IPN changes. It has no side effects, so `tests/unit.php` covers it.
- `src/OrderUpdater.php` applies the decision under a MySQL lock. An event is saved before the change and marked `applied` after it,
  so a repeated IPN finishes a change that failed.
- All orders of one cart have one invoice, so the tables use the cart ID.
- `turmite.php` must parse on PHP 7.2. The other files need PHP 8.1.
- The PrestaShop Validator needs the license comment in each file, an `index.php` in each folder and escaped Smarty variables.
  No overrides, and no `_PS_VERSION_` in `ps_versions_compliancy`.

## Test

- `php tests/unit.php`
- `php-cs-fixer check --diff`
- `tests/phpstan.sh` (Docker)
- End to end, on a Linux host with Docker and Node:

  ```sh
  cd tests/e2e
  npm install && npx playwright install chromium
  ./turmite-testbed up
  ./shop.sh up && ./shop.sh deploy
  node run.mjs 8
  node run.mjs 9
  ./shop.sh down && ./turmite-testbed down
  ```

## Release

1. Set the version in `turmite/turmite.php` and `turmite/config.xml`. A change of the tables needs a file in `turmite/upgrade/`.
2. Push to `main` and wait for CI.
3. `git tag v1.2.3 && git push origin v1.2.3`. The release workflow attaches `turmite.zip` to the GitHub release.
