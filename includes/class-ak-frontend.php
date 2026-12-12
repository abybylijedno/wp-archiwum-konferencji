<?php
defined( 'ABSPATH' ) || exit;

class AK_Frontend {

	public static function init() {
		add_shortcode( 'archiwum_konferencji', [ __CLASS__, 'shortcode' ] );
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( [ 'wydarzenie' => '' ], $atts, 'archiwum_konferencji' );

		wp_enqueue_style( 'ak-frontend', AK_URL . 'assets/frontend.css', [], ak_asset_ver( 'assets/frontend.css' ) );
		wp_enqueue_script( 'ak-frontend', AK_URL . 'assets/frontend.js', [], ak_asset_ver( 'assets/frontend.js' ), true );

		$has_access = AK_Access::has_access();
		if ( 'protected' === AK_Storage::mode() && ! $has_access ) {
			ob_start();
			echo '<div class="ak-archive" id="archiwum-konferencji">';
			self::password_form();
			echo '</div>';
			return ob_get_clean();
		}

		$args = [
			'post_type'   => AK_Post_Types::CPT,
			'post_status' => 'publish',
			'numberposts' => -1,
			'meta_key'    => '_ak_date',
			'orderby'     => 'meta_value',
			'order'       => 'ASC',
		];
		if ( '' !== $atts['wydarzenie'] ) {
			$args['tax_query'] = [ [
				'taxonomy' => AK_Post_Types::TAX,
				'field'    => 'slug',
				'terms'    => sanitize_title( $atts['wydarzenie'] ),
			] ];
		}
		$posts = get_posts( $args );
		if ( ! $posts ) {
			return '<p class="ak-empty">Archiwum jest na razie puste.</p>';
		}

		// Grupowanie po wydarzeniu; najnowsze wydarzenia na górze, nagrania w obrębie wydarzenia chronologicznie.
		$groups = [];
		foreach ( $posts as $p ) {
			$terms = get_the_terms( $p, AK_Post_Types::TAX );
			$term  = $terms && ! is_wp_error( $terms ) ? $terms[0] : null;
			$key   = $term ? $term->term_id : 0;
			$date  = (string) get_post_meta( $p->ID, '_ak_date', true );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [ 'name' => $term ? $term->name : 'Inne', 'latest' => '', 'posts' => [] ];
			}
			$groups[ $key ]['posts'][] = $p;
			if ( $date > $groups[ $key ]['latest'] ) {
				$groups[ $key ]['latest'] = $date;
			}
		}
		uasort( $groups, function ( $a, $b ) {
			return strcmp( $b['latest'], $a['latest'] );
		} );

		ob_start();
		echo '<div class="ak-archive" id="archiwum-konferencji">';

		echo '<input type="search" class="ak-filter" placeholder="Szukaj: tytuł, prelegent, wydarzenie…" aria-label="Szukaj w archiwum">';

		$first = true;
		foreach ( $groups as $g ) {
			printf(
				'<details class="ak-event"%s><summary><span class="ak-event-name">%s</span> <span class="ak-count">%s</span></summary>',
				$first ? ' open' : '',
				esc_html( $g['name'] ),
				esc_html( self::count_label( count( $g['posts'] ) ) )
			);
			$first = false;
			foreach ( $g['posts'] as $p ) {
				self::render_recording( $p, $g['name'], $has_access );
			}
			echo '</details>';
		}
		echo '<p class="ak-nomatch" hidden>Nic nie znaleziono.</p>';
		echo '</div>';
		return ob_get_clean();
	}

	private static function count_label( $n ) {
		if ( 1 === $n ) {
			return '1 nagranie';
		}
		$last = $n % 10;
		$tens = $n % 100;
		if ( $last >= 2 && $last <= 4 && ( $tens < 12 || $tens > 14 ) ) {
			return $n . ' nagrania';
		}
		return $n . ' nagrań';
	}

	private static function password_form() {
		$error = isset( $_GET['ak_err'] );
		$here  = ( is_ssl() ? 'https://' : 'http://' ) . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '/' );
		?>
		<form class="ak-unlock" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ak_unlock">
			<input type="hidden" name="ak_redirect" value="<?php echo esc_url( $here ); ?>">
			<label for="ak-pw">🔒 Archiwum jest chronione hasłem. Podaj hasło, aby zobaczyć nagrania.</label>
			<span class="ak-unlock-row">
				<input type="password" id="ak-pw" name="ak_password" placeholder="Hasło" autocomplete="current-password" required>
				<button type="submit">Odblokuj</button>
			</span>
			<?php if ( $error ) : ?>
				<span class="ak-error" role="alert">Nieprawidłowe hasło.</span>
			<?php endif; ?>
		</form>
		<?php
	}

	private static function render_recording( $p, $event_name, $has_access ) {
		$speaker = (string) get_post_meta( $p->ID, '_ak_speaker', true );
		$date    = (string) get_post_meta( $p->ID, '_ak_date', true );
		$files   = AK_Storage::files( $p->ID );
		$total   = count( $files );

		$meta = array_filter( [
			$speaker,
			$date ? date_i18n( 'j F Y', strtotime( $date ) ) : '',
		] );

		$search = mb_strtolower( $p->post_title . ' ' . $speaker . ' ' . $event_name );
		printf( '<article class="ak-rec" data-search="%s">', esc_attr( $search ) );
		printf( '<h3 class="ak-title">%s</h3>', esc_html( $p->post_title ) );
		if ( $meta ) {
			echo '<p class="ak-meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>';
		}

		foreach ( $files as $f ) {
			$title_part = $total > 1 ? sprintf( 'Część %d/%d', $f['part'], $total ) : '';
			$dl_name    = sanitize_file_name( $p->post_title . ( $total > 1 ? ' cz' . $f['part'] : '' ) ) . '.' . $f['ext'];
			echo '<div class="ak-part">';
			if ( $title_part ) {
				echo '<span class="ak-part-label">' . esc_html( $title_part ) . '</span>';
			}
			printf(
				'<audio controls preload="none" src="%s"></audio>',
				esc_url( AK_Storage::url( $p->ID, $f ) )
			);
			printf(
				'<a class="ak-dl" href="%s" download="%s">Pobierz (%s)</a>',
				esc_url( AK_Storage::url( $p->ID, $f, true ) ),
				esc_attr( $dl_name ),
				esc_html( size_format( $f['size'], 0 ) )
			);
			echo '</div>';
		}

		$docs = AK_Storage::docs( $p->ID );
		if ( $docs ) {
			echo '<ul class="ak-docs"><li class="ak-docs-label">Materiały:</li>';
			foreach ( $docs as $d ) {
				printf(
					'<li><a href="%s" target="_blank" rel="noopener">%s (%s)</a></li>',
					esc_url( AK_Storage::doc_url( $p->ID, $d ) ),
					esc_html( $d['name'] ),
					esc_html( size_format( $d['size'], 0 ) )
				);
			}
			echo '</ul>';
		}
		echo '</article>';
	}
}
