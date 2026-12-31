<?php
defined( 'ABSPATH' ) || exit;

/**
 * What our own server answers at a member's address. In GitHub mode the CNAME
 * sends visitors to GitHub, so this only covers visitors whose DNS is still old.
 */
final class AVSN_Router {

	public static function init(): void {
		add_filter( 'ms_site_check', array( __CLASS__, 'hidden_site' ) );
		add_action( 'before_signup_header', array( __CLASS__, 'no_site' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'profile' ), 1 );
	}

	/** A hidden WordPress site: a short notice while DNS changes, otherwise the member's profile. */
	public static function hidden_site( $check ) {
		if ( null !== $check || is_main_site() || is_super_admin() || ! AVSN_Switcher::is_hidden( get_current_blog_id() ) ) {
			return $check;
		}
		$row = AVSN_Names::by_site( get_current_blog_id() );
		if ( ! $row ) {
			return $check;
		}
		nocache_headers();
		if ( 'github' === $row->mode ) {
			header( 'Retry-After: 300' );
			wp_die( esc_html__( 'This site is moving. Please try again in a few minutes.', 'astravita-sites-network' ), '', array( 'response' => 503 ) );
		}
		wp_redirect( add_query_arg( 'avsn_profile', $row->name, get_home_url( get_main_site_id(), '/' ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- our own main site.
		exit;
	}

	/** Core sends an address without a site to wp-signup.php?new=name; members get their profile instead. */
	public static function no_site(): void {
		if ( 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_GET['new'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::send_to_profile( sanitize_text_field( wp_unslash( $_GET['new'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	public static function profile(): void {
		if ( is_main_site() && isset( $_GET['avsn_profile'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::send_to_profile( sanitize_text_field( wp_unslash( $_GET['avsn_profile'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			nocache_headers(); // The address can be approved a minute later.
			do_action( 'litespeed_control_set_nocache', 'member address' );
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
	}

	private static function send_to_profile( string $login ): void {
		$row = AVSN_Names::from_login( $login ) ? AVSN_Names::get( $login ) : null;
		do_action( 'litespeed_control_set_nocache', 'member address' );
		if ( ! $row || 'open' !== $row->registered ) { // Nobody has registered this address, or it still waits.
			return;
		}
		$page = AVSN_Names::from_login( $login ) && AVSN_Guide::has_pages() ? AVPG_People::page_of( $login ) : 0;
		if ( $page && 'publish' === get_post_status( $page ) && ! get_user_by( 'login', $login ) ) {
			nocache_headers();
			wp_safe_redirect( (string) get_permalink( $page ) );
			exit;
		}
		$user = AVSN_Names::from_login( $login ) ? get_user_by( 'login', $login ) : false; // Reserved names such as admin give nothing away.
		if ( ! $user || ! empty( $user->spam ) ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( self::profile_url( $user ) );
		exit;
	}

	public static function profile_url( WP_User $user ): string {
		if ( function_exists( 'bp_members_get_user_url' ) ) {
			$url = bp_members_get_user_url( $user->ID );
		} else {
			$url = get_author_posts_url( $user->ID, $user->user_nicename );
		}
		return (string) apply_filters( 'avsn_profile_url', $url, $user );
	}
}
