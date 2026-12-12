<?php

/** Symuluje jedno żądanie ak_chunk. */
function send_chunk( $upload_id, $offset, $data ) {
	$tmp = tempnam( sys_get_temp_dir(), 'akchunk' );
	file_put_contents( $tmp, $data );
	$_POST  = [ 'nonce' => 'x', 'upload_id' => $upload_id, 'offset' => (string) $offset ];
	$_FILES = [ 'chunk' => [ 'tmp_name' => $tmp, 'size' => strlen( $data ), 'error' => UPLOAD_ERR_OK ] ];
	$r = json_call( [ 'AK_Upload', 'chunk' ] );
	unlink( $tmp );
	return $r;
}

function finish_request( array $over = [] ) {
	$_POST = $over + [
		'nonce'   => 'x',
		'title'   => 'Komunikacja bez przemocy',
		'event'   => 'Formacja ludzka',
		'speaker' => 'Justyna D.',
		'date'    => '2025-01-18',
		'files'   => json_encode( [ [ 'upload_id' => put_tmp( MP3_BYTES ), 'ext' => 'mp3' ] ] ),
	];
	return json_call( [ 'AK_Upload', 'finish' ] );
}

/* ---------- ak_chunk ---------- */

test( 'chunk: składa plik z fragmentów w kolejności', function () {
	wp_grant( [ 'ak_upload' ] );
	$id = 'aaaaaaaaaaaaaaaa';
	assert_true( send_chunk( $id, 0, 'AAAA' )->success );
	assert_true( send_chunk( $id, 4, 'BBBB' )->success );
	$r = send_chunk( $id, 8, 'CC' );
	assert_same( 10, $r->data['size'] );
	assert_same( 'AAAABBBBCC', file_get_contents( AK_Storage::dir( 'tmp' ) . '/' . $id . '.part' ) );
} );

test( 'chunk: ponowienie fragmentu nie psuje pliku (retry po błędzie sieci)', function () {
	wp_grant( [ 'ak_upload' ] );
	$id = 'bbbbbbbbbbbbbbbb';
	send_chunk( $id, 0, 'AAAA' );
	send_chunk( $id, 4, 'BBBB' );
	send_chunk( $id, 4, 'BBBB' ); // ten sam fragment drugi raz
	send_chunk( $id, 8, 'CC' );
	assert_same( 'AAAABBBBCC', file_get_contents( AK_Storage::dir( 'tmp' ) . '/' . $id . '.part' ) );
} );

test( 'chunk: krótszy fragment po ponowieniu obcina "ogon" po nieudanej wcześniejszej próbie', function () {
	wp_grant( [ 'ak_upload' ] );
	$id = 'abababababababab';
	send_chunk( $id, 0, 'AAAA' );
	send_chunk( $id, 4, 'BBBBBBBB' ); // pierwsza próba zapisała za dużo (np. przerwane połączenie)
	send_chunk( $id, 4, 'BB' );       // ponowienie tego samego miejsca
	assert_same( 'AAAABB', file_get_contents( AK_Storage::dir( 'tmp' ) . '/' . $id . '.part' ) );
} );

test( 'chunk: odrzuca nieprawidłowy identyfikator (próba path traversal)', function () {
	wp_grant( [ 'ak_upload' ] );
	foreach ( [ '../../evil', 'ZZZZZZZZZZZZZZZZ', 'short', '' ] as $bad ) {
		assert_false( send_chunk( $bad, 0, 'x' )->success, 'id: ' . $bad );
	}
});

test( 'chunk: wymaga uprawnienia ak_upload', function () {
	$r = send_chunk( 'cccccccccccccccc', 0, 'x' );
	assert_false( $r->success );
	assert_same( 403, $r->status );
	assert_no_file( AK_Storage::dir( 'tmp' ) . '/cccccccccccccccc.part' );
} );

test( 'chunk: wymaga poprawnego nonce', function () {
	global $__wp;
	wp_grant( [ 'ak_upload' ] );
	$__wp['bad_nonce'] = true;
	assert_false( send_chunk( 'dddddddddddddddd', 0, 'x' )->success );
} );

test( 'chunk: zgłasza błąd, gdy PHP odrzuci fragment (np. za duży)', function () {
	wp_grant( [ 'ak_upload' ] );
	$_POST  = [ 'nonce' => 'x', 'upload_id' => 'eeeeeeeeeeeeeeee', 'offset' => '0' ];
	$_FILES = [ 'chunk' => [ 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_INI_SIZE ] ];
	$r = json_call( [ 'AK_Upload', 'chunk' ] );
	assert_false( $r->success );
	assert_contains( 'kod 1', $r->data['message'] );
} );

test( 'chunk: przy starcie nowego uploadu sprząta stare pliki tymczasowe, świeże zostawia', function () {
	wp_grant( [ 'ak_upload' ] );
	AK_Storage::ensure_dirs();
	$old   = AK_Storage::dir( 'tmp' ) . '/1111111111111111.part';
	$fresh = AK_Storage::dir( 'tmp' ) . '/2222222222222222.part';
	file_put_contents( $old, 'stary' );
	file_put_contents( $fresh, 'swiezy' );
	touch( $old, time() - 3 * DAY_IN_SECONDS );
	send_chunk( 'ffffffffffffffff', 0, 'x' );
	assert_no_file( $old );
	assert_file( $fresh );
} );

