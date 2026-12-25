<?php
/**
 * Order queries, for both WooCommerce order storages (HPOS tables and posts).
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Orders {

	/** Statuses that are not orders of the shop: deleted ones and carts not yet placed. */
	const NOT_ORDERS = "'trash','auto-draft','wc-checkout-draft'";

	public static function hpos() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * The customer of an order: the billing name, or the shipping one when that says nothing, and the phone.
	 *
	 * @param WC_Order $order Order.
	 * @return array{name:string,phone:string}
	 */
	public static function customer( $order ) {
		return array(
			'name'  => self::name(
				$order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
				$order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()
			),
			'phone' => (string) $order->get_billing_phone(),
		);
	}

	protected static function name( $billing, $shipping ) {
		return trim( '' !== Riskybuyer_Blacklist::normalize_name( $billing ) || '' === trim( $shipping ) ? $billing : $shipping );
	}

	/**
	 * Customers of the newest orders: [ order id => [ name, phone ] ].
	 *
	 * @param string $status Order status, '' = every one.
	 * @param int    $limit  Most orders to read.
	 * @return array<int,array{name:string,phone:string}>
	 */
	public static function customers( $status, $limit ) {
		$status = '' === $status || 0 === strpos( $status, 'wc-' ) ? $status : 'wc-' . $status;
		return self::hpos() ? self::customers_from_tables( $status, $limit ) : self::customers_from_posts( $status, $limit );
	}

	protected static function customers_from_tables( $status, $limit ) {
		global $wpdb;
		$where = '' !== $status ? 'o.status = %s' : 'o.status NOT IN (' . self::NOT_ORDERS . ')';
		$args  = '' !== $status ? array( $status, $limit ) : array( $limit );
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.id, ba.phone,
				        CONCAT_WS(' ', ba.first_name, ba.last_name) billing,
				        CONCAT_WS(' ', sa.first_name, sa.last_name) shipping
				   FROM {$wpdb->prefix}wc_orders o
				   LEFT JOIN {$wpdb->prefix}wc_order_addresses ba ON ba.order_id = o.id AND ba.address_type = 'billing'
				   LEFT JOIN {$wpdb->prefix}wc_order_addresses sa ON sa.order_id = o.id AND sa.address_type = 'shipping'
				  WHERE o.type = 'shop_order' AND {$where}
				  ORDER BY o.date_created_gmt DESC
				  LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = array(
				'name'  => self::name( (string) $r['billing'], (string) $r['shipping'] ),
				'phone' => (string) $r['phone'],
			);
		}
		return $out;
	}

	protected static function customers_from_posts( $status, $limit ) {
		$query = array(
			'limit'   => $limit,
			'orderby' => 'date',
			'order'   => 'DESC',
			'type'    => 'shop_order',
		);
		if ( '' !== $status ) {
			$query['status'] = substr( $status, 3 );
		}
		$out = array();
		foreach ( wc_get_orders( $query ) as $order ) {
			$out[ $order->get_id() ] = self::customer( $order );
		}
		return $out;
	}

	/**
	 * Billing name and phone of the newest orders whose name or phone contains $q.
	 *
	 * @param string $q     Search term.
	 * @param int    $limit Most rows to return.
	 * @return array<int,array{oid:string,first_name:string,last_name:string,phone:string}>
	 */
	public static function search( $q, $limit = 80 ) {
		global $wpdb;
		$like   = '%' . $wpdb->esc_like( $q ) . '%';
		$digits = Riskybuyer_Blacklist::phone_part( $q );
		$plike  = '' !== $digits ? '%' . $wpdb->esc_like( $digits ) . '%' : $like;
		$phone  = self::bare_phone( self::hpos() ? 'a.phone' : 'p.meta_value' );

		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		if ( self::hpos() ) {
			$sql = "SELECT a.order_id AS oid, a.first_name, a.last_name, a.phone
				FROM {$wpdb->prefix}wc_order_addresses a
				INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = a.order_id
				WHERE a.address_type = 'billing' AND o.type = 'shop_order' AND o.status NOT IN (" . self::NOT_ORDERS . ")
				AND ( CONCAT_WS(' ', a.first_name, a.last_name) LIKE %s OR {$phone} LIKE %s )
				ORDER BY a.order_id DESC LIMIT %d";
		} else {
			$sql = "SELECT o.ID AS oid, f.meta_value AS first_name, l.meta_value AS last_name, p.meta_value AS phone
				FROM {$wpdb->posts} o
				LEFT JOIN {$wpdb->postmeta} f ON f.post_id = o.ID AND f.meta_key = '_billing_first_name'
				LEFT JOIN {$wpdb->postmeta} l ON l.post_id = o.ID AND l.meta_key = '_billing_last_name'
				LEFT JOIN {$wpdb->postmeta} p ON p.post_id = o.ID AND p.meta_key = '_billing_phone'
				WHERE o.post_type = 'shop_order' AND o.post_status NOT IN (" . self::NOT_ORDERS . ")
				AND ( CONCAT_WS(' ', f.meta_value, l.meta_value) LIKE %s OR {$phone} LIKE %s )
				ORDER BY o.ID DESC LIMIT %d";
		}
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $like, $plike, $limit ), ARRAY_A );
		// phpcs:enable
	}

	/**
	 * Ids of the newest orders with this billing phone.
	 *
	 * @param string $phone_norm Normalized phone (last 9 digits).
	 * @param int    $except     Order to leave out.
	 * @param int    $limit      Most ids to return.
	 * @return int[]
	 */
	public static function by_phone( $phone_norm, $except, $limit ) {
		global $wpdb;
		$phone = self::bare_phone( self::hpos() ? 'a.phone' : 'p.meta_value' );
		// The key of a landline (7 or 8 digits) begins with the last digits of the country code. Typed without the code,
		// or with a 0 after it, the number does not end with the key.
		$cc     = Riskybuyer_Blacklist::default_country_code();
		$others = array( $phone_norm );
		for ( $n = 1; $n <= 2; $n++ ) {
			$short = substr( $phone_norm, $n );
			foreach ( array( $short, "0$short", "{$cc}0$short", "00{$cc}0$short" ) as $typed ) {
				if ( Riskybuyer_Blacklist::normalize_phone( $typed ) === $phone_norm ) {
					$others[] = $typed;
				}
			}
		}
		$in = implode( ',', array_fill( 0, count( $others ), '%s' ) );

		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		if ( self::hpos() ) {
			$sql = "SELECT o.id FROM {$wpdb->prefix}wc_orders o
				INNER JOIN {$wpdb->prefix}wc_order_addresses a ON a.order_id = o.id AND a.address_type = 'billing'
				WHERE o.type = 'shop_order' AND o.status NOT IN (" . self::NOT_ORDERS . ")
				AND o.id <> %d AND ( {$phone} LIKE %s OR {$phone} IN ({$in}) ) ORDER BY o.id DESC LIMIT %d";
		} else {
			$sql = "SELECT o.ID FROM {$wpdb->posts} o
				INNER JOIN {$wpdb->postmeta} p ON p.post_id = o.ID AND p.meta_key = '_billing_phone'
				WHERE o.post_type = 'shop_order' AND o.post_status NOT IN (" . self::NOT_ORDERS . ")
				AND o.ID <> %d AND ( {$phone} LIKE %s OR {$phone} IN ({$in}) ) ORDER BY o.ID DESC LIMIT %d";
		}
		return array_map( 'absint', $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( $except, '%' . $wpdb->esc_like( $phone_norm ) ), $others, array( $limit ) ) ) ) );
		// phpcs:enable
	}

	/**
	 * SQL for a phone column without the signs people put between digits.
	 *
	 * @param string $column Column name, never user input.
	 * @return string
	 */
	protected static function bare_phone( $column ) {
		foreach ( array( ' ', '-', '(', ')', '+', '.', '/' ) as $sign ) {
			$column = "REPLACE({$column},'{$sign}','')";
		}
		return $column;
	}
}
