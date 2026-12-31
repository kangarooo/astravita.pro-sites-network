<?php
defined( 'ABSPATH' ) || exit;

/** "Websites": the public list of registered and approved addresses, as [astravita_websites]. */
final class AVSN_Websites {

	private const CODE     = 'astravita_websites';
	private const PER_PAGE = 60;

	public static function init(): void {
		add_shortcode( self::CODE, array( __CLASS__, 'show' ) );
		add_action( 'init', static fn() => AVSN_Guide::make_page( 'avsn_websites_page', 'websites', __( 'Websites', 'astravita-sites-network' ), self::CODE ), 20 );
		add_filter( 'avtp_bar_items', static fn( array $items ): array => array_merge( $items, array( array( 'label' => __( 'Websites', 'astravita-sites-network' ), 'url' => self::url(), 'icon' => 'links' ) ) ) );
	}

	public static function url(): string {
		return AVSN_Guide::page_url( 'avsn_websites_page', '/websites/' );
	}

	/** The list may be in a page cache. */
	public static function changed(): void {
		if ( is_main_site() ) {
			do_action( 'litespeed_purge_post', (int) get_option( 'avsn_websites_page' ) );
		}
	}

	/** Never children, spammers, administrators' own profiles or pages that are not open. */
	private static function is_public( object $row ): bool {
		if ( $row->page_id ) {
			return AVSN_Guide::has_pages() && 'publish' === get_post_status( $row->page_id );
		}
		if ( 'external' === $row->dns_status ) {
			return true;
		}
		return AVSN_Switcher::may_use( $row->user_id ) && ! ( 'profile' === $row->mode && is_super_admin( $row->user_id ) );
	}

	public static function show(): string {
		if ( ! is_main_site() ) {
			return '';
		}
		AVSN_My_Site::enqueue();
		$rows  = array_values( array_filter( AVSN_Names::open(), array( __CLASS__, 'is_public' ) ) );
		$pages = (int) ceil( count( $rows ) / self::PER_PAGE );
		$page  = min( max( 1, absint( $_GET['part'] ?? 1 ) ), max( 1, $pages ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$out   = '';
		foreach ( array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $row ) {
			$user  = get_userdata( $row->user_id );
			$title = $row->page_id ? get_the_title( $row->page_id ) : ( 'external' === $row->dns_status || ! $user ? $row->name : $user->display_name );
			$kind  = $row->page_id ? ( AVPG_Page::kinds()[ AVPG_Page::facts( $row->page_id )['kind'] ] ?? '' ) : ( 'external' === $row->dns_status ? '' : __( 'Member', 'astravita-sites-network' ) );
			$out  .= '<li><strong>' . esc_html( $title ) . '</strong> <span>' . esc_html( $kind ) . '</span>' . AVSN_My_Site::address( $row ) . '</li>';
		}
		$out = $out ? '<ul class="avsn-mine avsn-grid">' . $out . '</ul>' : '<p>' . esc_html__( 'No websites yet. Yours can be the first.', 'astravita-sites-network' ) . '</p>';
		if ( $pages > 1 ) {
			$out .= '<nav aria-label="' . esc_attr__( 'More websites', 'astravita-sites-network' ) . '">' . paginate_links( array( 'base' => add_query_arg( 'part', '%#%', self::url() ), 'format' => '', 'current' => $page, 'total' => $pages ) ) . '</nav>';
		}
		return '<div class="avsn">' . $out . '<p class="avsn-do"><a class="avsn-btn" href="' . esc_url( AVSN_Guide::url() ) . '">' . esc_html__( 'Get your own', 'astravita-sites-network' ) . '</a></p></div>';
	}
}
