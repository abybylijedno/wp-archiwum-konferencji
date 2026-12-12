<?php
defined( 'ABSPATH' ) || exit;

class AK_Admin {

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
		add_action( 'add_meta_boxes_' . AK_Post_Types::CPT, [ __CLASS__, 'meta_boxes' ] );
		add_action( 'save_post_' . AK_Post_Types::CPT, [ __CLASS__, 'save_meta' ], 10, 2 );
		add_filter( 'manage_' . AK_Post_Types::CPT . '_posts_columns', [ __CLASS__, 'columns' ] );
		add_action( 'manage_' . AK_Post_Types::CPT . '_posts_custom_column', [ __CLASS__, 'column_content' ], 10, 2 );
	}

	/* ---------- menu ---------- */

	public static function menu() {
		$parent = 'edit.php?post_type=' . AK_Post_Types::CPT;
		add_submenu_page( $parent, 'Wgraj nagrania', 'Wgraj nagrania', 'ak_upload', 'ak-upload', [ __CLASS__, 'upload_page' ] );
		add_submenu_page( $parent, 'Ustawienia archiwum', 'Ustawienia', 'manage_options', 'ak-settings', [ __CLASS__, 'settings_page' ] );
	}

	public static function register_settings() {
		register_setting( 'ak_settings', AK_Access::PROTECT_OPTION, [
			'type'              => 'integer',
			'sanitize_callback' => function ( $v ) {
				return $v ? 1 : 0;
			},
			'default'           => 1,
		] );
		register_setting( 'ak_settings', AK_Access::OPTION, [
			'type'              => 'string',
			'sanitize_callback' => function ( $v ) {
				return trim( (string) $v );
			},
			'default'           => '',
		] );
	}

	/* ---------- strona uploadu ---------- */

	public static function assets( $hook ) {
		$on_upload = isset( $_GET['page'] ) && 'ak-upload' === $_GET['page'];
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_edit   = $screen && AK_Post_Types::CPT === $screen->post_type && 'post' === $screen->base;
		if ( ! ( $on_upload || $on_edit ) || ! current_user_can( 'ak_upload' ) ) {
			return;
		}
		AK_Storage::ensure_dirs();

		$events = get_terms( [
			'taxonomy'   => AK_Post_Types::TAX,
			'hide_empty' => false,
			'fields'     => 'names',
		] );
		global $wpdb;
		$speakers = $wpdb->get_col(
			"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_ak_speaker' AND meta_value <> '' ORDER BY meta_value"
		);

		// Fragment mniejszy niż limit PHP (z zapasem na narzut multipart).
		$chunk = (int) max( 256 * 1024, min( 4 * 1024 * 1024, floor( wp_max_upload_size() * 0.8 ) ) );

		wp_enqueue_style( 'ak-upload', AK_URL . 'assets/upload.css', [], ak_asset_ver( 'assets/upload.css' ) );
		wp_enqueue_script( 'ak-core', AK_URL . 'assets/ak-core.js', [], ak_asset_ver( 'assets/ak-core.js' ), true );
		if ( $on_upload ) {
			wp_enqueue_script( 'ak-upload', AK_URL . 'assets/upload.js', [ 'ak-core' ], ak_asset_ver( 'assets/upload.js' ), true );
		} else {
			wp_enqueue_script( 'ak-edit', AK_URL . 'assets/edit.js', [ 'ak-core' ], ak_asset_ver( 'assets/edit.js' ), true );
		}
		wp_localize_script( 'ak-core', 'AK_UPLOAD', [
			'docExts'   => array_keys( AK_Storage::DOC_MIMES ),
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'ak_upload' ),
			'chunk'     => $chunk,
			'events'    => is_wp_error( $events ) ? [] : array_values( $events ),
			'speakers'  => $speakers ? array_values( $speakers ) : [],
			'ffmpegUrl' => 'https://cdn.jsdelivr.net/npm/@ffmpeg/ffmpeg@0.12.10/dist/umd/ffmpeg.js',
			'workerUrl' => 'https://cdn.jsdelivr.net/npm/@ffmpeg/ffmpeg@0.12.10/dist/umd/814.ffmpeg.js',
			'utilUrl'   => 'https://cdn.jsdelivr.net/npm/@ffmpeg/util@0.12.1/dist/umd/index.js',
			'coreUrl'   => 'https://cdn.jsdelivr.net/npm/@ffmpeg/core@0.12.6/dist/esm/ffmpeg-core.js',
			'wasmUrl'   => 'https://cdn.jsdelivr.net/npm/@ffmpeg/core@0.12.6/dist/esm/ffmpeg-core.wasm',
		] );
	}

	public static function upload_page() {
		?>
		<div class="wrap ak-upload">
			<h1>Wgraj nagrania</h1>
			<p>
				Dodaj jeden lub wiele plików (MP3, M4A, WAV, FLAC, OGG, OPUS…). Pliki, które są już lekkim MP3/M4A,
				wchodzą bez zmian. Pozostałe są konwertowane w Twojej przeglądarce do M4A (AAC, mono, 48 kbps). Wszystko, co ma więcej niż 48 kbps, jest przekodowywane.
				Podczas wgrywania zostaw tę kartę otwartą.
			</p>

			<div id="ak-drop" class="ak-drop">
				<p>Przeciągnij pliki tutaj albo</p>
				<button type="button" class="button button-secondary" id="ak-pick">Wybierz pliki</button>
				<input type="file" id="ak-file" multiple hidden accept=".mp3,.m4a,.aac,.mp4,.wav,.flac,.ogg,.opus,.wma,audio/*">
			</div>

			<p>
				<label>
					<input type="checkbox" id="ak-normalize" checked>
					Normalizuj głośność (EBU R128, −16 LUFS). Wymusza ponowne kodowanie każdego pliku, więc trwa dłużej.
				</label>
			</p>

			<div id="ak-bulk" class="ak-bulk" hidden>
				<strong>Ustaw dla wszystkich:</strong>
				<label>Wydarzenie <input type="text" id="ak-bulk-event" list="ak-events"></label>
				<label>Prelegent <input type="text" id="ak-bulk-speaker" list="ak-speakers"></label>
				<label>Data <input type="date" id="ak-bulk-date"></label>
				<button type="button" class="button" id="ak-bulk-apply">Zastosuj</button>
			</div>

			<table class="widefat striped ak-table" id="ak-table" hidden>
				<thead>
					<tr>
						<th>Plik</th>
						<th>Tytuł *</th>
						<th>Wydarzenie *</th>
						<th>Prelegent</th>
						<th>Data *</th>
						<th title="Pliki z tym samym tytułem, wydarzeniem i prelegentem tworzą jedno nagranie z kilkoma częściami">Część</th>
						<th>Stan</th>
						<th></th>
					</tr>
				</thead>
				<tbody></tbody>
			</table>

			<p class="ak-actions" id="ak-actions" hidden>
				<button type="button" class="button button-primary button-hero" id="ak-start">Wgraj</button>
				<progress id="ak-progress" value="0" max="1" hidden></progress>
				<span id="ak-summary"></span>
			</p>
			<div id="ak-notices"></div>

			<datalist id="ak-events"></datalist>
			<datalist id="ak-speakers"></datalist>
		</div>
		<?php
	}

	/* ---------- ustawienia ---------- */

	public static function settings_page() {
		$exposed = AK_Storage::private_dir_exposed();
		?>
		<div class="wrap">
			<h1>Ustawienia archiwum</h1>

			<?php if ( true === $exposed ) : ?>
				<div class="notice notice-error"><p>
					<strong>Uwaga:</strong> katalog z chronionymi nagraniami jest dostępny publicznie
					(serwer ignoruje <code>.htaccess</code>, np. nginx). Hasło chroni wtedy tylko listę, a nie same pliki.
					Skonfiguruj serwer tak, by blokował <code>wp-content/uploads/archiwum/prywatne/</code> i <code>…/tmp/</code>.
				</p></div>
			<?php elseif ( null === $exposed ) : ?>
				<div class="notice notice-warning"><p>Nie udało się sprawdzić, czy katalog z chronionymi plikami jest zablokowany.</p></div>
			<?php else : ?>
				<div class="notice notice-success"><p>Katalog z chronionymi plikami jest poprawnie zablokowany.</p></div>
			<?php endif; ?>

			<?php if ( 'protected' === AK_Storage::mode() && '' === AK_Access::password() ) : ?>
				<div class="notice notice-warning"><p>
					Archiwum jest chronione, ale <strong>hasło jest puste</strong>. Nikt poza zespołem (zalogowanym) nie ma dostępu. Ustaw hasło poniżej.
				</p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'ak_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Dostęp</th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( AK_Access::PROTECT_OPTION ); ?>" value="1" <?php checked( 'protected', AK_Storage::mode() ); ?>>
								Chroń całe archiwum hasłem
							</label>
							<p class="description">Bez hasła nie widać nawet listy nagrań, a pliki są przechowywane w zablokowanym katalogu. Zmiana tego ustawienia przenosi wszystkie pliki.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ak_password">Hasło do archiwum</label></th>
						<td>
							<input type="text" id="ak_password" name="<?php echo esc_attr( AK_Access::OPTION ); ?>"
								value="<?php echo esc_attr( AK_Access::password() ); ?>" class="regular-text" autocomplete="off">
							<p class="description">Jedno hasło dla wszystkich. Zmiana hasła wylogowuje słuchaczy z dostępu do archiwum.</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2>Wyświetlanie na stronie</h2>
			<p>Wstaw na dowolnej stronie shortcode: <code>[archiwum_konferencji]</code>
				(tylko jedno wydarzenie: <code>[archiwum_konferencji wydarzenie="slug"]</code>).</p>
			<p class="description">Jeśli używasz wtyczki cache, wyklucz z cache ciasteczko <code>ak_access</code> albo stronę z archiwum.</p>
		</div>
		<?php
	}

	/* ---------- edycja pojedynczego nagrania ---------- */

	public static function meta_boxes() {
		add_meta_box( 'ak_details', 'Szczegóły nagrania', [ __CLASS__, 'details_box' ], AK_Post_Types::CPT, 'normal', 'high' );
	}

	public static function details_box( $post ) {
		wp_nonce_field( 'ak_save_meta', 'ak_meta_nonce' );
		$date  = get_post_meta( $post->ID, '_ak_date', true );
		$spk   = get_post_meta( $post->ID, '_ak_speaker', true );
		$files = AK_Storage::files( $post->ID );
		$docs  = AK_Storage::docs( $post->ID );

		global $wpdb;
		$speakers = $wpdb->get_col(
			"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_ak_speaker' AND meta_value <> '' ORDER BY meta_value"
		);
		?>
		<p>
			<label for="ak_date"><strong>Data nagrania</strong></label><br>
			<input type="date" id="ak_date" name="ak_date" value="<?php echo esc_attr( $date ); ?>" required>
		</p>
		<p>
			<label for="ak_speaker"><strong>Prelegent</strong></label><br>
			<input type="text" id="ak_speaker" name="ak_speaker" list="ak-speakers-list" value="<?php echo esc_attr( $spk ); ?>" class="regular-text">
			<datalist id="ak-speakers-list">
				<?php foreach ( $speakers as $s ) : ?>
					<option value="<?php echo esc_attr( $s ); ?>">
				<?php endforeach; ?>
			</datalist>
		</p>

		<div id="ak-edit" data-post="<?php echo (int) $post->ID; ?>">
			<h4>Pliki (części)</h4>
			<table class="widefat striped">
				<thead><tr><th>Część</th><th>Plik</th><th>Odsłuch</th><th>Usuń</th></tr></thead>
				<tbody id="ak-files-body">
				<?php if ( ! $files ) : ?>
					<tr id="ak-files-none"><td colspan="4">Brak plików.</td></tr>
				<?php endif; ?>
				<?php foreach ( $files as $f ) : ?>
					<tr>
						<td><input type="number" min="1" style="width:4em" name="ak_files[<?php echo esc_attr( $f['file'] ); ?>][part]" value="<?php echo (int) $f['part']; ?>"></td>
						<td><?php echo esc_html( $f['file'] ); ?> (<?php echo esc_html( size_format( $f['size'] ) ); ?>)</td>
						<td><audio controls preload="none" src="<?php echo esc_url( AK_Storage::url( $post->ID, $f ) ); ?>"></audio></td>
						<td><input type="checkbox" name="ak_files[<?php echo esc_attr( $f['file'] ); ?>][delete]" value="1"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">Kolejność części ustalają numery (zmiany zapisują się po kliknięciu „Aktualizuj”).</p>

			<div class="ak-add">
				<strong>Dodaj kolejną część</strong>
				<p>
					<input type="file" id="ak-part-file" multiple accept=".mp3,.m4a,.aac,.mp4,.wav,.flac,.ogg,.opus,.wma,audio/*">
					<label>
						<input type="checkbox" id="ak-normalize" checked>
						Normalizuj głośność (wymusza ponowne kodowanie)
					</label>
				</p>
				<p class="description">Plik jest konwertowany w przeglądarce (jak przy „Wgraj nagrania”) i zapisuje się od razu jako kolejna część. Zostaw kartę otwartą do końca.</p>
				<ul id="ak-part-log" class="ak-log"></ul>
			</div>

			<h4>Materiały dodatkowe</h4>
			<table class="widefat striped">
				<thead><tr><th>Plik</th><th>Rozmiar</th><th>Usuń</th></tr></thead>
				<tbody id="ak-docs-body">
				<?php if ( ! $docs ) : ?>
					<tr id="ak-docs-none"><td colspan="3">Brak materiałów.</td></tr>
				<?php endif; ?>
				<?php foreach ( $docs as $d ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( AK_Storage::doc_url( $post->ID, $d ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $d['name'] ); ?></a></td>
						<td><?php echo esc_html( size_format( $d['size'] ) ); ?></td>
						<td><input type="checkbox" name="ak_docs[<?php echo esc_attr( $d['file'] ); ?>][delete]" value="1"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<div class="ak-add">
				<strong>Dodaj materiały (np. PDF z konferencji)</strong>
				<p><input type="file" id="ak-doc-file" multiple accept=".<?php echo esc_attr( implode( ',.', array_keys( AK_Storage::DOC_MIMES ) ) ); ?>"></p>
				<p class="description">Dozwolone: <?php echo esc_html( implode( ', ', array_keys( AK_Storage::DOC_MIMES ) ) ); ?>. Zapisuje się od razu. Usunięcie wymaga zaznaczenia „Usuń” i kliknięcia „Aktualizuj”.</p>
				<ul id="ak-doc-log" class="ak-log"></ul>
			</div>
		</div>
		<?php
	}

	public static function save_meta( $post_id, $post ) {
		if ( ! isset( $_POST['ak_meta_nonce'] ) || ! wp_verify_nonce( $_POST['ak_meta_nonce'], 'ak_save_meta' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$date = sanitize_text_field( wp_unslash( $_POST['ak_date'] ?? '' ) );
		$d    = explode( '-', $date );
		if ( 3 === count( $d ) && checkdate( (int) $d[1], (int) $d[2], (int) $d[0] ) ) {
			update_post_meta( $post_id, '_ak_date', $date );
		}
		update_post_meta( $post_id, '_ak_speaker', sanitize_text_field( wp_unslash( $_POST['ak_speaker'] ?? '' ) ) );

		$posted = isset( $_POST['ak_files'] ) && is_array( $_POST['ak_files'] ) ? wp_unslash( $_POST['ak_files'] ) : [];
		$keep   = [];
		foreach ( AK_Storage::files( $post_id ) as $f ) {
			$p = $posted[ $f['file'] ] ?? null;
			if ( is_array( $p ) && ! empty( $p['delete'] ) ) {
				AK_Storage::delete( $f['file'] );
				continue;
			}
			if ( is_array( $p ) && isset( $p['part'] ) ) {
				$f['part'] = max( 1, (int) $p['part'] );
			}
			$keep[] = $f;
		}
		usort( $keep, function ( $a, $b ) {
			return $a['part'] <=> $b['part'];
		} );
		foreach ( $keep as $i => &$f ) {
			$f['part'] = $i + 1;
		}
		unset( $f );

		update_post_meta( $post_id, '_ak_files', $keep );

		$posted_docs = isset( $_POST['ak_docs'] ) && is_array( $_POST['ak_docs'] ) ? wp_unslash( $_POST['ak_docs'] ) : [];
		$docs_keep   = [];
		foreach ( AK_Storage::docs( $post_id ) as $d ) {
			$p = $posted_docs[ $d['file'] ] ?? null;
			if ( is_array( $p ) && ! empty( $p['delete'] ) ) {
				AK_Storage::delete( $d['file'] );
				continue;
			}
			$docs_keep[] = $d;
		}
		update_post_meta( $post_id, '_ak_docs', $docs_keep );
	}

	/* ---------- lista nagrań ---------- */

	public static function columns( $cols ) {
		$out = [];
		foreach ( $cols as $k => $v ) {
			if ( 'date' === $k ) {
				continue;
			}
			$out[ $k ] = $v;
		}
		$out['ak_speaker'] = 'Prelegent';
		$out['ak_date']    = 'Data nagrania';
		$out['ak_parts']   = 'Części';
		return $out;
	}

	public static function column_content( $col, $post_id ) {
		switch ( $col ) {
			case 'ak_speaker':
				echo esc_html( get_post_meta( $post_id, '_ak_speaker', true ) );
				break;
			case 'ak_date':
				$d = get_post_meta( $post_id, '_ak_date', true );
				echo $d ? esc_html( date_i18n( 'j F Y', strtotime( $d ) ) ) : '';
				break;
			case 'ak_parts':
				echo (int) count( AK_Storage::files( $post_id ) );
				break;
		}
	}
}
