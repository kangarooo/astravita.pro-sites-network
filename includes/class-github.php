<?php
defined( 'ABSPATH' ) || exit;

/**
 * Proof that a GitHub Pages site belongs to this member's name.
 *
 * Once a repo's custom domain is set, GitHub forwards its github.io address to
 * that domain. Only the repo's owner can set it, so the forward to
 * name.astravita.pro shows both that the page exists and that the owner agrees.
 */
final class AVSN_GitHub {

	/**
	 * Reads one pasted repository link: the browser address, a clone link, user/repo
	 * or the github.io address.
	 *
	 * @return array{0:string,1:string}|null User and repo; an empty repo is user.github.io.
	 */
	public static function from_link( string $link ): ?array {
		$link = (string) preg_replace( '~^(https?://|ssh://git@|git@)~i', '', trim( $link ) );
		$link = (string) preg_replace( '~[?#].*$~s', '', $link );
		if ( preg_match( '~^(?:(?:www\.)?github\.com[/:])?([^/:@.]+)/([^/]+)(?:/.*)?$~iD', $link, $m ) ) {
			$repo = (string) preg_replace( '/\.git$/i', '', $m[2] );
		} elseif ( preg_match( '~^([^/:@.]+)\.github\.io(?:/([^/]*)(?:/.*)?)?$~iD', $link, $m ) ) {
			$repo = $m[2] ?? '';
		} else {
			return null;
		}
		$user = self::clean_user( $m[1] );
		$repo = $user ? self::clean_repo( $repo, $user ) : null;
		return null === $repo ? null : array( $user, $repo );
	}

	/** The link as members see it. */
	public static function link( string $user, string $repo ): string {
		return '' === $user ? '' : 'https://github.com/' . $user . '/' . ( '' === $repo ? self::target( $user ) : $repo );
	}

	public static function clean_user( string $user ): string {
		$user = strtolower( trim( $user ) );
		return preg_match( '/^[a-z0-9](?:-?[a-z0-9]){0,38}$/D', $user ) ? $user : '';
	}

	/** Empty = the member's main site repo (user.github.io). Null = not a repo name. */
	public static function clean_repo( string $repo, string $user ): ?string {
		$repo = trim( $repo );
		if ( '' === $repo || strtolower( $repo ) === "$user.github.io" ) {
			return '';
		}
		return preg_match( '/^[A-Za-z0-9._-]{1,100}$/D', $repo ) && ! in_array( $repo, array( '.', '..' ), true ) ? $repo : null;
	}

	public static function target( string $user ): string {
		return "$user.github.io";
	}

	public static function pages_url( string $user, string $repo ): string {
		return 'https://' . self::target( $user ) . '/' . ( '' === $repo ? '' : rawurlencode( $repo ) . '/' );
	}

	/* ------------------------------------------------------- the menu code */

	/** Address of the AstraVita menu script; empty when the menu plugin is missing or too old. */
	public static function menu_url(): string {
		return (string) apply_filters( 'avsn_menu_url', class_exists( 'AVTP_Embed' ) ? AVTP_Embed::url() : '' );
	}

	/** The line members paste into their page. */
	public static function menu_code(): string {
		return class_exists( 'AVTP_Embed' ) ? AVTP_Embed::code() : '<script src="' . esc_url( self::menu_url() ) . '" defer></script>';
	}

	/** Whether this HTML really loads the menu: a comment or an example in the text doesn't count. */
	public static function has_menu( string $html ): bool {
		$want = wp_parse_url( self::menu_url() );
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $want && $tags->next_tag( 'script' ) ) {
			$type = strtolower( trim( (string) $tags->get_attribute( 'type' ) ) );
			$src  = wp_parse_url( trim( (string) $tags->get_attribute( 'src' ) ) );
			if ( in_array( $type, array( '', 'text/javascript', 'application/javascript', 'module' ), true )
				&& strtolower( $src['host'] ?? '' ) === ( $want['host'] ?? '' ) && ( $src['path'] ?? '' ) === ( $want['path'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Looks for the menu code. A connected page is read as visitors see it. Before
	 * that (or when it can't be read) we read the repo's main branch: its start page
	 * or, for Jekyll sites, the layout around it.
	 *
	 * @return string ok | no_menu | unknown (nothing could be read: decide nothing).
	 */
	public static function check_menu( string $user, string $repo, string $live_host = '' ): string {
		if ( $live_host ) {
			$page = self::read( "https://$live_host/" ) ?? self::read( "http://$live_host/" );
			if ( is_string( $page ) ) {
				return self::has_menu( $page ) ? 'ok' : 'no_menu';
			}
		}
		$base = 'https://raw.githubusercontent.com/' . $user . '/' . rawurlencode( '' === $repo ? self::target( $user ) : $repo ) . '/main/';
		$down = false;
		foreach ( array( 'index.html', '_layouts/default.html', '_includes/head.html' ) as $file ) {
			$page = self::read( $base . $file );
			if ( is_string( $page ) && self::has_menu( $page ) ) {
				return 'ok';
			}
			$down = $down || null === $page;
		}
		return $down ? 'unknown' : 'no_menu';
	}

	/** Whether GitHub already serves this address; also true behind Cloudflare's proxy, where DNS shows no CNAME. */
	public static function live( string $host ): bool {
		foreach ( array( 'https', 'http' ) as $scheme ) {
			$response = wp_safe_remote_get( "$scheme://$host/", array( 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 1024 ) );
			if ( ! is_wp_error( $response ) ) {
				return '' !== (string) wp_remote_retrieve_header( $response, 'x-github-request-id' );
			}
		}
		return false;
	}

	/** @return string|false|null The text; false = there is no such file; null = it could not be read now. */
	private static function read( string $url ): string|false|null {
		$response = wp_safe_remote_get( $url, array( 'timeout' => 10, 'redirection' => 2, 'limit_response_size' => MB_IN_BYTES ) );
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return 200 === $code ? wp_remote_retrieve_body( $response ) : ( 404 === $code ? false : null );
	}

	/** @return string ok | not_set | missing | unknown (GitHub could not be reached: decide nothing). */
	public static function check( string $user, string $repo, string $host ): string {
		$response = wp_safe_remote_get(
			self::pages_url( $user, $repo ),
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'limit_response_size' => 1024,
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'unknown';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 301, 302, 307, 308 ), true ) ) {
			$to = wp_parse_url( (string) wp_remote_retrieve_header( $response, 'location' ), PHP_URL_HOST );
			return strtolower( (string) $to ) === $host ? 'ok' : 'not_set';
		}
		if ( 404 === $code ) {
			return 'missing';
		}
		return 200 === $code ? 'not_set' : 'unknown';
	}
}
