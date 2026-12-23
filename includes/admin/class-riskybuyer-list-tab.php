<?php
/**
 * "List" tab: the entries of this site with an in-browser filter.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_List_Tab {

	public static function render( $bl ) {
		$entries = $bl->all( array( 'status' => 'active' ) );

		// Instant in-browser filter (all rows are rendered; JS hides non-matching ones).
		echo '<div class="rb-filters" id="rb-filterbar">';
		echo '<input type="search" id="rb-fphone" placeholder="' . esc_attr__( 'Phone', 'riskybuyer' ) . '" autocomplete="off">';
		echo '<input type="search" id="rb-fname" placeholder="' . esc_attr__( 'Name', 'riskybuyer' ) . '" autocomplete="off">';
		echo '<select id="rb-op" title="' . esc_attr__( 'Combine criteria', 'riskybuyer' ) . '">';
		echo '<option value="AND">' . esc_html__( 'All (AND)', 'riskybuyer' ) . '</option>';
		echo '<option value="OR">' . esc_html__( 'Any (OR)', 'riskybuyer' ) . '</option>';
		echo '</select>';
		echo '<select id="rb-freason" class="rb-reason-color"><option value="" data-color="">' . esc_html__( 'All reasons', 'riskybuyer' ) . '</option>';
		Riskybuyer_Add_Tab::reason_options( '' );
		echo '</select>';
		echo '<button type="button" class="button-link" id="rb-clear">' . esc_html__( 'Clear', 'riskybuyer' ) . '</button>';
		echo '<span class="rb-count description">' . esc_html__( 'Showing', 'riskybuyer' ) . ' <span id="rb-count"></span></span>';
		echo '</div>';

		self::render_entries_table( $entries, $bl->can_manage() );
	}

	/**
	 * A sortable column header (click to sort client-side).
	 *
	 * @param string $label Header label.
	 * @param string $key   Sort key.
	 */
	protected static function sortable_th( $label, $key ) {
		echo '<th class="rb-sortable" data-sort="' . esc_attr( $key ) . '"><span class="rb-th-label">' . esc_html( $label ) . '</span><span class="rb-sort-ind" aria-hidden="true"></span></th>';
	}

	/**
	 * Entries table. $with_actions adds edit/delete (admins).
	 *
	 * @param array $entries      Entries.
	 * @param bool  $with_actions Show actions column.
	 */
	protected static function render_entries_table( $entries, $with_actions ) {
		echo '<table id="rb-list" class="wp-list-table widefat fixed striped rb-table"><thead><tr>';
		self::sortable_th( __( 'Name', 'riskybuyer' ), 'name' );
		self::sortable_th( __( 'Phone', 'riskybuyer' ), 'phone' );
		self::sortable_th( __( 'Reason', 'riskybuyer' ), 'reason' );
		self::sortable_th( __( 'Note', 'riskybuyer' ), 'note' );
		self::sortable_th( __( 'Source', 'riskybuyer' ), 'source' );
		self::sortable_th( __( 'Added by', 'riskybuyer' ), 'addedby' );
		self::sortable_th( __( 'Date', 'riskybuyer' ), 'date' );
		if ( $with_actions ) {
			echo '<th>' . esc_html__( 'Actions', 'riskybuyer' ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$cols = $with_actions ? 8 : 7;
		if ( empty( $entries ) ) {
			echo '<tr><td colspan="' . (int) $cols . '">' . esc_html__( 'No entries.', 'riskybuyer' ) . '</td></tr>';
		} else {
			foreach ( $entries as $e ) {
				self::render_row( $e, $with_actions );
			}
			echo '<tr class="rb-nomatch" style="display:none"><td colspan="' . (int) $cols . '">' . esc_html__( 'No matches for the current filter.', 'riskybuyer' ) . '</td></tr>';
		}

		echo '</tbody></table>';
	}

	protected static function render_row( $e, $with_actions ) {
		$color  = Riskybuyer_Blacklist::reason_color( $e['reason_code'] );
		$label  = Riskybuyer_Blacklist::reason_label( $e['reason_code'] );
		$date   = ! empty( $e['created_at'] ) ? mysql2date( 'd.m.Y H:i', $e['created_at'] ) : '';
		$dname  = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $e['name_raw'], 'UTF-8' ) : strtolower( (string) $e['name_raw'] );
		$dphone = preg_replace( '/\D+/', '', (string) $e['phone_raw'] );
		echo '<tr class="rb-row" data-name="' . esc_attr( $dname ) . '" data-phone="' . esc_attr( $dphone ) . '" data-reason="' . esc_attr( $e['reason_code'] ) . '" data-ts="' . esc_attr( (string) $e['created_at'] ) . '">';
		echo '<td>' . esc_html( $e['name_raw'] ) . '</td>';
		echo '<td>' . esc_html( $e['phone_raw'] ) . '</td>';
		echo '<td><span class="rb-pill" style="background:' . esc_attr( $color ) . '">' . esc_html( $label ) . '</span></td>';
		echo '<td>' . esc_html( (string) $e['note'] ) . '</td>';
		echo '<td>' . esc_html( $e['source_site'] ) . '</td>';
		echo '<td>' . esc_html( $e['created_by_name'] ) . '</td>';
		echo '<td>' . esc_html( $date ) . '</td>';
		if ( $with_actions ) {
			self::render_row_actions( $e['uuid'] );
		}
		echo '</tr>';
	}

	protected static function render_row_actions( $uuid ) {
		echo '<td>';
		$edit_url = add_query_arg(
			array(
				'page' => Riskybuyer_Admin_Page::SLUG,
				'tab'  => 'add',
				'edit' => rawurlencode( $uuid ),
			),
			admin_url( 'admin.php' )
		);
		$edit_label = __( 'Edit', 'riskybuyer' );
		$del_label  = __( 'Delete', 'riskybuyer' );
		echo '<a class="button button-small rb-icon" href="' . esc_url( $edit_url ) . '" title="' . esc_attr( $edit_label ) . '" aria-label="' . esc_attr( $edit_label ) . '"><span class="dashicons dashicons-edit" aria-hidden="true"></span></a> ';
		echo '<form method="post" action="' . esc_url( Riskybuyer_Admin_Page::url() ) . '" style="display:inline" onsubmit="return confirm(\'' . esc_js( __( 'Remove this entry?', 'riskybuyer' ) ) . '\');">';
		wp_nonce_field( 'riskybuyer_admin' );
		echo '<input type="hidden" name="riskybuyer_action" value="delete">';
		echo '<input type="hidden" name="uuid" value="' . esc_attr( $uuid ) . '">';
		echo '<button type="submit" class="button button-small button-link-delete rb-icon" title="' . esc_attr( $del_label ) . '" aria-label="' . esc_attr( $del_label ) . '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>';
		echo '</form>';
		echo '</td>';
	}
}
