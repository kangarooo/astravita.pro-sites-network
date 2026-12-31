<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Create your page": one short guide for everybody, opened from the menu, the Sites
 * tab and a page's own Website button. Step 1: for me, or for a group, project,
 * business or place (an AstraVita Page). Step 2: what the address shows.
 */
final class AVSN_Guide {

	private const CODE = 'astravita_create_page';

	public static function init(): void {
		add_shortcode( self::CODE, array( __CLASS__, 'show' ) );
		add_action( 'init', array( __CLASS__, 'make_guide_page' ), 20 );
		add_action( 'admin_post_avsn_new_page', array( __CLASS__, 'new_page' ) );
		add_filter( 'astravita_page_tools', array( __CLASS__, 'page_tools' ), 10, 2 );
		add_filter( 'avpg_reserved_names', array( __CLASS__, 'taken_names' ) );
	}

	/** Made once, on the main site. Somebody may rename or move it, so its number is kept. */
	public static function make_guide_page(): void {
		if ( ! is_main_site() || wp_installing() || get_option( 'avsn_guide_page' ) || ! add_option( 'avsn_guide_page', 'making' ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_name'      => 'create-page',
				'post_title'     => __( 'Create your page', 'astravita-sites-network' ),
				'post_content'   => '<!-- wp:shortcode -->[' . self::CODE . ']<!-- /wp:shortcode -->',
				'comment_status' => 'closed',
			)
		);
		update_option( 'avsn_guide_page', (int) $id );
	}

	/** @param string $for me | new | the number of a page. */
	public static function url( string $for = '' ): string {
		if ( ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$url = self::url( $for );
			restore_current_blog();
			return $url;
		}
		$url = (string) get_permalink( (int) get_option( 'avsn_guide_page' ) );
		$url = $url ?: home_url( '/create-page/' );
		return '' === $for ? $url : add_query_arg( 'for', $for, $url );
	}

	public static function has_pages(): bool {
		return class_exists( 'AVPG_Page' ) && class_exists( 'AVPG_People' );
	}

