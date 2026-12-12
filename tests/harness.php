<?php
/** Bezzależnościowy mini-framework testowy (bez PHPUnit/composera, żeby CI było proste). */

class AssertionFailed extends Exception {}

$GLOBALS['__tests'] = [];

function test( $name, callable $fn ) {
	$GLOBALS['__tests'][] = [ $name, $fn ];
}

function fail( $msg ) {
	throw new AssertionFailed( $msg );
}

function assert_same( $expected, $actual, $msg = '' ) {
	if ( $expected !== $actual ) {
		fail( ( $msg ? $msg . ': ' : '' ) . 'oczekiwano ' . var_export( $expected, true ) . ', jest ' . var_export( $actual, true ) );
	}
}

function assert_true( $v, $msg = '' ) {
	assert_same( true, (bool) $v, $msg ?: 'oczekiwano prawdy' );
}

function assert_false( $v, $msg = '' ) {
	assert_same( false, (bool) $v, $msg ?: 'oczekiwano fałszu' );
}

function assert_contains( $needle, $haystack, $msg = '' ) {
	if ( false === strpos( (string) $haystack, (string) $needle ) ) {
		fail( ( $msg ? $msg . ': ' : '' ) . 'brak ' . var_export( $needle, true ) . ' w ' . var_export( mb_substr( (string) $haystack, 0, 300 ), true ) );
	}
}

function assert_not_contains( $needle, $haystack, $msg = '' ) {
	if ( false !== strpos( (string) $haystack, (string) $needle ) ) {
		fail( ( $msg ? $msg . ': ' : '' ) . 'nie powinno być ' . var_export( $needle, true ) );
	}
}

function assert_file( $path, $msg = '' ) {
	assert_true( is_file( $path ), $msg ?: 'brak pliku ' . $path );
}

function assert_no_file( $path, $msg = '' ) {
	assert_false( is_file( $path ), $msg ?: 'plik nie powinien istnieć: ' . $path );
}

/** Wykonuje wywołanie i zwraca rzucony wyjątek danej klasy (albo kończy test niepowodzeniem). */
function expect_throw( $class, callable $fn ) {
	try {
		$fn();
	} catch ( Throwable $e ) {
		if ( $e instanceof $class ) {
			return $e;
		}
		fail( 'oczekiwano ' . $class . ', rzucono ' . get_class( $e ) . ': ' . $e->getMessage() );
	}
	fail( 'oczekiwano wyjątku ' . $class );
}

/** Wywołuje handler AJAX i zwraca jego odpowiedź JSON (WPJsonResponse). */
function json_call( callable $fn ) {
	return expect_throw( 'WPJsonResponse', $fn );
}

function run_tests( array $only = [] ) {
	$pass = 0;
	$failures = [];
	foreach ( $GLOBALS['__tests'] as $t ) {
		list( $name, $fn ) = $t;
		if ( $only && ! array_filter( $only, function ( $f ) use ( $name ) {
			return false !== stripos( $name, $f );
		} ) ) {
			continue;
		}
		wp_reset();
		try {
			$fn();
			$pass++;
			echo '.';
		} catch ( Throwable $e ) {
			$failures[] = [ $name, $e ];
			echo 'F';
		}
	}
	echo "\n\n";
	foreach ( $failures as $f ) {
		echo 'NIEPOWODZENIE: ' . $f[0] . "\n  " . get_class( $f[1] ) . ': ' . $f[1]->getMessage() . "\n  (" . basename( $f[1]->getFile() ) . ':' . $f[1]->getLine() . ")\n\n";
	}
	echo sprintf( "%d przeszło, %d nie przeszło\n", $pass, count( $failures ) );
	return $failures ? 1 : 0;
}
