<?php

/** Plik 1000 bajtów: ostatni bajt ma indeks 999. */
test( 'range: brak nagłówka albo nieczytelny nagłówek daje cały plik', function () {
	assert_same( [ 0, 999, 200 ], AK_Stream::parse_range( '', 1000 ) );
	assert_same( [ 0, 999, 200 ], AK_Stream::parse_range( 'bytes=-', 1000 ) );
	assert_same( [ 0, 999, 200 ], AK_Stream::parse_range( 'cokolwiek', 1000 ) );
	assert_same( [ 0, 999, 200 ], AK_Stream::parse_range( 'bytes=abc-def', 1000 ) );
	assert_same( [ 0, 999, 200 ], AK_Stream::parse_range( null, 1000 ) );
} );

test( 'range: zakres od-do', function () {
	assert_same( [ 0, 99, 206 ], AK_Stream::parse_range( 'bytes=0-99', 1000 ) );
	assert_same( [ 500, 599, 206 ], AK_Stream::parse_range( 'bytes=500-599', 1000 ) );
} );

test( 'range: otwarty koniec (przewijanie w odtwarzaczu)', function () {
	assert_same( [ 500, 999, 206 ], AK_Stream::parse_range( 'bytes=500-', 1000 ) );
	assert_same( [ 999, 999, 206 ], AK_Stream::parse_range( 'bytes=999-', 1000 ) );
} );

test( 'range: ostatnie N bajtów', function () {
	assert_same( [ 900, 999, 206 ], AK_Stream::parse_range( 'bytes=-100', 1000 ) );
	assert_same( [ 0, 999, 206 ], AK_Stream::parse_range( 'bytes=-5000', 1000 ), 'więcej niż plik = cały plik' );
} );

test( 'range: koniec poza plikiem jest przycinany', function () {
	assert_same( [ 900, 999, 206 ], AK_Stream::parse_range( 'bytes=900-5000', 1000 ) );
} );

test( 'range: zakres nie do spełnienia daje null (416)', function () {
	assert_same( null, AK_Stream::parse_range( 'bytes=1000-', 1000 ) );
	assert_same( null, AK_Stream::parse_range( 'bytes=2000-3000', 1000 ) );
	assert_same( null, AK_Stream::parse_range( 'bytes=500-100', 1000 ) );
	assert_same( null, AK_Stream::parse_range( 'bytes=-0', 1000 ) );
} );

test( 'range: puste pliki', function () {
	assert_same( [ 0, -1, 200 ], AK_Stream::parse_range( '', 0 ) );
	assert_same( null, AK_Stream::parse_range( 'bytes=0-', 0 ) );
} );

test( 'range: toleruje białe znaki wokół nagłówka', function () {
	assert_same( [ 0, 9, 206 ], AK_Stream::parse_range( "  bytes=0-9 \r\n", 1000 ) );
} );

test( 'range: wiele zakresów nie jest obsługiwane i daje cały plik', function () {
	assert_same( [ 0, 999, 200 ], AK_Stream::parse_range( 'bytes=0-10,20-30', 1000 ) );
} );

test( 'stream: brak parametru ak_stream nic nie robi', function () {
	AK_Stream::maybe_serve();
	assert_same( null, $GLOBALS['__wp']['status'] );
} );
