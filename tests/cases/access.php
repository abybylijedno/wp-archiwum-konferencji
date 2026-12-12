<?php

function access_token( $password ) {
	return hash_hmac( 'sha256', $password, wp_salt( 'auth' ) );
}

test( 'access: zespół z ak_upload ma dostęp bez hasła i ciasteczka', function () {
	wp_grant( [ 'ak_upload' ] );
	assert_true( AK_Access::has_access() );
} );

test( 'access: bez hasła w ustawieniach nikt z zewnątrz nie wchodzi, nawet z ciasteczkiem', function () {
	$_COOKIE[ AK_Access::COOKIE ] = access_token( '' );
	assert_false( AK_Access::has_access() );
	$_COOKIE[ AK_Access::COOKIE ] = '';
	assert_false( AK_Access::has_access() );
} );

test( 'access: poprawne ciasteczko wpuszcza, złe i brak nie', function () {
	update_option( AK_Access::OPTION, 'sekret' );
	assert_false( AK_Access::has_access(), 'brak ciasteczka' );
	$_COOKIE[ AK_Access::COOKIE ] = 'cokolwiek';
	assert_false( AK_Access::has_access(), 'złe ciasteczko' );
	$_COOKIE[ AK_Access::COOKIE ] = access_token( 'sekret' );
	assert_true( AK_Access::has_access(), 'dobre ciasteczko' );
} );

test( 'access: zmiana hasła unieważnia wcześniej wydane ciasteczka', function () {
	update_option( AK_Access::OPTION, 'stare' );
	$_COOKIE[ AK_Access::COOKIE ] = access_token( 'stare' );
	assert_true( AK_Access::has_access() );
	update_option( AK_Access::OPTION, 'nowe' );
	assert_false( AK_Access::has_access() );
} );

test( 'access: złe hasło przekierowuje z błędem i nie wydaje dostępu', function () {
	update_option( AK_Access::OPTION, 'sekret' );
	$_POST = [ 'ak_password' => 'zle', 'ak_redirect' => 'http://example.test/archiwum/' ];
	$r = expect_throw( 'WPRedirect', [ 'AK_Access', 'unlock' ] );
	assert_contains( 'ak_err=1', $r->url );
	assert_contains( 'http://example.test/archiwum/', $r->url );
	assert_contains( '#archiwum-konferencji', $r->url );
} );

test( 'access: złe hasło odrzuca też puste hasło przy niepustym ustawieniu', function () {
	update_option( AK_Access::OPTION, 'sekret' );
	$_POST = [ 'ak_password' => '', 'ak_redirect' => 'http://example.test/' ];
	assert_contains( 'ak_err=1', expect_throw( 'WPRedirect', [ 'AK_Access', 'unlock' ] )->url );
} );

test( 'access: przekierowanie na obcą domenę jest zastępowane stroną główną (open redirect)', function () {
	update_option( AK_Access::OPTION, 'sekret' );
	$_POST = [ 'ak_password' => 'zle', 'ak_redirect' => 'https://evil.example/phish' ];
	$r = expect_throw( 'WPRedirect', [ 'AK_Access', 'unlock' ] );
	assert_not_contains( 'evil.example', $r->url );
	assert_contains( 'http://example.test/', $r->url );
} );

test( 'access: pusty tryb hasła nie pozwala wejść na pusty input', function () {
	// hasło niepuste w ustawieniach = '' w formularzu nie może pasować; hasło puste = nikt nie wchodzi
	$_POST = [ 'ak_password' => '', 'ak_redirect' => 'http://example.test/' ];
	assert_contains( 'ak_err=1', expect_throw( 'WPRedirect', [ 'AK_Access', 'unlock' ] )->url );
} );

test( 'access: włączenie ochrony przenosi pliki do katalogu prywatnego', function () {
	AK_Access::init();
	$id = make_recording( [ 'zone' => 'publiczne', 'docs' => [ 'a.pdf' ] ] );
	update_option( AK_Access::PROTECT_OPTION, 0 );   // pierwsze ustawienie opcji
	update_option( AK_Access::PROTECT_OPTION, 1 );   // zmiana wartości
	$f = AK_Storage::files( $id )[0]['file'];
	$d = AK_Storage::docs( $id )[0]['file'];
	assert_file( AK_Storage::path( 'prywatne', $f ) );
	assert_file( AK_Storage::path( 'prywatne', $d ) );
	assert_no_file( AK_Storage::path( 'publiczne', $f ) );
} );

test( 'access: wyłączenie ochrony przenosi pliki do katalogu publicznego', function () {
	AK_Access::init();
	$id = make_recording( [ 'zone' => 'prywatne' ] );
	update_option( AK_Access::PROTECT_OPTION, 1 );
	update_option( AK_Access::PROTECT_OPTION, 0 );
	assert_file( AK_Storage::path( 'publiczne', AK_Storage::files( $id )[0]['file'] ) );
} );

test( 'access: migracja po aktualizacji układa pliki raz i ustawia znacznik wersji', function () {
	$id = make_recording( [ 'zone' => 'publiczne' ] ); // stary układ, a domyślny tryb to "chronione"
	$f  = AK_Storage::files( $id )[0]['file'];

	AK_Access::maybe_migrate();
	assert_file( AK_Storage::path( 'prywatne', $f ) );
	assert_same( AK_Access::ZONE_VERSION, get_option( 'ak_zone_version' ) );

	// Drugie wywołanie nic nie robi: plik podrzucony z powrotem do publicznych zostaje.
	rename( AK_Storage::path( 'prywatne', $f ), AK_Storage::path( 'publiczne', $f ) );
	AK_Access::maybe_migrate();
	assert_file( AK_Storage::path( 'publiczne', $f ) );
} );
