<?php
/**
 * Remote synchronization with the central server.
 *
 * PULL: fetches entries from the server into a local cache table, which the
 * matcher merges into its index (read-extend). Works even when the server is
 * unreachable — it degrades gracefully to the local list.
 *
 * PUSH: sends this site's own entries to the server (writers only).
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Remote_Sync {

	const CRON = 'riskybuyer_sync_event';

	/** The server takes this much in one request (MAX_ENTRIES, MAX_BODY_BYTES in server/app/main.py). */
	const BATCH       = 500;
	const BATCH_BYTES = 900000;

	protected static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function hooks() {
		add_action( self::CRON, array( $this, 'pull' ) );
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Keep the hourly cron in sync with the enabled flag.
	 */
	public function maybe_schedule() {
		$scheduled = wp_next_scheduled( self::CRON );
		if ( Riskybuyer_Settings::is_sync_enabled() ) {
			if ( ! $scheduled ) {
				wp_schedule_event( self::next_run_ts(), 'daily', self::CRON );
			}
		} elseif ( $scheduled ) {
			wp_unschedule_event( $scheduled, self::CRON );
		}
	}

	/**
	 * Next 03:00 in the site timezone (as a UTC timestamp).
	 *
	 * @return int
	 */
	protected static function next_run_ts() {
		try {
			$tz   = wp_timezone();
			$now  = new DateTime( 'now', $tz );
			$next = new DateTime( 'today 03:00', $tz );
			if ( $next <= $now ) {
				$next->modify( '+1 day' );
			}
			return $next->getTimestamp();
		} catch ( Exception $e ) {
			return time() + DAY_IN_SECONDS;
		}
	}

	public static function clear_schedule() {
		$ts = wp_next_scheduled( self::CRON );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON );
		}
	}

	/**
	 * Common request headers (adds the API key if present).
	 */
	protected function headers() {
		$h   = array( 'Accept' => 'application/json' );
		$key = Riskybuyer_Settings::api_key();
		if ( '' !== $key ) {
			$h['Authorization'] = 'Bearer ' . $key;
		}
		return $h;
	}

	/**
	 * Validate a key against the server's /v1/whoami.
	 *
	 * @param string|null $server_url Server base URL (defaults to saved).
	 * @param string|null $key        API key (defaults to saved).
	 * @return array {valid:bool, scope?:string, domain?:string, error?:string}
	 */
	public function validate_key( $server_url = null, $key = null ) {
		$server_url = ( null !== $server_url ) ? untrailingslashit( trim( (string) $server_url ) ) : Riskybuyer_Settings::server_url();
		$key        = ( null !== $key ) ? trim( (string) $key ) : Riskybuyer_Settings::api_key();
		if ( '' === $server_url || '' === $key ) {
			return array(
				'valid'  => false,
				'reason' => 'missing',
				'error'  => 'missing',
			);
		}
		$res = wp_remote_get(
			$server_url . '/whoami',
			array(
				'timeout' => 12,
				'headers' => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $key,
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array(
				'valid'  => false,
				'reason' => 'unreachable',
				'error'  => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			// 401/403 = the server rejected the key; anything else = server-side trouble.
			return array(
				'valid'  => false,
				'reason' => ( 401 === $code || 403 === $code ) ? 'invalid' : 'unreachable',
				'error'  => 'HTTP ' . $code,
			);
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		return array(
			'valid'  => true,
			'scope'  => isset( $body['scope'] ) ? $body['scope'] : 'read',
			'domain' => isset( $body['site_domain'] ) ? $body['site_domain'] : '',
		);
	}

	protected function record_error( $msg ) {
		$st               = Riskybuyer_Settings::state();
		$st['last_error'] = (string) $msg;
		Riskybuyer_Settings::set_state( $st );
	}

	/**
	 * Pull what changed on the server into the cache, page by page. Returns true on success.
	 *
	 * @return bool
	 */
	public function pull() {
		if ( ! Riskybuyer_Settings::is_sync_enabled() ) {
			return false;
		}

		$server = Riskybuyer_Settings::server_url();
		$state  = Riskybuyer_Settings::state();
		// Another server has other people and counts its changes from its own beginning.
		$moved = '' !== $state['server'] && $server !== $state['server'];
		if ( $moved ) {
			$state['cursor']     = 0;
			$state['last_since'] = '';
		}
		$added   = 0;
		$updated = 0;

		do {
			$body = $this->fetch_page( $server, $state );
			if ( null === $body ) {
				return false;
			}
			if ( $moved ) {
				$this->clear_cache();
				$moved = false;
			}
			$counts   = $this->upsert_cache( isset( $body['entries'] ) && is_array( $body['entries'] ) ? $body['entries'] : array() );
			$added   += $counts['inserted'];
			$updated += $counts['updated'];

			$more = ! empty( $body['has_more'] );
			$from = isset( $body['cursor'] ) ? (int) $state['cursor'] : $state['last_since'];
			if ( isset( $body['cursor'] ) ) {
				$state['cursor'] = (int) $body['cursor'];
			}
			if ( ! empty( $body['now'] ) ) {
				$state['last_since'] = sanitize_text_field( $body['now'] );
			}
			$to = isset( $body['cursor'] ) ? (int) $state['cursor'] : $state['last_since'];

			// Saved after every page: a pull cut short goes on from here.
			$state['server']       = $server;
			$state['last_sync']    = time();
			$state['last_error']   = '';
			$state['cached']       = $this->cache_count();
			$state['last_added']   = $added;
			$state['last_updated'] = $updated;
			Riskybuyer_Settings::set_state( $state );
		} while ( $more && $from !== $to );
		$this->push_removals();
		return true;
	}

	/**
	 * One page of the list, or null when it could not be had (the reason is recorded).
	 *
	 * @param string $server Server base URL.
	 * @param array  $state  Sync state: where to go on from.
	 * @return array|null
	 */
	protected function fetch_page( $server, $state ) {
		$query = array( 'cursor' => (int) $state['cursor'] );
		if ( 0 === $query['cursor'] && '' !== $state['last_since'] ) {
			$query['since'] = rawurlencode( $state['last_since'] ); // a server that does not know cursors goes by this
		}
		$res = wp_remote_get(
			add_query_arg( $query, $server . '/entries' ),
			array(
				'timeout' => 15,
				'headers' => $this->headers(),
			)
		);
		if ( is_wp_error( $res ) ) {
			$this->record_error( $res->get_error_message() );
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code || 403 === $code ) {
			$this->record_error( __( 'The server requires a valid API key to read the shared list.', 'riskybuyer' ) );
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$this->record_error( 'HTTP ' . $code );
			return null;
		}
		return $body;
	}

	/**
	 * Upsert server entries into the cache table (by uuid).
	 *
	 * @param array $entries Server entries.
	 * @return array{inserted:int,updated:int} Counts of new vs. updated rows.
	 */
	protected function upsert_cache( $entries ) {
		global $wpdb;
		$t        = Riskybuyer_Local_Table_Provider::cache_table();
		$inserted = 0;
		$updated  = 0;
		$known    = $this->cached_uuids( array_filter( wp_list_pluck( $entries, 'uuid' ) ) );

		foreach ( $entries as $e ) {
			$uuid = isset( $e['uuid'] ) ? sanitize_text_field( $e['uuid'] ) : '';
			if ( '' === $uuid ) {
				continue;
			}
			$phone = isset( $e['phone'] ) ? $e['phone'] : ( isset( $e['phone_raw'] ) ? $e['phone_raw'] : ( isset( $e['phone_norm'] ) ? $e['phone_norm'] : '' ) );
			$name  = isset( $e['name'] ) ? $e['name'] : ( isset( $e['name_raw'] ) ? $e['name_raw'] : ( isset( $e['name_norm'] ) ? $e['name_norm'] : '' ) );
			$row   = array(
				'uuid'        => $uuid,
				'phone_norm'  => Riskybuyer_Blacklist::normalize_phone( $phone ),
				'phone_raw'   => sanitize_text_field( (string) $phone ),
				'name_norm'   => Riskybuyer_Blacklist::normalize_name( $name ),
				'name_raw'    => sanitize_text_field( (string) $name ),
				'reason_code' => Riskybuyer_Blacklist::valid_reason( isset( $e['reason'] ) ? $e['reason'] : ( isset( $e['reason_code'] ) ? $e['reason_code'] : 'other' ) ),
				'note'        => isset( $e['note'] ) ? wp_strip_all_tags( $e['note'] ) : '',
				'source_site' => isset( $e['source_site'] ) ? sanitize_text_field( $e['source_site'] ) : '',
				'status'      => isset( $e['status'] ) ? sanitize_key( $e['status'] ) : 'active',
				'updated_at'  => isset( $e['updated_at'] ) ? sanitize_text_field( $e['updated_at'] ) : current_time( 'mysql' ),
			);

			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
			if ( isset( $known[ $uuid ] ) ) {
				$wpdb->update( $t, $row, array( 'uuid' => $uuid ) );
				++$updated;
			} else {
				$wpdb->insert( $t, $row );
				$known[ $uuid ] = true;
				++$inserted;
			}
			// phpcs:enable
		}

		return array(
			'inserted' => $inserted,
			'updated'  => $updated,
		);
	}

	/**
	 * Which of these entries the cache already holds: [ uuid => true ].
	 *
	 * @param array $uuids Entry uuids.
	 * @return array<string,bool>
	 */
	protected function cached_uuids( array $uuids ) {
		global $wpdb;
		$t     = Riskybuyer_Local_Table_Provider::cache_table();
		$found = array();
		foreach ( array_chunk( array_map( 'strval', $uuids ), 500 ) as $some ) {
			$in = implode( ',', array_fill( 0, count( $some ), '%s' ) );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
			$found += array_fill_keys( $wpdb->get_col( $wpdb->prepare( "SELECT uuid FROM {$t} WHERE uuid IN ({$in})", $some ) ), true );
		}
		return $found;
	}

	/**
	 * Active cached entries (for merging into the matcher), without those removed on this site.
	 *
	 * @return array<int,array>
	 */
	public function cached_active() {
		global $wpdb;
		$t     = Riskybuyer_Local_Table_Provider::cache_table();
		$local = Riskybuyer_Local_Table_Provider::table();
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results(
			"SELECT c.* FROM {$t} c LEFT JOIN {$local} l ON l.uuid = c.uuid AND l.status = 'removed'
			WHERE c.status = 'active' AND l.uuid IS NULL ORDER BY c.updated_at DESC LIMIT 100000",
			ARRAY_A
		);
		// phpcs:enable
		return $rows ? $rows : array();
	}

	/**
	 * One active entry of the shared list, as the cache holds it.
	 *
	 * @param string $uuid Entry uuid.
	 * @return array|null
	 */
	public function cached( $uuid ) {
		global $wpdb;
		$t = Riskybuyer_Local_Table_Provider::cache_table();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE uuid = %s AND status = 'active'", $uuid ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Tell the server which of this site's entries were removed here. What the server still
	 * holds as active is repeated at every pull, so an unanswered request is not lost.
	 *
	 * @param string[] $uuids Just removed; empty = everything the server has not confirmed yet.
	 */
	public function push_removals( array $uuids = array() ) {
		global $wpdb;
		if ( ! Riskybuyer_Settings::is_sync_enabled() || '' === Riskybuyer_Settings::api_key() ) {
			return;
		}
		if ( ! $uuids ) {
			$t     = Riskybuyer_Local_Table_Provider::cache_table();
			$local = Riskybuyer_Local_Table_Provider::table();
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
			$uuids = $wpdb->get_col( $wpdb->prepare( "SELECT l.uuid FROM {$local} l JOIN {$t} c ON c.uuid = l.uuid AND c.status = 'active' WHERE l.status = 'removed' AND l.source_site = %s", Riskybuyer_Blacklist::instance()->provider()->source_site() ) );
		}
		$removals = array();
		foreach ( $uuids as $uuid ) {
			$removals[] = array(
				'uuid'   => $uuid,
				'status' => 'removed',
			);
		}
		$this->send( $removals, 8 );
	}

	public function cache_count() {
		global $wpdb;
		$t = Riskybuyer_Local_Table_Provider::cache_table();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'active'" );
	}

	public function clear_cache() {
		global $wpdb;
		$t = Riskybuyer_Local_Table_Provider::cache_table();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$wpdb->query( "DELETE FROM {$t}" );
		$st           = Riskybuyer_Settings::state();
		$st['cached'] = 0;
		Riskybuyer_Settings::set_state( $st );
	}

	/**
	 * Push this site's active local entries to the server (writers only).
	 * Returns the number sent, or WP_Error.
	 *
	 * @return int|WP_Error
	 */
	public function push_all() {
		if ( ! Riskybuyer_Settings::is_sync_enabled() ) {
			return new WP_Error( 'riskybuyer_sync_off', __( 'Sync is disabled.', 'riskybuyer' ) );
		}
		if ( '' === Riskybuyer_Settings::api_key() ) {
			return new WP_Error( 'riskybuyer_no_key', __( 'An API key is required to write to the server.', 'riskybuyer' ) );
		}

		$local = Riskybuyer_Blacklist::instance()->all( array( 'status' => 'active' ) );
		if ( empty( $local ) ) {
			return 0;
		}

		$payload = array();
		foreach ( $local as $e ) {
			$payload[] = array(
				'uuid'        => $e['uuid'],
				'phone'       => $e['phone_raw'],
				'name'        => $e['name_raw'],
				'reason'      => $e['reason_code'],
				'note'        => mb_substr( (string) $e['note'], 0, 1000 ), // the server keeps no more
				'source_site' => $e['source_site'],
				'status'      => $e['status'],
				'updated_at'  => ! empty( $e['updated_at'] ) ? $e['updated_at'] : $e['created_at'],
			);
		}
		return $this->send( $payload );
	}

	/**
	 * Send entries in batches the server accepts. Returns the number sent, or WP_Error.
	 *
	 * @param array $entries Entries in the server's format.
	 * @param int   $timeout Seconds to wait for each answer.
	 * @return int|WP_Error
	 */
	protected function send( array $entries, $timeout = 20 ) {
		$batches = array();
		$batch   = array();
		$size    = 0;
		foreach ( $entries as $e ) {
			$json = wp_json_encode( $e, JSON_UNESCAPED_UNICODE );
			if ( $batch && ( count( $batch ) >= self::BATCH || $size + strlen( $json ) > self::BATCH_BYTES ) ) {
				$batches[] = $batch;
				$batch     = array();
				$size      = 0;
			}
			$batch[] = $json;
			$size   += strlen( $json ) + 1;
		}
		if ( $batch ) {
			$batches[] = $batch;
		}

		$sent = 0;
		foreach ( $batches as $batch ) {
			$res  = wp_remote_post(
				Riskybuyer_Settings::server_url() . '/entries',
				array(
					'timeout' => $timeout,
					'headers' => array_merge( $this->headers(), array( 'Content-Type' => 'application/json' ) ),
					'body'    => '{"entries":[' . implode( ',', $batch ) . ']}',
				)
			);
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( $code < 200 || $code >= 300 ) {
				$why = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code . ' ' . wp_remote_retrieve_body( $res );
				if ( $sent ) {
					/* translators: 1: entries already sent, 2: all entries, 3: error message */
					$why = sprintf( __( 'sent %1$d of %2$d, then: %3$s', 'riskybuyer' ), $sent, count( $entries ), $why );
				}
				return new WP_Error( 'riskybuyer_http', $why );
			}
			$sent += count( $batch );
		}
		return $sent;
	}
}
