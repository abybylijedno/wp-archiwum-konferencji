<?php
/**
 * Minimalne atrapy WordPressa, wystarczające do testowania logiki wtyczki bez WP.
 * Stan trzyma $GLOBALS['__wp']; wp_reset() przywraca czysty stan przed każdym testem.
 * Funkcje, które w WP kończą żądanie (wp_send_json_*, wp_safe_redirect), rzucają wyjątek.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'COOKIEPATH', '/' );
define( 'COOKIE_DOMAIN', false );

class WP_Error {
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
}

/** Odpowiednik wp_send_json_*: w WP kończy żądanie, tu przerywa test wyjątkiem z odpowiedzią. */
class WPJsonResponse extends Exception {
	public $success;
	public $data;
	public $status;
	public function __construct( $success, $data, $status ) {
		parent::__construct( $success ? 'json success' : 'json error' );
		$this->success = $success;
		$this->data    = $data;
		$this->status  = $status;
	}
}

class WPRedirect extends Exception {
	public $url;
	public function __construct( $url ) {
		parent::__construct( 'redirect' );
		$this->url = $url;
	}
}

/* ---------- stan ---------- */

function wp_rrmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $f ) {
		if ( '.' === $f || '..' === $f ) {
			continue;
		}
		$p = $dir . '/' . $f;
		is_dir( $p ) && ! is_link( $p ) ? wp_rrmdir( $p ) : unlink( $p );
	}
	rmdir( $dir );
}

function wp_reset() {
	global $__wp;
	if ( isset( $__wp['dir'] ) ) {
		wp_rrmdir( $__wp['dir'] );
	}
	$dir = sys_get_temp_dir() . '/ak-test-' . bin2hex( random_bytes( 4 ) );
	mkdir( $dir . '/uploads', 0777, true );
	$__wp = [
		'dir'          => $dir,
		'options'      => [],
		'meta'         => [],
		'posts'        => [],
		'terms'        => [],
		'term_ids'     => [],
		'caps'         => [],
		'actions'      => [],
		'next_id'      => 100,
		'status'       => null,
		'screen'       => null,
		'bad_nonce'    => false,
		'ignore_htaccess' => false,
	];
	$_POST = $_GET = $_FILES = $_COOKIE = [];
	unset( $_SERVER['HTTP_RANGE'] );
}

/** Nadaje bieżącemu "użytkownikowi" uprawnienia (np. [ 'ak_upload', 'edit_post' ]). */
function wp_grant( array $caps ) {
	global $__wp;
	$__wp['caps'] = array_fill_keys( $caps, true );
}

function current_user_can( $cap, ...$args ) {
	global $__wp;
	return ! empty( $__wp['caps'][ $cap ] );
}

/* ---------- hooki i opcje ---------- */

function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	global $__wp;
	$__wp['actions'][ $hook ][] = $cb;
}
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	add_action( $hook, $cb, $prio, $args );
}
function wp_do_action( $hook, ...$args ) {
	global $__wp;
	foreach ( $__wp['actions'][ $hook ] ?? [] as $cb ) {
		call_user_func_array( $cb, $args );
	}
}

function get_option( $key, $default = false ) {
	global $__wp;
	return array_key_exists( $key, $__wp['options'] ) ? $__wp['options'][ $key ] : $default;
}
function add_option( $key, $value ) {
	global $__wp;
	$__wp['options'][ $key ] = $value;
	wp_do_action( 'add_option_' . $key, $key, $value );
	return true;
}
function update_option( $key, $value ) {
	global $__wp;
	if ( ! array_key_exists( $key, $__wp['options'] ) ) {
		return add_option( $key, $value );
	}
	$old = $__wp['options'][ $key ];
	if ( $old === $value ) {
		return false;
	}
	$__wp['options'][ $key ] = $value;
	wp_do_action( 'update_option_' . $key, $old, $value );
	return true;
}

/* ---------- wpisy, meta, terminy ---------- */

