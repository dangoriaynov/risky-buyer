<?php
// A flagged customer is recognised in their orders.

it( 'an order is marked by phone however it is written, or by name', function () {
	flag( '0888123456', 'Иван Петров', 'fake' );
	flag( '', 'Мария Колева', 'uncollected' );
	$by_phone = order( '+359 888 12-34-56', 'Someone Else' )->get_id();
	$by_name  = order( '0877000000', 'МАРИЯ  Колева' )->get_id();
	order( '0877000001', 'Мария Петрова' );
	$marked = marked();
	ksort( $marked );
	same( array( $by_phone => 'fake', $by_name => 'uncollected' ), $marked, 'marked orders' );
} );

it( 'a landline is one number with and without the country code and the leading zero', function () {
	flag( '+359 2 812 3456', '', 'fake' );
	order( '0888 123456', 'A B' );
	$orders = array();
	foreach ( array( '02 812 3456', '+35928123456', '+359 (0)2 812 3456', '00359 02 812-34-56', '2 812 3456' ) as $phone ) {
		$orders[ $phone ] = order( $phone, 'A B' )->get_id();
	}
	$ids = array_keys( marked() );
	sort( $ids );
	same( array_values( $orders ), $ids, 'marked orders' );
	foreach ( $orders as $phone => $id ) {
		$others = Riskybuyer_Orders::by_phone( Riskybuyer_Blacklist::normalize_phone( $phone ), $id, 12 );
		same( array_values( array_diff( array_reverse( $orders ), array( $id ) ) ), $others, "other orders of $phone" );
	}
} );

it( 'orders with a short village landline are found from one another', function () {
	$orders = array();
	foreach ( array( '05486 531', '+359 5486 531', '+359 (0)5486 531' ) as $phone ) {
		$orders[] = order( $phone, 'A B' )->get_id();
	}
	order( '05486 532', 'A B' );
	foreach ( $orders as $id ) {
		$others = Riskybuyer_Orders::by_phone( Riskybuyer_Blacklist::normalize_phone( '05486531' ), $id, 12 );
		same( array_values( array_diff( array_reverse( $orders ), array( $id ) ) ), $others, 'other orders' );
	}
} );

it( 'a phone means the same when it is added, corrected and pasted in a list', function () {
	$bl = Riskybuyer_Blacklist::instance();
	flag( '2 812 3456', '' );
	$corrected = flag( '0888123456', '' );
	same( true, $bl->update_entry( $corrected['uuid'], array( 'phone' => '2 812 9999' ) ), 'corrected' );
	forget_index();
	same( array( 'added' => 1, 'skipped' => 2, 'invalid' => 1 ), $bl->bulk_add( "28123456\n28129999\n28120000\n1234567", 'fake', '' ), 'pasted' );
	same( true, is_wp_error( flag( '1234567', '' ) ), 'too short to be a phone' );
	$phones = wp_list_pluck( $bl->all(), 'phone_norm' );
	sort( $phones );
	same( array( '928120000', '928123456', '928129999' ), $phones, 'match keys' );
} );

it( 'the phone says more than the name', function () {
	flag( '0888123456', '', 'abusive' );
	flag( '', 'Иван Петров', 'other' );
	$order = order( '0888123456', 'Иван Петров' );
	same( array( $order->get_id() => 'abusive' ), marked(), 'reason in the list' );
	same( 'abusive', Riskybuyer_Blacklist::instance()->match_order( $order )['reason_code'], 'reason in the order' );
} );

it( 'an order without a billing name is recognised by the shipping one', function () {
	flag( '', 'Иван Петров' );
	$order = order( '', '', array( 'shipping_first_name' => 'Иван', 'shipping_last_name' => 'Петров' ) );
	same( array( $order->get_id() ), array_keys( marked() ), 'marked orders' );
	same( false, null === Riskybuyer_Blacklist::instance()->match_order( $order ), 'recognised in the order' );
} );

it( 'the mark carries the reason and the note the shop left', function () {
	$entry = flag( '0888123456', '', 'uncollected', 'Two parcels <b>came back</b>' );
	order( '0888123456', 'A B' );
	$mark = current( Riskybuyer_Order_Matcher::build_marked_map() );
	same( array( $entry['uuid'], 'Uncollected shipment', 'Two parcels came back' ), array( $mark['uuid'], $mark['label'], $mark['note'] ), 'uuid, label, note' );
} );

