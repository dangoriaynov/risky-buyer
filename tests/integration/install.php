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

it( 'installing again leaves the tables as they are', function () {
	global $wpdb, $EZSQL_ERROR;
	$tables = array( Riskybuyer_Local_Table_Provider::table(), Riskybuyer_Local_Table_Provider::cache_table() );
	$schema = function () use ( $wpdb, $tables ) {
		return array_map(
			function ( $table ) use ( $wpdb ) {
				return preg_replace( '/ AUTO_INCREMENT=\d+/', '', $wpdb->get_row( "SHOW CREATE TABLE {$table}", ARRAY_N )[1] );
			},
			$tables
		);
	};
	$before = $schema();
	contains( 'created_by_name', $before[0], 'own entries' );
	same( false, strpos( $before[1], 'created_by' ), 'who added a shared entry' );
	$errors = count( (array) $EZSQL_ERROR );
	Riskybuyer_Local_Table_Provider::install();
	same( array(), array_slice( (array) $EZSQL_ERROR, $errors ), 'database errors' );
	same( $before, $schema(), 'tables' );
} );
