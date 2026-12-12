<?php
defined( 'ABSPATH' ) || exit;

/**
 * Pliki leżą w wp-content/uploads/archiwum/{publiczne,prywatne,tmp}.
 * "prywatne" i "tmp" są zablokowane przez .htaccess; prywatne pliki serwuje AK_Stream.
 */
class AK_Storage {

	const MIMES = [
		'mp3' => 'audio/mpeg',
		'm4a' => 'audio/mp4',
	];

	/** Dozwolone materiały dodatkowe (typ => MIME). */
	const DOC_MIMES = [
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'ppt'  => 'application/vnd.ms-powerpoint',
		'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'xls'  => 'application/vnd.ms-excel',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'odt'  => 'application/vnd.oasis.opendocument.text',
		'odp'  => 'application/vnd.oasis.opendocument.presentation',
		'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'txt'  => 'text/plain',
	];

	/** Typy, które przeglądarka może bezpiecznie otworzyć w karcie zamiast pobierać. */
	const DOC_INLINE = [ 'pdf', 'jpg', 'jpeg', 'png' ];

	public static function base_dir() {
		$u = wp_upload_dir();
		return $u['basedir'] . '/archiwum';
	}

	public static function base_url() {
		$u = wp_upload_dir();
		return $u['baseurl'] . '/archiwum';
	}

	/** @param string $zone publiczne|prywatne|tmp */
	public static function dir( $zone ) {
		return self::base_dir() . '/' . $zone;
	}

	public static function zone_for( $visibility ) {
		return 'protected' === $visibility ? 'prywatne' : 'publiczne';
	}

	public static function ensure_dirs() {
		$zones = [
			'publiczne' => false,
			'prywatne'  => true,
			'tmp'       => true,
		];
		foreach ( $zones as $zone => $locked ) {
			$dir = self::dir( $zone );
			wp_mkdir_p( $dir );
			if ( ! file_exists( $dir . '/index.php' ) ) {
				file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
			}
			if ( $locked && ! file_exists( $dir . '/.htaccess' ) ) {
				file_put_contents(
					$dir . '/.htaccess',
					"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n"
				);
			}
		}
	}

	/** Sprawdza, czy serwer faktycznie blokuje katalog "prywatne" (nginx ignoruje .htaccess). */
	public static function private_dir_exposed() {
		self::ensure_dirs();
		$probe = self::dir( 'prywatne' ) . '/probe.txt';
		file_put_contents( $probe, 'ak-probe' );
		$res = wp_remote_get( self::base_url() . '/prywatne/probe.txt', [ 'timeout' => 5 ] );
		@unlink( $probe );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		return 200 === wp_remote_retrieve_response_code( $res ) && 'ak-probe' === wp_remote_retrieve_body( $res );
	}

	public static function path( $zone, $name ) {
		return self::dir( $zone ) . '/' . basename( $name );
	}

	public static function new_name( $title, $ext ) {
		$slug = substr( sanitize_title( $title ), 0, 60 );
		if ( '' === $slug ) {
			$slug = 'nagranie';
		}
		return $slug . '-' . strtolower( wp_generate_password( 8, false, false ) ) . '.' . $ext;
	}

	public static function move( $name, $from_zone, $to_zone ) {
		if ( $from_zone === $to_zone ) {
			return true;
		}
		self::ensure_dirs();
		return @rename( self::path( $from_zone, $name ), self::path( $to_zone, $name ) );
	}

	/** Usuwa plik z obu katalogów (nazwy są unikalne, a plik może jeszcze nie być przeniesiony). */
	public static function delete( $name, $zone = null ) {
		foreach ( [ 'publiczne', 'prywatne' ] as $z ) {
			$path = self::path( $z, $name );
			if ( is_file( $path ) ) {
				@unlink( $path );
			}
		}
	}

	/* ---- dane nagrania (post meta) ---- */

	/** Tryb całego archiwum. Domyślnie chronione, więc brak ustawienia nigdy nie otwiera plików. */
	public static function mode() {
		return get_option( AK_Access::PROTECT_OPTION, 1 ) ? 'protected' : 'public';
	}

	/** Zachowane dla zgodności wywołań: widoczność nie zależy już od pojedynczego nagrania. */
	public static function visibility( $post_id = 0 ) {
		return self::mode();
	}

	/**
	 * Przenosi pliki do katalogu zgodnego z aktualnym trybem (idempotentne).
	 * @return int liczba plików, których nie udało się przenieść
	 */
	public static function reconcile() {
		self::ensure_dirs();
		$zone   = self::zone_for( self::mode() );
		$other  = 'prywatne' === $zone ? 'publiczne' : 'prywatne';
		$failed = 0;
		$ids    = get_posts( [
			'post_type'   => AK_Post_Types::CPT,
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		] );
		foreach ( $ids as $id ) {
			foreach ( array_merge( self::files( $id ), self::docs( $id ) ) as $f ) {
				if ( ! is_file( self::path( $zone, $f['file'] ) ) && is_file( self::path( $other, $f['file'] ) ) ) {
					if ( ! self::move( $f['file'], $other, $zone ) ) {
						$failed++;
					}
				}
			}
		}
		return $failed;
	}

	/** @return array[] każdy: file, part, size, ext; posortowane po part */
	public static function files( $post_id ) {
		$files = get_post_meta( $post_id, '_ak_files', true );
		if ( ! is_array( $files ) ) {
			return [];
		}
		usort( $files, function ( $a, $b ) {
			return (int) $a['part'] <=> (int) $b['part'];
		} );
		return $files;
	}

	/** @return array[] materiały dodatkowe: file, name (nazwa oryginalna), size, ext */
	public static function docs( $post_id ) {
		$docs = get_post_meta( $post_id, '_ak_docs', true );
		return is_array( $docs ) ? array_values( $docs ) : [];
	}

	public static function doc_url( $post_id, array $entry, $download = false ) {
		if ( 'protected' === self::mode() ) {
			return add_query_arg(
				array_filter( [
					'ak_stream' => $post_id,
					'doc'       => $entry['file'],
					'dl'        => $download ? 1 : null,
				] ),
				home_url( '/' )
			);
		}
		return self::base_url() . '/publiczne/' . rawurlencode( $entry['file'] );
	}

	/** Adres pliku: bezpośredni dla publicznych, przez AK_Stream dla chronionych. */
	public static function url( $post_id, array $entry, $download = false ) {
		if ( 'protected' === self::visibility( $post_id ) ) {
			return add_query_arg(
				array_filter( [
					'ak_stream' => $post_id,
					'part'      => (int) $entry['part'],
					'dl'        => $download ? 1 : null,
				] ),
				home_url( '/' )
			);
		}
		return self::base_url() . '/publiczne/' . rawurlencode( $entry['file'] );
	}

	public static function delete_all_for_post( $post_id ) {
		if ( AK_Post_Types::CPT !== get_post_type( $post_id ) ) {
			return;
		}
		foreach ( array_merge( self::files( $post_id ), self::docs( $post_id ) ) as $entry ) {
			self::delete( $entry['file'] );
		}
	}
}
