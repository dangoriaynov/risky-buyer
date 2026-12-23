<?php
// WooCommerce and the plugin make their tables and roles; a separate step, because the first load has none of them.
ini_set( 'error_log', '/dev/null' );
$_SERVER['HTTP_HOST'] = 'shop.test';
require '/var/www/html/wp-load.php';
WC_Install::install();
Riskybuyer_Local_Table_Provider::maybe_install();
