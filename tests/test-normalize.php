<?php
/**
 * The pure normalization rules, without WordPress: php tests/test-normalize.php
 *
 * @package RiskyBuyer
 */

define( 'ABSPATH', __DIR__ );

function __( $text ) {
	return $text;
}
function apply_filters( $hook, $value ) {
	return $value;
}

require __DIR__ . '/../includes/class-riskybuyer-blacklist.php';

// function => [ input => expected ].
$rules = array(
	// One person writes a number in many ways: all of them are one key.
	'normalize_phone' => array(
		'0876362452'        => '876362452',
		'+359 876 362 452'  => '876362452',
		'(0876) 362-452'    => '876362452',
		'00359876362452'    => '876362452',
		'876362452'         => '876362452',
		'02 812 3456'       => '928123456', // a landline: 8 digits after the country code.
		'+359 2 812 3456'   => '928123456',
		'+359 (0)2 812 3456' => '928123456',
		'00359 02 8123456'  => '928123456',
		'359028123456'      => '928123456',
		'2 812 3456'        => '928123456',
		'928123456'         => '928123456', // the key itself.
		'1234567'           => '',
		'12345'             => '',
		''                  => '',
	),
	'canonical_phone' => array(
		'0876 362 452'      => '+359876362452',
		'00359876362452'    => '+359876362452',
		'+359 876-362-452'  => '+359876362452',
		'359876362452'      => '+359876362452',
		'876362452'         => '+359876362452',
		'+359 (0)2 812 3456' => '+35928123456',
		'+359 0876 362 452' => '+359876362452',
		'+40 712 345 678'   => '+40712345678',
		'0040712345678'     => '+40712345678',
		' - '               => '',
	),
	'phone_part'      => array(
		'0888 123-456'      => '888123456',
		'+359888123456'     => '888123456',
		'00359 (0) 888 123456' => '888123456',
		'359888123456'      => '888123456',
		'0888 12'           => '88812',
		'+35988812'         => '88812',
		'35988'             => '35988',
		'+40712345678'      => '40712345678',
		'Иван'              => '',
	),
	'normalize_name'  => array(
		'Наталия Артемиева' => 'наталия артемиева',
		'  ИВАН  ИВАНОВ! '  => 'иван иванов',
		'Tsvetan-Petrov'    => 'tsvetan petrov',
		'Ab'                => '',
		'   '               => '',
	),
	'valid_reason'    => array(
		'fake'              => 'fake',
		'whatever'          => 'other',
	),
);

$run    = 0;
$failed = 0;
foreach ( $rules as $function => $cases ) {
	foreach ( $cases as $input => $expected ) {
		++$run;
		$got = Riskybuyer_Blacklist::$function( (string) $input );
		if ( $got !== $expected ) {
			++$failed;
			echo "FAIL $function(\"$input\"): expected \"$expected\", got \"$got\"\n";
		}
	}
}
echo "unit: $run cases, $failed failed\n";
exit( $failed ? 1 : 0 );
