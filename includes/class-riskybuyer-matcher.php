<?php
/**
 * Matches the orders currently being listed against the blacklist.
 *
 * Reads minimal order fields (id, phone, name) for the current status filter —
 * capped — so marking is consistent across pagination.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Order_Matcher {

	/**
	 * Build map: order_id => [ uuid, reason, label, color, note ].
	 *
	 * @return array
	 */
	public static function build_marked_map() {
		$bl    = Riskybuyer_Blacklist::instance();
		$limit = (int) apply_filters( 'riskybuyer_orders_scan_limit', 1500 );
		$map   = array();
		foreach ( Riskybuyer_Orders::customers( self::listed_status(), $limit ) as $id => $customer ) {
			$entry = $bl->match_customer( $customer );
			if ( $entry ) {
				$map[ (string) $id ] = array(
					'uuid'   => $entry['uuid'],
					'reason' => $entry['reason_code'],
					'label'  => Riskybuyer_Blacklist::reason_label( $entry['reason_code'] ),
					'color'  => Riskybuyer_Blacklist::reason_color( $entry['reason_code'] ),
					'note'   => isset( $entry['note'] ) ? $entry['note'] : '',
				);
			}
		}
		return $map;
	}

	/**
	 * Status the orders list is filtered by, '' = all.
	 *
	 * @return string
	 */
	protected static function listed_status() {
		foreach ( array( 'status', 'post_status' ) as $arg ) {
			if ( isset( $_GET[ $arg ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$status = sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return 'all' === $status ? '' : $status;
			}
		}
		return '';
	}
}
