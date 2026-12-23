<?php
// Activation touches only the plugin's own tables.

it( "another plugin's table with a similar name survives activation", function () {
	global $wpdb;
	$other = $wpdb->prefix . 'pc_blacklist';
	$wpdb->query( "CREATE TABLE {$other} (id INT) ENGINE=InnoDB" );
	update_option( 'pc_db_version', '7' );
	Riskybuyer_Local_Table_Provider::install();
	$left = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $other ) );
	$wpdb->query( "DROP TABLE IF EXISTS {$other}" );
	$version = get_option( 'pc_db_version' );
	delete_option( 'pc_db_version' );
	same( array( $other, '7' ), array( $left, $version ), 'table, option' );
} );
