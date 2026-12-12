<?php
defined( 'ABSPATH' ) || exit;

class AK_Post_Types {

	const CPT  = 'ak_nagranie';
	const TAX  = 'ak_wydarzenie';
	const ROLE = 'ak_nagrywajacy';

	public static function init() {
		add_action( 'init', [ __CLASS__, 'register' ] );
		add_action( 'before_delete_post', [ 'AK_Storage', 'delete_all_for_post' ] );
	}

	/** Uprawnienia typu wpisu (capability_type = ak_nagranie / ak_nagrania). */
	public static function caps() {
		return [
			'edit_ak_nagrania',
			'edit_others_ak_nagrania',
			'edit_private_ak_nagrania',
			'edit_published_ak_nagrania',
			'publish_ak_nagrania',
			'read_private_ak_nagrania',
			'delete_ak_nagrania',
			'delete_others_ak_nagrania',
			'delete_private_ak_nagrania',
			'delete_published_ak_nagrania',
		];
	}

	public static function register() {
		register_post_type( self::CPT, [
			'labels'              => [
				'name'          => 'Archiwum konferencji',
				'singular_name' => 'Nagranie',
				'menu_name'     => 'Archiwum',
				'all_items'     => 'Wszystkie nagrania',
				'edit_item'     => 'Edytuj nagranie',
				'search_items'  => 'Szukaj nagrań',
				'not_found'     => 'Brak nagrań.',
			],
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_rest'        => false,
			'menu_icon'           => 'dashicons-format-audio',
			'menu_position'       => 25,
			'supports'            => [ 'title' ],
			'capability_type'     => [ 'ak_nagranie', 'ak_nagrania' ],
			'map_meta_cap'        => true,
			// Nagrania dodaje się przez "Wgraj nagrania", nie przez standardowe "Dodaj nowe".
			'capabilities'        => [ 'create_posts' => 'do_not_allow' ],
		] );

		register_taxonomy( self::TAX, self::CPT, [
			'labels'            => [
				'name'          => 'Wydarzenia',
				'singular_name' => 'Wydarzenie',
				'all_items'     => 'Wszystkie wydarzenia',
				'edit_item'     => 'Edytuj wydarzenie',
				'add_new_item'  => 'Dodaj wydarzenie',
				'search_items'  => 'Szukaj wydarzeń',
				'menu_name'     => 'Wydarzenia',
			],
			'public'            => false,
			'show_ui'           => true,
			'show_admin_column' => true,
			'hierarchical'      => false,
			'show_in_rest'      => false,
			'rewrite'           => false,
			'capabilities'      => [
				'manage_terms' => 'edit_ak_nagrania',
				'edit_terms'   => 'edit_ak_nagrania',
				'delete_terms' => 'edit_ak_nagrania',
				'assign_terms' => 'edit_ak_nagrania',
			],
		] );
	}

	/** Rola "Nagrywający": wgrywa i edytuje nagrania, nic więcej. */
	public static function install_roles() {
		$caps = array_fill_keys( self::caps(), true );
		$caps['read']      = true;
		$caps['ak_upload'] = true;

		remove_role( self::ROLE );
		add_role( self::ROLE, 'Nagrywający', $caps );

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_merge( self::caps(), [ 'ak_upload' ] ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}
}
