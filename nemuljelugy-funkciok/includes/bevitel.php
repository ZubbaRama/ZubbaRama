<?php
/**
 * Versek bevitele és szerkesztése a [versek_bevitele] oldalon.
 *
 * - Új vers: cím, kategória, témák, szöveg -> egy Vers blokk (sortörések, behúzások megmaradnak).
 * - Saját verseim: piszkozatok és közzétett versek listája, címkereséssel.
 * - Szerkesztés (?vb_edit=ID): ugyanaz az egyszerű űrlap kitöltve; cím, szöveg, kategória,
 *   témák módosítható, piszkozat közzétehető, közzétett vers visszavehető piszkozatba.
 * - A vers oldalán bejelentkezve "Vers szerkesztése" link.
 *
 * Szerkesztéskor csak az első Vers blokk szövege cserélődik, minden más (aláírás-bekezdés,
 * képek) változatlan marad. Kiemelés: **vastag**, *dőlt*.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/* -------------------------------------------------------------
 * Szöveg <-> Vers blokk
 * ------------------------------------------------------------- */

/** Plain text (with **bold** / *italic* marks) -> safe HTML for inside <pre>. */
function vb_text_to_verse_html( $text ) {
	$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
	$lines = array_map( 'rtrim', explode( "\n", $text ) );
	$html  = esc_html( trim( implode( "\n", $lines ), "\n" ) );
	// Emphasis marks never cross a line break, so a stray "*" cannot swallow half the poem.
	$html = preg_replace( '~\*\*\*([^*\n]+?)\*\*\*~u', '<strong><em>$1</em></strong>', $html );
	$html = preg_replace( '~\*\*([^*\n]+?)\*\*~u', '<strong>$1</strong>', $html );
	$html = preg_replace( '~(?<![*\w])\*([^*\n]+?)\*(?![*\w])~u', '<em>$1</em>', $html );
	return $html;
}

