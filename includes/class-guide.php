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
		add_action( 'wp_ajax_avsn_name', array( __CLASS__, 'check_name' ) );
		add_action( 'bp_template_redirect', array( __CLASS__, 'group_create' ), 1 );
		add_filter( 'avpg_new_url', static fn() => self::url() );
		add_filter( 'avpg_verified_only', static fn( $needed, $user ) => $needed && ! AVSN_Switcher::may_ask( (int) $user ), 10, 2 );
		add_filter( 'astravita_page_tools', array( __CLASS__, 'page_tools' ), 10, 2 );
		add_filter( 'avpg_reserved_names', array( __CLASS__, 'taken_names' ) );
	}

	public static function make_guide_page(): void {
		self::make_page( 'avsn_guide_page', 'create-page', __( 'Create your page', 'astravita-sites-network' ), self::CODE );
	}

	/** Made once, on the main site. Somebody may rename or move it, so its number is kept. */
	public static function make_page( string $option, string $slug, string $title, string $code ): void {
		if ( ! is_main_site() || wp_installing() || get_option( $option ) || ! add_option( $option, 'making' ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_name'      => $slug,
				'post_title'     => $title,
				'post_content'   => "<!-- wp:shortcode -->[$code]<!-- /wp:shortcode -->",
				'comment_status' => 'closed',
			)
		);
		update_option( $option, (int) $id );
	}

	public static function page_url( string $option, string $path ): string {
		if ( ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$url = self::page_url( $option, $path );
			restore_current_blog();
			return $url;
		}
		$id = (int) get_option( $option );
		return ( $id ? (string) get_permalink( $id ) : '' ) ?: home_url( $path );
	}

	/** @param string $for me | new | the number of a page. */
	public static function url( string $for = '' ): string {
		$url = self::page_url( 'avsn_guide_page', '/create-page/' );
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

	/** BuddyPress sends members who may not make a group away without a word; here they can make a group's page. */
	public static function group_create(): void {
		if ( self::has_pages() && is_user_logged_in() && function_exists( 'bp_is_group_create' ) && bp_is_group_create() && ! bp_user_can_create_groups() ) {
			wp_safe_redirect( add_query_arg( 'kind', 'group', self::url( 'new' ) ) );
			exit;
		}
	}

	/** Groups this member runs in BuddyPress that have no page yet (PHP_INT_MAX: 0 would mean the page on screen). @return list<object> */
	public static function own_groups( int $user_id ): array {
		if ( ! self::has_pages() || ! function_exists( 'bp_is_active' ) || ! bp_is_active( 'groups' ) ) {
			return array();
		}
		$found = groups_get_groups( array( 'user_id' => $user_id, 'show_hidden' => true, 'per_page' => 50 ) );
		return array_values( array_filter( $found['groups'], static fn( $g ) => groups_is_user_admin( $user_id, $g->id ) && ! get_post_status( (int) groups_get_groupmeta( $g->id, 'avsn_page' ) ?: PHP_INT_MAX ) ) );
	}

	/** While somebody types a name: is it free? */
	public static function check_name(): void {
		check_ajax_referer( 'avsn_new_page' );
		$name = AVPG_Page::clean_name( sanitize_text_field( wp_unslash( $_POST['handle'] ?? '' ) ) );
		wp_send_json( array( 'name' => $name, 'bad' => self::has_pages() ? AVPG_Page::name_problem( $name, get_current_user_id() ) : '' ) );
	}

	/** @return array<string,array{string,string}> Kind => title and what it is for. */
	private static function kinds(): array {
		$about = array(
			'group'    => __( 'People with a shared interest', 'astravita-sites-network' ),
			'project'  => __( 'Something you make together', 'astravita-sites-network' ),
			'business' => __( 'A company, shop or service', 'astravita-sites-network' ),
			'ngo'      => __( 'An association or good cause', 'astravita-sites-network' ),
			'party'    => __( 'A political party or movement', 'astravita-sites-network' ),
			'house'    => __( 'One house and the people who own it', 'astravita-sites-network' ),
			'place'    => __( 'A venue, street or neighbourhood', 'astravita-sites-network' ),
		);
		$out = array();
		foreach ( self::has_pages() ? AVPG_Page::kinds() : array() as $key => $title ) {
			$out[ $key ] = array( $title, $about[ $key ] ?? '' );
		}
		return $out;
	}

	/** Cards for every kind of page. */
	public static function make_cards(): string {
		$out = '';
		foreach ( self::kinds() as $key => $kind ) {
			$out .= self::card( add_query_arg( 'kind', $key, self::url( 'new' ) ), $kind[0], $kind[1] );
		}
		return $out ? '<ul class="avsn-who">' . $out . '</ul>' : '';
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
			$open = 'publish' === get_post_status( $page ) ? '<p class="avsn-do"><a class="avsn-btn" href="' . esc_url( (string) get_permalink( $page ) ) . '">' . esc_html__( 'Open the page', 'astravita-sites-network' ) . '</a></p>' : '';
			return self::back() . '<h2>' . esc_html( get_the_title( $page ) ) . '</h2>' . $open . AVSN_My_Site::render( $page );
		}
		return self::choose( $user_id );
	}

	private static function back(): string {
		return '<p><a href="' . esc_url( self::url() ) . '">← ' . esc_html__( 'Back', 'astravita-sites-network' ) . '</a></p>';
	}

	private static function choose( int $user_id ): string {
		$user = get_userdata( $user_id );
		return '<div class="avsn"><h2>' . esc_html__( 'What do you want to make?', 'astravita-sites-network' ) . '</h2><ul class="avsn-who">'
			. self::card( self::url( 'me' ), __( 'Website for me', 'astravita-sites-network' ), $user->user_login . '.' . AVSN_Settings::domain() ) . '</ul>' . self::make_cards() . '</div>'
			. AVSN_My_Site::own_list( $user_id );
	}

	private static function card( string $url, string $title, string $text ): string {
		return '<li><a href="' . esc_url( $url ) . '"><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $text ) . '</span></a></li>';
	}

	private static function form( int $user_id ): string {
		$old = get_site_transient( "avsn_new_$user_id" );
		delete_site_transient( "avsn_new_$user_id" );
		// phpcs:disable WordPress.Security.NonceVerification -- only fills in the form.
		$group = absint( $_GET['group'] ?? 0 );
		$group = $group && in_array( $group, array_map( static fn( $g ) => (int) $g->id, self::own_groups( $user_id ) ), true ) ? groups_get_group( $group ) : null;
		$old   = is_array( $old ) ? $old : array( 'bad' => '', 'title' => $group->name ?? '', 'name' => '', 'kind' => sanitize_key( $_GET['kind'] ?? '' ), 'about' => wp_strip_all_tags( $group->description ?? '' ), 'group' => $group->id ?? 0 );
		// phpcs:enable
		ob_start();
		?>
		<div class="avsn">
			<h2><?php esc_html_e( 'Make a page', 'astravita-sites-network' ); ?></h2>
			<?php if ( $old['bad'] ) : ?>
				<p id="avsn-msg" tabindex="-1" class="avsn-msg is-error" role="alert"><?php echo esc_html( $old['bad'] ); ?></p>
			<?php endif; ?>
			<form method="post" class="avsn-form" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avsn_new_page">
				<input type="hidden" name="group" value="<?php echo (int) $old['group']; ?>">
				<?php wp_nonce_field( 'avsn_new_page' ); ?>
				<label for="avsn-kind"><?php esc_html_e( 'What is it?', 'astravita-sites-network' ); ?></label>
				<select id="avsn-kind" name="kind">
					<?php foreach ( AVPG_Page::kinds() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $old['kind'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="avsn-title"><?php esc_html_e( 'Title', 'astravita-sites-network' ); ?></label>
				<input id="avsn-title" name="title" type="text" required minlength="3" maxlength="80" value="<?php echo esc_attr( $old['title'] ); ?>">
				<label for="avsn-name"><?php esc_html_e( 'Name in the address', 'astravita-sites-network' ); ?></label>
				<span class="avsn-address"><input id="avsn-name" name="handle" type="text" maxlength="30" autocapitalize="none" autocomplete="off" spellcheck="false" aria-describedby="avsn-name-help" value="<?php echo esc_attr( $old['name'] ); ?>" data-avsn-check="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-ajax.php' ) ); ?>"><span>.<?php echo esc_html( AVSN_Settings::domain() ); ?></span></span>
				<p class="avsn-free" role="status" data-free="<?php esc_attr_e( 'This address is free.', 'astravita-sites-network' ); ?>"></p>
				<p id="avsn-name-help"><?php esc_html_e( 'English letters, numbers and dashes. Leave empty to use the title. It cannot be changed later.', 'astravita-sites-network' ); ?></p>
				<label for="avsn-about"><?php esc_html_e( 'A few words about it', 'astravita-sites-network' ); ?></label>
				<textarea id="avsn-about" name="about" rows="4" required maxlength="5000"><?php echo esc_textarea( $old['about'] ); ?></textarea>
				<p><?php esc_html_e( 'Your page opens at once. Next you can register its website.', 'astravita-sites-network' ); ?></p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Make the page', 'astravita-sites-network' ); ?></button>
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
				array( 'bad' => $id->get_error_message(), 'title' => $field( 'title' ), 'name' => $field( 'handle' ), 'kind' => $field( 'kind' ), 'about' => $about, 'group' => absint( $_POST['group'] ?? 0 ) ),
				5 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( self::url( 'new' ) );
			exit;
		}
		$group = absint( $_POST['group'] ?? 0 );
		if ( $group && function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( get_current_user_id(), $group ) ) {
			groups_update_groupmeta( $group, 'avsn_page', $id );
		}
		$text = 'publish' === get_post_status( $id ) ? __( 'Your page is open. Now you can register its website address.', 'astravita-sites-network' ) : __( 'Your page is saved. It opens after an editor has looked at it.', 'astravita-sites-network' );
		set_site_transient( 'avsn_msg_' . get_current_user_id(), array( 'ok' => true, 'code' => '', 'text' => $text, 'mode' => '', 'link' => '' ), MINUTE_IN_SECONDS );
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
		if ( mb_strlen( $title ) < 3 || '' === $about ) {
			return new WP_Error( 'avsn_input', __( 'Write a title of at least 3 letters and a few words about the page.', 'astravita-sites-network' ) );
		}
		if ( function_exists( 'avid_is_verified_adult' ) && ! avid_is_verified_adult( $user_id ) && count( self::own_pages( $user_id ) ) >= 3 && ! AVPG_Kit::is_editor( $user_id ) ) {
			return new WP_Error( 'avsn_three', __( 'You can make 3 pages now, and more once you are verified with Smart-ID.', 'astravita-sites-network' ) );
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
		if ( $row && $row->page_id === (int) $id && 'open' === $row->registered && 'profile' !== $row->mode ) {
			$list[] = array( 'label' => AVSN_Names::host( $row->name ), 'url' => 'https://' . AVSN_Names::host( $row->name ) . '/' );
		}
		if ( 'owner' === AVPG_People::role( (int) $id, get_current_user_id() ) ) {
			$list[] = array( 'label' => $row ? __( 'Choose the website', 'astravita-sites-network' ) : __( 'Register the website', 'astravita-sites-network' ), 'url' => self::url( (string) (int) $id ) );
		}
		return $list;
	}

	/** Addresses in use here cannot become the name of somebody else's page. */
	public static function taken_names( $names ): array {
		return array_merge( (array) $names, AVSN_Names::names_not_of( get_current_user_id() ), AVSN_Settings::reserved() );
	}
}
