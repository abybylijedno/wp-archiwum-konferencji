<?php

test( 'storage: tryb domyślnie chroniony, opcja 0 otwiera archiwum', function () {
	assert_same( 'protected', AK_Storage::mode() );
	update_option( AK_Access::PROTECT_OPTION, 0 );
	assert_same( 'public', AK_Storage::mode() );
	update_option( AK_Access::PROTECT_OPTION, 1 );
	assert_same( 'protected', AK_Storage::mode() );
} );

test( 'storage: zone_for mapuje tryb na katalog', function () {
	assert_same( 'prywatne', AK_Storage::zone_for( 'protected' ) );
	assert_same( 'publiczne', AK_Storage::zone_for( 'public' ) );
} );

test( 'storage: new_name robi slug bez polskich znaków i dodaje losowy sufiks', function () {
	assert_true( 1 === preg_match( '/^zrodlo-zycia-[a-z0-9]{8}\.m4a$/', AK_Storage::new_name( 'Źródło życia', 'm4a' ) ) );
	assert_true( 1 === preg_match( '/^nagranie-[a-z0-9]{8}\.mp3$/', AK_Storage::new_name( '', 'mp3' ) ) );
	assert_true( AK_Storage::new_name( 'a', 'm4a' ) !== AK_Storage::new_name( 'a', 'm4a' ), 'nazwy muszą być unikalne' );
	$long = AK_Storage::new_name( str_repeat( 'abc ', 100 ), 'm4a' );
	assert_true( strlen( $long ) < 80, 'slug jest skracany' );
} );

test( 'storage: ensure_dirs blokuje prywatne i tmp, nie blokuje publicznych', function () {
	AK_Storage::ensure_dirs();
	assert_file( AK_Storage::dir( 'prywatne' ) . '/.htaccess' );
	assert_file( AK_Storage::dir( 'tmp' ) . '/.htaccess' );
	assert_no_file( AK_Storage::dir( 'publiczne' ) . '/.htaccess' );
	assert_file( AK_Storage::dir( 'publiczne' ) . '/index.php' );
} );

test( 'storage: files() sortuje po numerze części, a brak meta daje pustą listę', function () {
	assert_same( [], AK_Storage::files( 999 ) );
	$id = wp_insert_post( [ 'post_type' => AK_Post_Types::CPT ] );
	update_post_meta( $id, '_ak_files', [
		[ 'file' => 'b.m4a', 'part' => 2, 'size' => 1, 'ext' => 'm4a' ],
		[ 'file' => 'a.m4a', 'part' => 1, 'size' => 1, 'ext' => 'm4a' ],
	] );
	assert_same( [ 'a.m4a', 'b.m4a' ], array_column( AK_Storage::files( $id ), 'file' ) );
} );

test( 'storage: url() prowadzi przez stream w trybie chronionym, bezpośrednio w publicznym', function () {
	$entry = [ 'file' => 'moj plik.m4a', 'part' => 2, 'size' => 1, 'ext' => 'm4a' ];
	$url   = AK_Storage::url( 7, $entry );
	assert_contains( 'ak_stream=7', $url );
	assert_contains( 'part=2', $url );
	assert_not_contains( 'dl=1', $url );
	assert_contains( 'dl=1', AK_Storage::url( 7, $entry, true ) );

	update_option( AK_Access::PROTECT_OPTION, 0 );
	assert_same( 'http://example.test/wp-content/uploads/archiwum/publiczne/moj%20plik.m4a', AK_Storage::url( 7, $entry ) );
} );

test( 'storage: doc_url działa tak samo dla materiałów', function () {
	$d = [ 'file' => 'slajdy-abc.pdf', 'name' => 'Slajdy.pdf', 'size' => 1, 'ext' => 'pdf' ];
	assert_contains( 'doc=slajdy-abc.pdf', AK_Storage::doc_url( 5, $d ) );
	assert_contains( 'ak_stream=5', AK_Storage::doc_url( 5, $d ) );
	update_option( AK_Access::PROTECT_OPTION, 0 );
	assert_same( 'http://example.test/wp-content/uploads/archiwum/publiczne/slajdy-abc.pdf', AK_Storage::doc_url( 5, $d ) );
} );

