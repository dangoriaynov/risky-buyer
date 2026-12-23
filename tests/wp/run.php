<?php
// Runs tests/integration/*.php inside WordPress. Each test gets a clean shop: its writes are rolled back.
$_SERVER['HTTP_HOST'] = 'shop.test';
$storage              = getenv( 'ORDER_STORAGE' ) ?: 'hpos';

// The storage is read while WooCommerce boots, so it has to be in place before that.
$GLOBALS['wp_filter']['pre_option_woocommerce_custom_orders_table_enabled'][10]['test'] = array(
	'function'      => function () use ( $storage ) {
		return 'hpos' === $storage ? 'yes' : 'no';
	},
	'accepted_args' => 0,
);
require '/var/www/html/wp-load.php';

$used = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'posts';
if ( $used !== $storage ) {
	fwrite( STDERR, "asked for the $storage order storage, WooCommerce uses $used\n" );
	exit( 1 );
}

require __DIR__ . '/helpers.php';
$only = $argv[1] ?? '';
foreach ( glob( dirname( __DIR__ ) . '/integration/*.php' ) as $file ) {
	Shop_Tests::$file = basename( $file, '.php' );
	require $file;
}
exit( Shop_Tests::run( $only, $storage ) );