it( 'the orders list is marked within the status it shows', function () {
	flag( '0888123456', '' );
	$new  = order( '0888123456', 'A B' )->get_id();
	$done = order( '0888123456', 'A B', array( 'status' => 'completed' ) )->get_id();
	order( '0888123456', 'A B' )->delete( false );

	foreach ( array( '' => array( $new, $done ), 'all' => array( $new, $done ), 'wc-completed' => array( $done ), 'completed' => array( $done ) ) as $status => $expected ) {
		$_GET = '' === $status ? array() : array( 'status' => $status );
		$ids  = array_keys( marked() );
		sort( $ids );
		same( $expected, $ids, "marked under \"$status\"" );
	}
} );

it( 'a corrected entry matches by its new phone only', function () {
	$entry = flag( '0888123456', '' );
	order( '0888123456', 'A B' );
	$new   = order( '0899999999', 'C D' )->get_id();
	Riskybuyer_Blacklist::instance()->update_entry( $entry['uuid'], array( 'phone' => '0899 999 999', 'reason' => 'abusive' ) );
	same( array( $new => 'abusive' ), marked(), 'marked orders' );
} );

it( 'the newest of several entries about one person counts', function () {
	global $wpdb;
	$old = flag( '0888123456', 'Иван Петров', 'other' );
	$wpdb->update( Riskybuyer_Local_Table_Provider::table(), array( 'created_at' => '2020-01-01 00:00:00' ), array( 'uuid' => $old['uuid'] ) );
	flag( '0888123456', 'Иван Петров', 'abusive' );
	$by_phone = order( '0888123456', 'X' )->get_id();
	$by_name  = order( '0877000000', 'Иван Петров' )->get_id();
	$marked   = marked();
	ksort( $marked );
	same( array( $by_phone => 'abusive', $by_name => 'abusive' ), $marked, 'marked orders' );
} );

it( 'an entry cannot be left with neither a phone nor a name', function () {
	$bl    = Riskybuyer_Blacklist::instance();
	$entry = flag( '0888123456', 'Иван Петров' );
	same( true, is_wp_error( $bl->update_entry( $entry['uuid'], array( 'phone' => '', 'name' => '' ) ) ), 'both emptied' );
	same( 'Иван Петров', $bl->get( $entry['uuid'] )['name_raw'], 'name' );
	same( true, $bl->update_entry( $entry['uuid'], array( 'phone' => '' ) ), 'phone emptied' );
	same( true, is_wp_error( $bl->update_entry( 'nobody', array( 'name' => 'Мария Колева' ) ) ), 'an entry that is not there' );
} );

it( 'a pasted list adds new people and skips the known and the unreadable', function () {
	flag( '0888123456', 'Иван Петров' );
	$text = implode(
		"\r\n",
		array(
			'Мария Колева, 0877 111 222',
			'0899333444;Георги Димов',
			'0888-123-456 | Друго Име',
			"\tМАРИЯ КОЛЕВА",
			'',
			'12',
		)
	);
	$bl = Riskybuyer_Blacklist::instance();
	same( array( 'added' => 2, 'skipped' => 2, 'invalid' => 1 ), $bl->bulk_add( $text, 'uncollected', 'season' ), 'result' );
	forget_index();
	$georgi = $bl->match( '899333444', '' );
	same( array( 'Георги Димов', '+359899333444', 'uncollected', 'season' ), array( $georgi['name_raw'], $georgi['phone_raw'], $georgi['reason_code'], $georgi['note'] ), 'added entry' );
} );

it( 'the order screen warns and links the buyer\'s other orders, without drafts and deleted ones', function () {
	flag( '0888123456', '', 'fake', 'Never picks up' );
	$other = order( '+359 888 123 456', 'A B' );
	$draft = order( '0888123456', 'A B', array( 'status' => 'checkout-draft' ) );
	$gone  = order( '0888123456', 'A B' );
	$gone->delete( false );
	order( '0877000000', 'C D' );
	$order = order( '0888123456', 'A B' );

	set_current_screen( 'hpos' === getenv( 'ORDER_STORAGE' ) ? 'woocommerce_page_wc-orders' : 'shop_order' );
	$_GET = array( 'action' => 'edit', 'id' => $order->get_id() );
	ob_start();
	Riskybuyer_Order_Metabox::instance()->order_notice();
	$html = ob_get_clean();
	contains( 'Fake order', $html, 'reason' );
	contains( 'Never picks up', $html, 'note' );
	preg_match_all( '/>#(\d+)</', $html, $m );
	same( array( (string) $other->get_id() ), $m[1], 'other orders' );
} );