test( 'storage: delete usuwa plik z obu katalogów i ignoruje brak pliku', function () {
	AK_Storage::ensure_dirs();
	file_put_contents( AK_Storage::path( 'publiczne', 'x.m4a' ), 'a' );
	file_put_contents( AK_Storage::path( 'prywatne', 'y.m4a' ), 'b' );
	AK_Storage::delete( 'x.m4a' );
	AK_Storage::delete( 'y.m4a' );
	AK_Storage::delete( 'nie-ma.m4a' );
	assert_no_file( AK_Storage::path( 'publiczne', 'x.m4a' ) );
	assert_no_file( AK_Storage::path( 'prywatne', 'y.m4a' ) );
} );

test( 'storage: path() odcina próbę wyjścia z katalogu', function () {
	assert_same( AK_Storage::dir( 'tmp' ) . '/passwd', AK_Storage::path( 'tmp', '../../etc/passwd' ) );
} );

test( 'storage: reconcile przenosi nagrania i materiały do katalogu zgodnego z trybem', function () {
	$id    = make_recording( [ 'zone' => 'publiczne', 'parts' => 2, 'docs' => [ 'Slajdy.pdf' ] ] );
	$files = AK_Storage::files( $id );
	$doc   = AK_Storage::docs( $id )[0];

	assert_same( 0, AK_Storage::reconcile() );
	foreach ( $files as $f ) {
		assert_file( AK_Storage::path( 'prywatne', $f['file'] ) );
		assert_no_file( AK_Storage::path( 'publiczne', $f['file'] ) );
	}
	assert_file( AK_Storage::path( 'prywatne', $doc['file'] ) );

	update_option( AK_Access::PROTECT_OPTION, 0 );
	assert_same( 0, AK_Storage::reconcile() );
	assert_file( AK_Storage::path( 'publiczne', $files[0]['file'] ) );
	assert_file( AK_Storage::path( 'publiczne', $doc['file'] ) );
} );

test( 'storage: reconcile jest idempotentny i nie liczy brakujących plików jako błędów', function () {
	$id = make_recording( [ 'zone' => 'prywatne' ] );
	AK_Storage::delete( AK_Storage::files( $id )[0]['file'] );
	assert_same( 0, AK_Storage::reconcile() );
	assert_same( 0, AK_Storage::reconcile() );
} );

test( 'storage: reconcile uwzględnia wpisy w każdym statusie (np. szkic)', function () {
	$id = make_recording( [ 'zone' => 'publiczne', 'status' => 'draft' ] );
	AK_Storage::reconcile();
	assert_file( AK_Storage::path( 'prywatne', AK_Storage::files( $id )[0]['file'] ) );
} );

test( 'storage: private_dir_exposed rozpoznaje serwer, który respektuje .htaccess', function () {
	assert_same( false, AK_Storage::private_dir_exposed() );
	assert_no_file( AK_Storage::dir( 'prywatne' ) . '/probe.txt', 'plik próbny jest sprzątany' );
} );

test( 'storage: private_dir_exposed wykrywa serwer ignorujący .htaccess (np. nginx)', function () {
	global $__wp;
	$__wp['ignore_htaccess'] = true;
	assert_same( true, AK_Storage::private_dir_exposed() );
} );

test( 'storage: usunięcie wpisu kasuje jego pliki i materiały', function () {
	$id    = make_recording( [ 'parts' => 2, 'docs' => [ 'a.pdf' ] ] );
	$names = array_merge( array_column( AK_Storage::files( $id ), 'file' ), array_column( AK_Storage::docs( $id ), 'file' ) );
	AK_Storage::delete_all_for_post( $id );
	foreach ( $names as $n ) {
		assert_no_file( AK_Storage::path( 'prywatne', $n ) );
	}
} );

test( 'storage: delete_all_for_post nie rusza innych typów wpisów', function () {
	$id = wp_insert_post( [ 'post_type' => 'page' ] );
	AK_Storage::ensure_dirs();
	file_put_contents( AK_Storage::path( 'prywatne', 'zostaje.m4a' ), 'x' );
	update_post_meta( $id, '_ak_files', [ [ 'file' => 'zostaje.m4a', 'part' => 1, 'size' => 1, 'ext' => 'm4a' ] ] );
	AK_Storage::delete_all_for_post( $id );
	assert_file( AK_Storage::path( 'prywatne', 'zostaje.m4a' ) );
} );