/** HTML inside a Verse block -> plain text with **bold** / *italic* marks. */
function vb_verse_html_to_text( $html ) {
	$html = preg_replace( '~<br\s*/?>~i', "\n", $html );
	$html = preg_replace( '~<(strong|em|b|i)>\s*</\1>~i', '', $html );
	// Emphasis is kept line by line: a tag pair that spans line breaks is closed and reopened
	// on every line, and spaces at its edges are moved outside it.
	foreach ( array( 'em|i', 'strong|b' ) as $tags ) { // Inner (italic) first, then bold around it.
		$html = preg_replace_callback(
			'~<(' . $tags . ')>(.*?)</\1>~is',
			function ( $m ) {
				$inner = $m[2];
				$parts = explode( "\n", $inner );
				$out   = array();
				foreach ( $parts as $part ) {
					if ( '' === trim( wp_strip_all_tags( $part ) ) ) {
						$out[] = $part;
						continue;
					}
					preg_match( '~^(\s*)(.*?)(\s*)$~s', $part, $p );
					$out[] = $p[1] . '{{' . $m[1] . '}}' . $p[2] . '{{/' . $m[1] . '}}' . $p[3];
				}
				return implode( "\n", $out );
			},
			$html
		);
	}
	$html = preg_replace( '~\{\{(/?)(strong|em|b|i)\}\}~', '<$1$2>', $html );
	$html = preg_replace( '~<(strong|em|b|i)>\s*</\1>~i', '', $html );
	$html = preg_replace( '~<strong><em>(.*?)</em></strong>|<em><strong>(.*?)</strong></em>~is', '***$1$2***', $html );
	$html = preg_replace( '~<(?:strong|b)>(.*?)</(?:strong|b)>~is', '**$1**', $html );
	$html = preg_replace( '~<(?:em|i)>(.*?)</(?:em|i)>~is', '*$1*', $html );
	$text = html_entity_decode( wp_strip_all_tags( $html, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( str_replace( array( "\r\n", "\r" ), "\n", $text ), "\n" );
}

/** Drop a first line that only repeats the title (he often types the title into the poem too). */
function vb_drop_title_line( $text, $title ) {
	$norm  = function ( $s ) {
		return mb_strtolower( trim( preg_replace( '~[\s.…!?,:;\'"„”’*-]+~u', ' ', $s ) ), 'UTF-8' );
	};
	$lines = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", ltrim( $text, "\n" ) ) );
	if ( $lines && '' !== $norm( $title ) && $norm( $lines[0] ) === $norm( $title ) ) {
		array_shift( $lines );
		while ( $lines && '' === trim( $lines[0] ) ) {
			array_shift( $lines );
		}
	}
	return implode( "\n", $lines );
}

function vb_verse_block( $text ) {
	$html = vb_text_to_verse_html( $text );
	return '' === $html ? '' : "<!-- wp:verse -->\n<pre class=\"wp-block-verse\">" . $html . "</pre>\n<!-- /wp:verse -->";
}

/** Kept for older callers: plain text -> one Verse block. */
function vb_poem_to_blocks( $text ) {
	return vb_verse_block( $text );
}

/** Locate the first Verse block. Returns [ offset, length, inner html ] or null. */
function vb_find_verse( $content ) {
	if ( preg_match( '~<!-- wp:verse(?:\s[^>]*)? -->\s*<pre[^>]*>(.*?)</pre>\s*<!-- /wp:verse -->~s', $content, $m, PREG_OFFSET_CAPTURE ) ) {
		return array( $m[0][1], strlen( $m[0][0] ), $m[1][0] );
	}
	return null;
}

/* -------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------- */

function vb_page_url( $args = array() ) {
	$base = get_permalink();
	if ( ! is_page() || false === strpos( (string) get_post_field( 'post_content', get_queried_object_id() ), '[versek_bevitele' ) ) {
		$page = get_page_by_path( 'versek-bevitele' );
		$base = $page ? get_permalink( $page ) : home_url( '/versek-bevitele/' );
	}
	return $args ? add_query_arg( $args, $base ) : $base;
}

/** The post being edited, if the current user may edit it. */
function vb_editable_post( $id ) {
	$post = $id ? get_post( absint( $id ) ) : null;
	if ( ! $post || 'post' !== $post->post_type || 'trash' === $post->post_status || ! current_user_can( 'edit_post', $post->ID ) ) {
		return null;
	}
	return $post;
}

/* -------------------------------------------------------------
 * Mentés
 * ------------------------------------------------------------- */

function vb_handle_submit() {
	if ( empty( $_POST['vb_submit'] ) ) {
		return;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
		wp_die( esc_html__( 'Nincs jogosultságod verset beküldeni.', 'versek-bevitele' ), 403 );
	}
	check_admin_referer( 'vb_submit', 'vb_nonce' );

	$action   = sanitize_key( wp_unslash( $_POST['vb_submit'] ) ); // publish | draft | update | unpublish
	$post_id  = absint( $_POST['vb_post_id'] ?? 0 );
	$existing = $post_id ? vb_editable_post( $post_id ) : null;
	if ( $post_id && ! $existing ) {
		wp_die( esc_html__( 'Ezt a verset nem szerkesztheted.', 'versek-bevitele' ), 403 );
	}

	$title    = sanitize_text_field( wp_unslash( $_POST['vb_title'] ?? '' ) );
	$poem     = sanitize_textarea_field( wp_unslash( $_POST['vb_poem'] ?? '' ) );
	$category = absint( $_POST['vb_category'] ?? 0 );
	$themes   = array_values( array_filter( array_map( 'absint', (array) ( $_POST['vb_themes'] ?? array() ) ), fn( $id ) => (bool) term_exists( $id, 'post_tag' ) ) );
	$locked   = $existing && ! vb_find_verse( $existing->post_content ); // No Verse block: text is edited in wp-admin only.
	$form_url = $existing ? vb_page_url( array( 'vb_edit' => $existing->ID ) ) : vb_page_url();

	if ( '' === $title || ( '' === trim( $poem ) && ! $locked ) || ! $category || ! term_exists( $category, 'category' ) ) {
		wp_safe_redirect( add_query_arg( 'vb_error', '1', $form_url ) );
		exit;
	}

	$status = 'draft';
	if ( 'publish' === $action || ( 'update' === $action && $existing && 'publish' === $existing->post_status ) ) {
		$status = current_user_can( 'publish_posts' ) ? 'publish' : 'pending';
	}
	if ( 'update' === $action && $existing && in_array( $existing->post_status, array( 'future', 'private', 'pending' ), true ) ) {
		$status = $existing->post_status;
	}

	$data = array(
		'post_title'    => $title,
		'post_status'   => $status,
		'post_type'     => 'post',
		'post_category' => array( $category ),
		'tags_input'    => $themes,
	);

	if ( ! $locked ) {
		$verse = vb_verse_block( vb_drop_title_line( $poem, $title ) );
		if ( $existing ) {
			$found = vb_find_verse( $existing->post_content );
			$data['post_content'] = substr_replace( $existing->post_content, $verse, $found[0], $found[1] );
		} else {
			$data['post_content'] = $verse;
		}
	}

	if ( $existing ) {
		$data['ID'] = $existing->ID;
		$result     = wp_update_post( wp_slash( $data ), true );
	} else {
		$data['post_author'] = get_current_user_id();
		$result              = wp_insert_post( wp_slash( $data ), true );
	}

	if ( is_wp_error( $result ) || ! $result ) {
		wp_safe_redirect( add_query_arg( 'vb_error', '2', $form_url ) );
		exit;
	}
	if ( 'publish' === $status ) {
		wp_safe_redirect( add_query_arg( 'vb_kesz', '1', get_permalink( $result ) ) );
	} else {
		wp_safe_redirect( vb_page_url( array( 'vb_saved' => $result ) ) );
	}
	exit;
}
add_action( 'template_redirect', 'vb_handle_submit' );

/* -------------------------------------------------------------
 * Űrlap és lista
 * ------------------------------------------------------------- */

function vb_status_label( $status ) {
	$labels = array(
		'publish' => 'Közzétéve',
		'draft'   => 'Piszkozat',
		'pending' => 'Jóváhagyásra vár',
		'future'  => 'Időzítve',
		'private' => 'Privát',
	);
	return $labels[ $status ] ?? $status;
}

function vb_messages( $edit ) {
	$out = '';
	if ( isset( $_GET['vb_error'] ) ) {
		$out .= '2' === $_GET['vb_error']
			? '<p class="vb-msg vb-error">A mentés nem sikerült. Kérlek, próbáld újra.</p>'
			: '<p class="vb-msg vb-error">Kérlek, töltsd ki a címet, válassz kategóriát, és írd be a verset.</p>';
	}
	if ( isset( $_GET['vb_saved'] ) && ! $edit ) {
		$saved = vb_editable_post( absint( $_GET['vb_saved'] ) );
		if ( $saved ) {
			$out .= '<p class="vb-msg">„' . esc_html( $saved->post_title ) . '” elmentve piszkozatként. Lent, a <strong>Saját verseim</strong> között bármikor megnyithatod a <strong>Szerkesztés</strong> gombbal, és onnan közzé is teheted.</p>';
		}
	}
	return $out;
}

function vb_form( $edit ) {
	$title     = $edit ? $edit->post_title : '';
	$cat_now   = $edit ? (int) ( wp_get_post_categories( $edit->ID )[0] ?? 0 ) : 0;
	$theme_now = $edit ? wp_get_post_tags( $edit->ID, array( 'fields' => 'ids' ) ) : array();
	$verse     = $edit ? vb_find_verse( $edit->post_content ) : null;
	$locked    = $edit && ! $verse;
	$poem      = $verse ? vb_verse_html_to_text( $verse[2] ) : '';

	$cats = wp_dropdown_categories(
		array(
			'name'              => 'vb_category',
			'id'                => 'vb_category',
			'taxonomy'          => 'category',
			'hide_empty'        => 0,
			'exclude'           => get_option( 'default_category' ),
			'show_option_none'  => '– Válassz kategóriát –',
			'option_none_value' => '0',
			'selected'          => $cat_now,
			'required'          => true,
			'echo'              => 0,
		)
	);

	ob_start();
	if ( $edit ) :
		?>
		<div class="vb-editing">
			<p><strong>Szerkesztés:</strong> „<?php echo esc_html( $edit->post_title ); ?>” – <?php echo esc_html( vb_status_label( $edit->post_status ) ); ?>
			<?php if ( 'publish' === $edit->post_status ) : ?>
				· <a href="<?php echo esc_url( get_permalink( $edit ) ); ?>" target="_blank" rel="noopener">Megnézem az oldalon</a>
			<?php else : ?>
				· <a href="<?php echo esc_url( get_preview_post_link( $edit ) ); ?>" target="_blank" rel="noopener">Előnézet</a>
			<?php endif; ?>
			· <a href="<?php echo esc_url( vb_page_url() ); ?>">Mégse, vissza</a></p>
		</div>
	<?php endif; ?>
	<form class="vb-form" method="post" action="<?php echo esc_url( $edit ? vb_page_url( array( 'vb_edit' => $edit->ID ) ) : vb_page_url() ); ?>">
		<?php wp_nonce_field( 'vb_submit', 'vb_nonce' ); ?>
		<?php if ( $edit ) : ?>
			<input type="hidden" name="vb_post_id" value="<?php echo (int) $edit->ID; ?>">
		<?php endif; ?>
		<p>
			<label for="vb_title"><strong>A vers címe</strong></label><br>
			<input type="text" id="vb_title" name="vb_title" required style="width:100%" value="<?php echo esc_attr( $title ); ?>">
		</p>
		<p>
			<label for="vb_category"><strong>Kategória</strong></label><br>
			<?php echo $cats; // phpcs:ignore WordPress.Security.EscapeOutput -- core markup. ?>
		</p>
		<?php if ( $locked ) : ?>
			<p class="vb-msg">Ennek a versnek a szövege régi formában van tárolva, ezért itt csak a címét, kategóriáját és témáit lehet módosítani. A szöveget a <a href="<?php echo esc_url( get_edit_post_link( $edit->ID ) ); ?>">WordPress-szerkesztőben</a> lehet javítani.</p>
		<?php else : ?>
			<p>
				<label for="vb_poem"><strong>A vers</strong></label><br>
				<small>Minden sor új sorba kerül. A versszakok közé hagyj egy üres sort. A címet nem kell újra beírni. Kiemelés: **vastag**, *dőlt*.</small><br>
				<textarea id="vb_poem" name="vb_poem" rows="18" required style="width:100%;font-family:inherit;font-size:1.1em;line-height:1.6"><?php echo esc_textarea( $poem ); ?></textarea>
			</p>
		<?php endif; ?>
		<fieldset class="vb-themes">
			<legend><strong>Témák (nem kötelező)</strong></legend>
			<?php foreach ( get_terms( array( 'taxonomy' => 'post_tag', 'hide_empty' => false ) ) as $theme ) : ?>
				<label><input type="checkbox" name="vb_themes[]" value="<?php echo (int) $theme->term_id; ?>" <?php checked( in_array( (int) $theme->term_id, $theme_now, true ) ); ?>> <?php echo esc_html( $theme->name ); ?></label>
			<?php endforeach; ?>
		</fieldset>
		<p><small>Az aláírás (Méhes József, Zümi bá’) magától kerül a vers alá.</small></p>
		<p>
			<?php if ( ! $edit ) : ?>
				<button type="submit" name="vb_submit" value="publish">Beküldés és közzététel</button>
				<button type="submit" name="vb_submit" value="draft">Mentés piszkozatként</button>
			<?php elseif ( 'publish' === $edit->post_status ) : ?>
				<button type="submit" name="vb_submit" value="update">Módosítások mentése</button>
				<button type="submit" name="vb_submit" value="unpublish" class="vb-secondary" onclick="return confirm('Biztosan leveszed a verset az oldalról? Piszkozat lesz belőle, később újra közzéteheted.');">Levétel az oldalról (piszkozat lesz)</button>
			<?php else : ?>
				<button type="submit" name="vb_submit" value="publish">Közzététel</button>
				<button type="submit" name="vb_submit" value="draft">Piszkozat mentése</button>
			<?php endif; ?>
		</p>
	</form>
	<?php
	return ob_get_clean();
}

function vb_list() {
	$search = sanitize_text_field( wp_unslash( $_GET['vb_kereses'] ?? '' ) );
	$base   = array(
		'post_type'           => 'post',
		'orderby'             => 'modified',
		'order'               => 'DESC',
		'ignore_sticky_posts' => true,
		'no_found_rows'       => true,
	);
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		$base['author'] = get_current_user_id();
	}

	$drafts = get_posts( $base + array( 'post_status' => array( 'draft', 'pending', 'future', 'private' ), 'posts_per_page' => 50 ) );
	$pub_q  = $base + array( 'post_status' => 'publish', 'posts_per_page' => $search ? 50 : 15 );
	if ( $search ) {
		$pub_q['s']              = $search;
		$pub_q['search_columns'] = array( 'post_title' );
		$pub_q['orderby']        = 'title';
		$pub_q['order']          = 'ASC';
	}
	$published = get_posts( $pub_q );

	$row = function ( $p ) {
		$view = 'publish' === $p->post_status ? get_permalink( $p ) : get_preview_post_link( $p );
		return '<li><span class="vb-title">' . esc_html( $p->post_title ? $p->post_title : '(cím nélkül)' ) . '</span>'
			. ' <span class="vb-meta">' . esc_html( vb_status_label( $p->post_status ) . ' · ' . get_the_modified_date( 'Y. m. d.', $p ) ) . '</span>'
			. ' <a class="vb-btn" href="' . esc_url( vb_page_url( array( 'vb_edit' => $p->ID ) ) ) . '">Szerkesztés</a>'
			. ' <a href="' . esc_url( $view ) . '" target="_blank" rel="noopener">' . ( 'publish' === $p->post_status ? 'Megnézem' : 'Előnézet' ) . '</a></li>';
	};

	ob_start();
	?>
	<section class="vb-list" id="sajat-verseim">
		<h2>Saját verseim</h2>
		<h3>Piszkozatok</h3>
		<?php if ( $drafts ) : ?>
			<ul><?php echo implode( '', array_map( $row, $drafts ) ); // phpcs:ignore -- escaped above. ?></ul>
		<?php else : ?>
			<p>Nincs piszkozat.</p>
		<?php endif; ?>
		<h3><?php echo $search ? 'Keresés: „' . esc_html( $search ) . '”' : 'Legutóbb közzétett versek'; ?></h3>
		<form method="get" action="<?php echo esc_url( vb_page_url() ); ?>#sajat-verseim" class="vb-search">
			<input type="search" name="vb_kereses" value="<?php echo esc_attr( $search ); ?>" placeholder="Vers keresése cím alapján" aria-label="Vers keresése cím alapján">
			<button type="submit">Keresés</button>
			<?php if ( $search ) : ?><a href="<?php echo esc_url( vb_page_url() ); ?>#sajat-verseim">Összes</a><?php endif; ?>
		</form>
		<?php if ( $published ) : ?>
			<ul><?php echo implode( '', array_map( $row, $published ) ); // phpcs:ignore -- escaped above. ?></ul>
		<?php else : ?>
			<p>Nincs találat.</p>
		<?php endif; ?>
	</section>
	<?php
	return ob_get_clean();
}

function vb_shortcode() {
	if ( ! is_user_logged_in() ) {
		return '<p>Versek beküldéséhez jelentkezz be.</p>'
			. wp_login_form( array( 'echo' => false, 'redirect' => get_permalink() ) );
	}
	if ( ! current_user_can( 'edit_posts' ) ) {
		return '<p>A fiókodnak nincs jogosultsága verset beküldeni.</p>';
	}

	$edit = isset( $_GET['vb_edit'] ) ? vb_editable_post( absint( $_GET['vb_edit'] ) ) : null;
	$out  = vb_style() . vb_messages( $edit );
	if ( isset( $_GET['vb_edit'] ) && ! $edit ) {
		$out .= '<p class="vb-msg vb-error">Ez a vers nem található, vagy nem szerkesztheted.</p>';
	}
	if ( ! $edit ) {
		$out .= '<p class="vb-jump"><a href="#sajat-verseim">↓ Saját verseim (piszkozatok és korábbi versek szerkesztése)</a></p>';
	}
	$out .= vb_form( $edit );
	if ( ! $edit ) {
		$out .= vb_list();
	}
	return $out;
}
add_shortcode( 'versek_bevitele', 'vb_shortcode' );

function vb_style() {
	return '<style>
.vb-editing{padding:10px 14px;border-left:4px solid #7a1f2b;background:rgba(122,31,43,.06);margin:0 0 1rem}
.vb-form button.vb-secondary{background:transparent;color:#7a1f2b;border:1px solid #7a1f2b}
.vb-list{margin-top:3rem}
.vb-list ul{list-style:none;padding:0;margin:0 0 1.5rem}
.vb-list li{display:flex;flex-wrap:wrap;align-items:center;gap:.25rem .75rem;padding:.6rem 0;border-bottom:1px solid rgba(127,127,127,.25)}
.vb-list .vb-title{font-weight:600;flex:1 1 16rem}
.vb-list .vb-meta{font-size:.9em;opacity:.75}
.vb-list a.vb-btn{display:inline-block;padding:8px 14px;border-radius:6px;background:#7a1f2b;color:#fff;text-decoration:none;min-height:44px;box-sizing:border-box;line-height:28px}
.vb-search{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin:0 0 1rem}
.vb-search input{font-size:16px;padding:8px;flex:1 1 14rem}
.vb-search button{font:inherit;padding:10px 16px;border-radius:6px;border:0;background:#7a1f2b;color:#fff;cursor:pointer}
.vb-jump{font-size:1.05em}
</style>';
}

/* -------------------------------------------------------------
 * "Vers szerkesztése" link a vers oldalán (csak bejelentkezve, jogosultnak)
 * ------------------------------------------------------------- */

function vb_edit_link( $content ) {
	if ( ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() || ! current_user_can( 'edit_post', get_the_ID() ) ) {
		return $content;
	}
	$note = isset( $_GET['vb_kesz'] ) ? '<p class="vb-msg">A vers elmentve és megjelent az oldalon.</p>' : '';
	return $note . $content . '<p class="vb-edit-link"><a href="' . esc_url( vb_page_url( array( 'vb_edit' => get_the_ID() ) ) ) . '">✎ Vers szerkesztése</a></p>';
}
add_filter( 'the_content', 'vb_edit_link', 20 );