/* ---------- ak_finish ---------- */

test( 'finish: tworzy nagranie z częściami, metadanymi i wydarzeniem', function () {
	wp_grant( [ 'ak_upload' ] );
	$u1 = put_tmp( M4A_BYTES );
	$u2 = put_tmp( M4A_BYTES . 'x' );
	$r  = finish_request( [ 'files' => json_encode( [
		[ 'upload_id' => $u1, 'ext' => 'm4a' ],
		[ 'upload_id' => $u2, 'ext' => 'm4a' ],
	] ) ] );
	assert_true( $r->success );
	$id = $r->data['post_id'];

	assert_same( 'Komunikacja bez przemocy', get_post( $id )->post_title );
	assert_same( AK_Post_Types::CPT, get_post( $id )->post_type );
	assert_same( '2025-01-18', get_post_meta( $id, '_ak_date', true ) );
	assert_same( 'Justyna D.', get_post_meta( $id, '_ak_speaker', true ) );
	assert_same( 'Formacja ludzka', get_the_terms( $id, AK_Post_Types::TAX )[0]->name );

	$files = AK_Storage::files( $id );
	assert_same( [ 1, 2 ], array_column( $files, 'part' ) );
	assert_same( [ strlen( M4A_BYTES ), strlen( M4A_BYTES ) + 1 ], array_column( $files, 'size' ) );
	foreach ( $files as $f ) {
		assert_file( AK_Storage::path( 'prywatne', $f['file'] ), 'domyślnie archiwum jest chronione' );
	}
	assert_no_file( AK_Storage::dir( 'tmp' ) . '/' . $u1 . '.part', 'plik tymczasowy został zużyty' );
} );

test( 'finish: w trybie publicznym pliki trafiają do katalogu publicznego', function () {
	wp_grant( [ 'ak_upload' ] );
	update_option( AK_Access::PROTECT_OPTION, 0 );
	$r = finish_request();
	assert_file( AK_Storage::path( 'publiczne', AK_Storage::files( $r->data['post_id'] )[0]['file'] ) );
} );

test( 'finish: zwraca link do edycji', function () {
	wp_grant( [ 'ak_upload' ] );
	$r = finish_request();
	assert_contains( 'post=' . $r->data['post_id'], $r->data['edit_url'] );
} );

test( 'finish: odrzuca nieprawidłowe dane i niczego nie tworzy', function () {
	global $__wp;
	wp_grant( [ 'ak_upload' ] );
	$cases = [
		'pusty tytuł'            => [ 'title' => '' ],
		'puste wydarzenie'       => [ 'event' => '' ],
		'zła data'               => [ 'date' => '2025-13-40' ],
		'data nie-data'          => [ 'date' => 'wczoraj' ],
		'puste pliki'            => [ 'files' => '[]' ],
		'zepsuty json'           => [ 'files' => '{nie json' ],
		'niedozwolone rozszerzenie' => [ 'files' => json_encode( [ [ 'upload_id' => put_tmp( MP3_BYTES ), 'ext' => 'wav' ] ] ) ],
		'rozszerzenie php'       => [ 'files' => json_encode( [ [ 'upload_id' => put_tmp( MP3_BYTES ), 'ext' => 'php' ] ] ) ],
		'brak pliku tymczasowego' => [ 'files' => json_encode( [ [ 'upload_id' => '0123456789abcdef', 'ext' => 'mp3' ] ] ) ],
		'zły identyfikator'      => [ 'files' => json_encode( [ [ 'upload_id' => '../../x', 'ext' => 'mp3' ] ] ) ],
		'tekst udający mp3'      => [ 'files' => json_encode( [ [ 'upload_id' => put_tmp( 'to jest tylko tekst, nie audio' ), 'ext' => 'mp3' ] ] ) ],
		'mp3 udające m4a'        => [ 'files' => json_encode( [ [ 'upload_id' => put_tmp( MP3_BYTES ), 'ext' => 'm4a' ] ] ) ],
	];
	foreach ( $cases as $name => $over ) {
		assert_false( finish_request( $over )->success, $name );
	}
	assert_same( [], $__wp['posts'], 'żaden wpis nie powstał' );
} );

test( 'finish: błędna druga część nie zostawia po sobie osieroconego wpisu', function () {
	global $__wp;
	wp_grant( [ 'ak_upload' ] );
	$ok  = put_tmp( M4A_BYTES );
	$bad = put_tmp( 'smieci' );
	$r   = finish_request( [ 'files' => json_encode( [
		[ 'upload_id' => $ok, 'ext' => 'm4a' ],
		[ 'upload_id' => $bad, 'ext' => 'm4a' ],
	] ) ] );
	assert_false( $r->success );
	assert_same( [], $__wp['posts'] );
	assert_file( AK_Storage::dir( 'tmp' ) . '/' . $ok . '.part', 'poprawna część nie została zużyta' );
} );