	/** Pages this member owns, also those still waiting for an editor. @return list<int> */
	public static function own_pages( int $user_id ): array {
		$out = array();
		foreach ( self::has_pages() ? AVPG_People::pages_of( $user_id ) : array() as $id => $role ) {
			if ( 'owner' === $role && in_array( get_post_status( $id ), array( 'publish', 'pending' ), true ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------- page */

	public static function show(): string {
		if ( ! is_main_site() ) {
			return '';
		}
		do_action( 'litespeed_control_set_nocache', 'personal page' );
		AVSN_My_Site::enqueue();
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '<div class="avsn"><p>' . esc_html__( 'Make a page for yourself, your group, project or business. You need an account first.', 'astravita-sites-network' ) . '</p><p class="avsn-do"><a class="avsn-btn" href="' . esc_url( wp_registration_url() ) . '">' . esc_html__( 'Create an account', 'astravita-sites-network' ) . '</a> <a href="' . esc_url( wp_login_url( self::url() ) ) . '">' . esc_html__( 'Log in', 'astravita-sites-network' ) . '</a></p></div>';
		}
		if ( ! AVSN_Switcher::may_use( $user_id ) ) {
			return '<p>' . esc_html__( 'This account cannot make pages.', 'astravita-sites-network' ) . '</p>';
		}
		$for = sanitize_key( $_GET['for'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'me' === $for ) {
			return self::back() . AVSN_My_Site::render();
		}
		if ( 'new' === $for && self::has_pages() ) {
			return self::back() . self::form( $user_id );
		}
		$page = absint( $for );
		if ( $page && in_array( $page, self::own_pages( $user_id ), true ) ) {
			return self::back() . '<h2>' . esc_html( get_the_title( $page ) ) . '</h2>' . AVSN_My_Site::render( $page );
		}
		return self::choose( $user_id );
	}

	private static function back(): string {
		return '<p><a href="' . esc_url( self::url() ) . '">← ' . esc_html__( 'Back', 'astravita-sites-network' ) . '</a></p>';
	}

	private static function choose( int $user_id ): string {
		$user = get_userdata( $user_id );
		$out  = '<div class="avsn"><h2>' . esc_html__( 'Who is it for?', 'astravita-sites-network' ) . '</h2><ul class="avsn-who">';
		$out .= self::card( self::url( 'me' ), __( 'For me', 'astravita-sites-network' ), '@' . $user->user_login );
		if ( self::has_pages() ) {
			$out .= self::card( self::url( 'new' ), __( 'For a group, project, business or place', 'astravita-sites-network' ), __( 'It gets its own page and name. You can add more owners.', 'astravita-sites-network' ) );
		}
		$out  .= '</ul>';
		$pages = '';
		foreach ( self::own_pages( $user_id ) as $id ) {
			$pages .= self::card( self::url( (string) $id ), get_the_title( $id ), '@' . AVPG_People::name_of( $id ) );
		}
		return $out . ( $pages ? '<h2>' . esc_html__( 'Pages you already have', 'astravita-sites-network' ) . '</h2><ul class="avsn-who">' . $pages . '</ul>' : '' ) . '</div>';
	}

	private static function card( string $url, string $title, string $text ): string {
		return '<li><a href="' . esc_url( $url ) . '"><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $text ) . '</span></a></li>';
	}

	private static function form( int $user_id ): string {
		$old = get_site_transient( "avsn_new_$user_id" );
		delete_site_transient( "avsn_new_$user_id" );
		$old = is_array( $old ) ? $old : array( 'bad' => '', 'title' => '', 'name' => '', 'kind' => '', 'about' => '' );
		ob_start();
		?>
		<div class="avsn">
			<h2><?php esc_html_e( 'About the page', 'astravita-sites-network' ); ?></h2>
			<?php if ( $old['bad'] ) : ?>
				<p id="avsn-msg" tabindex="-1" class="avsn-msg is-error" role="alert"><?php echo esc_html( $old['bad'] ); ?></p>
			<?php endif; ?>
			<form method="post" class="avsn-form" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avsn_new_page">
				<?php wp_nonce_field( 'avsn_new_page' ); ?>
				<label for="avsn-title"><?php esc_html_e( 'Title', 'astravita-sites-network' ); ?></label>
				<input id="avsn-title" name="title" type="text" required maxlength="80" value="<?php echo esc_attr( $old['title'] ); ?>">
				<label for="avsn-name"><?php esc_html_e( 'Name in the address', 'astravita-sites-network' ); ?></label>
				<input id="avsn-name" name="handle" type="text" maxlength="30" autocapitalize="none" spellcheck="false" aria-describedby="avsn-name-help" value="<?php echo esc_attr( $old['name'] ); ?>">
				<p id="avsn-name-help"><?php echo esc_html( sprintf( /* translators: %s: domain */ __( 'Letters, numbers and dashes, such as jumts for jumts.%s. Leave empty to use the title. It cannot be changed later.', 'astravita-sites-network' ), AVSN_Settings::domain() ) ); ?></p>
				<label for="avsn-kind"><?php esc_html_e( 'What is it?', 'astravita-sites-network' ); ?></label>
				<select id="avsn-kind" name="kind">
					<?php foreach ( AVPG_Page::kinds() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $old['kind'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="avsn-about"><?php esc_html_e( 'A few words about it', 'astravita-sites-network' ); ?></label>
				<textarea id="avsn-about" name="about" rows="4" required maxlength="5000"><?php echo esc_textarea( $old['about'] ); ?></textarea>
				<p><?php esc_html_e( 'An editor looks at every new page before others can see it.', 'astravita-sites-network' ); ?></p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Next: choose the website', 'astravita-sites-network' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public static function new_page(): void {
		check_admin_referer( 'avsn_new_page' );
		$field = static fn( string $key ): string => sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ); // phpcs:ignore WordPress.Security -- nonce checked above, sanitized here.
		$about = is_string( $_POST['about'] ?? null ) ? sanitize_textarea_field( wp_unslash( $_POST['about'] ) ) : '';
		$id    = self::make( get_current_user_id(), $field( 'title' ), $field( 'handle' ), $field( 'kind' ), $about );
		if ( is_wp_error( $id ) ) {
			set_site_transient(
				'avsn_new_' . get_current_user_id(),
				array( 'bad' => $id->get_error_message(), 'title' => $field( 'title' ), 'name' => $field( 'handle' ), 'kind' => $field( 'kind' ), 'about' => $about ),
				5 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( self::url( 'new' ) );
			exit;
		}
		wp_safe_redirect( self::url( (string) $id ) );
		exit;
	}

	/** The Pages plugin makes the page, with its own rules for names and its own approval. */
	public static function make( int $user_id, string $title, string $name, string $kind, string $about ): int|WP_Error {
		if ( ! self::has_pages() || ! AVSN_Switcher::may_use( $user_id ) ) {
			return new WP_Error( 'avsn_not_allowed', __( 'This account cannot make pages.', 'astravita-sites-network' ) );
		}
		if ( ! AVSN_Switcher::may_ask( $user_id ) ) {
			return new WP_Error( 'avsn_verify', __( 'Confirm your age with Smart-ID first.', 'astravita-sites-network' ) );
		}
		$title = mb_substr( trim( $title ), 0, 80 );
		$about = mb_substr( trim( $about ), 0, 5000 );
		if ( '' === $title || '' === $about ) {
			return new WP_Error( 'avsn_input', __( 'Write a title and a few words about the page.', 'astravita-sites-network' ) );
		}
		$waiting = array_filter( self::own_pages( $user_id ), static fn( $id ) => 'pending' === get_post_status( $id ) );
		if ( count( $waiting ) >= 3 && ! AVPG_Kit::is_editor( $user_id ) ) {
			return new WP_Error( 'avsn_waiting', __( 'Three of your pages already wait for approval. You can make more after that.', 'astravita-sites-network' ) );
		}
		if ( count( self::own_pages( $user_id ) ) >= 10 && ! AVPG_Kit::is_editor( $user_id ) ) {
			return new WP_Error( 'avsn_many', __( 'You can own 10 pages.', 'astravita-sites-network' ) );
		}
		return AVPG_Page::make(
			array(
				'title' => $title,
				'name'  => AVPG_Page::clean_name( '' !== trim( $name ) ? $name : $title ),
				'about' => $about,
				'facts' => array( 'kind' => isset( AVPG_Page::kinds()[ $kind ] ) ? $kind : 'group', 'join' => 'ask', 'town' => '', 'web' => '' ),
			),
			$user_id
		);
	}

	/* ------------------------------------------------------ in Pages itself */

	/** On a page: its own website for everybody, and the choice for its owners. */
	public static function page_tools( $list, $id ): array {
		$list = (array) $list;
		$row  = AVSN_Names::get( AVPG_People::name_of( (int) $id ) );
		if ( $row && $row->page_id === (int) $id && 'profile' !== $row->mode ) {
			$list[] = array( 'label' => AVSN_Names::host( $row->name ), 'url' => 'https://' . AVSN_Names::host( $row->name ) . '/' );
		}
		if ( 'owner' === AVPG_People::role( (int) $id, get_current_user_id() ) ) {
			$list[] = array( 'label' => __( 'Choose the website', 'astravita-sites-network' ), 'url' => self::url( (string) (int) $id ) );
		}
		return $list;
	}

	/** Addresses in use here cannot become the name of somebody else's page. */
	public static function taken_names( $names ): array {
		return array_merge( (array) $names, AVSN_Names::names_not_of( get_current_user_id() ), AVSN_Settings::reserved() );
	}
}
