<?php
/**
 * Local storage: a custom DB table on this site.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Local_Table_Provider implements Riskybuyer_Storage_Provider {

	/** What a removed entry holds instead of the person's data. */
	const ERASED = array(
		'phone_norm'  => '',
		'phone_raw'   => '',
		'name_norm'   => '',
		'name_raw'    => '',
		'reason_code' => 'other',
		'note'        => '',
	);

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'riskybuyer_blacklist';
	}

	/**
	 * Cache table for entries pulled from the central server.
	 *
	 * @return string
	 */
	public static function cache_table() {
		global $wpdb;
		return $wpdb->prefix . 'riskybuyer_remote_cache';
	}

	/**
	 * Create/upgrade the tables (activation hook).
	 */
	public static function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		self::take_over_probclient();

		self::create_table(
			self::table(),
			"
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_by_name VARCHAR(191) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			updated_by BIGINT UNSIGNED NOT NULL DEFAULT 0,"
		);
		self::create_table( self::cache_table() );
		self::erase_removed();
		self::renormalize_phones( self::table() );
		self::renormalize_phones( self::cache_table() );

		update_option( 'riskybuyer_db_version', RISKYBUYER_DB_VERSION );
	}

	/** Entries removed before removal erased the person. */
	protected static function erase_removed() {
		global $wpdb;
		$wpdb->update( self::table(), self::ERASED, array( 'status' => 'removed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Bring the match keys saved by earlier versions in line with the present rules, or orders would no longer find them. */
	protected static function renormalize_phones( $table ) {
		global $wpdb;
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		foreach ( $wpdb->get_results( "SELECT id, phone_raw, phone_norm FROM {$table} WHERE phone_raw <> ''" ) as $row ) {
			$norm = Riskybuyer_Blacklist::normalize_phone( $row->phone_raw );
			if ( $norm !== $row->phone_norm ) {
				$wpdb->update( $table, array( 'phone_norm' => $norm ), array( 'id' => $row->id ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * @param string $table       Table name.
	 * @param string $own_columns Columns only this table has, each on a line of its own: dbDelta reads an empty line as a column.
	 */
	protected static function create_table( $table, $own_columns = '' ) {
		global $wpdb;
		dbDelta(
			"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			phone_norm VARCHAR(32) NOT NULL DEFAULT '',
			phone_raw VARCHAR(64) NOT NULL DEFAULT '',
			name_norm VARCHAR(191) NOT NULL DEFAULT '',
			name_raw VARCHAR(191) NOT NULL DEFAULT '',
			reason_code VARCHAR(32) NOT NULL DEFAULT 'other',
			note TEXT NULL,
			source_site VARCHAR(191) NOT NULL DEFAULT '',
			status VARCHAR(16) NOT NULL DEFAULT 'active',{$own_columns}
			updated_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY phone_norm (phone_norm),
			KEY name_norm (name_norm),
			KEY status (status)
		) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Take over the tables and options of the plugin's former name, "probclient".
	 */
	protected static function take_over_probclient() {
		global $wpdb;
		$renames = array(
			$wpdb->prefix . 'probclient_blacklist'    => self::table(),
			$wpdb->prefix . 'probclient_remote_cache' => self::cache_table(),
		);
		foreach ( $renames as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
			$old_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) );
			$new_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) );
			if ( $old_exists && ! $new_exists ) {
				$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
			}
			// phpcs:enable
		}
		foreach ( array( 'settings', 'sync_state', 'db_version' ) as $opt ) {
			$oldk = 'probclient_' . $opt;
			$val  = get_option( $oldk, null );
			if ( null !== $val && false === get_option( 'riskybuyer_' . $opt, false ) ) {
				update_option( 'riskybuyer_' . $opt, $val );
			}
			delete_option( $oldk );
		}
		wp_clear_scheduled_hook( 'probclient_sync_event' );
	}

	/**
	 * Create the table on demand if missing/outdated (robust to manual uploads).
	 */
	public static function maybe_install() {
		if ( get_option( 'riskybuyer_db_version' ) !== RISKYBUYER_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function all( array $filters = array() ) {
		global $wpdb;
		$table = self::table();

		$status = isset( $filters['status'] ) ? $filters['status'] : 'active';
		$where  = 'all' === $status ? '' : $wpdb->prepare( 'WHERE status = %s', $status );

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results( "SELECT * FROM {$table} {$where} ORDER BY created_at DESC, id DESC LIMIT 5000", ARRAY_A );
		return $rows ? $rows : array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function get( $uuid ) {
		global $wpdb;
		$table = self::table();
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE uuid = %s", $uuid ), ARRAY_A );
		// phpcs:enable
		return $row ? $row : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function add( array $entry ) {
		global $wpdb;
		$data = $entry;
		if ( empty( $data['updated_at'] ) ) {
			unset( $data['updated_at'] ); // let DB default (NULL) apply.
		}
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$ok = $wpdb->insert( self::table(), $data );
		// phpcs:enable
		if ( ! $ok ) {
			return new WP_Error( 'riskybuyer_db', __( 'Database write error.', 'riskybuyer' ) );
		}
		$entry['id'] = (int) $wpdb->insert_id;
		return $entry;
	}

	/**
	 * {@inheritDoc}
	 */
	public function update( $uuid, array $changes ) {
		global $wpdb;
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$ok = $wpdb->update( self::table(), $changes, array( 'uuid' => $uuid ) );
		// phpcs:enable
		return false !== $ok;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( $uuid ) {
		return $this->update(
			$uuid,
			self::ERASED + array(
				'status'     => 'removed',
				'updated_at' => current_time( 'mysql' ),
				'updated_by' => get_current_user_id(),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function source_site() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return $host ? $host : 'local';
	}
}
