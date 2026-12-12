<?php

test( 'wersja: nagłówek wtyczki i stała AK_VERSION są zgodne i zgodne z semverem', function () {
	$src = file_get_contents( dirname( __DIR__, 2 ) . '/archiwum-konferencji.php' );
	assert_true( 1 === preg_match( '/^\s*\*\s*Version:\s*(\S+)\s*$/m', $src, $m ), 'brak nagłówka Version' );
	assert_same( AK_VERSION, $m[1], 'nagłówek vs AK_VERSION' );
	assert_true(
		1 === preg_match( '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', AK_VERSION ),
		'AK_VERSION nie jest semverem: ' . AK_VERSION
	);
} );

test( 'wersja: wersja zasobu zawiera wersję wtyczki i zmienia się razem z plikiem', function () {
	$v = ak_asset_ver( 'assets/upload.js' );
	assert_true( 0 === strpos( $v, AK_VERSION . '.' ), $v );
	assert_same( AK_VERSION, ak_asset_ver( 'assets/nie-istnieje.js' ), 'brak pliku = sama wersja' );
} );

test( 'wersja: każdy plik PHP wtyczki zaczyna się od zabezpieczenia ABSPATH', function () {
	foreach ( glob( dirname( __DIR__, 2 ) . '/includes/*.php' ) as $f ) {
		assert_contains( "defined( 'ABSPATH' ) || exit;", file_get_contents( $f ), basename( $f ) );
	}
} );
