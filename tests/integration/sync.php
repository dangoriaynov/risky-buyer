<?php
// The shared list: opt-in, readable while the server is down, and only the shop's own entries are sent.

function sync_on( $key = 'secret' ) {
	Riskybuyer_Settings::update( array( 'sync_enabled' => 1, 'server_url' => 'https://list.test/v1/', 'api_key' => $key ) );
}

function serve( $code, $body ) {
	Shop_Tests::$server = function () use ( $code, $body ) {
		return array( $code, $body );
	};
}

/** The server holds one person, as another shop reported them. */
function shared( array $changes = array() ) {
	return array_merge( array( 'uuid' => '11111111-2222-3333-4444-555555555555', 'phone_raw' => '+359 888 123 456', 'name_raw' => 'Иван Петров', 'reason_code' => 'uncollected', 'note' => 'n', 'source_site' => 'other.test', 'status' => 'active', 'updated_at' => '2030-01-02 03:04:05' ), $changes );
}

function pull() {
	$ok = Riskybuyer_Remote_Sync::instance()->pull();
	forget_index();
	return $ok;
}

it( 'a shop that did not opt in contacts nobody', function () {
	same( 0, Riskybuyer_Settings::defaults()['sync_enabled'], 'default' );
	flag( '0888123456', '' );
	same( false, pull(), 'pull' );
	same( true, is_wp_error( Riskybuyer_Remote_Sync::instance()->push_all() ), 'push' );
	same( array(), Shop_Tests::$sent, 'requests' );
} );

it( 'people other shops reported mark the orders here', function () {
	sync_on();
	$order = order( '0888123456', 'Someone' );
	serve( 200, array( 'entries' => array( shared() ), 'cursor' => 7, 'has_more' => false ) );
	same( true, pull(), 'pull' );
	same( array( $order->get_id() => 'uncollected' ), marked(), 'marked orders' );
	same( 'Bearer secret', Shop_Tests::$sent[0]['args']['headers']['Authorization'], 'key' );
	same( 'https://list.test/v1/entries?cursor=0', Shop_Tests::$sent[0]['url'], 'first request' );

	pull();
	same( 'https://list.test/v1/entries?cursor=7', Shop_Tests::$sent[1]['url'], 'second request asks only for what is new' );
	same( array( 1, 0 ), array( Riskybuyer_Settings::state()['cached'], Riskybuyer_Settings::state()['last_added'] ), 'cached, added the second time' );
} );

/** A server that keeps $people and gives them out $size at a time. */
function serve_pages( array $people, $size, $break_at = PHP_INT_MAX ) {
	Shop_Tests::$server = function ( $url ) use ( $people, $size, $break_at ) {
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$from = (int) $query['cursor'];
		if ( $from >= $break_at ) {
			return array( 500, '' );
		}
		$page = array_slice( $people, $from, $size );
		return array( 200, array( 'entries' => $page, 'cursor' => $from + count( $page ), 'has_more' => $from + $size < count( $people ) ) );
	};
}

function crowd( $count ) {
	return array_map(
		function ( $n ) {
			return shared( array( 'uuid' => sprintf( 'person-%04d', $n ), 'phone_raw' => sprintf( '0888%06d', $n ), 'name_raw' => '' ) );
		},
		range( 1, $count )
	);
}

it( 'a long list arrives whole, and a pull cut short goes on where it stopped', function () {
	sync_on();
	$last = order( '0888000005', 'Someone' );
	serve_pages( crowd( 5 ), 2, 4 );
	same( false, pull(), 'cut short' );
	same( 4, Riskybuyer_Settings::state()['cached'], 'kept' );
	serve_pages( crowd( 5 ), 2 );
	Shop_Tests::$sent = array();
	same( true, pull(), 'pull' );
	same( array( 'https://list.test/v1/entries?cursor=4' ), wp_list_pluck( Shop_Tests::$sent, 'url' ), 'requests' );
	same( array( $last->get_id() ), array_keys( marked() ), 'marked orders' );
	same( array( 5, 1 ), array( Riskybuyer_Settings::state()['cached'], Riskybuyer_Settings::state()['last_added'] ), 'cached, added' );
} );

