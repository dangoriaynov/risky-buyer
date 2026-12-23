<?php
/**
 * "Settings" tab: synchronization with the central server.
 *
 * @package RiskyBuyer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Riskybuyer_Settings_Tab {

	public static function render( $bl ) {
		if ( ! $bl->can_manage() ) {
			echo '<p><em>' . esc_html__( 'Only an administrator can change settings.', 'riskybuyer' ) . '</em></p>';
			return;
		}
		$s       = Riskybuyer_Settings::get();
		$state   = Riskybuyer_Settings::state();
		$last    = $state['last_sync'] ? date_i18n( 'd.m.Y H:i', (int) $state['last_sync'] ) : __( 'never', 'riskybuyer' );
		$enabled = ! empty( $s['sync_enabled'] );
		$has_key = '' !== $s['api_key'];

		$sync_label = __( 'Sync now', 'riskybuyer' );
		$push_label = __( 'Push my list to the server', 'riskybuyer' );
		$clear_lbl  = __( 'Clear key', 'riskybuyer' );
		$sent_text  = __( 'Data sent to the server: phone, name, reason, note, and your site domain.', 'riskybuyer' );

		echo '<div class="rb-settings">';
		echo '<h2>' . esc_html__( 'Synchronization with the central server', 'riskybuyer' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'When enabled, your checks are extended with phone numbers from the shared server (created by other sites). Your own entries always stay on your site. Disable to use the local list only.', 'riskybuyer' ) . '</p>';

		// Settings save automatically (no page reload, no Save button).
		$status_html = esc_html__( 'Last update from the shared list:', 'riskybuyer' ) . ' <strong id="rb-last-sync">' . esc_html( $last ) . '</strong><br>'
			. esc_html__( 'Phone numbers downloaded:', 'riskybuyer' ) . ' <strong id="rb-cached-count">' . (int) $state['cached'] . '</strong><br>'
			. esc_html__( 'New in last sync:', 'riskybuyer' ) . ' <strong id="rb-added-count">' . (int) $state['last_added'] . '</strong>';
		$status_aria = wp_strip_all_tags( str_replace( '<br>', ' · ', $status_html ) );

		echo '<p class="rb-enable-row"><label><input type="checkbox" id="rb-sync-enabled"' . checked( $enabled, true, false ) . '> <strong>' . esc_html__( 'Enable sync with the central server', 'riskybuyer' ) . '</strong></label>';
		echo '<span class="rb-info" tabindex="0" role="img" aria-label="' . esc_attr( $sent_text ) . '"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="rb-tip">' . esc_html( $sent_text ) . '</span></span>';
		echo '<span class="rb-info" tabindex="0" role="img" aria-label="' . esc_attr( $status_aria ) . '"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><span class="rb-tip">' . wp_kses( $status_html, array( 'strong' => array( 'id' => array() ), 'br' => array() ) ) . '</span></span>';
		echo ' <span id="rb-save-status" class="description"></span></p>';

		echo '<div id="rb-sync-fields"' . ( $enabled ? '' : ' style="display:none"' ) . '>';
		echo '<table class="form-table"><tbody>';

		// Server URL with inline action icons (sync = read, push = write/key only).
		echo '<tr><th><label for="rb-server-url">' . esc_html__( 'Server URL', 'riskybuyer' ) . '</label></th><td>';
		echo '<span class="rb-url-row">';
		echo '<input type="url" id="rb-server-url" class="regular-text" value="' . esc_attr( $s['server_url'] ) . '">';
		echo '<button type="button" id="rb-sync-now" class="button rb-iconbtn rb-iconbtn-sync" title="' . esc_attr( $sync_label ) . '" aria-label="' . esc_attr( $sync_label ) . '"><span class="dashicons dashicons-update" aria-hidden="true"></span></button>';
		echo '<button type="button" id="rb-push" class="button rb-iconbtn rb-iconbtn-push" title="' . esc_attr( $push_label ) . '" aria-label="' . esc_attr( $push_label ) . '" style="display:none"><span class="dashicons dashicons-upload" aria-hidden="true"></span></button>';
		echo '</span> <span id="rb-sync-msg" class="description"></span>';
		echo '</td></tr>';

		// API key — locked (grey, read-only) once a key is set; red ✕ clears it.
		echo '<tr><th><label for="rb-api-key">' . esc_html__( 'API key', 'riskybuyer' ) . '</label></th><td>';
		echo '<span class="rb-key-wrap"><input type="password" autocomplete="new-password" id="rb-api-key" class="regular-text' . ( $has_key ? ' rb-locked' : '' ) . '" value="' . esc_attr( $s['api_key'] ) . '"' . ( $has_key ? ' readonly' : '' ) . '>';
		echo '<button type="button" id="rb-key-clear" class="rb-key-clear" title="' . esc_attr( $clear_lbl ) . '" aria-label="' . esc_attr( $clear_lbl ) . '"' . ( $has_key ? '' : ' style="display:none"' ) . '>✕</button></span> ';
		echo '<span id="rb-key-status" class="description"></span>';
		echo '<p class="description">' . esc_html__( 'Required to read the shared list. Sending your entries to the server needs a key with write access.', 'riskybuyer' ) . '</p></td></tr>';
		echo '</tbody></table>';

		if ( ! empty( $state['last_error'] ) ) {
			echo '<p style="color:#b32d2e">' . esc_html__( 'Last error:', 'riskybuyer' ) . ' ' . esc_html( $state['last_error'] ) . '</p>';
		}
		echo '</div></div>';
	}
}
