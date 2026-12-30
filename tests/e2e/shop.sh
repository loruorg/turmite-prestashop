#!/usr/bin/env bash
# PrestaShop shops for the end-to-end tests, on a Linux host with Docker. All containers use the host network.
#
#   shop.sh up [8|9]       start the shops (the first start installs PrestaShop, about 2 minutes)
#   shop.sh deploy [8|9]   copy the module into the shops and install it
#   shop.sh down           remove the containers and their data
#
# Settings: SHOP_NAME (default tm-prestashop), SHOP_PORT (default 18210). MariaDB gets SHOP_PORT, the shops the next ports.
set -euo pipefail

NAME=${SHOP_NAME:-tm-prestashop}
PORT=${SHOP_PORT:-18210}
ONLY=${2:-}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SHOPS=("8 $((PORT + 1)) prestashop/prestashop:8.2.9-8.1-apache" "9 $((PORT + 2)) prestashop/prestashop:9.2.2-apache")

each() {
	local shop
	for shop in "${SHOPS[@]}"; do
		[ -z "$ONLY" ] || [ "$ONLY" = "${shop%% *}" ] || continue
		# shellcheck disable=SC2086
		"$1" $shop
	done
}

start() {
	docker run -d --label fleet=1 --name "$NAME-$1" --network host \
		-e DB_SERVER=127.0.0.1 -e DB_PORT="$PORT" -e DB_USER=root -e DB_PASSWD=shop -e DB_NAME="ps$1" -e PS_ERASE_DB=1 -e PS_INSTALL_DB=1 \
		-e PS_INSTALL_AUTO=1 -e PS_DOMAIN="localhost:$2" -e PS_FOLDER_INSTALL=setup -e PS_COUNTRY=US \
		-e ADMIN_MAIL=demo@example.com -e ADMIN_PASSWD=turmite-testbed-only --entrypoint bash "$3" -c \
		"sed -i 's/^Listen 80\$/Listen 127.0.0.1:$2/' /etc/apache2/ports.conf; sed -i 's/:80>/:$2>/' /etc/apache2/sites-available/*.conf
		mkdir /tmp/post-install-scripts; printf '#!/bin/sh\nmv /var/www/html/admin[!-]* /var/www/html/backoffice || mv /var/www/html/admin /var/www/html/backoffice\n' >/tmp/post-install-scripts/admin.sh
		chmod +x /tmp/post-install-scripts/admin.sh; exec /tmp/docker_run.sh" >/dev/null
}

deploy() {
	docker exec "$NAME-$1" rm -rf /var/www/html/modules/turmite
	docker cp -q "$ROOT/turmite" "$NAME-$1:/var/www/html/modules/turmite"
	docker exec "$NAME-$1" chown -R www-data:www-data /var/www/html/modules/turmite
	docker exec -u www-data "$NAME-$1" php -d memory_limit=-1 bin/console prestashop:module install turmite
}

remove() { docker rm -fv "$NAME-$1" >/dev/null 2>&1 || true; }

case ${1:-} in
up)
	each remove
	docker container inspect "$NAME-db" >/dev/null 2>&1 || docker run -d --label fleet=1 --name "$NAME-db" --network host \
		--tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=shop mariadb:11.4 --port="$PORT" --bind-address=127.0.0.1 \
		--innodb-flush-log-at-trx-commit=0 >/dev/null
	each start
	;;
deploy) each deploy ;;
down)
	each remove
	docker rm -fv "$NAME-db" >/dev/null 2>&1 || true
	;;
*)
	sed -n '2,9p' "$0"
	exit 2
	;;
esac
