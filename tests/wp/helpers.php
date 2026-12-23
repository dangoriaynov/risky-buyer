<?php
/** Registers and runs the integration tests. */
class Shop_Tests {

	public static $file  = '';
	/** Requests the plugin sent out. */
	public static $sent = array();
	/** @var callable|null Answers them: fn( url, args ) => [ code, body ]. */
	public static $server;
	private static $tests = array();

	public static function add( $contract, callable $body ) {
		self::$tests[ self::$file . ': ' . $contract ] = $body;
	}

	public static function run( $only, $storage ) {
		global $wpdb;
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $done, $args, $url ) {
				Shop_Tests::$sent[] = array( 'url' => $url, 'args' => $args );
				if ( ! Shop_Tests::$server ) {
					return new WP_Error( 'no_server', 'server is down' );
				}
				list( $code, $body ) = call_user_func( Shop_Tests::$server, $url, $args );
				return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
			},
			10,
			3
		);
		$start = microtime( true );
		$ran   = 0;
		$bad   = 0;
		foreach ( self::$tests as $name => $body ) {
			if ( '' !== $only && false === strpos( $name, $only ) ) {
				continue;
			}
			++$ran;
			self::$sent   = array();
			self::$server = null;
			as_user( 'administrator' );
			$wpdb->query( 'START TRANSACTION' );
			try {
				$body();
			} catch ( Throwable $e ) {
				++$bad;
				$at = $e instanceof Shop_Test_Failure ? $e->getTrace()[1] : array( 'file' => $e->getFile(), 'line' => $e->getLine() );
				echo "FAIL $name\n     {$e->getMessage()}\n     {$at['file']}:{$at['line']}\n";
			}
			$wpdb->query( 'ROLLBACK' );
			wp_cache_flush();
			$_POST    = array();
			$_REQUEST = array();
			$_GET     = array();
			forget_index();
		}
		printf( "%s orders: %d tests, %d failed, %.1f s\n", $storage, $ran, $bad, microtime( true ) - $start );
		return $bad || ! $ran ? 1 : 0;
	}
}

class Shop_Test_Failure extends Exception {}

function it( $contract, callable $body ) {
	Shop_Tests::add( $contract, $body );
}

function same( $expected, $actual, $what ) {
	if ( $expected !== $actual ) {
		fail_test( $what . ': expected ' . wp_json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ', got ' . wp_json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
	}
}

function contains( $needle, $haystack, $what ) {
	if ( false === strpos( (string) $haystack, (string) $needle ) ) {
		fail_test( "$what: \"$needle\" is not in \"$haystack\"" );
	}
}

function fail_test( $why ) {
	throw new Shop_Test_Failure( $why );
}

/** The list is indexed once per request; the next step of a test is a new request. */
function forget_index() {
	$idx = new ReflectionProperty( 'Riskybuyer_Blacklist', 'idx' );
	$idx->setAccessible( true );
	$idx->setValue( Riskybuyer_Blacklist::instance(), null );
}

function as_user( $role ) {
	$id = username_exists( $role );
	if ( ! $id ) {
		$id = wp_insert_user( array( 'user_login' => $role, 'user_pass' => 'x', 'role' => $role, 'display_name' => $role ) );
	}
	wp_set_current_user( $id );
}

function order( $phone, $name, array $props = array() ) {
	list( $first, $last ) = explode( ' ', $name . ' ', 2 );
	$order = new WC_Order();
	$order->set_props( array_merge( array( 'status' => 'processing', 'billing_phone' => $phone, 'billing_first_name' => $first, 'billing_last_name' => trim( $last ) ), $props ) );
	$order->save();
	return $order;
}

function flag( $phone, $name, $reason = 'fake', $note = '' ) {
	$entry = Riskybuyer_Blacklist::instance()->add_entry( compact( 'phone', 'name', 'reason', 'note' ) );
	forget_index();
	return $entry;
}

/** Orders marked in the list: [ order id => reason ]. */
function marked() {
	forget_index();
	return array_map(
		function ( $m ) {
			return $m['reason'];
		},
		Riskybuyer_Order_Matcher::build_marked_map()
	);
}

/** Calls an AJAX action the way the browser does; returns the decoded answer. */
function ajax( $action, array $post = array(), $nonce = null ) {
	$_POST              = wp_slash( $post );
	$_POST['nonce']     = $nonce ?? wp_create_nonce( 'riskybuyer_ajax' );
	$_REQUEST           = $_POST;
	$stop               = function () {
		return function ( $message ) {
			echo '' === (string) $message ? '' : wp_json_encode( array( 'success' => false, 'refused' => $message ) );
			throw new RuntimeException( 'answered' );
		};
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $stop );
	ob_start();
	try {
		do_action( 'wp_ajax_riskybuyer_' . $action );
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	$answer = json_decode( ob_get_clean(), true );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $stop );
	forget_index();
	return $answer;
}
