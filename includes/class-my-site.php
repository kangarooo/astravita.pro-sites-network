<?php
defined( 'ABSPATH' ) || exit;

/** The member's page: under Profile in the main site's dashboard, and as [astravita_my_site]. */
final class AVSN_My_Site {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_avsn_choose', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_avid_create_site', array( __CLASS__, 'before_create' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_shortcode( 'astravita_my_site', array( __CLASS__, 'shortcode' ) );
		add_filter( 'avtp_bar_items', array( __CLASS__, 'bar_item' ) );
		add_action( 'bp_setup_nav', array( __CLASS__, 'profile_tab' ), 100 );
		add_action( 'bp_template_redirect', array( __CLASS__, 'old_tab' ), 1 );
	}

	public static function menu(): void {
		if ( is_main_site() ) {
			add_users_page( __( 'My Site', 'astravita-sites-network' ), __( 'My Site', 'astravita-sites-network' ), 'read', 'avsn-my-site', array( __CLASS__, 'admin_page' ) );
		}
	}

	/**
	 * The Sites tab on every profile: that member's sites, and on your own profile the
	 * choice as well. It replaces BuddyPress' tab, which only knows WordPress sites.
	 */
	public static function profile_tab(): void {
		if ( ! is_main_site() ) {
			return;
		}
		bp_core_remove_nav_item( 'blogs' );
		bp_core_new_nav_item(
			array(
				'name'                => __( 'Sites', 'astravita-sites-network' ),
				'slug'                => 'my-site',
				'position'            => 30,
				'default_subnav_slug' => 'my-site',
				'screen_function'     => static function () {
					self::enqueue();
					add_action( 'bp_template_content', array( __CLASS__, 'tab_content' ) );
					bp_core_load_template( 'members/single/plugins' );
				},
			)
		);
	}

	public static function tab_content(): void {
		$user_id = (int) bp_displayed_user_id();
		$list    = self::site_list( $user_id );
		// phpcs:disable WordPress.Security.EscapeOutput -- escaped in site_list() and render().
		if ( get_current_user_id() === $user_id ) {
			echo $list . self::render();
		} else {
			echo $list ?: '<p>' . esc_html__( 'This member has no site yet.', 'astravita-sites-network' ) . '</p>';
		}
		// phpcs:enable
	}

	/** Old links and the toolbar still lead to /blogs/. */
	public static function old_tab(): void {
		if ( function_exists( 'bp_is_user' ) && is_main_site() && bp_is_user() && bp_is_current_component( 'blogs' ) ) {
			wp_safe_redirect( self::url( (int) bp_displayed_user_id() ) );
			exit;
		}
	}

	/** Empty when the member has no site. */
	public static function site_list( int $user_id ): string {
		$out = '';
		foreach ( AVSN_Names::sites_of( $user_id ) as $row ) {
			$host = AVSN_Names::host( $row->name );
			$out .= '<li><a href="' . esc_url( ( is_ssl() ? 'https://' : 'http://' ) . $host . '/' ) . '">' . esc_html( $host ) . '</a> <span>'
				. ( 'github' === $row->mode ? esc_html__( 'GitHub site', 'astravita-sites-network' ) : esc_html__( 'WordPress site', 'astravita-sites-network' ) ) . '</span></li>';
		}
		return $out ? '<ul class="avsn-sites">' . $out . '</ul>' : '';
	}

	public static function url( int $user_id = 0 ): string {
		$user_id = $user_id ?: get_current_user_id();
		if ( is_main_site() && function_exists( 'bp_members_get_user_url' ) && function_exists( 'bp_members_get_path_chunks' ) ) {
			return (string) apply_filters( 'avsn_my_site_url', bp_members_get_user_url( $user_id, bp_members_get_path_chunks( array( 'my-site' ) ) ) );
		}
		$parent = user_can( $user_id, 'edit_users' ) ? 'users.php' : 'profile.php';
		return (string) apply_filters( 'avsn_my_site_url', get_admin_url( get_main_site_id(), "$parent?page=avsn-my-site" ) );
	}

