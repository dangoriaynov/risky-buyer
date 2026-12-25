<?php
/**
 * Blacklist service — normalization, permissions, CRUD and matching.
 *
 * The rest of the plugin uses this service and never the provider directly,
 * so permission checks and normalization live in one place.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Blacklist {

	/** @var Riskybuyer_Storage_Provider */
	protected $provider;

	/** @var array|null Cached active index. */
	protected $idx = null;

	/** @var Riskybuyer_Blacklist|null */
	protected static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		$provider = new Riskybuyer_Local_Table_Provider();
		/**
		 * Swap the storage backend (e.g. a future central/remote provider).
		 *
		 * @param Riskybuyer_Storage_Provider $provider Default local provider.
		 */
		$this->provider = apply_filters( 'riskybuyer_storage_provider', $provider );
	}

	public function provider() {
		return $this->provider;
	}

	/* --------------------------------------------------------------------- */
	/* Reasons                                                               */
	/* --------------------------------------------------------------------- */

	public static function reasons() {
		return array(
			'uncollected' => array(
				'label' => __( 'Uncollected shipment', 'riskybuyer' ),
				'color' => '#e08a00',
			),
			'fake'        => array(
				'label' => __( 'Fake order', 'riskybuyer' ),
				'color' => '#d63638',
			),
			'abusive'     => array(
				'label' => __( 'Problematic / abusive', 'riskybuyer' ),
				'color' => '#9b1c1c',
			),
			'other'       => array(
				'label' => __( 'Other', 'riskybuyer' ),
				'color' => '#6b7280',
			),
		);
	}

	public static function reason_label( $code ) {
		$r = self::reasons();
		return isset( $r[ $code ] ) ? $r[ $code ]['label'] : $r['other']['label'];
	}

	public static function reason_color( $code ) {
		$r = self::reasons();
		return isset( $r[ $code ] ) ? $r[ $code ]['color'] : $r['other']['color'];
	}

	public static function valid_reason( $code ) {
		return array_key_exists( (string) $code, self::reasons() ) ? $code : 'other';
	}

	/* --------------------------------------------------------------------- */
	/* Normalization (pure — no WP deps — unit-testable)                     */
	/* --------------------------------------------------------------------- */

	public static function normalize_phone( $s ) {
		// A landline is 8 digits without its zero, so through the canonical form: its last 9 depend on how it was typed.
		$typed  = preg_replace( '/\D+/', '', (string) $s );
		$digits = ltrim( self::canonical_phone( $s ), '+' );
		return strlen( $typed ) < 8 || strlen( $digits ) < 9 ? '' : substr( $digits, -9 );
	}

	/**
	 * Default country calling code used to canonicalize national numbers.
	 * Filterable so non-Bulgarian sites can change it.
	 *
	 * @return string Digits only, e.g. "359".
	 */
	public static function default_country_code() {
		return preg_replace( '/\D+/', '', (string) apply_filters( 'riskybuyer_default_country_code', '359' ) );
	}

	/**
	 * Canonical, human-readable phone for storage/display: always in
	 * international "+CC…" form. Rules:
	 *   - "00" international prefix  → "+"               (0035988… → +35988…)
	 *   - already "+…"              → kept
	 *   - leading national trunk 0  → "+" + country code (0888… → +359888…)
	 *   - 10+ digits, no prefix     → assumed to already include a country code
	 *   - shorter bare number       → "+" + country code prepended
	 *   - trunk 0 after the code    → dropped            (+359 (0)2… → +3592…)
	 *
	 * @param string $s Raw phone input.
	 * @return string Canonical phone, or '' when empty.
	 */
	public static function canonical_phone( $s ) {
		$s      = trim( (string) $s );
		$digits = preg_replace( '/\D+/', '', $s );
		if ( '' === $digits ) {
			return '';
		}
		$cc = self::default_country_code();

		if ( '00' === substr( $digits, 0, 2 ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( '+' !== substr( $s, 0, 1 ) ) {
			if ( '0' === substr( $digits, 0, 1 ) ) {
				$digits = $cc . substr( $digits, 1 );
			} elseif ( strlen( $digits ) <= 9 ) {
				$digits = $cc . $digits;
			}
		}
		if ( '' !== $cc && 0 === strpos( $digits, $cc . '0' ) ) {
			$digits = $cc . substr( $digits, strlen( $cc ) + 1 );
		}
		return '+' . $digits;
	}

	/**
	 * The digits of a phone typed whole or in part that every way of writing it shares:
	 * without the country code or the leading zero. '' when there are no digits.
	 *
	 * @param string $s Typed text.
	 * @return string
	 */
	public static function phone_part( $s ) {
		$s      = trim( (string) $s );
		$digits = preg_replace( '/\D+/', '', $s );
		$bare   = ltrim( $digits, '0' );
		$cc     = self::default_country_code();
		$abroad = '+' === substr( $s, 0, 1 ) || '00' === substr( $digits, 0, 2 ) || strlen( $bare ) > 9;
		if ( $abroad && '' !== $cc && 0 === strpos( $bare, $cc ) && strlen( $bare ) > strlen( $cc ) ) {
			return ltrim( substr( $bare, strlen( $cc ) ), '0' );
		}
		return $bare;
	}

	public static function normalize_name( $s ) {
		$s = (string) $s;
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$s = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
		return ( mb_strlen( $s ) >= 3 ) ? $s : '';
	}

	/* --------------------------------------------------------------------- */
	/* Permissions                                                           */
	/* --------------------------------------------------------------------- */

	public function can_add() {
		return current_user_can( 'edit_shop_orders' );
	}

	public function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/* --------------------------------------------------------------------- */
	/* CRUD                                                                  */
	/* --------------------------------------------------------------------- */

	public function add_entry( $data ) {
		if ( ! $this->can_add() ) {
			return new WP_Error( 'riskybuyer_forbidden', __( 'You do not have permission to add.', 'riskybuyer' ) );
		}

		$phone_raw  = self::canonical_phone( isset( $data['phone'] ) ? $data['phone'] : '' );
		$name_raw   = isset( $data['name'] ) ? trim( (string) $data['name'] ) : '';
		$phone_norm = self::normalize_phone( isset( $data['phone'] ) ? $data['phone'] : '' );
		$name_norm  = self::normalize_name( $name_raw );

		if ( '' === $phone_norm && '' === $name_norm ) {
			return new WP_Error( 'riskybuyer_empty', __( 'A valid phone or name is required.', 'riskybuyer' ) );
		}

		$user  = wp_get_current_user();
		$entry = array(
			'uuid'            => wp_generate_uuid4(),
			'phone_norm'      => $phone_norm,
			'phone_raw'       => $phone_raw,
			'name_norm'       => $name_norm,
			'name_raw'        => $name_raw,
			'reason_code'     => self::valid_reason( isset( $data['reason'] ) ? $data['reason'] : 'other' ),
			'note'            => isset( $data['note'] ) ? wp_strip_all_tags( $data['note'] ) : '',
			'source_site'     => $this->provider->source_site(),
			'status'          => 'active',
			'created_by'      => $user ? (int) $user->ID : 0,
			'created_by_name' => $user ? $user->display_name : '',
			'created_at'      => current_time( 'mysql' ),
			'updated_by'      => 0,
			'updated_at'      => null,
		);

		$this->idx = null;
		return $this->provider->add( $entry );
	}

	public function update_entry( $uuid, $changes ) {
		if ( ! $this->can_manage() ) {
			return new WP_Error( 'riskybuyer_forbidden', __( 'Only an administrator can edit.', 'riskybuyer' ) );
		}

		$allowed = array();
		if ( isset( $changes['reason'] ) ) {
			$allowed['reason_code'] = self::valid_reason( $changes['reason'] );
		}
		if ( isset( $changes['note'] ) ) {
			$allowed['note'] = wp_strip_all_tags( $changes['note'] );
		}
		if ( isset( $changes['name'] ) ) {
			$allowed['name_raw']  = trim( (string) $changes['name'] );
			$allowed['name_norm'] = self::normalize_name( $changes['name'] );
		}
		if ( isset( $changes['phone'] ) ) {
			$allowed['phone_raw']  = self::canonical_phone( $changes['phone'] );
			$allowed['phone_norm'] = self::normalize_phone( $changes['phone'] );
		}
		if ( empty( $allowed ) ) {
			return false;
		}
		$entry = $this->get( $uuid );
		if ( ! $entry ) {
			return new WP_Error( 'riskybuyer_not_found', __( 'This entry is no longer in the list. Reload the page.', 'riskybuyer' ) );
		}
		$after = array_merge( $entry, $allowed );
		if ( '' === $after['phone_norm'] && '' === $after['name_norm'] ) {
			return new WP_Error( 'riskybuyer_empty', __( 'A valid phone or name is required.', 'riskybuyer' ) );
		}

		$allowed['updated_by'] = get_current_user_id();
		$allowed['updated_at'] = current_time( 'mysql' );

		$this->idx = null;
		if ( ! $this->provider->update( $uuid, $allowed ) ) {
			return new WP_Error( 'riskybuyer_db', __( 'Database write error.', 'riskybuyer' ) );
		}
		return true;
	}

	/**
	 * Remove an entry of this site, here and in the shared list. Another site's entry stays in
	 * the shared list and is only no longer used here.
	 *
	 * @param string $uuid Entry uuid.
	 * @return string|WP_Error 'removed' or 'hidden'.
	 */
	public function delete_entry( $uuid ) {
		if ( ! $this->can_manage() ) {
			return new WP_Error( 'riskybuyer_forbidden', __( 'Only an administrator can delete.', 'riskybuyer' ) );
		}
		$this->idx = null;
		$sync      = Riskybuyer_Remote_Sync::instance();
		$own       = $this->provider->source_site();
		$local     = $this->provider->get( $uuid );

		if ( $local && 'removed' === $local['status'] && $local['source_site'] !== $own ) {
			return 'hidden'; // asked again, from a page opened before
		}
		if ( $local ) {
			if ( ! $this->provider->delete( $uuid ) ) {
				return new WP_Error( 'riskybuyer_db', __( 'Database write error.', 'riskybuyer' ) );
			}
			$site = $own;
		} else {
			$shared = $sync->cached( $uuid );
			if ( ! $shared ) {
				return new WP_Error( 'riskybuyer_not_found', __( 'This entry is no longer in the list. Reload the page.', 'riskybuyer' ) );
			}
			$site = $shared['source_site'];
			// A removed row under the same uuid, without the person's data: matching leaves such entries out.
			$mark = $this->provider->add(
				array(
					'uuid'        => $uuid,
					'source_site' => $site,
					'status'      => 'removed',
					'created_by'  => get_current_user_id(),
					'created_at'  => current_time( 'mysql' ),
				)
			);
			if ( is_wp_error( $mark ) ) {
				return $mark;
			}
		}
		if ( $site !== $own ) {
			return 'hidden';
		}
		$sync->push_removals( array( $uuid ) );
		return 'removed';
	}

	public function all( $filters = array() ) {
		return $this->provider->all( $filters );
	}

	/** An entry of the list; a removed one is not in it. */
	public function get( $uuid ) {
		$entry = $this->provider->get( $uuid );
		return $entry && 'active' === $entry['status'] ? $entry : null;
	}

	/* --------------------------------------------------------------------- */
	/* Matching                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Active entries used for matching: local always, plus the cached remote
	 * entries when sync is enabled. Deduplicated by uuid, newest first.
	 *
	 * @return array<int,array>
	 */
	public function active_for_match() {
		$local = $this->provider->all( array( 'status' => 'active' ) );

		if ( ! class_exists( 'Riskybuyer_Settings' ) || ! Riskybuyer_Settings::is_sync_enabled() ) {
			return $local;
		}
		$remote = Riskybuyer_Remote_Sync::instance()->cached_active();
		if ( empty( $remote ) ) {
			return $local;
		}

		$seen = array();
		$out  = array();
		foreach ( array_merge( $local, $remote ) as $e ) {
			$uuid = isset( $e['uuid'] ) ? $e['uuid'] : '';
			if ( '' !== $uuid ) {
				if ( isset( $seen[ $uuid ] ) ) {
					continue;
				}
				$seen[ $uuid ] = true;
			}
			$out[] = $e;
		}

		usort(
			$out,
			function ( $a, $b ) {
				$da = ! empty( $a['created_at'] ) ? $a['created_at'] : ( ! empty( $a['updated_at'] ) ? $a['updated_at'] : '1970-01-01' );
				$db = ! empty( $b['created_at'] ) ? $b['created_at'] : ( ! empty( $b['updated_at'] ) ? $b['updated_at'] : '1970-01-01' );
				return strtotime( $db ) <=> strtotime( $da );
			}
		);
		return $out;
	}

	/**
	 * Build an in-memory index of active entries for fast bulk matching.
	 *
	 * @return array{phones:array,names:array}
	 */
	public function index() {
		if ( null !== $this->idx ) {
			return $this->idx;
		}
		$phones = array();
		$names  = array();
		foreach ( $this->active_for_match() as $e ) {
			// Newest first: what was said last about a person is what counts.
			if ( ! empty( $e['phone_norm'] ) && ! isset( $phones[ $e['phone_norm'] ] ) ) {
				$phones[ $e['phone_norm'] ] = $e;
			}
			if ( ! empty( $e['name_norm'] ) && ! isset( $names[ $e['name_norm'] ] ) ) {
				$names[ $e['name_norm'] ] = $e;
			}
		}
		$this->idx = array(
			'phones' => $phones,
			'names'  => $names,
		);
		return $this->idx;
	}

	/**
	 * Match by normalized phone/name. Phone takes precedence over name.
	 *
	 * @param string $phone_norm Normalized phone.
	 * @param string $name_norm  Normalized name.
	 * @return array|null Matched entry or null.
	 */
	public function match( $phone_norm, $name_norm ) {
		$idx = $this->index();
		if ( '' !== $phone_norm && isset( $idx['phones'][ $phone_norm ] ) ) {
			return $idx['phones'][ $phone_norm ];
		}
		if ( '' !== $name_norm && isset( $idx['names'][ $name_norm ] ) ) {
			return $idx['names'][ $name_norm ];
		}
		return null;
	}

	/**
	 * Match a WooCommerce order against the blacklist.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null Matched entry or null.
	 */
	public function match_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		return $this->match_customer( Riskybuyer_Orders::customer( $order ) );
	}

	/**
	 * @param array{name:string,phone:string} $customer As written in the order.
	 * @return array|null Matched entry or null.
	 */
	public function match_customer( $customer ) {
		return $this->match( self::normalize_phone( $customer['phone'] ), self::normalize_name( $customer['name'] ) );
	}

	/**
	 * Bulk add: one client per line; fields split by , ; tab or |.
	 * A token with >=6 digits is treated as the phone, the rest as the name.
	 * Skips lines already in the list (by phone or name) and invalid lines.
	 *
	 * @param string $text   Raw textarea content.
	 * @param string $reason Reason applied to the whole batch.
	 * @param string $note   Note applied to the whole batch.
	 * @return array{added:int,skipped:int,invalid:int}|WP_Error
	 */
	public function bulk_add( $text, $reason, $note ) {
		if ( ! $this->can_add() ) {
			return new WP_Error( 'riskybuyer_forbidden', __( 'You do not have permission to add.', 'riskybuyer' ) );
		}
		$reason = self::valid_reason( $reason );
		$note   = wp_strip_all_tags( (string) $note );

		// Seed a local "seen" set once, then keep it up to date in-batch.
		$idx         = $this->index();
		$seen_phones = $idx['phones'];
		$seen_names  = $idx['names'];

		$added   = 0;
		$skipped = 0;
		$invalid = 0;

		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			list( $name, $phone ) = self::parse_line( $line );
			$phone_norm = self::normalize_phone( $phone );
			$name_norm  = self::normalize_name( $name );

			if ( '' === $phone_norm && '' === $name_norm ) {
				++$invalid;
				continue;
			}
			if ( ( '' !== $phone_norm && isset( $seen_phones[ $phone_norm ] ) ) ||
				( '' !== $name_norm && isset( $seen_names[ $name_norm ] ) ) ) {
				++$skipped;
				continue;
			}

			$res = $this->add_entry(
				array(
					'name'   => $name,
					'phone'  => $phone,
					'reason' => $reason,
					'note'   => $note,
				)
			);
			if ( is_wp_error( $res ) ) {
				++$invalid;
			} else {
				++$added;
				if ( '' !== $phone_norm ) {
					$seen_phones[ $phone_norm ] = true;
				}
				if ( '' !== $name_norm ) {
					$seen_names[ $name_norm ] = true;
				}
			}
		}

		$this->idx = null;
		return array(
			'added'   => $added,
			'skipped' => $skipped,
			'invalid' => $invalid,
		);
	}

	/**
	 * @param string $line One line of a pasted list.
	 * @return string[] [ name, phone ]
	 */
	protected static function parse_line( $line ) {
		$phone = '';
		$name  = array();
		foreach ( preg_split( '/[,;\t|]+/', $line ) as $part ) {
			$part = trim( $part );
			if ( '' === $phone && strlen( preg_replace( '/\D+/', '', $part ) ) >= 6 ) {
				$phone = $part;
			} elseif ( '' !== $part ) {
				$name[] = $part;
			}
		}
		return array( implode( ' ', $name ), $phone );
	}
}
