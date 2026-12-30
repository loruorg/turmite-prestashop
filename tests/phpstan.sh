#!/usr/bin/env bash
# PHPStan against the classes of PrestaShop 8 and 9. Needs Docker, and downloads PHPStan to the temp folder.
#
#   phpstan.sh [IMAGE_TAG...]
set -euo pipefail

VERSION=2.4.1
root=$(cd "$(dirname "$0")/.." && pwd)
phar=${TMPDIR:-/tmp}/phpstan-$VERSION.phar
[ -s "$phar" ] || curl -fsSL -o "$phar" "https://github.com/phpstan/phpstan/releases/download/$VERSION/phpstan.phar"
[ $# -gt 0 ] || set -- 8.2.9-8.1-apache 9.2.2-apache
for tag in "$@"; do
	echo "PrestaShop $tag"
	docker run --rm --network host -v "$root:/module:ro" -v "$phar:/phpstan.phar:ro" -w /var/www/html --entrypoint php \
		"prestashop/prestashop:$tag" -d memory_limit=2G /phpstan.phar analyse --no-progress -c /module/phpstan.neon
done
