<?php
/**
 * Casos de cálculo de las ofertas, en el servidor, sin WordPress: php ofertas-casos.php class-offers-calc.php ofertas-casos.json
 */
define( 'ABSPATH', __DIR__ );
require $argv[1];
$data = json_decode( file_get_contents( $argv[2] ) );
$bad  = 0;
foreach ( $data->casos as $case ) {
	$offers = array_map( static fn( $offer ) => (array) $offer + array( 'from' => 0, 'to' => 0 ), $case->ofertas );
	$lines  = array_map( static fn( $line ) => (object) ( (array) $line + array( 'special' => (string) $line->uf ) ), $case->lineas );
	$found  = VFWoo_Webkul_POS_Bridge\Offers_Calc::run( $offers, $lines, $data->ahora );
	$off    = array();
	$gross  = 0;
	$sums   = true;
	foreach ( $lines as $index => $line ) {
		$gross += VFWoo_Webkul_POS_Bridge\Offers_Calc::cents( $line->uf * $line->quantity );
		$off[]  = $found[ $index ]['discount'] ?? 0;
		$sums   = $sums && array_sum( array_column( $found[ $index ]['items'] ?? array(), 'discount' ) ) === end( $off );
	}
	$ok   = $off === $case->lineas_descuento && $gross - array_sum( $off ) === $case->total && $sums;
	$bad += $ok ? 0 : 1;
	echo $ok ? 'OK    ' : 'FALLA ', $case->nombre, $ok ? '' : ' ' . json_encode( array( $off, $gross ) ), "\n";
}
echo count( $data->casos ) - $bad, ' de ', count( $data->casos ), "\n";
exit( $bad ? 1 : 0 );
