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

it( 'an upgrade erases people removed before, and only them', function () {
	global $wpdb;
	$gone = flag( '0888123456', 'Иван Петров' );
	$kept = flag( '0899000000', 'Мария Колева' );
	$wpdb->update( Riskybuyer_Local_Table_Provider::table(), array( 'status' => 'removed' ), array( 'uuid' => $gone['uuid'] ) );
	update_option( 'riskybuyer_db_version', '2' );
	Riskybuyer_Local_Table_Provider::maybe_install();
	$rows = array_column( Riskybuyer_Blacklist::instance()->all( array( 'status' => 'all' ) ), null, 'uuid' );
	same( array( '', '', '', '' ), array( $rows[ $gone['uuid'] ]['phone_raw'], $rows[ $gone['uuid'] ]['phone_norm'], $rows[ $gone['uuid'] ]['name_raw'], $rows[ $gone['uuid'] ]['name_norm'] ), 'removed' );
	same( array( '+359899000000', 'Мария Колева' ), array( $rows[ $kept['uuid'] ]['phone_raw'], $rows[ $kept['uuid'] ]['name_raw'] ), 'active' );
} );
