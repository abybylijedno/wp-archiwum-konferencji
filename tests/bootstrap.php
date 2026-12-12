<?php
/** Ładuje atrapy WP, harness i wtyczkę oraz definiuje pomocniki do budowania danych testowych. */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
// Ostrzeżenia i notki PHP traktujemy jak błędy, żeby nie umykały w testach.
set_error_handler( function ( $no, $str, $file, $line ) {
	if ( ! ( error_reporting() & $no ) ) {
		return false; // wyciszone operatorem @ w kodzie wtyczki
	}
	throw new ErrorException( $str, 0, $no, $file, $line );
} );

require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/harness.php';
wp_reset();
require dirname( __DIR__ ) . '/archiwum-konferencji.php';

const MP3_BYTES = "ID3\x04\x00\x00\x00\x00\x00\x00audio-mp3-data";
const M4A_BYTES = "\x00\x00\x00\x18ftypM4A \x00\x00\x00\x00audio-m4a-data";
const PDF_BYTES = "%PDF-1.4\n% test pdf\n";

/** Wrzuca zawartość do katalogu tymczasowego jak ak_chunk; zwraca upload_id. */
function put_tmp( $contents ) {
	AK_Storage::ensure_dirs();
	$id = bin2hex( random_bytes( 8 ) );
	file_put_contents( AK_Storage::dir( 'tmp' ) . '/' . $id . '.part', $contents );
	return $id;
}

/** Tworzy nagranie z fizycznymi plikami w podanym katalogu (publiczne|prywatne). Zwraca ID wpisu. */
function make_recording( array $o = [] ) {
	$o += [
		'title'   => 'Konferencja testowa',
		'event'   => 'Rekolekcje',
		'date'    => '2025-02-10',
		'speaker' => 'Jan Kowalski',
		'zone'    => 'prywatne',
		'parts'   => 1,
		'docs'    => [],
		'status'  => 'publish',
	];
	AK_Storage::ensure_dirs();
	$id = wp_insert_post( [
		'post_type'   => AK_Post_Types::CPT,
		'post_title'  => $o['title'],
		'post_status' => $o['status'],
	] );
	$files = [];
	for ( $i = 1; $i <= $o['parts']; $i++ ) {
		$name = AK_Storage::new_name( $o['title'], 'm4a' );
		file_put_contents( AK_Storage::path( $o['zone'], $name ), M4A_BYTES );
		$files[] = [ 'file' => $name, 'part' => $i, 'size' => strlen( M4A_BYTES ), 'ext' => 'm4a' ];
	}
	$docs = [];
	foreach ( $o['docs'] as $orig ) {
		$name = AK_Storage::new_name( pathinfo( $orig, PATHINFO_FILENAME ), 'pdf' );
		file_put_contents( AK_Storage::path( $o['zone'], $name ), PDF_BYTES );
		$docs[] = [ 'file' => $name, 'name' => $orig, 'size' => strlen( PDF_BYTES ), 'ext' => 'pdf' ];
	}
	update_post_meta( $id, '_ak_files', $files );
	update_post_meta( $id, '_ak_docs', $docs );
	update_post_meta( $id, '_ak_date', $o['date'] );
	update_post_meta( $id, '_ak_speaker', $o['speaker'] );
	wp_set_object_terms( $id, $o['event'], AK_Post_Types::TAX );
	return $id;
}

/** Wywołuje prywatną metodę statyczną (do testowania pomocników). */
function call_private( $class, $method, ...$args ) {
	$m = new ReflectionMethod( $class, $method );
	$m->setAccessible( true );
	return $m->invoke( null, ...$args );
}