it( 'a server without cursors is asked by time', function () {
	sync_on();
	serve( 200, array( 'entries' => array( shared() ), 'now' => '2030-01-02 04:00:00' ) );
	pull();
	pull();
	same( 'https://list.test/v1/entries?cursor=0&since=2030-01-02%2004%3A00%3A00', Shop_Tests::$sent[1]['url'], 'second request' );
	serve( 200, array( 'entries' => array(), 'now' => '2030-01-02 04:00:00', 'has_more' => true ) );
	$before = count( Shop_Tests::$sent );
	pull();
	same( $before + 1, count( Shop_Tests::$sent ), 'a server that stands still is not asked for ever' );
} );

it( 'a new server replaces the people of the old one', function () {
	sync_on();
	$old = order( '0888123456', 'A' );
	$new = order( '0888000001', 'B' );
	serve( 200, array( 'entries' => array( shared() ), 'cursor' => 90 ) );
	pull();
	Riskybuyer_Settings::update( array( 'sync_enabled' => 1, 'server_url' => 'https://new.test/v1', 'api_key' => 'k' ) );
	Shop_Tests::$server = null;
	pull();
	same( array( $old->get_id() ), array_keys( marked() ), 'while the new one does not answer' );
	serve_pages( crowd( 1 ), 10 );
	pull();
	same( 'https://new.test/v1/entries?cursor=0', end( Shop_Tests::$sent )['url'], 'request' );
	same( array( $new->get_id() ), array_keys( marked() ), 'marked orders' );
} );

it( 'a person removed from the shared list is no longer marked', function () {
	sync_on();
	order( '0888123456', 'Иван Петров' );
	serve( 200, array( 'entries' => array( shared() ) ) );
	pull();
	serve( 200, array( 'entries' => array( shared( array( 'status' => 'removed' ) ) ) ) );
	pull();
	same( array(), marked(), 'marked orders' );
	same( 0, Riskybuyer_Settings::state()['cached'], 'cached' );
} );

$troubles = array(
	'is down'          => array( null, 'server is down' ),
	'fails'            => array( array( 500, '' ), 'HTTP 500' ),
	'refuses the key'  => array( array( 403, '' ), 'valid API key' ),
);
foreach ( $troubles as $case => list( $answer, $message ) ) {
	it( "while the server $case the last copy keeps working", function () use ( $answer, $message ) {
		sync_on();
		$order = order( '0888123456', '' );
		serve( 200, array( 'entries' => array( shared() ), 'now' => 'T1' ) );
		pull();
		$answer ? serve( $answer[0], $answer[1] ) : Shop_Tests::$server = null;
		same( false, pull(), 'pull' );
		same( array( $order->get_id() ), array_keys( marked() ), 'marked orders' );
		contains( $message, Riskybuyer_Settings::state()['last_error'], 'error shown to the owner' );
		same( 'T1', Riskybuyer_Settings::state()['last_since'], 'where the next pull starts' );
	} );
}

it( 'only the active entries of this shop are sent', function () {
	sync_on();
	serve( 200, array( 'entries' => array( shared() ) ) );
	pull();
	$gone = flag( '0877111222', 'Gone' );
	Riskybuyer_Blacklist::instance()->delete_entry( $gone['uuid'] );
	$own = flag( '0888999888', 'Мария Колева', 'abusive', 'note' );

	same( 1, Riskybuyer_Remote_Sync::instance()->push_all(), 'sent' );
	$body = json_decode( end( Shop_Tests::$sent )['args']['body'], true );
	same(
		array( array( 'uuid' => $own['uuid'], 'phone' => '+359888999888', 'name' => 'Мария Колева', 'reason' => 'abusive', 'note' => 'note', 'source_site' => 'shop.test', 'status' => 'active', 'updated_at' => $own['created_at'] ) ),
		$body['entries'],
		'entries'
	);
	serve( 422, array( 'detail' => 'refused' ) );
	same( true, is_wp_error( Riskybuyer_Remote_Sync::instance()->push_all() ), 'a refused push is an error' );
	sync_on( '' );
	$before = count( Shop_Tests::$sent );
	same( true, is_wp_error( Riskybuyer_Remote_Sync::instance()->push_all() ), 'without a key' );
	same( $before, count( Shop_Tests::$sent ), 'requests without a key' );
} );

