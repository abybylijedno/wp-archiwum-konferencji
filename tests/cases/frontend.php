<?php

function archive_html() {
	return AK_Frontend::shortcode( [] );
}

test( 'frontend: bez dostępu widać tylko formularz hasła, nie tytuły ani prelegentów', function () {
	make_recording( [ 'title' => 'Tajny tytuł', 'speaker' => 'Tajny Prelegent', 'event' => 'Tajne wydarzenie' ] );
	$html = archive_html();
	assert_contains( 'ak-unlock', $html );
	assert_contains( 'type="password"', $html );
	foreach ( [ 'Tajny tytuł', 'Tajny Prelegent', 'Tajne wydarzenie', 'ak_stream', '<audio' ] as $secret ) {
		assert_not_contains( $secret, $html, 'wyciek: ' . $secret );
	}
} );

test( 'frontend: formularz hasła pokazuje błąd po złym haśle', function () {
	$_GET['ak_err'] = '1';
	assert_contains( 'Nieprawidłowe hasło', archive_html() );
} );

test( 'frontend: pusty, chroniony archiwum nie zdradza, że jest puste', function () {
	assert_contains( 'ak-unlock', archive_html() );
} );

test( 'frontend: z dostępem widać nagrania pogrupowane po wydarzeniach', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording( [ 'title' => 'Pierwsza', 'event' => 'Rekolekcje zimowe', 'date' => '2025-02-10' ] );
	make_recording( [ 'title' => 'Druga', 'event' => 'Dni skupienia', 'date' => '2025-07-31' ] );
	$html = archive_html();
	assert_contains( 'Rekolekcje zimowe', $html );
	assert_contains( 'Dni skupienia', $html );
	assert_contains( 'Pierwsza', $html );
	assert_contains( 'Druga', $html );
	assert_true( strpos( $html, 'Dni skupienia' ) < strpos( $html, 'Rekolekcje zimowe' ), 'najnowsze wydarzenie na górze' );
	assert_not_contains( 'ak-unlock', $html );
} );

test( 'frontend: nagranie wieloczęściowe ma oznaczenia "Część i/n", jednoczęściowe nie', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording( [ 'title' => 'Podzielone', 'parts' => 2 ] );
	make_recording( [ 'title' => 'Pojedyncze', 'parts' => 1, 'event' => 'Inne wydarzenie' ] );
	$html = archive_html();
	assert_contains( 'Część 1/2', $html );
	assert_contains( 'Część 2/2', $html );
	assert_not_contains( 'Część 1/1', $html );
	assert_same( 3, substr_count( $html, '<audio' ) );
} );

test( 'frontend: w trybie chronionym odtwarzacz idzie przez stream, w publicznym bezpośrednio', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording();
	assert_contains( 'ak_stream=', archive_html() );

	update_option( AK_Access::PROTECT_OPTION, 0 );
	$html = archive_html();
	assert_not_contains( 'ak_stream=', $html );
	assert_contains( '/archiwum/publiczne/', $html );
	assert_not_contains( 'ak-unlock', $html, 'tryb publiczny nie pokazuje hasła' );
} );

test( 'frontend: archiwum publiczne dostępne bez hasła i bez uprawnień', function () {
	update_option( AK_Access::PROTECT_OPTION, 0 );
	make_recording( [ 'title' => 'Dla wszystkich' ] );
	assert_contains( 'Dla wszystkich', archive_html() );
} );

test( 'frontend: pod nagraniem są materiały z linkami', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording( [ 'docs' => [ 'Slajdy.pdf', 'Notatki.pdf' ] ] );
	$html = archive_html();
	assert_contains( 'Materiały:', $html );
	assert_contains( 'Slajdy.pdf', $html );
	assert_contains( 'Notatki.pdf', $html );
	assert_contains( 'doc=', $html );
} );

test( 'frontend: nagrania bez materiałów nie mają sekcji "Materiały"', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording();
	assert_not_contains( 'Materiały:', archive_html() );
} );

test( 'frontend: pomija wpisy nieopublikowane', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording( [ 'title' => 'Szkic roboczy', 'status' => 'draft' ] );
	make_recording( [ 'title' => 'Opublikowane', 'event' => 'Inne' ] );
	$html = archive_html();
	assert_not_contains( 'Szkic roboczy', $html );
	assert_contains( 'Opublikowane', $html );
} );

test( 'frontend: tytuł i prelegent są escapowane (XSS)', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording( [ 'title' => '<img src=x onerror=alert(1)>', 'speaker' => '"><script>x</script>' ] );
	$html = archive_html();
	assert_not_contains( '<img src=x', $html );
	assert_not_contains( '<script>x', $html );
	assert_contains( '&lt;img src=x', $html );
} );

test( 'frontend: pusty archiwum z dostępem pokazuje komunikat', function () {
	wp_grant( [ 'ak_upload' ] );
	assert_contains( 'puste', archive_html() );
} );

test( 'frontend: odmiana liczebnika "nagranie/nagrania/nagrań"', function () {
	$cases = [
		1 => '1 nagranie', 2 => '2 nagrania', 4 => '4 nagrania', 5 => '5 nagrań', 11 => '11 nagrań',
		12 => '12 nagrań', 14 => '14 nagrań', 21 => '21 nagrań', 22 => '22 nagrania', 25 => '25 nagrań', 112 => '112 nagrań',
	];
	foreach ( $cases as $n => $expected ) {
		assert_same( $expected, call_private( 'AK_Frontend', 'count_label', $n ), (string) $n );
	}
} );

test( 'frontend: filtr wydarzenia zawęża listę', function () {
	wp_grant( [ 'ak_upload' ] );
	make_recording( [ 'title' => 'Tu', 'event' => 'Rekolekcje' ] );
	make_recording( [ 'title' => 'Tam', 'event' => 'Dni skupienia' ] );
	$html = AK_Frontend::shortcode( [ 'wydarzenie' => 'rekolekcje' ] );
	assert_contains( 'Tu', $html );
	assert_not_contains( 'Tam', $html );
} );
