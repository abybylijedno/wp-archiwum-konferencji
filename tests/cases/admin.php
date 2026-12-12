<?php

function save_meta_for( $id, array $post ) {
	wp_grant( [ 'edit_post' ] );
	$_POST = $post + [ 'ak_meta_nonce' => 'x', 'ak_date' => '2025-02-10', 'ak_speaker' => 'Jan' ];
	AK_Admin::save_meta( $id, get_post( $id ) );
}

test( 'admin: zapis aktualizuje datę i prelegenta', function () {
	$id = make_recording();
	save_meta_for( $id, [ 'ak_date' => '2026-03-04', 'ak_speaker' => 'Anna Nowak' ] );
	assert_same( '2026-03-04', get_post_meta( $id, '_ak_date', true ) );
	assert_same( 'Anna Nowak', get_post_meta( $id, '_ak_speaker', true ) );
} );

test( 'admin: niepoprawna data nie nadpisuje istniejącej', function () {
	$id = make_recording( [ 'date' => '2025-02-10' ] );
	save_meta_for( $id, [ 'ak_date' => '2025-99-99' ] );
	assert_same( '2025-02-10', get_post_meta( $id, '_ak_date', true ) );
	save_meta_for( $id, [ 'ak_date' => '' ] );
	assert_same( '2025-02-10', get_post_meta( $id, '_ak_date', true ) );
} );

test( 'admin: usunięcie części kasuje plik i renumeruje pozostałe od 1', function () {
	$id    = make_recording( [ 'parts' => 3 ] );
	$files = AK_Storage::files( $id );
	save_meta_for( $id, [ 'ak_files' => [
		$files[0]['file'] => [ 'part' => '1', 'delete' => '1' ],
		$files[1]['file'] => [ 'part' => '2' ],
		$files[2]['file'] => [ 'part' => '3' ],
	] ] );
	$left = AK_Storage::files( $id );
	assert_same( [ $files[1]['file'], $files[2]['file'] ], array_column( $left, 'file' ) );
	assert_same( [ 1, 2 ], array_column( $left, 'part' ) );
	assert_no_file( AK_Storage::path( 'prywatne', $files[0]['file'] ) );
	assert_file( AK_Storage::path( 'prywatne', $files[1]['file'] ) );
} );

test( 'admin: zmiana numerów zmienia kolejność części', function () {
	$id    = make_recording( [ 'parts' => 2 ] );
	$files = AK_Storage::files( $id );
	save_meta_for( $id, [ 'ak_files' => [
		$files[0]['file'] => [ 'part' => '2' ],
		$files[1]['file'] => [ 'part' => '1' ],
	] ] );
	assert_same( [ $files[1]['file'], $files[0]['file'] ], array_column( AK_Storage::files( $id ), 'file' ) );
} );

test( 'admin: zapis bez pól plików nie gubi części', function () {
	$id = make_recording( [ 'parts' => 2 ] );
	save_meta_for( $id, [] );
	assert_same( 2, count( AK_Storage::files( $id ) ) );
} );

test( 'admin: usunięcie materiału kasuje plik, pozostałe zostają', function () {
	$id   = make_recording( [ 'docs' => [ 'a.pdf', 'b.pdf' ] ] );
	$docs = AK_Storage::docs( $id );
	save_meta_for( $id, [ 'ak_docs' => [ $docs[0]['file'] => [ 'delete' => '1' ] ] ] );
	assert_same( [ $docs[1]['file'] ], array_column( AK_Storage::docs( $id ), 'file' ) );
	assert_no_file( AK_Storage::path( 'prywatne', $docs[0]['file'] ) );
	assert_file( AK_Storage::path( 'prywatne', $docs[1]['file'] ) );
} );

test( 'admin: zapis bez nonce lub bez uprawnień nic nie zmienia', function () {
	global $__wp;
	$id = make_recording( [ 'speaker' => 'Oryginał' ] );

	$__wp['bad_nonce'] = true;
	save_meta_for( $id, [ 'ak_speaker' => 'Podmiana' ] );
	assert_same( 'Oryginał', get_post_meta( $id, '_ak_speaker', true ) );

	$__wp['bad_nonce'] = false;
	$_POST = [ 'ak_meta_nonce' => 'x', 'ak_speaker' => 'Podmiana', 'ak_date' => '2025-02-10' ];
	wp_grant( [] );
	AK_Admin::save_meta( $id, get_post( $id ) );
	assert_same( 'Oryginał', get_post_meta( $id, '_ak_speaker', true ) );

	unset( $_POST['ak_meta_nonce'] );
	wp_grant( [ 'edit_post' ] );
	AK_Admin::save_meta( $id, get_post( $id ) );
	assert_same( 'Oryginał', get_post_meta( $id, '_ak_speaker', true ) );
} );

test( 'admin: nazwa pliku w polu formularza nie pozwala usunąć cudzego pliku', function () {
	$id    = make_recording();
	$other = make_recording( [ 'title' => 'Cudze' ] );
	$foreign = AK_Storage::files( $other )[0]['file'];
	save_meta_for( $id, [ 'ak_files' => [ $foreign => [ 'delete' => '1' ] ] ] );
	assert_file( AK_Storage::path( 'prywatne', $foreign ) );
} );

test( 'admin: kolumny listy mają prelegenta, datę i części, bez daty publikacji', function () {
	$cols = AK_Admin::columns( [ 'cb' => '', 'title' => 'Tytuł', 'date' => 'Data' ] );
	assert_true( isset( $cols['ak_speaker'], $cols['ak_date'], $cols['ak_parts'] ) );
	assert_false( isset( $cols['date'] ) );
} );

test( 'admin: kolumna "Części" liczy pliki', function () {
	$id = make_recording( [ 'parts' => 3 ] );
	ob_start();
	AK_Admin::column_content( 'ak_parts', $id );
	assert_same( '3', ob_get_clean() );
} );