	public static function bar_item( array $items ): array {
		if ( is_user_logged_in() && AVSN_Switcher::may_choose( get_current_user_id() ) ) {
			$items[] = array( 'label' => __( 'My Site', 'astravita-sites-network' ), 'url' => self::url(), 'icon' => 'star' );
		}
		return $items;
	}

	/** AstraVita ID's "Create my site" can't see a hidden site, so send those members here. */
	public static function before_create(): void {
		$row = AVSN_Names::for_user( get_current_user_id() );
		if ( $row && ( $row->site_id || 'none' !== $row->dns_status ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function admin_assets( string $hook ): void {
		if ( str_ends_with( $hook, '_page_avsn-my-site' ) ) {
			self::enqueue();
		}
	}

	private static function enqueue(): void {
		wp_enqueue_style( 'avsn-my-site', AVSN_URL . 'assets/my-site.css', array(), AVSN_VERSION );
		wp_enqueue_script( 'avsn-my-site', AVSN_URL . 'assets/my-site.js', array(), AVSN_VERSION, true );
	}

	/* -------------------------------------------------------------- saving */

	public static function handle(): void {
		check_admin_referer( 'avsn_choose' );
		$user_id = get_current_user_id();
		$mode    = sanitize_key( $_POST['mode'] ?? '' );
		$field   = static fn( string $key ): string => sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ); // phpcs:ignore WordPress.Security -- nonce checked above, sanitized here.
		$result  = match ( $mode ) {
			'profile'   => AVSN_Switcher::to_profile( $user_id ),
			'wordpress' => AVSN_Switcher::to_wordpress( $user_id, $field( 'theme' ) ),
			'github'    => self::connect( $user_id, $field( 'gh_link' ) ),
			default     => new WP_Error( 'avsn_mode', __( 'Please choose what your address shows.', 'astravita-sites-network' ) ),
		};
		$message = array(
			'ok'   => ! is_wp_error( $result ),
			'code' => is_wp_error( $result ) ? $result->get_error_code() : '',
			'text' => is_wp_error( $result ) ? $result->get_error_message() : self::done_text( $user_id ),
			'mode' => $mode,
			'link' => $field( 'gh_link' ),
		);
		set_site_transient( 'avsn_msg_' . $user_id, $message, MINUTE_IN_SECONDS );
		wp_safe_redirect( wp_get_referer() ?: self::url() );
		exit;
	}

	private static function connect( int $user_id, string $link ): true|WP_Error {
		$parts = AVSN_GitHub::from_link( $link );
		return $parts
			? AVSN_Switcher::to_github( $user_id, $parts[0], $parts[1] )
			: new WP_Error( 'avsn_input', __( 'This is not a repository link. Copy it from your browser on GitHub, for example https://github.com/anna/my-site', 'astravita-sites-network' ) );
	}

	private static function done_text( int $user_id ): string {
		$row = AVSN_Names::for_user( $user_id );
		if ( 'adding' === $row->dns_status ) {
			return __( 'We found your GitHub page. Your address will be connected soon; until then it shows the same page as before.', 'astravita-sites-network' );
		}
		return array(
			'profile'   => __( 'Done. Your address shows your profile.', 'astravita-sites-network' ),
			'wordpress' => __( 'Done. Your address shows your WordPress site.', 'astravita-sites-network' ),
			'github'    => __( 'Connected. It can take up to an hour until everyone sees your GitHub page and it opens with https.', 'astravita-sites-network' ),
		)[ $row->mode ];
	}

	/* ---------------------------------------------------------------- page */

	public static function admin_page(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'My Site', 'astravita-sites-network' ) . '</h1>' . self::render() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in render().
	}

	public static function shortcode(): string {
		if ( ! is_main_site() ) {
			return '';
		}
		self::enqueue();
		return self::render();
	}

	private static function render(): string {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '<p><a href="' . esc_url( wp_login_url( (string) get_permalink() ) ) . '">' . esc_html__( 'Log in to choose your site.', 'astravita-sites-network' ) . '</a></p>';
		}
		if ( ! AVSN_Switcher::may_choose( $user_id ) ) {
			return '<p class="avsn-msg">' . esc_html__( 'Here you will choose what your own address shows: your profile, a WordPress site or your GitHub page. It opens for you once you are verified with Smart-ID (16+).', 'astravita-sites-network' ) . '</p>';
		}
		$row = AVSN_Names::for_user( $user_id );
		if ( ! $row ) {
			return '<p>' . esc_html__( 'Your username cannot be used as a web address.', 'astravita-sites-network' ) . '</p>';
		}
		$msg = get_site_transient( 'avsn_msg_' . $user_id );
		delete_site_transient( 'avsn_msg_' . $user_id );
		$msg     = is_array( $msg ) ? $msg : array();
		$failed  = $msg && ! $msg['ok'];
		$host    = AVSN_Names::host( $row->name );
		$waiting = 'adding' === $row->dns_status;
		$chosen  = $failed && in_array( $msg['mode'], array( 'profile', 'wordpress', 'github' ), true ) ? $msg['mode'] : ( $waiting ? 'github' : $row->mode );
		$link    = $failed && 'github' === $msg['mode'] ? $msg['link'] : AVSN_GitHub::link( $row->gh_user, $row->gh_repo );
		$labels  = array(
			'profile'   => __( 'Profile', 'astravita-sites-network' ),
			'wordpress' => __( 'WordPress site', 'astravita-sites-network' ),
			'github'    => __( 'GitHub site', 'astravita-sites-network' ),
		);
		$github  = AVSN_Settings::github_open( $user_id ) || 'github' === $row->mode;
		$bad     = $failed && ( 'avsn_input' === $msg['code'] || str_starts_with( $msg['code'], 'avsn_github_' ) );
		$repo    = AVSN_GitHub::from_link( $link );
		$pages   = $repo ? AVSN_GitHub::link( ...$repo ) . '/settings/pages' : '';

		ob_start();
		?>
		<div class="avsn">
			<?php if ( $msg ) : ?>
				<p id="avsn-msg" tabindex="-1" class="avsn-msg <?php echo $msg['ok'] ? 'is-ok' : 'is-error'; ?>" role="<?php echo $msg['ok'] ? 'status' : 'alert'; ?>"><?php echo esc_html( $msg['text'] ); ?></p>
			<?php endif; ?>
			<p class="avsn-now">
				<a href="<?php echo esc_url( ( is_ssl() ? 'https://' : 'http://' ) . $host . '/' ); ?>"><?php echo esc_html( $host ); ?></a>
				<span>
				<?php
				/* translators: %s: Profile, WordPress site or GitHub site */
				echo esc_html( sprintf( __( 'shows: %s', 'astravita-sites-network' ), $labels[ $row->mode ] ) );
				?>
				</span>
			</p>
			<?php if ( $waiting && ! $msg ) : ?>
				<p class="avsn-msg"><?php esc_html_e( 'We found your GitHub page. Your address will be connected soon; until then it shows the same page as before.', 'astravita-sites-network' ); ?></p>
			<?php elseif ( 'removing' === $row->dns_status && ! $failed ) : ?>
				<p class="avsn-msg"><?php esc_html_e( 'We are disconnecting GitHub. Your address may show the GitHub page a little longer.', 'astravita-sites-network' ); ?></p>
			<?php elseif ( 'active' === $row->dns_status && $row->menu_fails && ! $msg ) : ?>
				<p class="avsn-msg is-error"><?php echo esc_html( AVSN_Switcher::menu_missing_text() ); ?></p>
			<?php elseif ( 'none' === $row->dns_status && $row->note && ! $msg ) : ?>
				<p class="avsn-msg is-error"><?php echo esc_html( $row->note ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avsn_choose">
				<?php wp_nonce_field( 'avsn_choose' ); ?>
				<fieldset>
					<legend><?php esc_html_e( 'What should your address show?', 'astravita-sites-network' ); ?></legend>

					<div class="avsn-choice">
						<label><input type="radio" name="mode" value="profile" <?php checked( $chosen, 'profile' ); ?>> <strong><?php echo esc_html( $labels['profile'] ); ?></strong></label>
						<p><?php esc_html_e( 'Visitors go to your AstraVita profile.', 'astravita-sites-network' ); ?></p>
					</div>

					<div class="avsn-choice">
						<label><input type="radio" name="mode" value="wordpress" <?php checked( $chosen, 'wordpress' ); ?>> <strong><?php echo esc_html( $labels['wordpress'] ); ?></strong></label>
						<p><?php $row->site_id ? esc_html_e( 'Your WordPress site. If you switch away it is hidden, not deleted.', 'astravita-sites-network' ) : esc_html_e( 'We make a WordPress site for you. Choose how it looks; you can change it later.', 'astravita-sites-network' ); ?></p>
						<?php if ( ! $row->site_id ) : ?>
							<div class="avsn-more">
								<label for="avsn-theme"><?php esc_html_e( 'Theme', 'astravita-sites-network' ); ?></label>
								<select id="avsn-theme" name="theme">
									<?php foreach ( AVSN_Switcher::themes() as $slug => $title ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $title ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						<?php elseif ( 'wordpress' === $row->mode ) : ?>
							<p><a href="<?php echo esc_url( get_admin_url( $row->site_id ) ); ?>"><?php esc_html_e( 'Open the dashboard', 'astravita-sites-network' ); ?></a></p>
						<?php endif; ?>
					</div>

					<?php if ( $github ) : ?>
					<div class="avsn-choice">
						<label><input type="radio" name="mode" value="github" <?php checked( $chosen, 'github' ); ?>> <strong><?php echo esc_html( $labels['github'] ); ?></strong></label>
						<p><?php esc_html_e( 'Your own GitHub Pages site, shown at this address.', 'astravita-sites-network' ); ?></p>
						<div class="avsn-more">
							<ol>
								<li>
									<?php esc_html_e( 'Add the AstraVita menu to your page: paste this line into the head of index.html. On other pages too, if you want the menu there.', 'astravita-sites-network' ); ?>
									<code class="avsn-code"><?php echo esc_html( AVSN_GitHub::menu_code() ); ?></code>
									<button type="button" class="button button-small" data-avsn-copy="<?php echo esc_attr( AVSN_GitHub::menu_code() ); ?>" data-avsn-done="<?php esc_attr_e( 'Copied', 'astravita-sites-network' ); ?>" hidden><?php esc_html_e( 'Copy', 'astravita-sites-network' ); ?></button>
								</li>
								<li><?php esc_html_e( 'In your GitHub repository open Settings → Pages.', 'astravita-sites-network' ); ?><?php if ( $pages ) : ?> <a href="<?php echo esc_url( $pages ); ?>"><?php esc_html_e( 'Open it on GitHub', 'astravita-sites-network' ); ?></a><?php endif; ?></li>
								<li><?php esc_html_e( 'Under Branch choose main and / (root), then save. Your page must be in the main branch, and the repository must be public.', 'astravita-sites-network' ); ?></li>
								<li><?php esc_html_e( 'Under Custom domain enter this address and save:', 'astravita-sites-network' ); ?> <code><?php echo esc_html( $host ); ?></code> <button type="button" class="button button-small" data-avsn-copy="<?php echo esc_attr( $host ); ?>" data-avsn-done="<?php esc_attr_e( 'Copied', 'astravita-sites-network' ); ?>" hidden><?php esc_html_e( 'Copy', 'astravita-sites-network' ); ?></button></li>
								<li><?php esc_html_e( 'Paste the repository link below and press Save. We check your page and connect it.', 'astravita-sites-network' ); ?></li>
								<li><?php esc_html_e( 'Later, when GitHub allows it, tick Enforce HTTPS there.', 'astravita-sites-network' ); ?></li>
							</ol>
							<label for="avsn-gh-link"><?php esc_html_e( 'Repository link', 'astravita-sites-network' ); ?></label>
							<input id="avsn-gh-link" name="gh_link" type="text" inputmode="url" maxlength="300" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="https://github.com/anna/my-site" value="<?php echo esc_attr( $link ); ?>"<?php echo $bad ? ' aria-invalid="true" aria-describedby="avsn-msg"' : ''; ?>>
							<p><?php esc_html_e( 'Keep the menu code on your page. We look for it every day at midday.', 'astravita-sites-network' ); ?></p>
						</div>
					</div>
					<?php endif; ?>
				</fieldset>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'astravita-sites-network' ); ?></button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
