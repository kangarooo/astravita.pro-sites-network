<?php
defined( 'ABSPATH' ) || exit;

/** Network Admin → Sites → Member websites: every name, waiting DNS changes, and the settings. */
final class AVSN_Network_Admin {

	private const PER_PAGE = 50;

	public static function init(): void {
		add_action( 'network_admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_avsn_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_avsn_check', array( __CLASS__, 'check' ) );
		add_action( 'admin_post_avsn_answer', array( __CLASS__, 'answer' ) );
		add_action( 'admin_post_avsn_external', array( __CLASS__, 'external' ) );
		add_action( 'admin_post_avsn_disconnect', array( __CLASS__, 'disconnect' ) );
	}

	public static function menu(): void {
		$title = __( 'Member websites', 'astravita-sites-network' );
		$count = AVSN_Names::count_dns( 'waiting' );
		$badge = $count ? ' <span class="awaiting-mod">' . number_format_i18n( $count ) . '</span>' : '';
		add_submenu_page( 'sites.php', $title, $title . $badge, 'manage_network_options', 'avsn-names', array( __CLASS__, 'render' ) );
	}

	private static function back( string $done ): never {
		wp_safe_redirect( add_query_arg( 'avsn_done', $done, network_admin_url( 'sites.php?page=avsn-names' ) ) );
		exit;
	}

	public static function save(): void {
		check_admin_referer( 'avsn_settings' );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		AVSN_Settings::save( wp_unslash( $_POST ) );
		if ( AVSN_DNS::is_manual() ) {
			self::back( 'saved' );
		}
		$result = AVSN_DNS::test();
		set_site_transient( 'avsn_dns_test', is_wp_error( $result ) ? (string) ( $result->get_error_data() ?: $result->get_error_message() ) : '', 5 * MINUTE_IN_SECONDS );
		self::back( is_wp_error( $result ) ? 'dns_bad' : 'dns_ok' );
	}

	/** Runs the hourly checks now, e.g. after adding a record by hand. */
	public static function check(): void {
		check_admin_referer( 'avsn_check' );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		AVSN_Switcher::tick();
		self::back( 'checked' );
	}

	/** Approve or decline a member's GitHub page. */
	public static function answer(): void {
		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		check_admin_referer( 'avsn_answer_' . $name );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		if ( 'remove' === ( $_POST['answer'] ?? '' ) ) {
			self::back( AVSN_Switcher::unregister( $name ) ? 'unregistered' : 'busy' );
		}
		$yes    = 'yes' === ( $_POST['answer'] ?? '' );
		$result = $yes ? AVSN_Switcher::approve( $name ) : AVSN_Switcher::decline( $name );
		self::back( is_wp_error( $result ) ? 'busy' : ( $yes ? 'approved' : 'declined' ) );
	}