test( 'finish: czyści tytuł z tagów HTML', function () {
	wp_grant( [ 'ak_upload' ] );
	$r = finish_request( [ 'title' => '<script>alert(1)</script>Tytuł' ] );
	assert_same( 'alert(1)Tytuł', get_post( $r->data['post_id'] )->post_title );
} );

test( 'finish: wymaga uprawnień', function () {
	assert_same( 403, finish_request()->status );
} );

/* ---------- ak_add_part ---------- */

function add_part_request( $post_id, $contents, $ext = 'm4a' ) {
	$_POST = [ 'nonce' => 'x', 'post_id' => (string) $post_id, 'upload_id' => put_tmp( $contents ), 'ext' => $ext ];
	return json_call( [ 'AK_Upload', 'add_part' ] );
}

test( 'add_part: dokłada kolejną część z numerem o jeden większym', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording( [ 'parts' => 2 ] );
	$r  = add_part_request( $id, M4A_BYTES );
	assert_true( $r->success );
	assert_same( 3, $r->data['part'] );
	assert_same( [ 1, 2, 3 ], array_column( AK_Storage::files( $id ), 'part' ) );
	assert_file( AK_Storage::path( 'prywatne', $r->data['file'] ) );
	assert_contains( 'ak_stream=' . $id, $r->data['url'] );
} );

test( 'add_part: numeruje od 1 przy nagraniu bez plików', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording( [ 'parts' => 0 ] );
	assert_same( 1, add_part_request( $id, MP3_BYTES, 'mp3' )->data['part'] );
} );

test( 'add_part: odrzuca zły plik, zły typ i brak uprawnień do edycji', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording( [ 'parts' => 1 ] );
	assert_false( add_part_request( $id, 'smieci' )->success );
	assert_false( add_part_request( $id, M4A_BYTES, 'wav' )->success );
	assert_same( 1, count( AK_Storage::files( $id ) ) );

	wp_grant( [ 'ak_upload' ] ); // ma ak_upload, ale nie może edytować tego wpisu
	assert_same( 403, add_part_request( $id, M4A_BYTES )->status );
	assert_same( 1, count( AK_Storage::files( $id ) ) );
} );

test( 'add_part: nie działa na wpisach innego typu', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$page = wp_insert_post( [ 'post_type' => 'page' ] );
	assert_same( 403, add_part_request( $page, M4A_BYTES )->status );
} );

/* ---------- ak_add_doc ---------- */

function add_doc_request( $post_id, $contents, $name ) {
	$_POST = [ 'nonce' => 'x', 'post_id' => (string) $post_id, 'upload_id' => put_tmp( $contents ), 'name' => $name ];
	return json_call( [ 'AK_Upload', 'add_doc' ] );
}

test( 'add_doc: przyjmuje PDF i zapamiętuje oryginalną nazwę', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording();
	$r  = add_doc_request( $id, PDF_BYTES, 'Notatki z konferencji.pdf' );
	assert_true( $r->success );
	assert_same( 'Notatki-z-konferencji.pdf', $r->data['name'] );
	$docs = AK_Storage::docs( $id );
	assert_same( 1, count( $docs ) );
	assert_same( 'pdf', $docs[0]['ext'] );
	assert_file( AK_Storage::path( 'prywatne', $docs[0]['file'] ) );
	assert_contains( 'doc=' . $docs[0]['file'], $r->data['url'] );
} );

test( 'add_doc: obsługuje docx, png, txt', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording();
	assert_true( add_doc_request( $id, "PK\x03\x04reszta", 'a.docx' )->success );
	assert_true( add_doc_request( $id, "\x89PNG\r\n\x1a\nreszta", 'b.png' )->success );
	assert_true( add_doc_request( $id, "zwykły tekst\n", 'c.txt' )->success );
	assert_same( 3, count( AK_Storage::docs( $id ) ) );
} );

test( 'add_doc: odrzuca pliki wykonywalne i HTML nawet z poprawną zawartością', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording();
	foreach ( [ 'shell.php', 'x.phtml', 'strona.html', 'obraz.svg', 'skrypt.js', 'bez-rozszerzenia', '.htaccess' ] as $name ) {
		assert_false( add_doc_request( $id, PDF_BYTES, $name )->success, $name );
	}
	assert_same( [], AK_Storage::docs( $id ) );
} );

test( 'add_doc: odrzuca plik, którego zawartość nie pasuje do rozszerzenia', function () {
	wp_grant( [ 'ak_upload', 'edit_post' ] );
	$id = make_recording();
	assert_false( add_doc_request( $id, '<?php echo 1;', 'podszyty.pdf' )->success );
	assert_false( add_doc_request( $id, PDF_BYTES, 'pdf-jako.docx' )->success );
	assert_false( add_doc_request( $id, "bin\x00arny", 'binarny.txt' )->success );
	assert_same( [], AK_Storage::docs( $id ) );
} );

test( 'add_doc: wymaga prawa do edycji nagrania', function () {
	wp_grant( [ 'ak_upload' ] );
	$id = make_recording();
	assert_same( 403, add_doc_request( $id, PDF_BYTES, 'a.pdf' )->status );
} );
