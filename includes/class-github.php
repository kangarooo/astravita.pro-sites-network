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
