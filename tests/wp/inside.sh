#!/usr/bin/env bash
# Runs in the container: installs the shop, then the suite once per order storage.
set -euo pipefail
cp -r /usr/src/wordpress/. /var/www/html
cd /var/www/html
cp wp-config-docker.php wp-config.php
ln -s /plugin wp-content/plugins/risky-buyer
ln -s /woocommerce wp-content/plugins/woocommerce
php /plugin/tests/wp/install.php
php /plugin/tests/wp/activate.php
status=0
for storage in hpos posts; do
  ORDER_STORAGE=$storage php /plugin/tests/wp/run.php "$@" || status=1
done
exit $status
