<?php
/**
 * Plugin Name: Archiwum konferencji
 * Description: Archiwum nagrań audio z konferencji: wsadowy upload (z konwersją w przeglądarce), grupowanie po wydarzeniach i częściach, opcjonalne hasło współdzielone.
 * Version: 0.1.6
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Text Domain: archiwum-konferencji
 */

defined( 'ABSPATH' ) || exit;

define( 'AK_VERSION', '0.1.6' );
define( 'AK_DIR', plugin_dir_path( __FILE__ ) );
define( 'AK_URL', plugin_dir_url( __FILE__ ) );

/** Wersja zasobu zależna od daty pliku, żeby przeglądarka nie trzymała starego JS/CSS po aktualizacji. */
function ak_asset_ver( $relative_path ) {
	$mtime = @filemtime( AK_DIR . $relative_path );
	return AK_VERSION . ( $mtime ? '.' . $mtime : '' );
}

require_once AK_DIR . 'includes/class-ak-storage.php';
require_once AK_DIR . 'includes/class-ak-post-types.php';
require_once AK_DIR . 'includes/class-ak-access.php';
require_once AK_DIR . 'includes/class-ak-stream.php';
require_once AK_DIR . 'includes/class-ak-upload.php';
require_once AK_DIR . 'includes/class-ak-admin.php';
require_once AK_DIR . 'includes/class-ak-frontend.php';

register_activation_hook( __FILE__, function () {
	AK_Post_Types::register();
	AK_Post_Types::install_roles();
	AK_Storage::ensure_dirs();
} );

AK_Post_Types::init();
AK_Access::init();
AK_Stream::init();
AK_Upload::init();
AK_Admin::init();
AK_Frontend::init();