function wp_insert_post( $args, $wp_error = false ) {
	global $__wp;
	$id = $__wp['next_id']++;
	$__wp['posts'][ $id ] = (object) ( $args + [
		'ID'          => $id,
		'post_status' => 'publish',
		'post_title'  => '',
		'post_type'   => 'post',
		'post_author' => 0,
	] );
	$__wp['posts'][ $id ]->ID = $id;
	return $id;
}
function get_post( $id ) {
	global $__wp;
	return $__wp['posts'][ (int) $id ] ?? null;
}
function get_post_type( $id ) {
	$p = get_post( $id );
	return $p ? $p->post_type : false;
}
function wp_delete_post( $id, $force = false ) {
	global $__wp;
	$p = get_post( $id );
	unset( $__wp['posts'][ $id ], $__wp['meta'][ $id ], $__wp['terms'][ $id ] );
	return $p;
}
function get_posts( $args = [] ) {
	global $__wp;
	$out = [];
	foreach ( $__wp['posts'] as $p ) {
		if ( isset( $args['post_type'] ) && $p->post_type !== $args['post_type'] ) {
			continue;
		}
		$status = $args['post_status'] ?? 'publish';
		if ( 'any' !== $status && $p->post_status !== $status ) {
			continue;
		}
		if ( ! empty( $args['tax_query'][0]['terms'] ) ) {
			$slugs = array_map( function ( $t ) {
				return $t->slug;
			}, $__wp['terms'][ $p->ID ] ?? [] );
			if ( ! in_array( $args['tax_query'][0]['terms'], $slugs, true ) ) {
				continue;
			}
		}
		$out[] = $p;
	}
	if ( isset( $args['meta_key'] ) ) {
		$k = $args['meta_key'];
		usort( $out, function ( $a, $b ) use ( $k ) {
			return strcmp( (string) get_post_meta( $a->ID, $k, true ), (string) get_post_meta( $b->ID, $k, true ) );
		} );
	}
	if ( ( $args['fields'] ?? '' ) === 'ids' ) {
		return array_map( function ( $p ) {
			return $p->ID;
		}, $out );
	}
	return $out;
}
function get_post_meta( $id, $key = '', $single = false ) {
	global $__wp;
	$has = isset( $__wp['meta'][ $id ] ) && array_key_exists( $key, $__wp['meta'][ $id ] );
	if ( $single ) {
		return $has ? $__wp['meta'][ $id ][ $key ] : '';
	}
	return $has ? [ $__wp['meta'][ $id ][ $key ] ] : [];
}
function update_post_meta( $id, $key, $value ) {
	global $__wp;
	$__wp['meta'][ $id ][ $key ] = $value;
	return true;
}
function wp_set_object_terms( $id, $term, $taxonomy ) {
	global $__wp;
	$name = (string) $term;
	if ( ! isset( $__wp['term_ids'][ $name ] ) ) {
		$__wp['term_ids'][ $name ] = count( $__wp['term_ids'] ) + 1;
	}
	$__wp['terms'][ $id ] = [ (object) [
		'term_id' => $__wp['term_ids'][ $name ],
		'name'    => $name,
		'slug'    => sanitize_title( $name ),
	] ];
	return [ $__wp['term_ids'][ $name ] ];
}
function get_the_terms( $post, $taxonomy ) {
	global $__wp;
	$id = is_object( $post ) ? $post->ID : $post;
	return $__wp['terms'][ $id ] ?? false;
}
function get_terms( $args = [] ) {
	global $__wp;
	return array_keys( $__wp['term_ids'] );
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}

/* ---------- sanitizacja i formatowanie ---------- */

function absint( $v ) {
	return abs( (int) $v );
}
function wp_unslash( $v ) {
	return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v );
}
function remove_accents( $s ) {
	return strtr( $s, [
		'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
		'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
	] );
}
function sanitize_title( $s ) {
	$s = strtolower( remove_accents( (string) $s ) );
	return trim( preg_replace( '/[^a-z0-9]+/', '-', $s ), '-' );
}
function sanitize_file_name( $s ) {
	$s = preg_replace( '/[^\p{L}\p{N}._-]+/u', '-', (string) $s );
	return trim( $s, '-' );
}
function sanitize_text_field( $s ) {
	return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
}
function size_format( $bytes, $decimals = 0 ) {
	$units = [ 'GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024 ];
	foreach ( $units as $u => $n ) {
		if ( $bytes >= $n ) {
			return number_format( $bytes / $n, $decimals ) . ' ' . $u;
		}
	}
	return $bytes . ' B';
}
function wp_generate_password( $len = 12, $special = true, $extra = false ) {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out   = '';
	for ( $i = 0; $i < $len; $i++ ) {
		$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
	}
	return $out;
}
function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	return array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) );
}
function date_i18n( $format, $ts = false ) {
	return date( $format, $ts ? $ts : time() );
}

/* ---------- escapowanie i URL-e ---------- */

