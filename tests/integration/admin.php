<?php
// Who may flag, unflag and change the settings, and what the buttons do.

it( 'an order is flagged with the customer it belongs to', function () {
	as_user( 'shop_manager' );
	$order  = order( '0888 123 456', 'Иван Петров' );
	$answer = ajax( 'mark', array( 'order_id' => $order->get_id(), 'reason' => 'uncollected', 'note' => "It's back" ) );
	same( array( true, 'Иван Петров', '+359888123456', "It's back" ), array( $answer['success'], $answer['data']['name'], $answer['data']['phone'], $answer['data']['note'] ), 'answer' );
	same( array( $order->get_id() => 'uncollected' ), marked(), 'marked orders' );
	$entry = Riskybuyer_Blacklist::instance()->get( $answer['data']['uuid'] );
	same( array( 'shop_manager', 'shop.test' ), array( $entry['created_by_name'], $entry['source_site'] ), 'who and where' );
} );

it( 'what is typed by hand replaces what the order says', function () {
	$answer = ajax( 'mark', array( 'order_id' => order( '0888123456', 'Иван Петров' )->get_id(), 'phone' => '0899000000', 'name' => ' ' ) );
	same( array( 'Иван Петров', '+359899000000' ), array( $answer['data']['name'], $answer['data']['phone'] ), 'name, phone' );
} );

it( 'a customer with neither a phone nor a name cannot be flagged', function () {
	same( false, ajax( 'mark', array( 'phone' => '123', 'name' => 'A' ) )['success'], 'answer' );
	same( array(), Riskybuyer_Blacklist::instance()->all(), 'entries' );
} );

it( 'removing the flag unmarks the orders', function () {
	$entry = flag( '0888123456', '' );
	order( '0888123456', 'A B' );
	same( 1, count( marked() ), 'marked before' );
	same( true, ajax( 'unmark', array( 'uuid' => $entry['uuid'] ) )['success'], 'answer' );
	same( array(), marked(), 'marked after' );
} );

it( 'removing an entry erases the person and leaves nothing to edit', function () {
	$uuid = ajax( 'mark', array( 'phone' => '0888123456', 'name' => 'Иван Петров', 'reason' => 'fake', 'note' => 'n' ) )['data']['uuid'];
	$list = Riskybuyer_Blacklist::instance();
	same( 'removed', $list->delete_entry( $uuid ), 'answer' );
	$kept = $list->provider()->get( $uuid );
	same( array( 'removed', '', '', '', '', '', 'other' ), array( $kept['status'], $kept['phone_raw'], $kept['phone_norm'], $kept['name_raw'], $kept['name_norm'], $kept['note'], $kept['reason_code'] ), 'what is kept' );
	same( null, $list->get( $uuid ), 'entry of the list' );
	$edit = $list->update_entry( $uuid, array( 'name' => 'Иван Петров' ) );
	same( 'riskybuyer_not_found', is_wp_error( $edit ) ? $edit->get_error_code() : $edit, 'edit' );
} );

$rights = array(
	// action             => who may.
	'mark'             => array( 'administrator', 'shop_manager' ),
	'search_customers' => array( 'administrator', 'shop_manager' ),
	'unmark'           => array( 'administrator' ),
	'save_settings'    => array( 'administrator' ),
	'validate_key'     => array( 'administrator' ),
	'sync_now'         => array( 'administrator' ),
	'push'             => array( 'administrator' ),
);
foreach ( $rights as $action => $who ) {
	it( "$action is only for: " . implode( ', ', $who ), function () use ( $action, $who ) {
		Riskybuyer_Settings::update( array( 'sync_enabled' => 1, 'server_url' => 'https://list.test/v1', 'api_key' => 'k' ) );
		Shop_Tests::$server = function () {
			return array( 200, array( 'entries' => array(), 'scope' => 'read' ) );
		};
		$entry = flag( '0888123456', 'Иван Петров' );
		$post  = array( 'uuid' => $entry['uuid'], 'phone' => '0877111222', 'q' => 'Ив', 'sync_enabled' => 1, 'server_url' => 'https://other.test/v1', 'api_key' => 'new' );

		$allowed = array();
		foreach ( array( 'administrator', 'shop_manager', 'customer' ) as $role ) {
			$before = array( Riskybuyer_Settings::get(), Riskybuyer_Blacklist::instance()->all(), count( Shop_Tests::$sent ) );
			as_user( $role );
			if ( ajax( $action, $post )['success'] ) {
				$allowed[] = $role;
			} else {
				same( $before, array( Riskybuyer_Settings::get(), Riskybuyer_Blacklist::instance()->all(), count( Shop_Tests::$sent ) ), "$role was refused but something changed" );
			}
		}
		same( $who, $allowed, 'allowed' );
		as_user( 'administrator' );
		same( '-1', (string) ( ajax( $action, $post, 'forged' )['refused'] ?? 'accepted' ), 'forged request' );
	} );
}

it( 'the customer search groups orders by phone and shows their numbers', function () {
	$a = order( '0888123456', 'Иван Петров' );
	$b = order( '+359 888 123 456', 'Иван П.' );
	$c = order( '0877000000', 'Иванка Колева' );
	order( '0899000000', 'Георги 100% Димов' );
	$find = function ( $q ) {
		return array_map(
			function ( $r ) {
				return array( $r['name'], $r['phone'], $r['label'] );
			},
			ajax( 'search_customers', array( 'q' => $q ) )['data']['results']
		);
	};
	same(
		array(
			array( 'Иванка Колева', '+359877000000', "Иванка Колева · +359877000000 (#{$c->get_id()})" ),
			array( 'Иван П.', '+359888123456', "Иван П. · +359888123456 (#{$b->get_id()}, #{$a->get_id()})" ),
		),
		$find( 'Иван' ),
		'by name'
	);
	same( 1, count( $find( '0877000' ) ), 'by phone' );
	same( 1, count( $find( '100%' ) ), 'by a name with a percent sign' );
	same( array(), $find( 'Ив_н' ), 'an underscore stands for itself' );
	same( array(), $find( 'И' ), 'one letter is too little' );
} );

it( 'the customer search finds a phone however it was written', function () {
	order( '0888 123-456', 'Иван Петров' );
	order( '+359 (88) 812 34 57', 'Мария Колева' );
	$names = function ( $q ) {
		return array_column( ajax( 'search_customers', array( 'q' => $q ) )['data']['results'], 'name' );
	};
	foreach ( array( '0888123456', '0888 123 456', '+359888123456', '00359 888 123456', '888123456' ) as $q ) {
		same( array( 'Иван Петров' ), $names( $q ), $q );
	}
	foreach ( array( '08881234', '+35988812', '0888 12' ) as $q ) {
		same( array( 'Мария Колева', 'Иван Петров' ), $names( $q ), $q );
	}
} );
