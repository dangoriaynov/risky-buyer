<?php
/**
 * "Add" tab: one client, many clients, and editing an entry.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Add_Tab {

	public static function render( $bl ) {
		$edit_entry = null;
		if ( $bl->can_manage() && isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			$edit_entry = $bl->get( sanitize_text_field( wp_unslash( $_GET['edit'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		}

		// Editing: just the prefilled form.
		if ( $edit_entry ) {
			self::render_form( $edit_entry, $bl->can_manage() );
			return;
		}

		self::render_customer_search();

		// Which form to keep open (after a submit we re-open the one just used).
		$open = isset( $_GET['rb_open'] ) ? sanitize_key( wp_unslash( $_GET['rb_open'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

		echo '<div class="rb-add-toggles">';
		echo '<button type="button" class="button rb-toggle" data-target="rb-single-wrap"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' . esc_html__( 'Add one client', 'riskybuyer' ) . '</button>';
		echo '<button type="button" class="button rb-toggle" data-target="rb-bulk-wrap"><span class="dashicons dashicons-list-view" aria-hidden="true"></span>' . esc_html__( 'Bulk add', 'riskybuyer' ) . '</button>';
		echo '</div>';

		echo '<div id="rb-single-wrap" class="rb-collapse"' . ( 'single' === $open ? '' : ' style="display:none"' ) . '>';
		self::render_form( null, $bl->can_manage() );
		echo '</div>';

		echo '<div id="rb-bulk-wrap" class="rb-collapse"' . ( 'bulk' === $open ? '' : ' style="display:none"' ) . '>';
		self::render_bulk_form();
		echo '</div>';
	}

	/**
	 * Reason pre-selected on the Add forms: the last reason this user picked,
	 * otherwise the first (top) reason in the list.
	 *
	 * @return string
	 */
	protected static function default_reason() {
		$reasons = Riskybuyer_Blacklist::reasons();
		$last    = (string) get_user_meta( get_current_user_id(), 'riskybuyer_last_reason', true );
		if ( $last && isset( $reasons[ $last ] ) ) {
			return $last;
		}
		$keys = array_keys( $reasons );
		return $keys ? $keys[0] : 'other';
	}

	/**
	 * Search box (outside the add form, so Enter can't submit it) to pull a
	 * customer from existing orders and prefill the name + phone fields.
	 */
	protected static function render_customer_search() {
		echo '<div class="rb-form rb-cust-search">';
		echo '<label for="rb-cust-q">' . esc_html__( 'Find a customer from your orders', 'riskybuyer' ) . '</label>';
		echo '<div class="rb-cust-box">';
		echo '<input type="search" id="rb-cust-q" autocomplete="off" placeholder="' . esc_attr__( 'Type a name or phone…', 'riskybuyer' ) . '">';
		echo '<div id="rb-cust-results" class="rb-cust-results" data-empty="' . esc_attr__( 'No matching customers.', 'riskybuyer' ) . '"></div>';
		echo '</div>';
		echo '<p class="description rb-cust-hint">' . esc_html__( 'Pick someone who already ordered to fill in the name and phone below.', 'riskybuyer' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Render the reason <select> options.
	 *
	 * @param string $current Selected reason code.
	 */
	public static function reason_options( $current = 'other' ) {
		foreach ( Riskybuyer_Blacklist::reasons() as $code => $r ) {
			echo '<option value="' . esc_attr( $code ) . '" data-color="' . esc_attr( $r['color'] ) . '"'
				. selected( $current, $code, false )
				. ' style="background-color:' . esc_attr( $r['color'] ) . ';color:#fff">'
				. esc_html( $r['label'] ) . '</option>';
		}
	}

	protected static function render_form( $edit_entry, $can_manage ) {
		$is_edit = ( $edit_entry && $can_manage );
		if ( $is_edit ) {
			echo '<h2>' . esc_html__( 'Edit entry', 'riskybuyer' ) . '</h2>';
		}
		echo '<form method="post" action="' . esc_url( Riskybuyer_Admin_Page::url() ) . '" class="rb-form">';
		wp_nonce_field( 'riskybuyer_admin' );
		echo '<input type="hidden" name="riskybuyer_action" value="' . ( $is_edit ? 'update' : 'add' ) . '">';
		if ( $is_edit ) {
			echo '<input type="hidden" name="uuid" value="' . esc_attr( $edit_entry['uuid'] ) . '">';
		}

		echo '<p class="rb-field"><label for="rb-name">' . esc_html__( 'Name', 'riskybuyer' ) . '</label>';
		echo '<input type="text" id="rb-name" name="name" value="' . esc_attr( $is_edit ? $edit_entry['name_raw'] : '' ) . '"></p>';

		echo '<p class="rb-field"><label for="rb-phone">' . esc_html__( 'Phone', 'riskybuyer' ) . '</label>';
		echo '<input type="text" id="rb-phone" name="phone" value="' . esc_attr( $is_edit ? $edit_entry['phone_raw'] : '' ) . '"></p>';

		echo '<p class="rb-field"><label for="rb-reason">' . esc_html__( 'Reason', 'riskybuyer' ) . '</label>';
		echo '<select id="rb-reason" name="reason" class="rb-reason-color">';
		self::reason_options( $is_edit ? $edit_entry['reason_code'] : self::default_reason() );
		echo '</select></p>';

		echo '<p class="rb-field"><label for="rb-note">' . esc_html__( 'Note', 'riskybuyer' ) . '</label>';
		echo '<textarea id="rb-note" name="note" rows="2">' . esc_textarea( $is_edit ? (string) $edit_entry['note'] : '' ) . '</textarea></p>';

		echo '<p class="rb-actions">';
		submit_button( $is_edit ? __( 'Save changes', 'riskybuyer' ) : __( 'Add client', 'riskybuyer' ), 'primary', 'submit', false );
		if ( $is_edit ) {
			echo ' <a class="button" href="' . esc_url( Riskybuyer_Admin_Page::url( 'list' ) ) . '">' . esc_html__( 'Cancel', 'riskybuyer' ) . '</a>';
		}
		echo '</p>';
		echo '</form>';
	}

	protected static function render_bulk_form() {
		echo '<form method="post" action="' . esc_url( Riskybuyer_Admin_Page::url() ) . '" class="rb-form">';
		wp_nonce_field( 'riskybuyer_admin' );
		echo '<input type="hidden" name="riskybuyer_action" value="bulk_add">';

		echo '<p class="rb-field"><label for="rb-bulk">' . esc_html__( 'Clients (one per line)', 'riskybuyer' ) . '</label>';
		echo '<textarea id="rb-bulk" name="bulk" rows="8" class="code" placeholder="0888123456, Ivan Ivanov&#10;0877000111&#10;Maria Petrova"></textarea>';
		echo '<span class="description">' . esc_html__( 'Fields separated by comma / tab / semicolon. A value with 6+ digits is treated as the phone, the rest as the name. The reason and note below apply to the whole list. Existing entries (by phone or name) are skipped.', 'riskybuyer' ) . '</span></p>';

		echo '<p class="rb-field"><label for="rb-bulk-reason">' . esc_html__( 'Reason', 'riskybuyer' ) . '</label>';
		echo '<select id="rb-bulk-reason" name="reason" class="rb-reason-color">';
		self::reason_options( self::default_reason() );
		echo '</select></p>';

		echo '<p class="rb-field"><label for="rb-bulk-note">' . esc_html__( 'Note', 'riskybuyer' ) . '</label>';
		echo '<textarea id="rb-bulk-note" name="note" rows="2"></textarea></p>';

		echo '<p class="rb-actions">';
		submit_button( __( 'Add in bulk', 'riskybuyer' ), 'primary', 'submit', false );
		echo '</p>';
		echo '</form>';
	}
}
