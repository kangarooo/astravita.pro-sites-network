<?php
defined( 'ABSPATH' ) || exit;

/** The switch itself: profile ↔ WordPress ↔ GitHub, and the checks that keep it safe. */
final class AVSN_Switcher {

	private const HIDDEN = 'avsn_hidden';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'avsn_tick', array( __CLASS__, 'tick' ) );
		add_action( 'avid_member_site_created', array( __CLASS__, 'site_created' ), 10, 2 );
		add_action( 'wp_uninitialize_site', array( __CLASS__, 'site_deleted' ) );
		add_action( 'unarchive_blog', array( __CLASS__, 'forget_hidden' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'user_gone' ) );
		add_action( 'make_spam_user', array( __CLASS__, 'user_gone' ) );
	}

	public static function schedule(): void {
		if ( is_main_site() && ! wp_next_scheduled( 'avsn_tick' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'avsn_tick' );
		}
	}

	/** Same rule as AstraVita ID: Smart-ID verified 16+ members. */
	public static function may_choose( int $user_id ): bool {
		$user = get_userdata( $user_id );
		$ok   = $user && empty( $user->spam ) && function_exists( 'avid_is_verified_adult' ) && avid_is_verified_adult( $user_id );
		return (bool) apply_filters( 'avsn_may_choose', $ok, $user_id );
	}

	/* ------------------------------------------------------------- choices */

	public static function to_profile( int $user_id ): true|WP_Error {
		$row = self::row_or_error( $user_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		self::hide_site( $row->site_id );
		AVSN_Names::save( $row->name, array( 'mode' => 'profile', 'note' => '' ) );
		self::release_dns( $row->name );
		return true;
	}

	public static function to_wordpress( int $user_id, string $theme = '' ): true|WP_Error {
		$row = self::row_or_error( $user_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$site_id = $row->site_id;
		if ( ! $site_id ) {
			if ( ! class_exists( 'AVID_Multisite' ) ) {
				return new WP_Error( 'avsn_no_id', __( 'WordPress sites need the AstraVita ID plugin.', 'astravita-sites-network' ) );
			}
			if ( '' !== $theme && ! isset( self::themes()[ $theme ] ) ) {
				return new WP_Error( 'avsn_theme', __( 'Please choose one of the listed themes.', 'astravita-sites-network' ) );
			}
			$installing = wp_installing();
			$site_id = AVID_Multisite::create_member_site( $user_id );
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
	public static function to_github( int $user_id, string $gh_user, string $gh_repo ): true|WP_Error {
		if ( ! AVSN_Settings::get( 'allow_github' ) ) {
			return new WP_Error( 'avsn_off', __( 'GitHub sites are switched off at the moment.', 'astravita-sites-network' ) );
		}
		$row = self::row_or_error( $user_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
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
		$target = AVSN_GitHub::target( $gh_user );
		if ( 'none' !== $row->dns_status && $row->dns_target !== $target && ! self::release_dns( $row->name ) ) {
			return new WP_Error( 'avsn_wait', __( 'Your previous GitHub address is still being removed. Please try again later.', 'astravita-sites-network' ) );
		}
		$before = AVSN_Names::get( $row->name );
		AVSN_Names::save(
			$row->name,
			array(
				'gh_user'    => $gh_user,
				'gh_repo'    => $gh_repo,
				'dns_target' => $target,
				'dns_status' => 'active' === $before->dns_status ? 'active' : 'adding',
				'fails'      => 0,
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
			AVSN_Names::save( $name, array( 'mode' => 'github', 'dns_status' => 'active', 'note' => '', 'dns_error' => '' ) );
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
		return true; // Manual mode: waiting for the admin to add the record.
	}

	/** @return bool Whether no record is left. */
	private static function release_dns( string $name ): bool {
		$row = AVSN_Names::get( $name );
		if ( ! $row || 'none' === $row->dns_status ) {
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
		AVSN_Names::save( $name, $data );
		return $done;
	}

	private static function github_error( string $status, string $host ): ?WP_Error {
		$messages = array(
			/* translators: %s: address such as anna.astravita.pro */
			'not_set' => sprintf( __( 'GitHub shows your page, but its custom domain is not %s yet. Set it in the repository under Settings → Pages, then try again.', 'astravita-sites-network' ), $host ),
			'missing' => __( 'There is no GitHub Pages site at this address. Check the names, and that Pages is switched on in the repository.', 'astravita-sites-network' ),
			'unknown' => __( 'GitHub could not be reached. Please try again in a few minutes.', 'astravita-sites-network' ),
		);
		return isset( $messages[ $status ] ) ? new WP_Error( 'avsn_github_' . $status, $messages[ $status ] ) : null;
	}

	/** The member's row, or why they can't change it. */
	private static function row_or_error( int $user_id ): object {
		if ( ! self::may_choose( $user_id ) ) {
			return new WP_Error( 'avsn_not_allowed', __( 'Only Smart-ID verified members (16+) can choose a site.', 'astravita-sites-network' ) );
		}
		$row = AVSN_Names::for_user( $user_id );
		if ( ! $row ) {
			return new WP_Error( 'avsn_name', __( 'Your username cannot be used as a web address.', 'astravita-sites-network' ) );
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
			AVSN_Names::save( $row->name, array( 'site_id' => (int) $site_id, 'mode' => 'wordpress' ) );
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
		if ( $row && $row->user_id === (int) $user_id ) {
			AVSN_Names::save( $row->name, array( 'mode' => 'profile' ) );
			self::release_dns( $row->name );
		}
	}

	/* -------------------------------------------------------------- checks */

	public static function tick(): void {
		foreach ( AVSN_Names::with_dns( array( 'removing' ) ) as $row ) {
			self::release_dns( $row->name );
		}
		foreach ( AVSN_Names::with_dns( array( 'adding' ) ) as $row ) {
			if ( ! self::may_choose( $row->user_id ) ) {
				self::release_dns( $row->name );
			} elseif ( 'ok' === AVSN_GitHub::check( $row->gh_user, $row->gh_repo, AVSN_Names::host( $row->name ) ) ) {
				self::finish_github( $row->name );
			}
		}
		foreach ( AVSN_Names::due( 50 ) as $row ) {
			self::check_connected( $row );
		}
	}

	/** Two failed checks, an hour apart, take the name off GitHub so nobody else can claim it there. */
	public static function check_connected( object $row ): void {
		$status = AVSN_GitHub::check( $row->gh_user, $row->gh_repo, AVSN_Names::host( $row->name ) );
		$data   = array( 'checked_at' => gmdate( 'Y-m-d H:i:s' ) );
		if ( 'ok' === $status ) {
			$data['fails'] = 0;
		} elseif ( 'unknown' !== $status ) {
			$data['fails'] = $row->fails + 1;
		}
		AVSN_Names::save( $row->name, $data );
		if ( ( $data['fails'] ?? 0 ) < 2 ) {
			return;
		}
		$note = __( 'Your GitHub page was disconnected because it was removed or its custom domain changed. Your address shows your profile now.', 'astravita-sites-network' );
		AVSN_Names::save( $row->name, array( 'mode' => 'profile', 'note' => $note ) );
		self::release_dns( $row->name );
		$user = get_userdata( $row->user_id );
		if ( $user ) {
			wp_mail( $user->user_email, AVSN_Names::host( $row->name ), $note . "\n\n" . AVSN_My_Site::url() );
		}
	}
}
