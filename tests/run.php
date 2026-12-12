<?php
/**
 * Uruchamianie: php tests/run.php [fragment nazwy testu ...]
 * Kod wyjścia 0 = wszystko przeszło.
 */

require __DIR__ . '/bootstrap.php';

foreach ( glob( __DIR__ . '/cases/*.php' ) as $case ) {
	require $case;
}

exit( run_tests( array_slice( $argv, 1 ) ) );
