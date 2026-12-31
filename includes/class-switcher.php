<?php
defined( 'ABSPATH' ) || exit;

/** The switch itself: profile ↔ WordPress ↔ GitHub, and the checks that keep it safe. */
final class AVSN_Switcher {

	private const HIDDEN = 'avsn_hidden';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'avsn_tick', array( __CLASS__, 'tick' ) );
		add_action( 'avsn_menu_day', array( __CLASS__, 'menu_day' ) );
		add_action( 'avid_member_site_created', array( __CLASS__, 'site_created' ), 10, 2 );
		add_action( 'wp_uninitialize_site', array( __CLASS__, 'site_deleted' ) );
		add_action( 'unarchive_blog', array( __CLASS__, 'forget_hidden' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'user_gone' ) );
		add_action( 'make_spam_user', array( __CLASS__, 'user_gone' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'page_gone' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'page_gone' ) );
	}

	public static function schedule(): void {
		if ( is_main_site() && ! wp_next_scheduled( 'avsn_tick' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'avsn_tick' );
		}
		if ( is_main_site() && ! wp_next_scheduled( 'avsn_menu_day' ) ) {
			wp_schedule_single_event( self::next_midday(), 'avsn_menu_day' );
		}
	}

	/** Same rule as AstraVita ID: Smart-ID verified 16+ members. */
	public static function may_choose( int $user_id ): bool {
		$user = get_userdata( $user_id );
		$ok   = $user && empty( $user->spam ) && ( AVSN_Settings::is_tester( $user_id ) || ( function_exists( 'avid_is_verified_adult' ) && avid_is_verified_adult( $user_id ) ) );
		return (bool) apply_filters( 'avsn_may_choose', $ok, $user_id );
	}

	/** May have a page at all: every member except children's accounts. */
	public static function may_use( int $user_id ): bool {
		$user = get_userdata( $user_id );
		$ok   = $user && empty( $user->spam ) && ! ( class_exists( 'AVID_Kids' ) && AVID_Kids::is_kid( $user_id ) );
		return (bool) apply_filters( 'avsn_may_use', $ok, $user_id );
	}

	/**
	 * May ask for something new. AstraVita ID lets only Smart-ID verified members post; until
	 * Smart-ID is set up nobody can be, so the admin's approval of each page counts instead.
	 */
	public static function may_ask( int $user_id ): bool {
		if ( ! self::may_use( $user_id ) ) {
			return false;
		}
		$ready = class_exists( 'AVID_OIDC' ) && AVID_OIDC::is_configured();
		if ( ! apply_filters( 'avsn_smart_id_ready', $ready ) || is_super_admin( $user_id ) || AVSN_Settings::is_tester( $user_id ) ) {
			return true;
		}
		return ! ( class_exists( 'AVID_Content_Gate' ) && AVID_Settings::get( 'verified_only_content' ) && AVID_Content_Gate::limited( $user_id ) );
	}

	/* ------------------------------------------------------------- choices
	 * $page_id: the choice is for an AstraVita Page the member owns; 0 = for themselves.
	 */

	public static function to_profile( int $user_id, int $page_id = 0 ): true|WP_Error {
		return self::locked( $user_id, $page_id, array( __CLASS__, 'do_profile' ) );
	}

	/** Runs one change with the name locked, on the row as it is once we hold the lock. */
	private static function locked( int $user_id, int $page_id, callable $change ): true|WP_Error {
		$row = self::row_or_error( $user_id, $page_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$name = $row->name;
		if ( ! AVSN_Names::lock( $name, (int) apply_filters( 'avsn_lock_wait', 15 ) ) ) {
			return new WP_Error( 'avsn_busy', __( 'Your last change is still being saved. Wait a moment and try again.', 'astravita-sites-network' ) );
		}
		try {
			$row = self::row_or_error( $user_id, $page_id );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$new    = ! $row->saved;
			$result = $change( AVSN_Names::keep( $row ) );
			$now    = AVSN_Names::get( $name );
			if ( $new && is_wp_error( $result ) && 'none' === $now->dns_status && ! $now->site_id ) {
				AVSN_Names::delete( $name ); // Nothing was registered.
			} elseif ( '' === $now->registered ) {
				self::register( $now, $user_id );
			}
			return $result;
		} finally {
			AVSN_Names::unlock( $name );
		}
	}

	/** The first choice for an address registers it. Trusted people's addresses open at once, the others wait for the admin. */
	private static function register( object $row, int $user_id ): void {
		$trusted = is_super_admin( $user_id ) || AVSN_Settings::is_tester( $user_id ) || ( function_exists( 'avid_is_verified_adult' ) && avid_is_verified_adult( $user_id ) );
		$open    = $trusted || in_array( $row->dns_status, array( 'active', 'adding' ), true );
		AVSN_Names::save( $row->name, array( 'registered' => $open ? 'open' : 'waiting' ) );
		if ( ! $open && 'asked' !== $row->dns_status ) { // do_github() has written already.
			self::tell_waiting( $row->name, (string) ( $row->page_id ? get_permalink( $row->page_id ) : AVSN_Router::profile_url( get_userdata( $user_id ) ) ) );
		}
		AVSN_Websites::changed();
	}

	private static function tell_waiting( string $name, string $content ): void {
		self::mail_admin( sprintf( /* translators: %s: address */ __( '%s waits for your approval', 'astravita-sites-network' ), AVSN_Names::host( $name ) ), $content . "\n\n" . network_admin_url( 'sites.php?page=avsn-names' ) );
	}

	private static function do_profile( object $row ): true {
		self::hide_site( $row->site_id );
		AVSN_Names::save( $row->name, array( 'mode' => 'profile', 'note' => '' ) );
		self::release_dns( $row->name );
		return true;
	}

	public static function to_wordpress( int $user_id, string $theme = '' ): true|WP_Error {
		if ( ! self::may_choose( $user_id ) ) {
			return new WP_Error( 'avsn_not_allowed', __( 'WordPress sites are only for Smart-ID verified members (16+).', 'astravita-sites-network' ) );
		}
		return self::locked( $user_id, 0, static fn( object $row ) => self::do_wordpress( $row, $theme ) );
	}

	private static function do_wordpress( object $row, string $theme ): true|WP_Error {
		$site_id = $row->site_id;
		if ( ! $site_id ) {
			if ( ! class_exists( 'AVID_Multisite' ) ) {
				return new WP_Error( 'avsn_no_id', __( 'WordPress sites need the AstraVita ID plugin.', 'astravita-sites-network' ) );
			}
			if ( '' !== $theme && ! isset( self::themes()[ $theme ] ) ) {
				return new WP_Error( 'avsn_theme', __( 'Please choose one of the listed themes.', 'astravita-sites-network' ) );
			}
			if ( false === AVSN_DNS::wildcard() ) {
				return new WP_Error( 'avsn_no_wildcard', __( 'WordPress sites are not open yet. We are still preparing their addresses.', 'astravita-sites-network' ) );
			}
			$installing = wp_installing();
			$site_id = AVID_Multisite::create_member_site( $row->user_id );
			wp_installing( $installing ); // Core leaves this on after making a site, and then drops transients.
			if ( ! $site_id ) {
				return new WP_Error( 'avsn_create', __( 'Your WordPress site could not be created. Please contact support.', 'astravita-sites-network' ) );
			}
			if ( '' !== $theme ) {
				switch_to_blog( $site_id );
				switch_theme( $theme );
				restore_current_blog();
			}
		}
		self::show_site( $site_id );
		AVSN_Names::save( $row->name, array( 'mode' => 'wordpress', 'site_id' => $site_id, 'note' => '' ) );
		self::release_dns( $row->name );
		return true;
	}

	/** Checks GitHub first, then adds the record; the old page stays until the record exists. */
	public static function to_github( int $user_id, string $gh_user, string $gh_repo, int $page_id = 0 ): true|WP_Error {
		if ( AVSN_Settings::github_off() ) {
			return new WP_Error( 'avsn_off', __( 'GitHub sites are switched off at the moment.', 'astravita-sites-network' ) );
		}
		if ( self::may_use( $user_id ) && ! self::may_ask( $user_id ) ) {
			return new WP_Error( 'avsn_verify', __( 'Confirm your age with Smart-ID first.', 'astravita-sites-network' ) );
		}
		if ( self::too_many_tries( $user_id ) ) {
			return new WP_Error( 'avsn_rate', __( 'You have tried many times. Wait 10 minutes, then try again.', 'astravita-sites-network' ) );
		}
		return self::locked( $user_id, $page_id, static fn( object $row ) => self::do_github( $row, $gh_user, $gh_repo, self::needs_no_approval( $user_id, $page_id ) ) );
	}

	public static function needs_no_approval( int $user_id, int $page_id ): bool {
		if ( ! AVSN_Settings::github_open( $user_id ) ) {
			return false;
		}
		return $page_id ? 'publish' === get_post_status( $page_id ) : self::may_choose( $user_id ) || is_super_admin( $user_id );
	}

	/** Ten GitHub tries in 10 minutes, so nobody can use us to flood GitHub or the DNS service. */
	private static function too_many_tries( int $user_id ): bool {
		$key   = "avsn_rate_$user_id";
		$tries = array_filter( (array) get_site_transient( $key ), static fn( $t ) => $t > time() - 10 * MINUTE_IN_SECONDS );
		if ( count( $tries ) >= 10 ) {
			return true;
		}
		$tries[] = time();
		set_site_transient( $key, $tries, 10 * MINUTE_IN_SECONDS );
		return false;
	}

	private static function do_github( object $row, string $gh_user, string $gh_repo, bool $at_once ): true|WP_Error {
		$gh_user = AVSN_GitHub::clean_user( $gh_user );
		$gh_repo = $gh_user ? AVSN_GitHub::clean_repo( $gh_repo, $gh_user ) : null;
		if ( ! $gh_user || null === $gh_repo ) {
			return new WP_Error( 'avsn_input', __( 'Please check the GitHub username and repository name.', 'astravita-sites-network' ) );
		}
		$host  = AVSN_Names::host( $row->name );
		$error = self::github_error( AVSN_GitHub::check( $gh_user, $gh_repo, $host ), $host );
		if ( $error ) {
			return $error;
		}
		if ( ! AVSN_GitHub::menu_url() ) {
			return new WP_Error( 'avsn_no_menu_plugin', __( 'GitHub sites cannot be connected right now. Please contact support.', 'astravita-sites-network' ) );
		}
		$error = self::github_error( AVSN_GitHub::check_menu( $gh_user, $gh_repo ), $host );
		if ( $error ) {
			return $error;
		}
		$target = AVSN_GitHub::target( $gh_user );
		if ( 'none' !== $row->dns_status && $row->dns_target !== $target && ! self::release_dns( $row->name ) ) {
			return new WP_Error( 'avsn_wait', __( 'Your previous GitHub address is still being removed. Please try again later.', 'astravita-sites-network' ) );
		}
		$before = AVSN_Names::get( $row->name );
		if ( ! $at_once && 'active' !== $before->dns_status && 'adding' !== $before->dns_status && "$gh_user/$gh_repo" !== $before->approved ) {
			AVSN_Names::save(
				$row->name,
				array(
					'mode'       => 'github' === $before->mode ? 'profile' : $before->mode,
					'gh_user'    => $gh_user,
					'gh_repo'    => $gh_repo,
					'dns_target' => $target,
					'dns_status' => 'asked',
					'note'       => '',
					'checked_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			if ( 'asked' !== $before->dns_status ) {
				self::tell_waiting( $row->name, AVSN_GitHub::link( $gh_user, $gh_repo ) );
			}
			return true;
		}
		AVSN_Names::save(
			$row->name,
			array(
				'gh_user'    => $gh_user,
				'gh_repo'    => $gh_repo,
				'dns_target' => $target,
				'dns_status' => 'active' === $before->dns_status ? 'active' : 'adding',
				'told'       => 'adding' === $before->dns_status ? $before->told : 0,
				'fails'      => 0,
				'menu_fails' => 0,
				'note'       => '',
				'checked_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return self::finish_github( $row->name );
	}

	/** Adds the record and, only once it exists, hides the WordPress site. */
	private static function finish_github( string $name ): true|WP_Error {
		$row    = AVSN_Names::get( $name );
		$result = AVSN_DNS::add( $name, $row->dns_target );
		if ( true === $result ) {
			AVSN_Names::save( $name, array( 'mode' => 'github', 'dns_status' => 'active', 'told' => 0, 'note' => '', 'dns_error' => '' ) );
			self::hide_site( $row->site_id );
			return true;
		}
		if ( is_wp_error( $result ) ) {
			$taken = 'avsn_taken' === $result->get_error_code();
			AVSN_Names::save(
				$name,
				array(
					'dns_status' => $taken ? 'none' : 'adding',
					'note'       => $taken ? $result->get_error_message() : '',
					'dns_error'  => (string) $result->get_error_data(),
				)
			);
			return $result;
		}
		if ( ! $row->told ) { // Manual mode: waiting for the admin.
			self::tell_admin_dns( $row, 'CNAME: ' . __( 'add', 'astravita-sites-network' ) );
		}
		return true;
	}

	/** @return bool Whether no record is left. */
	private static function release_dns( string $name ): bool {
		$row = AVSN_Names::get( $name );
		if ( ! $row || 'none' === $row->dns_status ) {
			return true;
		}
		if ( 'asked' === $row->dns_status ) { // There is no record yet.
			AVSN_Names::save( $name, array( 'dns_status' => 'none', 'dns_target' => '' ) );
			if ( ! $row->user_id ) {
				AVSN_Names::delete( $name );
			}
			return true;
		}
		$result = AVSN_DNS::remove( $name, $row->dns_target );
		$done   = true === $result;
		$data   = array(
			'dns_status' => $done ? 'none' : 'removing',
			'fails'      => 0,
			'dns_error'  => is_wp_error( $result ) ? (string) $result->get_error_data() : '',
		);
		if ( $done ) {
			$data['dns_target'] = '';
		}
		if ( 'removing' !== $row->dns_status ) {
			$data['told'] = 0;
			$row->told    = 0;
		}
		if ( $done && ! $row->user_id ) { // The account is gone, and now so is the record.
			AVSN_Names::delete( $name );
			return true;
		}
		AVSN_Names::save( $name, $data );
		if ( false === $result && ! $row->told ) {
			self::tell_admin_dns( $row, 'CNAME: ' . __( 'delete', 'astravita-sites-network' ) );
		}
		return $done;
	}

	/** One email per record that has to be added or deleted by hand. */
	private static function tell_admin_dns( object $row, string $what ): void {
		AVSN_Names::save( $row->name, array( 'told' => 1 ) );
		self::mail_admin( AVSN_Names::host( $row->name ), "$what\n\n{$row->name}  CNAME  {$row->dns_target}\n\n" . network_admin_url( 'sites.php?page=avsn-names' ) );
	}

	private static function mail_admin( string $subject, string $text ): void {
		wp_mail( (string) get_site_option( 'admin_email' ), '[AstraVita Sites] ' . $subject, $text );
	}

	private static function waiting_row( string $name ): ?object {
		$row = AVSN_Names::get( $name );
		return $row && ( 'asked' === $row->dns_status || 'waiting' === $row->registered ) && AVSN_Names::lock( $name, 15 ) ? $row : null;
	}

	/** The admin has looked at the content. A page that still waits for an editor is opened too. */
	public static function approve( string $name ): true|WP_Error {
		$row = self::waiting_row( $name );
		if ( ! $row ) {
			return new WP_Error( 'avsn_input', __( 'This request is not waiting any more.', 'astravita-sites-network' ) );
		}
		if ( $row->page_id && 'pending' === get_post_status( $row->page_id ) ) {
			wp_update_post( array( 'ID' => $row->page_id, 'post_status' => 'publish' ) );
		}
		AVSN_Names::save( $name, array( 'registered' => 'open', 'note' => '' ) );
		$text = __( 'Your website address was approved.', 'astravita-sites-network' );
		if ( 'asked' === $row->dns_status ) {
			AVSN_Names::save( $name, array( 'approved' => "$row->gh_user/$row->gh_repo", 'dns_status' => 'adding', 'told' => 0, 'fails' => 0, 'menu_fails' => 0 ) );
			self::retry_adding( AVSN_Names::get( $name ) );
			$text = __( 'Your GitHub page was approved. Your address will show it soon.', 'astravita-sites-network' );
		}
		AVSN_Names::unlock( $name );
		self::mail_member( $row, $text );
		AVSN_Websites::changed();
		return true;
	}

	/** A new registration is taken away; an address that was open before only keeps what it showed. */
	public static function decline( string $name ): true|WP_Error {
		$row = self::waiting_row( $name );
		if ( ! $row ) {
			return new WP_Error( 'avsn_input', __( 'This request is not waiting any more.', 'astravita-sites-network' ) );
		}
		$note = 'asked' === $row->dns_status
			? __( 'Your GitHub page was not approved for this address. Write to us if you have questions.', 'astravita-sites-network' )
			: __( 'Your website address was not approved. Write to us if you have questions.', 'astravita-sites-network' );
		if ( 'waiting' === $row->registered && ! $row->site_id ) {
			AVSN_Names::delete( $name );
		} else {
			AVSN_Names::save( $name, array( 'dns_status' => 'none', 'dns_target' => '', 'registered' => 'open', 'note' => $note ) );
		}
		AVSN_Names::unlock( $name );
		self::mail_member( $row, $note );
		return true;
	}

	/** Takes back a registration that has no DNS record and no WordPress site. */
	public static function unregister( string $name ): bool {
		$row = AVSN_Names::get( $name );
		if ( ! $row || 'none' !== $row->dns_status || $row->site_id ) {
			return false;
		}
		AVSN_Names::delete( $name );
		AVSN_Websites::changed();
		return true;
	}

	private static function mail_member( object $row, string $text ): void {
		$user = get_userdata( $row->user_id );
		if ( $user ) {
			wp_mail( $user->user_email, AVSN_Names::host( $row->name ), $text . "\n\n" . ( $row->page_id ? AVSN_Guide::url( (string) $row->page_id ) : AVSN_My_Site::url( $row->user_id ) ) );
		}
	}

	/** Network admin takes a name off GitHub. */
	public static function disconnect( string $name ): bool {
		$row = AVSN_Names::get( $name );
		if ( ! $row || in_array( $row->dns_status, array( 'none', 'external', 'asked' ), true ) || ! AVSN_Names::lock( $name, 15 ) ) {
			return false;
		}
		AVSN_Names::save( $name, array( 'approved' => '' ) );
		self::take_off( $row, __( 'An administrator disconnected your GitHub page. Your address shows your profile now.', 'astravita-sites-network' ) );
		AVSN_Names::unlock( $name );
		return true;
	}

	/** Puts an address that already works (its DNS made by hand) on a member's Sites tab, and reserves it. */
	public static function add_external( string $name, string $login, string $link ): true|WP_Error {
		$name = strtolower( trim( $name ) );
		$user = get_user_by( 'login', trim( $login ) );
		$repo = '' === trim( $link ) ? array( '', '' ) : AVSN_GitHub::from_link( $link );
		if ( ! $user || ! $repo || ! preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $name ) ) {
			return new WP_Error( 'avsn_input', __( 'Check the address name, the username and the repository link.', 'astravita-sites-network' ) );
		}
		$site = get_site_by_path( AVSN_Names::host( $name ), '/' );
		if ( AVSN_Names::get( $name ) || get_user_by( 'login', $name ) || ( $site && AVSN_Names::host( $name ) === $site->domain ) ) {
			return new WP_Error( 'avsn_occupied', __( 'This name is already used by a member or a site.', 'astravita-sites-network' ) );
		}
		AVSN_Names::save( $name, array( 'user_id' => $user->ID, 'mode' => 'github', 'gh_user' => $repo[0], 'gh_repo' => $repo[1], 'dns_status' => 'external', 'registered' => 'open' ) );
		return true;
	}

	/** Takes such an address off the list. Its DNS record and page stay as they are. */
	public static function remove_external( string $name ): bool {
		$row = AVSN_Names::get( $name );
		if ( ! $row || 'external' !== $row->dns_status ) {
			return false;
		}
		AVSN_Names::delete( $name );
		return true;
	}

	/** Shows the profile again, removes the record and tells the member why. */
	private static function take_off( object $row, string $note ): void {
		AVSN_Names::save( $row->name, array( 'mode' => 'github' === $row->mode ? 'profile' : $row->mode, 'note' => $note ) );
		self::release_dns( $row->name );
		self::mail_member( $row, $note );
	}

	private static function github_error( string $status, string $host ): ?WP_Error {
		$messages = array(
			/* translators: %s: address such as anna.astravita.pro */
			'not_set' => sprintf( __( 'We found your page, but its custom domain is not %s yet. In the repository open Settings → Pages, set it there and save, then try again.', 'astravita-sites-network' ), $host ),
			'missing' => __( 'We found no GitHub Pages site for this repository. Check the link, and that Pages is switched on in the repository.', 'astravita-sites-network' ),
			'no_menu' => __( 'Your page does not have the AstraVita menu code yet. Copy the line below into the head of index.html in the main branch, save it on GitHub, then try again.', 'astravita-sites-network' ),
			'unknown' => __( 'GitHub could not be reached. Please try again in a few minutes.', 'astravita-sites-network' ),
		);
		return isset( $messages[ $status ] ) ? new WP_Error( 'avsn_github_' . $status, $messages[ $status ] ) : null;
	}

	/** The member's row, or why they can't change it. */
	private static function row_or_error( int $user_id, int $page_id = 0 ): object {
		if ( ! self::may_use( $user_id ) ) {
			return new WP_Error( 'avsn_not_allowed', __( 'This account cannot make pages.', 'astravita-sites-network' ) );
		}
		if ( $page_id && ! in_array( $page_id, AVSN_Guide::own_pages( $user_id ), true ) ) {
			return new WP_Error( 'avsn_not_allowed', __( 'Only an owner of this page can choose its website.', 'astravita-sites-network' ) );
		}
		$row = $page_id ? AVSN_Names::for_page( $page_id, $user_id ) : AVSN_Names::for_user( $user_id );
		if ( ! $row ) {
			return new WP_Error( 'avsn_name', __( 'This name cannot be used as a web address.', 'astravita-sites-network' ) );
		}
		$existing = get_site_by_path( AVSN_Names::host( $row->name ), '/' );
		if ( $existing && AVSN_Names::host( $row->name ) === $existing->domain && (int) $existing->blog_id !== $row->site_id ) {
			return new WP_Error( 'avsn_occupied', __( 'This address is already used by another site. Please contact support.', 'astravita-sites-network' ) );
		}
		$site = $row->site_id ? get_site( $row->site_id ) : null;
		if ( $site && ( $site->spam || $site->deleted || ( $site->archived && ! self::is_hidden( $row->site_id ) ) ) ) {
			return new WP_Error( 'avsn_suspended', __( 'Your site was suspended by an administrator, so it cannot be changed.', 'astravita-sites-network' ) );
		}
		return $row;
	}

	/** Themes a new free site may use: AstraVita ID's main themes, else every network theme. @return array<string,string> */
	public static function themes(): array {
		$main = class_exists( 'AVID_Multisite' ) ? AVID_Multisite::main_themes() : array();
		$out  = array();
		foreach ( array_keys( WP_Theme::get_allowed_on_network() ) as $slug ) {
			$theme = wp_get_theme( $slug );
			if ( $theme->exists() && ( ! $main || in_array( $slug, $main, true ) ) ) {
				$out[ $slug ] = $theme->get( 'Name' );
			}
		}
		return $out;
	}

	/* ------------------------------------------- hiding the WordPress site */

	public static function is_hidden( int $site_id ): bool {
		return $site_id && (bool) get_site_meta( $site_id, self::HIDDEN, true );
	}

	private static function hide_site( int $site_id ): void {
		$site = $site_id && ! is_main_site( $site_id ) ? get_site( $site_id ) : null;
		if ( ! $site || $site->archived ) { // Archived by an admin stays the admin's.
			return;
		}
		update_blog_status( $site_id, 'archived', 1 );
		update_site_meta( $site_id, self::HIDDEN, 1 );
	}

	private static function show_site( int $site_id ): void {
		if ( self::is_hidden( $site_id ) ) {
			update_blog_status( $site_id, 'archived', 0 );
			self::forget_hidden( $site_id );
		}
	}

	public static function forget_hidden( $site_id ): void {
		delete_site_meta( (int) $site_id, self::HIDDEN );
	}

	/* -------------------------------------------------------------- events */

	/** Site made at sign-up or with AstraVita ID's own button. */
	public static function site_created( $site_id, $user_id ): void {
		$row = AVSN_Names::for_user( (int) $user_id );
		if ( $row && ! $row->site_id ) {
			AVSN_Names::keep( $row );
			AVSN_Names::save( $row->name, array( 'site_id' => (int) $site_id, 'mode' => 'wordpress', 'registered' => 'open' ) );
		}
	}

	public static function site_deleted( $site ): void {
		$row = AVSN_Names::by_site( (int) $site->id );
		if ( $row ) {
			AVSN_Names::save( $row->name, array( 'site_id' => 0, 'mode' => 'wordpress' === $row->mode ? 'profile' : $row->mode ) );
		}
	}

	/** Account deleted or marked as spam: their GitHub page must leave our domain. */
	public static function user_gone( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		$row  = $user ? AVSN_Names::get( $user->user_login ) : null;
		if ( ! $row || $row->user_id !== (int) $user_id ) {
			return;
		}
		$locked  = AVSN_Names::lock( $row->name, 15 );
		$deleted = 'wpmu_delete_user' === current_action();
		if ( $deleted && 'none' === $row->dns_status ) {
			AVSN_Names::delete( $row->name );
		} else {
			// Without the lock the hourly check finishes this: the row has no valid member any more.
			AVSN_Names::save( $row->name, array( 'mode' => 'profile', 'user_id' => $deleted ? 0 : $row->user_id ) );
			if ( $locked ) {
				self::release_dns( $row->name );
			}
		}
		if ( $locked ) {
			AVSN_Names::unlock( $row->name );
		}
	}

	/** An AstraVita Page was put in the trash or deleted: its website leaves our domain. */
	public static function page_gone( $post_id ): void {
		if ( ! is_main_site() || ! AVSN_Guide::has_pages() || AVPG_Page::TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		$row = AVSN_Names::by_page( (int) $post_id );
		if ( ! $row ) {
			return;
		}
		$locked  = AVSN_Names::lock( $row->name, 15 );
		$deleted = 'before_delete_post' === current_action();
		if ( $deleted && 'none' === $row->dns_status ) {
			AVSN_Names::delete( $row->name );
		} else {
			AVSN_Names::save( $row->name, array( 'mode' => 'profile', 'user_id' => $deleted ? 0 : $row->user_id ) );
			if ( $locked ) {
				self::release_dns( $row->name );
			}
		}
		if ( $locked ) {
			AVSN_Names::unlock( $row->name );
		}
	}

	/* -------------------------------------------------------------- checks */

	public static function tick(): void {
		if ( ! AVSN_Names::lock( '*tick*' ) ) { // Another run is still busy.
			return;
		}
		$until = time() + 45; // Stay well inside common PHP time limits; the next run goes on.
		foreach ( AVSN_Names::with_dns( array( 'removing' ) ) as $row ) {
			if ( time() < $until ) {
				self::with_name( $row, static fn( object $row ) => self::release_dns( $row->name ) );
			}
		}
		foreach ( AVSN_Names::with_dns( array( 'adding' ) ) as $row ) {
			if ( time() < $until ) {
				self::with_name( $row, array( __CLASS__, 'retry_adding' ) );
			}
		}
		$results = array();
		foreach ( AVSN_Names::due( 50 ) as $row ) {
			if ( time() < $until ) {
				$results[] = array( $row, AVSN_GitHub::check( $row->gh_user, $row->gh_repo, AVSN_Names::host( $row->name ) ) );
			}
		}
		$bad = count( array_filter( $results, static fn( $r ) => in_array( $r[1], array( 'missing', 'not_set' ), true ) ) );
		if ( $bad >= 5 && $bad > AVSN_Names::count_dns( 'active' ) / 2 ) {
			self::outage( $results, $bad );
		} else {
			foreach ( $results as list( $row, $status ) ) {
				self::with_name( $row, static fn( object $row ) => self::check_connected( $row, $status ) );
			}
		}
		update_site_option( 'avsn_last_tick', time() );
		AVSN_Names::unlock( '*tick*' );
	}

	public static function next_midday(): int {
		$noon = new DateTimeImmutable( 'today 12:00', wp_timezone() );
		return ( $noon->getTimestamp() > time() ? $noon : $noon->modify( '+1 day' ) )->getTimestamp();
	}

	/**
	 * Once a day at midday: do the connected pages still have the menu code?
	 * Missing one day: the member gets an email. Missing the next day too: disconnected.
	 */
	public static function menu_day(): void {
		if ( ! AVSN_GitHub::menu_url() || ! AVSN_Names::lock( '*menu*' ) ) {
			return;
		}
		$until   = time() + 45;
		$since   = gmdate( 'Y-m-d H:i:s', time() - 12 * HOUR_IN_SECONDS );
		$results = array();
		foreach ( AVSN_Names::menu_due( $since, 200 ) as $row ) {
			if ( time() < $until ) {
				$results[] = array( $row, AVSN_GitHub::check_menu( $row->gh_user, $row->gh_repo, AVSN_Names::host( $row->name ) ) );
			}
		}
		$bad = count( array_filter( $results, static fn( $r ) => 'no_menu' === $r[1] ) );
		if ( $bad >= 5 && $bad > AVSN_Names::count_dns( 'active' ) / 2 ) { // Most at once: our menu address probably changed.
			foreach ( $results as list( $row ) ) {
				AVSN_Names::save( $row->name, array( 'menu_checked' => gmdate( 'Y-m-d H:i:s' ) ) );
			}
			self::outage( array(), $bad );
		} else {
			foreach ( $results as list( $row, $status ) ) {
				self::with_name( $row, static fn( object $row ) => self::menu_result( $row, $status ) );
			}
		}
		if ( AVSN_Names::menu_due( $since, 1 ) ) { // More pages than fit in one run.
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'avsn_menu_day' );
		}
		AVSN_Names::unlock( '*menu*' );
	}

	private static function menu_result( object $row, string $status ): void {
		$data = array( 'menu_checked' => gmdate( 'Y-m-d H:i:s' ) );
		if ( 'unknown' !== $status ) {
			$data['menu_fails'] = 'ok' === $status ? 0 : $row->menu_fails + 1;
		}
		AVSN_Names::save( $row->name, $data );
		$fails = $data['menu_fails'] ?? 0;
		if ( 1 === $fails ) {
			$user = get_userdata( $row->user_id );
			if ( $user ) {
				wp_mail( $user->user_email, AVSN_Names::host( $row->name ), self::menu_missing_text() . "\n\n" . AVSN_GitHub::menu_code() . "\n\n" . AVSN_My_Site::url( $row->user_id ) );
			}
		} elseif ( $fails > 1 ) {
			self::take_off( $row, __( 'Your GitHub page was disconnected because the AstraVita menu code was missing for two days. Put it back and connect again.', 'astravita-sites-network' ) );
		}
	}

	public static function menu_missing_text(): string {
		return __( 'The AstraVita menu code is missing from your GitHub page. Put it back before midday tomorrow, or your address will show your profile again.', 'astravita-sites-network' );
	}

	/** Runs $do on the current row, unless someone is changing the name or already has. */
	private static function with_name( object $row, callable $do ): void {
		if ( ! AVSN_Names::lock( $row->name ) ) {
			return;
		}
		$now = AVSN_Names::get( $row->name );
		if ( $now && $now->dns_status === $row->dns_status && $now->dns_target === $row->dns_target && $now->gh_repo === $row->gh_repo ) {
			$do( $now );
		}
		AVSN_Names::unlock( $row->name );
	}

	private static function retry_adding( object $row ): void {
		AVSN_Names::save( $row->name, array( 'checked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		if ( self::lost_permission( $row ) ) {
			self::release_dns( $row->name );
		} elseif ( 'ok' === AVSN_GitHub::check( $row->gh_user, $row->gh_repo, AVSN_Names::host( $row->name ) ) && 'ok' === AVSN_GitHub::check_menu( $row->gh_user, $row->gh_repo ) ) {
			self::finish_github( $row->name );
		}
	}

	/** Deleted, spam or no longer verified. While AstraVita ID is switched off nobody loses anything. */
	private static function lost_permission( object $row ): bool {
		if ( $row->page_id ) { // While the Pages plugin is switched off nobody loses anything.
			return AVSN_Guide::has_pages() && 'publish' !== get_post_status( $row->page_id );
		}
		if ( ! get_userdata( $row->user_id ) ) {
			return true;
		}
		if ( $row->approved === "$row->gh_user/$row->gh_repo" ) {
			return ! self::may_use( $row->user_id );
		}
		return function_exists( 'avid_is_verified_adult' ) && ! self::may_choose( $row->user_id );
	}

	/** Most pages fail together: that is GitHub or our connection, not the members. */
	private static function outage( array $results, int $bad ): void {
		foreach ( $results as list( $row ) ) {
			AVSN_Names::save( $row->name, array( 'checked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}
		if ( get_site_transient( 'avsn_outage' ) ) {
			return;
		}
		set_site_transient( 'avsn_outage', $bad, DAY_IN_SECONDS );
		self::mail_admin(
			__( 'GitHub checks are failing', 'astravita-sites-network' ),
			/* translators: %d: number of pages */
			sprintf( __( '%d connected GitHub pages failed their check at the same time. That is probably a GitHub problem, so nobody was disconnected.', 'astravita-sites-network' ), $bad ) . "\n\n" . network_admin_url( 'sites.php?page=avsn-names' )
		);
	}

	/** Two failed checks, an hour apart, take the name off GitHub so nobody else can claim it there. */
	public static function check_connected( object $row, ?string $status = null ): void {
		if ( self::lost_permission( $row ) ) {
			self::take_off( $row, __( 'Your GitHub page was disconnected because your account is no longer verified.', 'astravita-sites-network' ) );
			return;
		}
		$status ??= AVSN_GitHub::check( $row->gh_user, $row->gh_repo, AVSN_Names::host( $row->name ) );
		$data     = array( 'checked_at' => gmdate( 'Y-m-d H:i:s' ) );
		if ( 'ok' === $status ) {
			$data['fails'] = 0;
		} elseif ( 'unknown' !== $status ) {
			$data['fails'] = $row->fails + 1;
		}
		AVSN_Names::save( $row->name, $data );
		if ( ( $data['fails'] ?? 0 ) >= 2 ) {
			self::take_off( $row, __( 'Your GitHub page was disconnected because it was removed or its custom domain changed. Your address shows your profile now.', 'astravita-sites-network' ) );
		}
	}
}
