<?php
defined( 'ABSPATH' ) || exit;

/** Jedno współdzielone hasło dla nagrań oznaczonych jako "chronione". */
class AK_Access {

	const COOKIE = 'ak_access';
	const OPTION         = 'ak_password';
	const PROTECT_OPTION = 'ak_protect_all';
	const ZONE_VERSION   = '2';

	public static function init() {
		add_action( 'admin_post_nopriv_ak_unlock', [ __CLASS__, 'unlock' ] );
		add_action( 'admin_post_ak_unlock', [ __CLASS__, 'unlock' ] );
		add_action( 'update_option_' . self::PROTECT_OPTION, [ __CLASS__, 'on_protect_change' ] );
		add_action( 'add_option_' . self::PROTECT_OPTION, [ __CLASS__, 'on_protect_change' ] );
		add_action( 'init', [ __CLASS__, 'maybe_migrate' ], 20 );
	}

	/** Zmiana trybu przenosi wszystkie pliki między katalogiem publicznym a prywatnym. */
	public static function on_protect_change() {
		$failed = AK_Storage::reconcile();
		if ( $failed && function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'ak_settings', 'ak_move', 'Nie udało się przenieść plików: ' . $failed . '. Sprawdź uprawnienia katalogu uploads/archiwum.', 'error' );
		}
	}

	/** Po aktualizacji z wersji z hasłem per nagranie: ułóż wszystkie pliki zgodnie z trybem globalnym. */
	public static function maybe_migrate() {
		if ( get_option( 'ak_zone_version' ) === self::ZONE_VERSION ) {
			return;
		}
		AK_Storage::reconcile();
		update_option( 'ak_zone_version', self::ZONE_VERSION );
	}

	public static function password() {
		return (string) get_option( self::OPTION, '' );
	}

	private static function token() {
		return hash_hmac( 'sha256', self::password(), wp_salt( 'auth' ) );
	}

	public static function has_access() {
		if ( current_user_can( 'ak_upload' ) ) {
			return true;
		}
		if ( '' === self::password() || empty( $_COOKIE[ self::COOKIE ] ) ) {
			return false;
		}
		return hash_equals( self::token(), (string) $_COOKIE[ self::COOKIE ] );
	}

	public static function unlock() {
		$given = isset( $_POST['ak_password'] ) ? (string) wp_unslash( $_POST['ak_password'] ) : '';
		$back  = isset( $_POST['ak_redirect'] ) ? esc_url_raw( wp_unslash( $_POST['ak_redirect'] ) ) : '';
		$back  = wp_validate_redirect( $back, home_url( '/' ) );
		$back  = remove_query_arg( 'ak_err', $back );

		$real = self::password();
		if ( '' !== $real && hash_equals( $real, $given ) ) {
			setcookie( self::COOKIE, self::token(), [
				'expires'  => time() + 30 * DAY_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			] );
			wp_safe_redirect( $back . '#archiwum-konferencji' );
			exit;
		}

		usleep( 700000 ); // spowalnia zgadywanie hasła
		wp_safe_redirect( add_query_arg( 'ak_err', 1, $back ) . '#archiwum-konferencji' );
		exit;
	}
}
