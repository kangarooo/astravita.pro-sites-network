<?php
defined( 'ABSPATH' ) || exit;

/** Network Admin → Sites → Member names: every name, waiting DNS changes, and the settings. */
final class AVSN_Network_Admin {

	private const PER_PAGE = 50;

	public static function init(): void {
		add_action( 'network_admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_avsn_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_avsn_check', array( __CLASS__, 'check' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'sites.php', __( 'Member names', 'astravita-sites-network' ), __( 'Member names', 'astravita-sites-network' ), 'manage_network_options', 'avsn-names', array( __CLASS__, 'render' ) );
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
		self::back( 'saved' );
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
			<h1><?php esc_html_e( 'Member names', 'astravita-sites-network' ); ?></h1>
			<?php if ( $done ) : ?>
				<div class="notice notice-success"><p><?php 'checked' === $done ? esc_html_e( 'Checks finished.', 'astravita-sites-network' ) : esc_html_e( 'Settings saved.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! is_subdomain_install() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'This network uses folders, not subdomains, so member addresses cannot work.', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>
			<?php if ( AVSN_Settings::get( 'allow_github' ) && defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN && str_ends_with( '.' . AVSN_Settings::domain(), '.' . ltrim( COOKIE_DOMAIN, '.' ) ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Login cookies are shared with all subdomains, so browsers also send them to members\' GitHub pages. Limit them to the main site before opening GitHub sites to everyone (see the README).', 'astravita-sites-network' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $waiting ) : ?>
				<h2><?php esc_html_e( 'DNS changes for you to make', 'astravita-sites-network' ); ?></h2>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Do', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Type', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Name', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Points to', 'astravita-sites-network' ); ?></th></tr></thead><tbody>
				<?php foreach ( $waiting as $row ) : ?>
					<tr><td><strong><?php 'adding' === $row->dns_status ? esc_html_e( 'Add', 'astravita-sites-network' ) : esc_html_e( 'Delete', 'astravita-sites-network' ); ?></strong></td><td>CNAME</td><td><code><?php echo esc_html( $row->name ); ?></code></td><td><code><?php echo esc_html( $row->dns_target ); ?></code></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>" style="margin:1em 0">
				<input type="hidden" name="action" value="avsn_check"><?php wp_nonce_field( 'avsn_check' ); ?>
				<button class="button"><?php esc_html_e( 'Check now', 'astravita-sites-network' ); ?></button>
			</form>

			<form method="get"><input type="hidden" name="page" value="avsn-names">
				<p class="search-box"><label class="screen-reader-text" for="avsn-s"><?php esc_html_e( 'Search names', 'astravita-sites-network' ); ?></label><input id="avsn-s" type="search" name="s" value="<?php echo esc_attr( $search ); ?>"> <button class="button"><?php esc_html_e( 'Search names', 'astravita-sites-network' ); ?></button></p>
			</form>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Address', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Shows', 'astravita-sites-network' ); ?></th><th>GitHub</th><th>DNS</th><th><?php esc_html_e( 'Last check', 'astravita-sites-network' ); ?></th><th><?php esc_html_e( 'Note', 'astravita-sites-network' ); ?></th></tr></thead><tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( AVSN_Names::host( $row->name ) ); ?></td>
					<td><?php echo esc_html( $modes[ $row->mode ] ?? $row->mode ); ?></td>
					<td><?php echo esc_html( $row->gh_user ? $row->gh_user . '/' . ( $row->gh_repo ?: $row->gh_user . '.github.io' ) : '' ); ?></td>
					<td><?php echo esc_html( $row->dns_status . ( $row->fails ? " ({$row->fails} failed)" : '' ) ); ?></td>
					<td><?php echo esc_html( (string) $row->checked_at ); ?></td>
					<td><?php echo esc_html( trim( $row->dns_error . ' ' . $row->note ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="6"><?php esc_html_e( 'No names yet. A name appears when its member opens My Site.', 'astravita-sites-network' ); ?></td></tr>
			<?php endif; ?>
			</tbody></table>
			<?php echo wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => max( 1, (int) ceil( $total / self::PER_PAGE ) ) ) ) ); ?>

			<h2><?php esc_html_e( 'Settings', 'astravita-sites-network' ); ?></h2>
			<form method="post" action="<?php echo esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avsn_settings"><?php wp_nonce_field( 'avsn_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'GitHub sites', 'astravita-sites-network' ); ?></th><td><label><input type="checkbox" name="allow_github" value="1" <?php checked( (bool) AVSN_Settings::get( 'allow_github' ) ); ?>> <?php esc_html_e( 'Members can connect GitHub Pages', 'astravita-sites-network' ); ?></label></td></tr>
					<tr><th><label for="avsn-provider"><?php esc_html_e( 'DNS records', 'astravita-sites-network' ); ?></label></th><td><select id="avsn-provider" name="provider">
						<option value="manual" <?php selected( $provider, 'manual' ); ?>><?php esc_html_e( 'I add them by hand', 'astravita-sites-network' ); ?></option>
						<option value="cloudflare" <?php selected( $provider, 'cloudflare' ); ?>>Cloudflare</option>
						<option value="hostinger" <?php selected( $provider, 'hostinger' ); ?>>Hostinger</option>
					</select></td></tr>
					<tr><th><label for="avsn-zone"><?php esc_html_e( 'Cloudflare zone ID', 'astravita-sites-network' ); ?></label></th><td><input id="avsn-zone" type="text" class="regular-text" name="cf_zone_id" value="<?php echo esc_attr( (string) AVSN_Settings::get( 'cf_zone_id' ) ); ?>"></td></tr>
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
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: constant name */ __( 'Safer: define( \'%s\', \'...\' ) in wp-config.php.', 'astravita-sites-network' ), $info[1] ) ); ?></p>
						<?php endif; ?>
						</td></tr>
					<?php endforeach; ?>
					<tr><th><label for="avsn-reserved"><?php esc_html_e( 'More reserved names', 'astravita-sites-network' ); ?></label></th><td><textarea id="avsn-reserved" class="large-text" rows="3" name="extra_reserved"><?php echo esc_textarea( (string) AVSN_Settings::get( 'extra_reserved' ) ); ?></textarea><p class="description"><?php esc_html_e( 'Separate with commas. www, mail, admin and other common names are always reserved.', 'astravita-sites-network' ); ?></p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
