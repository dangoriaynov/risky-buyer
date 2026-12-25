<?php
// The forms of the plugin's own page.

/** Submits a form of the page; returns where it leads: [ tab, type, notice, open form ]. */
function submit_form( array $post ) {
	$_POST    = wp_slash( $post + array( '_wpnonce' => wp_create_nonce( 'riskybuyer_admin' ) ) );
	$_REQUEST = $_POST;
	$catch    = function ( $location ) {
		throw new RuntimeException( $location );
	};
	add_filter( 'wp_redirect', $catch );
	try {
		Riskybuyer_Admin_Page::instance()->handle_actions();
		$location = '';
	} catch ( RuntimeException $e ) {
		$location = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $catch );
	forget_index();
	parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $q );
	return array( $q['tab'] ?? '', $q['riskybuyer_type'] ?? '', $q['riskybuyer_notice'] ?? '', $q['rb_open'] ?? '' );
}

function page( array $get = array() ) {
	$_GET = $get;
	ob_start();
	Riskybuyer_Admin_Page::instance()->render_page();
	return ob_get_clean();
}

it( 'the add form adds a client and offers the same reason next time', function () {
	as_user( 'shop_manager' );
	same(
		array( 'add', 'success', 'Client added to the list.', 'single' ),
		submit_form( array( 'riskybuyer_action' => 'add', 'name' => "O'Neil Ltd", 'phone' => '0888 123 456', 'reason' => 'abusive', 'note' => 'n' ) ),
		'answer'
	);
	$entry = Riskybuyer_Blacklist::instance()->all()[0];
	same( array( "O'Neil Ltd", '+359888123456', 'abusive', 'n' ), array( $entry['name_raw'], $entry['phone_raw'], $entry['reason_code'], $entry['note'] ), 'entry' );
	same( 2, preg_match_all( '/value="abusive"[^>]*selected/', page( array( 'tab' => 'add' ) ) ), 'forms with the reason chosen' );
	same( array( 'add', 'error' ), array_slice( submit_form( array( 'riskybuyer_action' => 'add', 'phone' => '12' ) ), 0, 2 ), 'neither phone nor name' );
} );

it( 'the bulk form says how many it added, skipped and could not read', function () {
	flag( '0888123456', '' );
	same(
		array( 'add', 'success', 'Added: 1 · skipped (already in list): 1 · invalid: 1', 'bulk' ),
		submit_form( array( 'riskybuyer_action' => 'bulk_add', 'bulk' => "0888123456\n0877000111, Мария Петрова\n--", 'reason' => 'fake' ) ),
		'answer'
	);
} );

it( 'only an administrator edits and removes entries on the page', function () {
	$entry  = flag( '0888123456', 'Иван Петров' );
	$update = array( 'riskybuyer_action' => 'update', 'uuid' => $entry['uuid'], 'name' => 'Иван П.', 'phone' => '0888123456', 'reason' => 'other' );
	$delete = array( 'riskybuyer_action' => 'delete', 'uuid' => $entry['uuid'] );

	as_user( 'shop_manager' );
	same( array( 'list', 'error' ), array_slice( submit_form( $update ), 0, 2 ), 'edit by a manager' );
	same( array( 'list', 'error' ), array_slice( submit_form( $delete ), 0, 2 ), 'removal by a manager' );
	same( 'Иван Петров', Riskybuyer_Blacklist::instance()->all()[0]['name_raw'], 'name' );
	same( false, strpos( page(), 'riskybuyer_action' ), 'buttons in the list of a manager' );

	as_user( 'administrator' );
	same( array( 'list', 'success', 'Entry updated.', '' ), submit_form( $update ), 'edit' );
	contains( 'Иван П.', page(), 'list' );
	same( array( 'list', 'error', 'Database write error.', '' ), submit_form( array( 'name' => str_repeat( 'Ж', 192 ) ) + $update ), 'a name longer than the table holds' );
	same( array( 'list', 'success', 'Entry removed.', '' ), submit_form( $delete ), 'removal' );
	contains( 'No entries.', page(), 'list' );
} );

it( 'what customers and other sites wrote is shown as text', function () {
	$bad   = '"><img src=x onerror=alert(1)>';
	$entry = flag( '0888123456', $bad, 'fake', $bad );
	Riskybuyer_Blacklist::instance()->provider()->update( $entry['uuid'], array( 'note' => $bad, 'source_site' => $bad, 'created_by_name' => $bad ) );
	$order = order( '0888123456', 'A B' );
	$_GET  = array( 'action' => 'edit', 'id' => $order->get_id() );
	set_current_screen( 'hpos' === getenv( 'ORDER_STORAGE' ) ? 'woocommerce_page_wc-orders' : 'shop_order' );
	ob_start();
	Riskybuyer_Order_Metabox::instance()->order_notice();
	Riskybuyer_Order_Metabox::instance()->render_box( $order );
	$pages = array( 'order' => ob_get_clean(), 'list' => page(), 'form' => page( array( 'edit' => $entry['uuid'] ) ), 'notice' => page( array( 'riskybuyer_notice' => $bad ) ) );
	foreach ( $pages as $where => $html ) {
		contains( '&lt;img', $html, $where );
		same( false, strpos( $html, '<img' ), "$where: a tag" );
	}
} );
