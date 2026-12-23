<?php
/**
 * Admin management page with tabs: List / Add / Settings.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Admin_Page {

	const SLUG = 'riskybuyer';

	protected static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_menu', array( $this, 'reorder_menu' ), 100 );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		// Uses the runtime basename so it works whatever the folder/main-file is named.
		add_filter( 'plugin_action_links_' . plugin_basename( RISKYBUYER_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Add a "Settings" link to the plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		$link = '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'riskybuyer' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}

	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Risky buyers', 'riskybuyer' ),
			__( 'Risky buyers', 'riskybuyer' ),
			'edit_shop_orders',
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Place our item just before WooCommerce → Settings (slug "wc-settings").
	 */
	public function reorder_menu() {
		global $submenu;
		if ( empty( $submenu['woocommerce'] ) ) {
			return;
		}

		$items = $submenu['woocommerce'];
		$ours  = null;
		foreach ( $items as $i => $it ) {
			if ( isset( $it[2] ) && self::SLUG === $it[2] ) {
				$ours = $it;
				unset( $items[ $i ] );
				break;
			}
		}
		if ( null === $ours ) {
			return;
		}

		$rebuilt  = array();
		$inserted = false;
		foreach ( $items as $it ) {
			if ( ! $inserted && isset( $it[2] ) && 'wc-settings' === $it[2] ) {
				$rebuilt[] = $ours;
				$inserted  = true;
			}
			$rebuilt[] = $it;
		}
		if ( ! $inserted ) {
			$rebuilt[] = $ours;
		}

		$submenu['woocommerce'] = array_values( $rebuilt );
	}

	public static function url( $tab = '' ) {
		$args = array( 'page' => self::SLUG );
		if ( $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Handle add/update/delete/bulk POSTs, then redirect with a notice.
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['riskybuyer_action'] ) ) {
			return;
		}
		check_admin_referer( 'riskybuyer_admin' );

		$bl   = Riskybuyer_Blacklist::instance();
		$tab  = 'list';
		$open = '';
		switch ( sanitize_key( wp_unslash( $_POST['riskybuyer_action'] ) ) ) {
			case 'add':
				$tab    = 'add';
				$open   = 'single';
				$result = $this->add( $bl );
				break;
			case 'bulk_add':
				$tab    = 'add';
				$open   = 'bulk';
				$result = $this->bulk_add( $bl );
				break;
			case 'update':
				$result = $bl->update_entry( $this->posted_uuid(), $this->posted_entry() );
				$result = is_wp_error( $result ) ? $result : __( 'Entry updated.', 'riskybuyer' );
				break;
			case 'delete':
				$result = $bl->delete_entry( $this->posted_uuid() );
				$result = is_wp_error( $result ) ? $result : __( 'Entry removed.', 'riskybuyer' );
				break;
			default:
				$result = '';
		}

		$args = array(
			'riskybuyer_notice' => rawurlencode( is_wp_error( $result ) ? $result->get_error_message() : $result ),
			'riskybuyer_type'   => is_wp_error( $result ) ? 'error' : 'success',
		);
		if ( '' !== $open ) {
			$args['rb_open'] = $open;
		}
		wp_safe_redirect( add_query_arg( $args, self::url( $tab ) ) );
		exit;
	}

	/**
	 * @param Riskybuyer_Blacklist $bl Blacklist.
	 * @return string|WP_Error Notice to show.
	 */
	protected function add( $bl ) {
		$entry = $bl->add_entry( $this->posted_entry() );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		$this->remember_reason( $entry['reason_code'] );
		return __( 'Client added to the list.', 'riskybuyer' );
	}

	/**
	 * @param Riskybuyer_Blacklist $bl Blacklist.
	 * @return string|WP_Error Notice to show.
	 */
	protected function bulk_add( $bl ) {
		$text  = isset( $_POST['bulk'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bulk'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$entry = $this->posted_entry();
		$done  = $bl->bulk_add( $text, $entry['reason'], $entry['note'] );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$this->remember_reason( $entry['reason'] );
		/* translators: 1: added count, 2: skipped count, 3: invalid count */
		return sprintf( __( 'Added: %1$d · skipped (already in list): %2$d · invalid: %3$d', 'riskybuyer' ), $done['added'], $done['skipped'], $done['invalid'] );
	}

	protected function posted_uuid() {
		return isset( $_POST['uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['uuid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Remember the last reason this user picked, to pre-select it next time.
	 *
	 * @param string $code Reason code.
	 */
	protected function remember_reason( $code ) {
		$code    = sanitize_key( $code );
		$reasons = Riskybuyer_Blacklist::reasons();
		if ( isset( $reasons[ $code ] ) ) {
			update_user_meta( get_current_user_id(), 'riskybuyer_last_reason', $code );
		}
	}

	protected function posted_entry() {
		// Nonce is verified by handle_actions() (check_admin_referer) before this runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		$data = array(
			'name'   => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'phone'  => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'reason' => isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : 'other',
			'note'   => isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
		return $data;
	}

	public function render_page() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$bl = Riskybuyer_Blacklist::instance();

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $tab, array( 'list', 'add', 'settings' ), true ) ) {
			$tab = 'list';
		}
		// Editing an entry happens in the "add" tab with a prefilled form.
		if ( $bl->can_manage() && isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			$tab = 'add';
		}

		echo '<div class="wrap rb-wrap">';
		echo '<h1>' . esc_html__( 'Risky buyers', 'riskybuyer' ) . '</h1>';

		// Notice.
		if ( isset( $_GET['riskybuyer_notice'] ) && '' !== $_GET['riskybuyer_notice'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			$msg   = sanitize_text_field( wp_unslash( $_GET['riskybuyer_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			$ntype = ( isset( $_GET['riskybuyer_type'] ) && 'error' === $_GET['riskybuyer_type'] ) ? 'error' : 'success'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			echo '<div class="notice notice-' . esc_attr( $ntype ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}

		// Tabs.
		$tabs = array(
			'list' => __( 'List', 'riskybuyer' ),
			'add'  => __( 'Add', 'riskybuyer' ),
		);
		if ( $bl->can_manage() ) {
			$tabs['settings'] = __( 'Settings', 'riskybuyer' );
		}
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			$cls = 'nav-tab' . ( $tab === $key ? ' nav-tab-active' : '' );
			echo '<a class="' . esc_attr( $cls ) . '" href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</h2>';

		if ( 'add' === $tab ) {
			Riskybuyer_Add_Tab::render( $bl );
		} elseif ( 'settings' === $tab ) {
			Riskybuyer_Settings_Tab::render( $bl );
		} else {
			Riskybuyer_List_Tab::render( $bl );
		}

		echo '</div>';
	}
}