/** The entries the plugin asked the server to remove. */
function asked_to_remove() {
	$uuids = array();
	foreach ( Shop_Tests::$sent as $request ) {
		foreach ( json_decode( $request['args']['body'] ?? '', true )['entries'] ?? array() as $entry ) {
			if ( 'removed' === $entry['status'] ) {
				same( array( 'uuid', 'status' ), array_keys( $entry ), 'nothing about the person is sent' );
				$uuids[] = $entry['uuid'];
			}
		}
	}
	return $uuids;
}

it( 'a person this shop removed is removed from the shared list, even if the server was down', function () {
	sync_on();
	$own = flag( '0888123456', '' );
	order( '0888123456', 'A' );
	serve( 200, array( 'entries' => array( shared( array( 'uuid' => $own['uuid'], 'source_site' => 'shop.test' ) ) ), 'cursor' => 1 ) );
	pull();
	Shop_Tests::$server = null;
	Shop_Tests::$sent   = array();
	same( true, ajax( 'unmark', array( 'uuid' => $own['uuid'] ) )['success'], 'answer' );
	same( array( $own['uuid'] ), asked_to_remove(), 'asked at once' );
	same( array(), marked(), 'marked while the server still has them' );

	Shop_Tests::$sent = array();
	serve( 200, array( 'entries' => array(), 'cursor' => 1 ) );
	pull();
	same( array( $own['uuid'] ), asked_to_remove(), 'asked again' );
	serve( 200, array( 'entries' => array( shared( array( 'uuid' => $own['uuid'], 'status' => 'removed' ) ) ), 'cursor' => 2 ) );
	pull();
	Shop_Tests::$sent = array();
	serve( 200, array( 'entries' => array(), 'cursor' => 0 ) );
	pull();
	same( array( $own['uuid'] ), asked_to_remove(), 'asked again: the server can have gone back to a backup and forgotten' );
} );

it( "another shop's entry can be switched off here without touching the shared list", function () {
	sync_on();
	$order = order( '0888123456', 'Иван Петров' );
	serve( 200, array( 'entries' => array( shared() ), 'cursor' => 1 ) );
	pull();
	same( 1, count( marked() ), 'marked before' );
	ob_start();
	Riskybuyer_Order_Metabox::instance()->render_box( $order );
	contains( 'Do not mark on this site', ob_get_clean(), 'button' );
	same( 'hidden', ajax( 'unmark', array( 'uuid' => shared()['uuid'] ) )['data']['result'], 'answer' );
	same( array(), marked(), 'marked after' );
	pull();
	same( array(), marked(), 'marked after the next pull' );
	same( 'hidden', ajax( 'unmark', array( 'uuid' => shared()['uuid'] ) )['data']['result'], 'answer to a click in a page opened before' );
	same( array(), asked_to_remove(), 'asked to remove' );
	$kept = Riskybuyer_Blacklist::instance()->provider()->get( shared()['uuid'] );
	same( array( '', '' ), array( $kept['phone_raw'], $kept['name_raw'] ), 'what is kept about the person' );
} );

it( 'removing what is not there is not a success', function () {
	$answer = ajax( 'unmark', array( 'uuid' => 'nobody' ) );
	same( false, $answer['success'], 'answer' );
	contains( 'no longer in the list', $answer['data']['message'], 'message' );
} );

