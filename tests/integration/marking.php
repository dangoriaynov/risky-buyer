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

it( 'a lookup finds people by a part of the phone or the name', function () {
	flag( '0888123456', 'Иван Петров' );
	flag( '0888777777', 'Мария Колева' );
	$find = function ( $phone, $name, $op = 'AND' ) {
		$names = wp_list_pluck( Riskybuyer_Blacklist::instance()->possible_matches( $phone, $name, '', $op ), 'name_raw' );
		sort( $names );
		return $names;
	};
	same( array( 'Иван Петров' ), $find( '123', '' ), 'part of the phone' );
	same( array(), $find( '12', '' ), 'too few digits' );
	same( array( 'Мария Колева' ), $find( '', 'колев' ), 'part of the name' );
	same( array(), $find( '123', 'Мария' ), 'both must match' );
	same( array( 'Иван Петров', 'Мария Колева' ), $find( '123', 'Мария', 'OR' ), 'either may match' );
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