	/** Adds or removes an address that already worked before this plugin. */
	public static function external(): void {
		check_admin_referer( 'avsn_external' );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$field = static fn( string $key ): string => sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ); // phpcs:ignore WordPress.Security -- nonce checked above, sanitized here.
		if ( '' !== $field( 'remove' ) ) {
			self::back( AVSN_Switcher::remove_external( $field( 'remove' ) ) ? 'removed' : 'busy' );
		}
		$result = AVSN_Switcher::add_external( $field( 'name' ), $field( 'login' ), $field( 'link' ) );
		self::back( is_wp_error( $result ) ? $result->get_error_code() : 'added' );
	}

	public static function disconnect(): void {
		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		check_admin_referer( 'avsn_disconnect_' . $name );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		self::back( AVSN_Switcher::disconnect( $name ) ? 'disconnected' : 'busy' );
	}

	/** Hourly checks not running means dead GitHub pages stay connected. */
	/** Links to what the address shows or will show. */
	private static function content( object $row ): void {
		$links = array();
		$user  = get_userdata( $row->user_id );
		if ( $row->page_id ) {
			$links[ 'publish' === get_post_status( $row->page_id ) ? (string) get_permalink( $row->page_id ) : get_admin_url( get_main_site_id(), "post.php?post=$row->page_id&action=edit" ) ] = __( 'Open the page', 'astravita-sites-network' );
		} elseif ( $user && 'external' !== $row->dns_status ) {
			$links[ AVSN_Router::profile_url( $user ) ] = __( 'Open the profile', 'astravita-sites-network' );
		}
		if ( 'profile' !== $row->mode ) {
			$links[ AVSN_My_Site::open_url( $row ) ] = __( 'Open the website', 'astravita-sites-network' );
		}
		if ( $row->gh_user && ( 'profile' !== $row->mode || 'none' !== $row->dns_status ) ) {
			$links[ AVSN_GitHub::link( $row->gh_user, $row->gh_repo ) ] = __( 'GitHub code', 'astravita-sites-network' );
		}
		foreach ( $links as $url => $text ) {
			echo '<a class="button button-small" target="_blank" rel="noopener" href="' . esc_url( $url ) . '">' . esc_html( $text ) . '<span class="screen-reader-text"> ' . esc_html( $row->name ) . '</span></a> ';
		}
	}

	private static function checks_are_late(): bool {
		return AVSN_Names::count_dns( 'active' ) + AVSN_Names::count_dns( 'waiting' ) > 0 && (int) get_site_option( 'avsn_last_tick' ) < time() - 3 * HOUR_IN_SECONDS;
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only list.
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$page   = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
		$done   = sanitize_key( $_GET['avsn_done'] ?? '' );
		// phpcs:enable
		list( $rows, $total ) = AVSN_Names::page( $page, self::PER_PAGE, $search );
		$waiting              = AVSN_DNS::is_manual() ? AVSN_Names::with_dns( array( 'adding', 'removing' ) ) : array();
		$provider             = AVSN_Settings::get( 'provider' );
		$modes                = array( 'profile' => 'Profile', 'wordpress' => 'WordPress', 'github' => 'GitHub' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Member websites', 'astravita-sites-network' ); ?></h1>
			<?php if ( $done ) : ?>
				<div class="notice notice-<?php echo in_array( $done, array( 'busy', 'dns_bad', 'avsn_input', 'avsn_occupied' ), true ) ? 'error' : 'success'; ?>"><p>
				<?php
				echo esc_html(
					match ( $done ) {
						'checked'      => __( 'Checks finished.', 'astravita-sites-network' ),
						'disconnected' => __( 'Disconnected. The member was told by email. To stop them connecting again, add the name to the reserved names below.', 'astravita-sites-network' ),
						'dns_ok'       => __( 'Saved and tested: records can be added and deleted. Member addresses are now connected and disconnected by themselves.', 'astravita-sites-network' ),
						/* translators: %s: reason, in English */
						'dns_bad'      => sprintf( __( 'Saved, but the DNS test failed: %s. Check the token and its permissions.', 'astravita-sites-network' ), (string) get_site_transient( 'avsn_dns_test' ) ),
						'busy'         => __( 'This name could not be changed right now. Try again in a minute.', 'astravita-sites-network' ),
						'unregistered' => __( 'The registration was removed.', 'astravita-sites-network' ),
						'approved'     => __( 'Approved. The member was told by email.', 'astravita-sites-network' ),
						'declined'     => __( 'Declined. The member was told by email.', 'astravita-sites-network' ),
						'added'        => __( 'Added. The address is on the member\'s Sites tab.', 'astravita-sites-network' ),
						'removed'      => __( 'Removed from the list. The page and its DNS record were not changed.', 'astravita-sites-network' ),
						'avsn_input'   => __( 'Check the address name, the username and the repository link.', 'astravita-sites-network' ),
						'avsn_occupied' => __( 'This name is already used by a member or a site.', 'astravita-sites-network' ),
						default        => __( 'Settings saved.', 'astravita-sites-network' ),
					}
				);
				?>
				</p></div>
			<?php endif; ?>
			<?php if ( ! is_subdomain_install() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'This network uses folders, not subdomains, so member addresses cannot work.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! AVSN_Settings::github_off() && AVSN_Settings::cookies_are_shared() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Login cookies are shared with all subdomains, so browsers also send them to members\' GitHub pages. Until they are limited to the main site (see the README), approve only people you trust: a page can change after you approve it.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>

			<?php if ( false === AVSN_DNS::wildcard() ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: %s: domain */ __( 'Members cannot create WordPress sites yet: *.%s does not lead to this WordPress. Profiles, pages and GitHub sites work without that.', 'astravita-sites-network' ), AVSN_Settings::domain() ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! AVSN_GitHub::menu_url() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'GitHub sites cannot be connected: the AstraVita menu plugin 0.3 or newer is not active.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>
			<?php if ( self::checks_are_late() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'The hourly checks have not run for over 3 hours. Check that WP-Cron works on the main site.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>
			<?php if ( get_site_transient( 'avsn_outage' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'In the last day many GitHub pages failed their check at the same time, so nobody was disconnected.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>

			<?php $asked = AVSN_Names::to_approve(); ?>
			<?php if ( $asked ) : ?>
				<h2><?php esc_html_e( 'Waiting for your approval', 'astravita-sites-network' ); ?></h2>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Address', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Who', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Content', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Action', 'astravita-sites-network' ); ?></th></tr></thead><tbody>
				<?php foreach ( $asked as $row ) : ?>
					<?php $user = get_userdata( $row->user_id ); ?>
					<tr>
						<td><?php echo esc_html( AVSN_Names::host( $row->name ) ); ?></td>
						<td>@<?php echo esc_html( $user ? $user->user_login : '' ); ?>
							<?php if ( $row->page_id ) : ?>
								<br><a style="text-decoration:underline" href="<?php echo esc_url( get_admin_url( get_main_site_id(), "post.php?post=$row->page_id&action=edit" ) ); ?>"><?php echo esc_html( get_the_title( $row->page_id ) ); ?></a>
								<?php echo 'pending' === get_post_status( $row->page_id ) ? esc_html__( '(new page, opens with your approval)', 'astravita-sites-network' ) : ''; ?>
							<?php endif; ?>
						</td>
						<td><?php self::content( $row ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="avsn_answer"><input type="hidden" name="name" value="<?php echo esc_attr( $row->name ); ?>"><?php wp_nonce_field( 'avsn_answer_' . $row->name ); ?>
								<button class="button button-primary" name="answer" value="yes"><?php esc_html_e( 'Approve', 'astravita-sites-network' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row->name ); ?></span></button>
								<button class="button" name="answer" value="no"><?php esc_html_e( 'Decline', 'astravita-sites-network' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row->name ); ?></span></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>

			<?php if ( $waiting ) : ?>
				<h2><?php esc_html_e( 'DNS changes for you to make', 'astravita-sites-network' ); ?></h2>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Do', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Type', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Name', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Points to', 'astravita-sites-network' ); ?></th></tr></thead><tbody>
				<?php foreach ( $waiting as $row ) : ?>
					<tr><td><strong><?php 'adding' === $row->dns_status ? esc_html_e( 'Add', 'astravita-sites-network' ) : esc_html_e( 'Delete', 'astravita-sites-network' ); ?></strong></td><td>CNAME</td><td><code><?php echo esc_html( $row->name ); ?></code></td><td><code><?php echo esc_html( $row->dns_target ); ?></code></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<p><?php esc_html_e( 'In Cloudflare choose DNS only for these records, not Proxied. Otherwise the rule for member addresses takes them over.', 'astravita-sites-network' ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>" style="margin:1em 0">
				<input type="hidden" name="action" value="avsn_check"><?php wp_nonce_field( 'avsn_check' ); ?>
				<button class="button"><?php esc_html_e( 'Check now', 'astravita-sites-network' ); ?></button>
			</form>

			<form method="get"><input type="hidden" name="page" value="avsn-names">
				<p class="search-box"><label class="screen-reader-text" for="avsn-s"><?php esc_html_e( 'Search names', 'astravita-sites-network' ); ?></label><input id="avsn-s" type="search" name="s" value="<?php echo esc_attr( $search ); ?>"> <button class="button"><?php esc_html_e( 'Search names', 'astravita-sites-network' ); ?></button></p>
			</form>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Address', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Who', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Shows', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Content', 'astravita-sites-network' ); ?></th><th>DNS</th><th><?php esc_html_e( 'Last check', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Note', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Action', 'astravita-sites-network' ); ?></th></tr></thead><tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( AVSN_Names::host( $row->name ) ); ?></td>
					<td>@<?php echo esc_html( get_userdata( $row->user_id )->user_login ?? '' ); ?></td>
					<td><?php echo esc_html( 'waiting' === $row->registered ? __( 'Waits for your approval', 'astravita-sites-network' ) : ( $modes[ $row->mode ] ?? $row->mode ) ); ?></td>
					<td><?php self::content( $row ); ?></td>
					<td><?php echo esc_html( $row->dns_status . ( $row->fails ? " ({$row->fails} failed)" : '' ) . ( $row->menu_fails ? ', ' . __( 'menu missing', 'astravita-sites-network' ) : '' ) ); ?></td>
					<td><?php echo esc_html( (string) $row->checked_at ); ?></td>
					<td><?php echo esc_html( trim( $row->dns_error . ' ' . $row->note ) ); ?></td>
					<td>
					<?php if ( in_array( $row->dns_status, array( 'active', 'adding' ), true ) ) : ?>
						<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="avsn_disconnect"><input type="hidden" name="name" value="<?php echo esc_attr( $row->name ); ?>"><?php wp_nonce_field( 'avsn_disconnect_' . $row->name ); ?>
							<button class="button button-small"><?php esc_html_e( 'Disconnect GitHub', 'astravita-sites-network' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row->name ); ?></span></button>
						</form>
					<?php elseif ( 'external' === $row->dns_status ) : ?>
						<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="avsn_external"><input type="hidden" name="remove" value="<?php echo esc_attr( $row->name ); ?>"><?php wp_nonce_field( 'avsn_external' ); ?>
							<button class="button button-small"><?php esc_html_e( 'Remove from list', 'astravita-sites-network' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row->name ); ?></span></button>
						</form>
					<?php elseif ( 'none' === $row->dns_status && ! $row->site_id && 'open' === $row->registered ) : ?>
						<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="avsn_answer"><input type="hidden" name="name" value="<?php echo esc_attr( $row->name ); ?>"><?php wp_nonce_field( 'avsn_answer_' . $row->name ); ?>
							<button class="button button-small" name="answer" value="remove"><?php esc_html_e( 'Remove registration', 'astravita-sites-network' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row->name ); ?></span></button>
						</form>
					<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="8"><?php esc_html_e( 'No websites are registered yet.', 'astravita-sites-network' ); ?></td></tr>
			<?php endif; ?>
			</tbody></table>
			<?php echo wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => max( 1, (int) ceil( $total / self::PER_PAGE ) ) ) ) ); ?>

			<h2><?php esc_html_e( 'Add an existing address', 'astravita-sites-network' ); ?></h2>
			<p><?php esc_html_e( 'For a page that already works on its own subdomain. It appears on the member\'s Sites tab and nobody else can take the name. DNS is not changed.', 'astravita-sites-network' ); ?></p>
			<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avsn_external"><?php wp_nonce_field( 'avsn_external' ); ?>
				<table class="form-table" role="presentation">
					<tr><th><label for="avsn-x-name"><?php esc_html_e( 'Address', 'astravita-sites-network' ); ?></label></th><td><input id="avsn-x-name" type="text" name="name" required maxlength="63">.<?php echo esc_html( AVSN_Settings::domain() ); ?></td></tr>
					<tr><th><label for="avsn-x-login"><?php esc_html_e( 'Username of the member', 'astravita-sites-network' ); ?></label></th><td><input id="avsn-x-login" type="text" name="login" required></td></tr>
					<tr><th><label for="avsn-x-link"><?php esc_html_e( 'Repository link', 'astravita-sites-network' ); ?></label></th><td><input id="avsn-x-link" type="text" class="regular-text" name="link"></td></tr>
				</table>
				<?php submit_button( __( 'Add address', 'astravita-sites-network' ), 'secondary' ); ?>
			</form>

			<h2><?php esc_html_e( 'Settings', 'astravita-sites-network' ); ?></h2>
			<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avsn_settings"><?php wp_nonce_field( 'avsn_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'GitHub sites', 'astravita-sites-network' ); ?></th><td><label class="screen-reader-text" for="avsn-allow"><?php esc_html_e( 'GitHub sites', 'astravita-sites-network' ); ?></label>
						<?php $who = 1 === AVSN_Settings::get( 'allow_github' ) ? 'all' : AVSN_Settings::get( 'allow_github' ); ?>
						<select id="avsn-allow" name="allow_github">
							<option value="off" <?php selected( in_array( $who, array( 0, 'off' ), true ) ); ?>><?php esc_html_e( 'Off', 'astravita-sites-network' ); ?></option>
							<option value="admins" <?php selected( $who, 'admins' ); ?>><?php esc_html_e( 'After your approval', 'astravita-sites-network' ); ?></option>
							<option value="all" <?php selected( $who, 'all' ); ?>><?php esc_html_e( 'At once for verified members and approved pages', 'astravita-sites-network' ); ?></option>
						</select></td></tr>
					<tr><th><label for="avsn-provider"><?php esc_html_e( 'DNS records', 'astravita-sites-network' ); ?></label></th><td><select id="avsn-provider" name="provider">
						<option value="manual" <?php selected( $provider, 'manual' ); ?>><?php esc_html_e( 'I add them by hand', 'astravita-sites-network' ); ?></option>
						<option value="cloudflare" <?php selected( $provider, 'cloudflare' ); ?>>Cloudflare</option>
						<option value="hostinger" <?php selected( $provider, 'hostinger' ); ?>>Hostinger</option>
					</select></td></tr>
					<tr><th><label for="avsn-zone"><?php esc_html_e( 'Cloudflare zone ID', 'astravita-sites-network' ); ?></label></th><td><input id="avsn-zone" type="text" class="regular-text" name="cf_zone_id" value="<?php echo esc_attr( (string) AVSN_Settings::get( 'cf_zone_id' ) ); ?>"><p class="description"><?php esc_html_e( 'Leave empty: we find it with the token.', 'astravita-sites-network' ); ?></p></td></tr>
					<?php
					foreach ( array( 'cf_token' => array( 'Cloudflare API token', 'AVSN_CF_TOKEN' ), 'hostinger_token' => array( 'Hostinger API token', 'AVSN_HOSTINGER_TOKEN' ) ) as $key => $info ) :
						$saved = (bool) AVSN_Settings::get( $key );
						?>
						<tr><th><label for="avsn-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $info[0] ); ?></label></th><td>
						<?php if ( AVSN_Settings::from_constant( $key ) ) : ?>
							<?php esc_html_e( 'Set in wp-config.php', 'astravita-sites-network' ); ?>
						<?php else : ?>
							<input id="avsn-<?php echo esc_attr( $key ); ?>" class="regular-text" type="password" name="<?php echo esc_attr( $key ); ?>" autocomplete="new-password" placeholder="<?php echo $saved ? esc_attr__( 'Saved. Leave empty to keep it.', 'astravita-sites-network' ) : ''; ?>">
							<?php if ( $saved ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>_clear" value="1"> <?php esc_html_e( 'Delete', 'astravita-sites-network' ); ?></label>
							<?php endif; ?>
							<?php if ( 'cf_token' === $key ) : ?>
								<ol>
									<li><a href="https://dash.cloudflare.com/profile/api-tokens" target="_blank" rel="noopener"><?php esc_html_e( 'Open API tokens in Cloudflare', 'astravita-sites-network' ); ?></a> <?php esc_html_e( 'and choose Create token, then the Edit zone DNS template.', 'astravita-sites-network' ); ?></li>
									<li><?php esc_html_e( 'Permissions: Zone, DNS, Edit. Add one more: Zone, Zone, Read.', 'astravita-sites-network' ); ?></li>
									<li><?php echo esc_html( sprintf( /* translators: %s: domain */ __( 'Zone resources: only %s.', 'astravita-sites-network' ), AVSN_Settings::domain() ) ); ?></li>
									<li><?php esc_html_e( 'Create it, copy the token, paste it here, choose Cloudflare under DNS records and save. We add and delete a test record to check it.', 'astravita-sites-network' ); ?></li>
								</ol>
							<?php endif; ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: constant name */ __( 'Safer: define( \'%s\', \'...\' ) in wp-config.php.', 'astravita-sites-network' ), $info[1] ) ); ?></p>
						<?php endif; ?>
						</td></tr>
					<?php endforeach; ?>
					<tr><th><label for="avsn-testers"><?php esc_html_e( 'Testers', 'astravita-sites-network' ); ?></label></th><td><input id="avsn-testers" type="text" class="regular-text" name="testers" value="<?php echo esc_attr( (string) AVSN_Settings::get( 'testers' ) ); ?>"><p class="description"><?php esc_html_e( 'Usernames that connect GitHub at once, without Smart-ID or approval, separated with commas. Only people you trust.', 'astravita-sites-network' ); ?></p></td></tr>
					<tr><th><label for="avsn-reserved"><?php esc_html_e( 'More reserved names', 'astravita-sites-network' ); ?></label></th><td><textarea id="avsn-reserved" class="large-text" rows="3" name="extra_reserved"><?php echo esc_textarea( (string) AVSN_Settings::get( 'extra_reserved' ) ); ?></textarea><p class="description"><?php esc_html_e( 'Separate with commas. www, mail, admin and other common names are always reserved.', 'astravita-sites-network' ); ?></p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