/** A server with the limits of the real one; returns nothing for what it refused. */
function accept_like_the_server( array &$taken, $fail_at = 0 ) {
	Shop_Tests::$server = function ( $url, $args ) use ( &$taken, $fail_at ) {
		static $calls = 0;
		$entries = json_decode( $args['body'], true )['entries'];
		if ( ++$calls === $fail_at ) {
			return array( 503, '' );
		}
		if ( count( $entries ) > 500 || strlen( $args['body'] ) > 1024 * 1024 ) {
			return array( 422, '' );
		}
		$taken = array_merge( $taken, $entries );
		return array( 200, array( 'ok' => true, 'upserted' => count( $entries ) ) );
	};
}

function own_entries( $count, $note = '' ) {
	global $wpdb;
	$rows = array();
	for ( $n = 0; $n < $count; $n++ ) {
		$rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %s)', "own-entry-$n", '888000000', '+359888000000', $note, '2030-01-01 00:00:00' );
	}
	$wpdb->query( 'INSERT INTO ' . Riskybuyer_Local_Table_Provider::table() . ' (uuid, phone_norm, phone_raw, note, created_at) VALUES ' . implode( ',', $rows ) );
}

it( 'a list longer than one request takes is sent in parts', function () {
	sync_on();
	own_entries( 1001 );
	$taken = array();
	accept_like_the_server( $taken );
	same( 1001, Riskybuyer_Remote_Sync::instance()->push_all(), 'sent' );
	same( array( 1001, 3 ), array( count( array_unique( wp_list_pluck( $taken, 'uuid' ) ) ), count( Shop_Tests::$sent ) ), 'entries, requests' );

	accept_like_the_server( $taken, 2 );
	contains( '500 of 1001', Riskybuyer_Remote_Sync::instance()->push_all()->get_error_message(), 'error after the first part' );
} );

it( 'long notes do not make a request too big', function () {
	sync_on();
	own_entries( 500, str_repeat( 'Ж', 3000 ) );
	$taken = array();
	accept_like_the_server( $taken );
	same( 500, Riskybuyer_Remote_Sync::instance()->push_all(), 'sent' );
	same( str_repeat( 'Ж', 1000 ), $taken[0]['note'], 'note' );
} );

it( 'the key never goes over plain http', function () {
	Riskybuyer_Settings::update( array( 'sync_enabled' => 1, 'server_url' => 'http://list.test/v1', 'api_key' => 'k' ) );
	serve( 200, array( 'entries' => array(), 'cursor' => 0, 'scope' => 'read' ) );
	pull();
	ajax( 'validate_key', array( 'server_url' => 'http://list.test/v1', 'api_key' => 'k' ) );
	same( array( 'https', 'https' ), array_map( function ( $r ) { return wp_parse_url( $r['url'], PHP_URL_SCHEME ); }, Shop_Tests::$sent ), 'requests' );
} );

foreach ( array( 200 => array( true, null ), 401 => array( false, 'invalid' ), 403 => array( false, 'invalid' ), 500 => array( false, 'unreachable' ) ) as $code => $expected ) {
	it( "checking a key: the server says $code", function () use ( $code, $expected ) {
		serve( $code, array( 'scope' => 'write', 'site_domain' => 'shop.test' ) );
		$answer = ajax( 'validate_key', array( 'server_url' => 'https://list.test/v1/', 'api_key' => ' typed ' ) )['data'];
		same( $expected, array( $answer['valid'], $answer['reason'] ?? null ), 'valid, reason' );
		same( array( 'https://list.test/v1/whoami', 'Bearer typed' ), array( Shop_Tests::$sent[0]['url'], Shop_Tests::$sent[0]['args']['headers']['Authorization'] ), 'request' );
	} );
}

it( 'the list is refreshed nightly while sync is on', function () {
	ajax( 'save_settings', array( 'sync_enabled' => 1, 'server_url' => 'https://list.test/v1', 'api_key' => 'k' ) );
	same( '03:00', wp_date( 'H:i', wp_next_scheduled( Riskybuyer_Remote_Sync::CRON ) ), 'time in the shop' );
	ajax( 'save_settings', array( 'server_url' => 'https://list.test/v1', 'api_key' => 'k' ) );
	same( false, wp_next_scheduled( Riskybuyer_Remote_Sync::CRON ), 'schedule after switching off' );
} );
