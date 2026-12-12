<?php
defined( 'ABSPATH' ) || exit;

/**
 * Upload fragmentami (omija limit upload_max_filesize) + utworzenie nagrania.
 * Przeglądarka wysyła pliki kawałek po kawałku (ak_chunk), a potem jednym
 * wywołaniem (ak_finish) tworzy nagranie złożone z jednej lub kilku części.
 */
class AK_Upload {

	const MAX_BYTES = 1073741824; // 1 GB na plik, po konwersji i tak zwykle < 100 MB

	public static function init() {
		add_action( 'wp_ajax_ak_chunk', [ __CLASS__, 'chunk' ] );
		add_action( 'wp_ajax_ak_finish', [ __CLASS__, 'finish' ] );
		add_action( 'wp_ajax_ak_add_part', [ __CLASS__, 'add_part' ] );
		add_action( 'wp_ajax_ak_add_doc', [ __CLASS__, 'add_doc' ] );
	}

	private static function guard() {
		check_ajax_referer( 'ak_upload', 'nonce' );
		if ( ! current_user_can( 'ak_upload' ) ) {
			wp_send_json_error( [ 'message' => 'Brak uprawnień.' ], 403 );
		}
	}

	private static function valid_id( $id ) {
		return is_string( $id ) && preg_match( '/^[a-f0-9]{16}$/', $id );
	}

	public static function chunk() {
		self::guard();

		$id     = isset( $_POST['upload_id'] ) ? (string) $_POST['upload_id'] : '';
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;

		if ( ! self::valid_id( $id ) ) {
			wp_send_json_error( [ 'message' => 'Nieprawidłowy identyfikator uploadu.' ] );
		}
		if ( empty( $_FILES['chunk'] ) || UPLOAD_ERR_OK !== $_FILES['chunk']['error'] ) {
			$code = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : -1;
			wp_send_json_error( [ 'message' => 'Błąd przesyłania fragmentu (kod ' . $code . ').' ] );
		}
		if ( $offset + (int) $_FILES['chunk']['size'] > self::MAX_BYTES ) {
			wp_send_json_error( [ 'message' => 'Plik jest za duży.' ] );
		}

		AK_Storage::ensure_dirs();
		if ( 0 === $offset ) {
			self::purge_tmp();
		}

		$path = AK_Storage::dir( 'tmp' ) . '/' . $id . '.part';
		$in   = fopen( $_FILES['chunk']['tmp_name'], 'rb' );
		$out  = fopen( $path, 'c+b' );
		if ( ! $in || ! $out ) {
			wp_send_json_error( [ 'message' => 'Nie można zapisać pliku tymczasowego.' ] );
		}
		// Ponowienie fragmentu nadpisuje to samo miejsce, więc retry jest bezpieczny.
		ftruncate( $out, $offset );
		fseek( $out, $offset );
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );

		clearstatcache( true, $path );
		wp_send_json_success( [ 'size' => filesize( $path ) ] );
	}

	/** Usuwa porzucone pliki tymczasowe starsze niż 2 dni. */
	private static function purge_tmp() {
		foreach ( glob( AK_Storage::dir( 'tmp' ) . '/*.part' ) ?: [] as $file ) {
			if ( filemtime( $file ) < time() - 2 * DAY_IN_SECONDS ) {
				@unlink( $file );
			}
		}
	}

	private static function looks_like_audio( $path, $ext ) {
		$head = file_get_contents( $path, false, null, 0, 12 );
		if ( false === $head || strlen( $head ) < 8 ) {
			return false;
		}
		if ( 'm4a' === $ext ) {
			return 'ftyp' === substr( $head, 4, 4 );
		}
		return 'ID3' === substr( $head, 0, 3 ) || ( 0xFF === ord( $head[0] ) && 0xE0 === ( ord( $head[1] ) & 0xE0 ) );
	}

	/** Materiały: sprawdzamy nagłówek pliku, żeby rozszerzenie nie kłamało. */
	private static function doc_looks_valid( $path, $ext ) {
		$head = file_get_contents( $path, false, null, 0, 8 );
		if ( false === $head || '' === $head ) {
			return false;
		}
		switch ( $ext ) {
			case 'pdf':
				return 0 === strncmp( $head, '%PDF', 4 );
			case 'docx':
			case 'pptx':
			case 'xlsx':
			case 'odt':
			case 'odp':
			case 'ods':
				return 0 === strncmp( $head, 'PK', 2 );
			case 'doc':
			case 'ppt':
			case 'xls':
				return 0 === strncmp( $head, "\xD0\xCF\x11\xE0", 4 );
			case 'jpg':
			case 'jpeg':
				return 0 === strncmp( $head, "\xFF\xD8\xFF", 3 );
			case 'png':
				return 0 === strncmp( $head, "\x89PNG", 4 );
			case 'txt':
				return false === strpos( (string) file_get_contents( $path, false, null, 0, 4096 ), "\0" );
		}
		return false;
	}

	private static function recording_from_request() {
		$post_id = absint( $_POST['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post || AK_Post_Types::CPT !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => 'Nie znaleziono nagrania lub brak uprawnień.' ], 403 );
		}
		return $post;
	}

	private static function tmp_from_request() {
		$uid = (string) ( $_POST['upload_id'] ?? '' );
		if ( ! self::valid_id( $uid ) ) {
			wp_send_json_error( [ 'message' => 'Nieprawidłowy identyfikator uploadu.' ] );
		}
		$tmp = AK_Storage::dir( 'tmp' ) . '/' . $uid . '.part';
		if ( ! is_file( $tmp ) ) {
			wp_send_json_error( [ 'message' => 'Nie znaleziono przesłanego pliku.' ] );
		}
		return $tmp;
	}

	/** Dodaje kolejną część do istniejącego nagrania (numer = największy dotychczasowy + 1). */
	public static function add_part() {
		self::guard();
		$post = self::recording_from_request();
		$ext  = strtolower( (string) ( $_POST['ext'] ?? '' ) );
		if ( ! isset( AK_Storage::MIMES[ $ext ] ) ) {
			wp_send_json_error( [ 'message' => 'Nieprawidłowy plik (dozwolone: MP3, M4A).' ] );
		}
		$tmp = self::tmp_from_request();
		if ( ! self::looks_like_audio( $tmp, $ext ) ) {
			wp_send_json_error( [ 'message' => 'Plik nie wygląda na poprawne nagranie ' . strtoupper( $ext ) . '.' ] );
		}

		AK_Storage::ensure_dirs();
		$name = AK_Storage::new_name( $post->post_title, $ext );
		$size = filesize( $tmp );
		if ( ! @rename( $tmp, AK_Storage::path( AK_Storage::zone_for( AK_Storage::mode() ), $name ) ) ) {
			wp_send_json_error( [ 'message' => 'Nie udało się zapisać pliku na serwerze.' ] );
		}

		$files = AK_Storage::files( $post->ID );
		$next  = 1;
		foreach ( $files as $f ) {
			$next = max( $next, (int) $f['part'] + 1 );
		}
		$entry   = [
			'file' => $name,
			'part' => $next,
			'size' => $size,
			'ext'  => $ext,
		];
		$files[] = $entry;
		update_post_meta( $post->ID, '_ak_files', $files );

		wp_send_json_success( $entry + [
			'size_h' => size_format( $size ),
			'url'    => AK_Storage::url( $post->ID, $entry ),
		] );
	}

	/** Dodaje materiał dodatkowy (PDF, prezentacja itp.) do nagrania. */
	public static function add_doc() {
		self::guard();
		$post = self::recording_from_request();
		$orig = sanitize_file_name( wp_unslash( $_POST['name'] ?? '' ) );
		$ext  = strtolower( pathinfo( $orig, PATHINFO_EXTENSION ) );
		if ( '' === $orig || ! isset( AK_Storage::DOC_MIMES[ $ext ] ) ) {
			wp_send_json_error( [ 'message' => 'Niedozwolony typ pliku (dozwolone: ' . implode( ', ', array_keys( AK_Storage::DOC_MIMES ) ) . ').' ] );
		}
		$tmp = self::tmp_from_request();
		if ( ! self::doc_looks_valid( $tmp, $ext ) ) {
			wp_send_json_error( [ 'message' => 'Zawartość pliku nie pasuje do rozszerzenia .' . $ext . '.' ] );
		}

		AK_Storage::ensure_dirs();
		$name = AK_Storage::new_name( pathinfo( $orig, PATHINFO_FILENAME ), $ext );
		$size = filesize( $tmp );
		if ( ! @rename( $tmp, AK_Storage::path( AK_Storage::zone_for( AK_Storage::mode() ), $name ) ) ) {
			wp_send_json_error( [ 'message' => 'Nie udało się zapisać pliku na serwerze.' ] );
		}

		$docs    = AK_Storage::docs( $post->ID );
		$entry   = [
			'file' => $name,
			'name' => $orig,
			'size' => $size,
			'ext'  => $ext,
		];
		$docs[]  = $entry;
		update_post_meta( $post->ID, '_ak_docs', $docs );

		wp_send_json_success( $entry + [
			'size_h' => size_format( $size ),
			'url'    => AK_Storage::doc_url( $post->ID, $entry ),
		] );
	}

	public static function finish() {
		self::guard();

		$title      = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$event      = sanitize_text_field( wp_unslash( $_POST['event'] ?? '' ) );
		$speaker    = sanitize_text_field( wp_unslash( $_POST['speaker'] ?? '' ) );
		$date       = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
		$visibility = AK_Storage::mode();
		$files      = json_decode( wp_unslash( $_POST['files'] ?? '[]' ), true );

		if ( '' === $title || '' === $event ) {
			wp_send_json_error( [ 'message' => 'Tytuł i wydarzenie są wymagane.' ] );
		}
		$d = explode( '-', $date );
		if ( 3 !== count( $d ) || ! checkdate( (int) $d[1], (int) $d[2], (int) $d[0] ) ) {
			wp_send_json_error( [ 'message' => 'Nieprawidłowa data.' ] );
		}
		if ( ! is_array( $files ) || ! $files ) {
			wp_send_json_error( [ 'message' => 'Brak plików.' ] );
		}

		// Walidacja wszystkich części przed zapisem czegokolwiek.
		$parts = [];
		foreach ( $files as $f ) {
			$uid = $f['upload_id'] ?? '';
			$ext = strtolower( (string) ( $f['ext'] ?? '' ) );
			if ( ! self::valid_id( $uid ) || ! isset( AK_Storage::MIMES[ $ext ] ) ) {
				wp_send_json_error( [ 'message' => 'Nieprawidłowy plik (dozwolone: MP3, M4A).' ] );
			}
			$tmp = AK_Storage::dir( 'tmp' ) . '/' . $uid . '.part';
			if ( ! is_file( $tmp ) || ! self::looks_like_audio( $tmp, $ext ) ) {
				wp_send_json_error( [ 'message' => 'Plik nie wygląda na poprawne nagranie ' . strtoupper( $ext ) . '.' ] );
			}
			$parts[] = [
				'tmp'  => $tmp,
				'ext'  => $ext,
				'size' => filesize( $tmp ),
			];
		}

		$post_id = wp_insert_post( [
			'post_type'   => AK_Post_Types::CPT,
			'post_status' => 'publish',
			'post_title'  => $title,
			'post_author' => get_current_user_id(),
		], true );
		if ( is_wp_error( $post_id ) ) {
			wp_send_json_error( [ 'message' => $post_id->get_error_message() ] );
		}

		$zone    = AK_Storage::zone_for( $visibility );
		$entries = [];
		foreach ( $parts as $i => $p ) {
			$name = AK_Storage::new_name( $title, $p['ext'] );
			if ( ! @rename( $p['tmp'], AK_Storage::path( $zone, $name ) ) ) {
				foreach ( $entries as $e ) {
					AK_Storage::delete( $e['file'], $zone );
				}
				wp_delete_post( $post_id, true );
				wp_send_json_error( [ 'message' => 'Nie udało się zapisać pliku na serwerze.' ] );
			}
			$entries[] = [
				'file' => $name,
				'part' => $i + 1,
				'size' => $p['size'],
				'ext'  => $p['ext'],
			];
		}

		update_post_meta( $post_id, '_ak_files', $entries );
		update_post_meta( $post_id, '_ak_date', $date );
		update_post_meta( $post_id, '_ak_speaker', $speaker );
		wp_set_object_terms( $post_id, $event, AK_Post_Types::TAX );

		wp_send_json_success( [
			'post_id'  => $post_id,
			'edit_url' => get_edit_post_link( $post_id, 'raw' ),
		] );
	}
}
