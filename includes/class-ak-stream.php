<?php
defined( 'ABSPATH' ) || exit;

/** Serwuje pliki chronionych nagrań i materiałów (z obsługą Range, żeby działało przewijanie). */
class AK_Stream {

	public static function init() {
		add_action( 'init', [ __CLASS__, 'maybe_serve' ], 1 );
	}

	private static function fail( $code ) {
		nocache_headers();
		status_header( $code );
		exit;
	}

	/** Ścieżka pliku w katalogu zgodnym z trybem; plik mógł jeszcze nie zostać przeniesiony, więc sprawdzamy też drugi. */
	private static function locate( $name ) {
		$zone = AK_Storage::zone_for( AK_Storage::mode() );
		$path = AK_Storage::path( $zone, $name );
		if ( ! is_file( $path ) ) {
			$path = AK_Storage::path( 'prywatne' === $zone ? 'publiczne' : 'prywatne', $name );
		}
		return is_file( $path ) ? $path : null;
	}

	public static function maybe_serve() {
		if ( ! isset( $_GET['ak_stream'] ) ) {
			return;
		}
		$post_id = absint( $_GET['ak_stream'] );
		$post    = get_post( $post_id );

		if ( ! $post || AK_Post_Types::CPT !== $post->post_type || 'publish' !== $post->post_status ) {
			self::fail( 404 );
		}
		if ( 'protected' === AK_Storage::mode() && ! AK_Access::has_access() ) {
			self::fail( 403 );
		}

		if ( isset( $_GET['doc'] ) ) {
			self::serve_doc( $post_id, (string) wp_unslash( $_GET['doc'] ) );
		}
		self::serve_part( $post, isset( $_GET['part'] ) ? max( 1, absint( $_GET['part'] ) ) : 1 );
	}

	private static function serve_part( $post, $part ) {
		$entry = null;
		foreach ( AK_Storage::files( $post->ID ) as $f ) {
			if ( (int) $f['part'] === $part ) {
				$entry = $f;
				break;
			}
		}
		$path = $entry ? self::locate( $entry['file'] ) : null;
		if ( ! $path ) {
			self::fail( 404 );
		}

		$download = null;
		if ( ! empty( $_GET['dl'] ) ) {
			$total    = count( AK_Storage::files( $post->ID ) );
			$download = sanitize_file_name( $post->post_title . ( $total > 1 ? ' cz' . $part : '' ) ) . '.' . $entry['ext'];
		}
		self::send( $path, AK_Storage::MIMES[ $entry['ext'] ] ?? 'application/octet-stream', $download, 'attachment' );
	}

	private static function serve_doc( $post_id, $file ) {
		$entry = null;
		foreach ( AK_Storage::docs( $post_id ) as $d ) {
			if ( $d['file'] === $file ) {
				$entry = $d;
				break;
			}
		}
		$path = $entry ? self::locate( $entry['file'] ) : null;
		if ( ! $path ) {
			self::fail( 404 );
		}
		$inline = in_array( $entry['ext'], AK_Storage::DOC_INLINE, true ) && empty( $_GET['dl'] );
		self::send( $path, AK_Storage::DOC_MIMES[ $entry['ext'] ] ?? 'application/octet-stream', $entry['name'], $inline ? 'inline' : 'attachment' );
	}

	/**
	 * Interpretuje nagłówek Range (jeden zakres bajtów).
	 *
	 * @return array|null [ start, end, status ]; brak lub nieczytelny nagłówek daje cały plik (200),
	 *                    null oznacza zakres nie do spełnienia (416).
	 */
	public static function parse_range( $header, $size ) {
		$full = [ 0, $size - 1, 200 ];
		if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', trim( (string) $header ), $m ) || ( '' === $m[1] && '' === $m[2] ) ) {
			return $full;
		}
		if ( '' === $m[1] ) {
			// "bytes=-N": ostatnie N bajtów.
			$start = max( 0, $size - (int) $m[2] );
			$end   = $size - 1;
		} else {
			$start = (int) $m[1];
			$end   = '' !== $m[2] ? min( $size - 1, (int) $m[2] ) : $size - 1;
		}
		if ( $start > $end || $start >= $size ) {
			return null;
		}
		return [ $start, $end, 206 ];
	}

	private static function send( $path, $mime, $filename, $disposition ) {
		$size  = filesize( $path );
		$range = self::parse_range( $_SERVER['HTTP_RANGE'] ?? '', $size );
		if ( null === $range ) {
			header( 'Content-Range: bytes */' . $size );
			status_header( 416 );
			exit;
		}
		list( $start, $end, $code ) = $range;

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( function_exists( 'ini_set' ) ) {
			@ini_set( 'zlib.output_compression', 'Off' );
		}
		@set_time_limit( 0 );

		status_header( $code );
		header( 'Content-Type: ' . $mime );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Accept-Ranges: bytes' );
		header( 'Cache-Control: private, max-age=3600' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		if ( 206 === $code ) {
			header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $end, $size ) );
		}
		if ( $filename ) {
			$ascii = preg_replace( '/[^A-Za-z0-9._-]+/', '_', remove_accents( $filename ) );
			header( sprintf( 'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s', $disposition, $ascii, rawurlencode( $filename ) ) );
		}

		$fh = fopen( $path, 'rb' );
		fseek( $fh, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) && ! connection_aborted() ) {
			$chunk = fread( $fh, min( 65536, $left ) );
			if ( false === $chunk ) {
				break;
			}
			echo $chunk;
			$left -= strlen( $chunk );
			flush();
		}
		fclose( $fh );
		exit;
	}
}