function esc_attr( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function esc_html( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function esc_url_raw( $s ) {
	return (string) $s;
}
function home_url( $path = '' ) {
	return 'http://example.test' . $path;
}
function admin_url( $path = '' ) {
	return 'http://example.test/wp-admin/' . $path;
}
function add_query_arg( $key, $value = null, $url = null ) {
	if ( is_array( $key ) ) {
		$args = $key;
		$url  = (string) $value;
	} else {
		$args = [ $key => $value ];
	}
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
}
function remove_query_arg( $key, $url = '' ) {
	$parts = explode( '?', $url, 2 );
	if ( 2 !== count( $parts ) ) {
		return $url;
	}
	parse_str( $parts[1], $q );
	foreach ( (array) $key as $k ) {
		unset( $q[ $k ] );
	}
	return $parts[0] . ( $q ? '?' . http_build_query( $q ) : '' );
}
function get_edit_post_link( $id, $context = 'display' ) {
	return 'http://example.test/wp-admin/post.php?post=' . $id . '&action=edit';
}
function is_ssl() {
	return false;
}
function wp_validate_redirect( $url, $fallback = '' ) {
	return 0 === strpos( $url, 'http://example.test' ) ? $url : $fallback;
}
function wp_safe_redirect( $url ) {
	throw new WPRedirect( $url );
}

/* ---------- AJAX / żądanie ---------- */

function wp_send_json_success( $data = null, $status = null ) {
	throw new WPJsonResponse( true, $data, $status );
}
function wp_send_json_error( $data = null, $status = null ) {
	throw new WPJsonResponse( false, $data, $status );
}
function check_ajax_referer( $action, $field ) {
	global $__wp;
	if ( $__wp['bad_nonce'] ) {
		throw new WPJsonResponse( false, 'bad nonce', 403 );
	}
	return 1;
}
function wp_verify_nonce( $nonce, $action ) {
	global $__wp;
	return ! $__wp['bad_nonce'];
}
function wp_create_nonce( $action ) {
	return 'nonce';
}
function wp_nonce_field( $action, $name ) {
	echo '<input type="hidden" name="' . $name . '" value="nonce">';
}
function get_current_user_id() {
	return 1;
}
function status_header( $code ) {
	global $__wp;
	$__wp['status'] = $code;
}
function nocache_headers() {}
function wp_salt( $scheme = 'auth' ) {
	return 'test-salt-' . $scheme;
}

/* ---------- pliki ---------- */

function wp_upload_dir() {
	global $__wp;
	return [
		'basedir' => $__wp['dir'] . '/uploads',
		'baseurl' => 'http://example.test/wp-content/uploads',
	];
}
function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || mkdir( $dir, 0777, true );
}
function wp_max_upload_size() {
	return 8 * 1048576;
}

/**
 * Odpowiednik żądania HTTP do własnej strony: serwuje pliki z katalogu uploads,
 * a katalogi z .htaccess blokuje (jak Apache), chyba że $__wp['ignore_htaccess'] (jak nginx).
 */
function wp_remote_get( $url, $args = [] ) {
	global $__wp;
	$prefix = 'http://example.test/wp-content/uploads';
	if ( 0 !== strpos( $url, $prefix ) ) {
		return new WP_Error( 'http', 'unsupported' );
	}
	$rel  = substr( $url, strlen( $prefix ) );
	$path = $__wp['dir'] . '/uploads' . $rel;
	$dir  = dirname( $path );
	if ( ! $__wp['ignore_htaccess'] && file_exists( $dir . '/.htaccess' ) ) {
		return [ 'code' => 403, 'body' => '' ];
	}
	return is_file( $path ) ? [ 'code' => 200, 'body' => file_get_contents( $path ) ] : [ 'code' => 404, 'body' => '' ];
}
function wp_remote_retrieve_response_code( $r ) {
	return $r['code'];
}
function wp_remote_retrieve_body( $r ) {
	return $r['body'];
}

/* ---------- rejestracje, kolejkowanie, panel (nie mają znaczenia dla logiki) ---------- */

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}
function plugin_dir_url( $file ) {
	return 'http://example.test/wp-content/plugins/archiwum-konferencji/';
}
function register_activation_hook( $file, $cb ) {}
function register_post_type( $name, $args = [] ) {}
function register_taxonomy( $name, $type, $args = [] ) {}
function register_setting( $group, $name, $args = [] ) {}
function add_role( $role, $name, $caps = [] ) {}
function remove_role( $role ) {}
function get_role( $role ) {
	return null;
}
function add_shortcode( $tag, $cb ) {}
function add_meta_box( ...$args ) {}
function add_submenu_page( ...$args ) {}
function add_settings_error( ...$args ) {
	global $__wp;
	$__wp['settings_errors'][] = $args;
}
function settings_fields( $group ) {}
function submit_button() {}
function checked( $a, $b = true, $echo = true ) {
	$r = (string) $a === (string) $b ? ' checked="checked"' : '';
	if ( $echo ) {
		echo $r;
	}
	return $r;
}
function wp_enqueue_style( ...$args ) {}
function wp_enqueue_script( ...$args ) {}
function wp_localize_script( ...$args ) {}
function get_current_screen() {
	global $__wp;
	return $__wp['screen'];
}
