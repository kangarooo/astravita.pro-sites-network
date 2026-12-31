<?php
defined( 'ABSPATH' ) || exit;

/**
 * Adds and removes one CNAME per member. It never touches a record it did not
 * make: a name that already has another record is refused, and only a CNAME that
 * still points to the expected GitHub address is deleted.
 *
 * Every method returns true, false ("not done yet", manual mode) or a WP_Error.
 */
final class AVSN_DNS {

	private const TTL = 300;

	public static function add( string $name, string $target ): bool|WP_Error {
		if ( self::is_manual() ) {
			return true === self::points_to( $name, $target ) || AVSN_GitHub::live( AVSN_Names::host( $name ) );
		}
		$records = self::records( $name );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		foreach ( $records as $record ) {
			if ( 'CNAME' === $record['type'] && self::same( $record['content'], $target ) ) {
				return true;
			}
		}
		if ( $records ) {
			return new WP_Error( 'avsn_taken', __( 'This address already has another DNS record. Please contact support.', 'astravita-sites-network' ) );
		}
		if ( 'cloudflare' === AVSN_Settings::get( 'provider' ) ) {
			$result = self::cloudflare(
				'POST',
				'',
				array(
					'type'    => 'CNAME',
					'name'    => AVSN_Names::host( $name ),
					'content' => $target,
					'ttl'     => self::TTL,
					'proxied' => false, // GitHub can only issue the certificate when it answers directly.
					'comment' => 'AstraVita Sites Network',
				)
			);
		} else {
			$result = self::hostinger(
				'PUT',
				array(
					'overwrite' => false, // Never true: this must only add.
					'zone'      => array(
						array(
							'name'    => $name,
							'type'    => 'CNAME',
							'ttl'     => self::TTL,
							'records' => array( array( 'content' => $target . '.' ) ),
						),
					),
				)
			);
		}
		return is_wp_error( $result ) ? $result : true;
	}

	public static function remove( string $name, string $target ): bool|WP_Error {
		if ( self::is_manual() ) {
			return false === self::points_to( $name, $target ) && ! AVSN_GitHub::live( AVSN_Names::host( $name ) ); // Unknown is not removed.
		}
		$records = self::records( $name );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		foreach ( $records as $record ) {
			if ( 'CNAME' !== $record['type'] || ! self::same( $record['content'], $target ) ) {
				continue;
			}
			$result = 'cloudflare' === AVSN_Settings::get( 'provider' )
				? self::cloudflare( 'DELETE', '/' . rawurlencode( $record['id'] ) )
				: self::hostinger( 'DELETE', array( 'filters' => array( array( 'name' => $name, 'type' => 'CNAME' ) ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	public static function is_manual(): bool {
		return 'manual' === AVSN_Settings::get( 'provider' );
	}

	/** Looks up the zone ID, so the admin only needs a token. '' = not found, or the token may not read zones. */
	public static function find_zone(): string {
		$result = self::request( 'GET', 'https://api.cloudflare.com/client/v4/zones?name=' . rawurlencode( AVSN_Settings::domain() ), (string) AVSN_Settings::get( 'cf_token' ), null );
		foreach ( is_wp_error( $result ) ? array() : (array) ( $result['result'] ?? array() ) as $zone ) {
			if ( AVSN_Settings::domain() === ( $zone['name'] ?? '' ) ) {
				return (string) $zone['id'];
			}
		}
		return '';
	}

	/** Adds one record nobody uses and deletes it again: the only way to know that the key may really do both. */
	public static function test(): true|WP_Error {
		$name   = 'avsn-test-' . strtolower( wp_generate_password( 8, false ) );
		$result = self::add( $name, AVSN_Settings::domain() );
		if ( true === $result ) {
			$result = self::remove( $name, AVSN_Settings::domain() );
		}
		return false === $result ? self::error( 'DNS records are added by hand' ) : $result;
	}

	/** Public DNS answer, for manual mode. Null = the lookup failed. */
	public static function points_to( string $name, string $target ): ?bool {
		$host  = AVSN_Names::host( $name );
		$found = apply_filters( 'avsn_lookup_cname', null, $host );
		if ( null === $found ) {
			$answers = @dns_get_record( $host, DNS_CNAME ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- warns when the name doesn't exist.
			$found   = is_array( $answers ) ? ( $answers[0]['target'] ?? '' ) : false;
		}
		if ( false === $found ) {
			return null;
		}
		return self::same( (string) $found, $target );
	}

	/**
	 * Whether a member's WordPress site would open: the "*" record leads to this WordPress.
	 * Null = could not be asked.
	 */
	public static function wildcard(): ?bool {
		$known = apply_filters( 'avsn_wildcard', 'ask' );
		return 'ask' !== $known ? $known : ( 'unknown' === self::star() ? null : 'yes' === self::star() );
	}

	/** Whether name.astravita.pro opens for names without their own record, at least by forwarding to the page on the main site. */
	public static function addresses(): bool {
		$known = apply_filters( 'avsn_wildcard', 'ask' );
		return 'ask' !== $known ? (bool) $known : in_array( self::star(), array( 'yes', 'forward' ), true );
	}

	/** Opens an address nobody has. yes = our WordPress answers; forward = a rule at the DNS service sends it to ?avsn_profile=; no; unknown. */
	private static function star(): string {
		$saved = get_site_transient( 'avsn_star' );
		if ( false !== $saved ) {
			return $saved;
		}
		$name    = 'avsn-' . strtolower( wp_generate_password( 12, false ) );
		$answers = @dns_get_record( AVSN_Names::host( $name ), DNS_A + DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$saved   = is_array( $answers ) ? 'no' : 'unknown';
		if ( $answers ) {
			$to    = (string) wp_remote_retrieve_header( wp_safe_remote_get( 'https://' . AVSN_Names::host( $name ) . '/', array( 'timeout' => 10, 'redirection' => 0 ) ), 'location' );
			$saved = str_contains( $to, "avsn_profile=$name" ) ? 'forward' : ( str_contains( $to, "new=$name" ) ? 'yes' : 'no' );
		}
		set_site_transient( 'avsn_star', $saved, 'yes' === $saved ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $saved;
	}

	private static function same( string $a, string $b ): bool {
		return '' !== $a && strtolower( rtrim( $a, '.' ) ) === strtolower( rtrim( $b, '.' ) );
	}

	/** @return list<array{id:string,type:string,content:string}>|WP_Error Records at exactly this name. */
	private static function records( string $name ): array|WP_Error {
		$out = array();
		if ( 'cloudflare' === AVSN_Settings::get( 'provider' ) ) {
			$host   = AVSN_Names::host( $name );
			$result = self::cloudflare( 'GET', '?per_page=100&name.exact=' . rawurlencode( $host ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( (array) ( $result['result'] ?? array() ) as $r ) {
				if ( strtolower( (string) ( $r['name'] ?? '' ) ) === $host ) {
					$out[] = array( 'id' => (string) $r['id'], 'type' => (string) $r['type'], 'content' => (string) ( $r['content'] ?? '' ) );
				}
			}
			return $out;
		}
		$result = self::hostinger( 'GET' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $result as $set ) {
			if ( ! is_array( $set ) || strtolower( (string) ( $set['name'] ?? '' ) ) !== $name ) {
				continue;
			}
			foreach ( (array) ( $set['records'] ?? array() ) as $r ) {
				$out[] = array( 'id' => '', 'type' => (string) $set['type'], 'content' => (string) ( $r['content'] ?? '' ) );
			}
		}
		return $out;
	}

	private static function cloudflare( string $method, string $path, ?array $body = null ): array|WP_Error {
		$zone  = (string) AVSN_Settings::get( 'cf_zone_id' );
		$token = (string) AVSN_Settings::get( 'cf_token' );
		if ( ! $zone || ! $token ) {
			return self::error( 'Cloudflare: zone ID or API token missing' );
		}
		$result = self::request( $method, "https://api.cloudflare.com/client/v4/zones/$zone/dns_records$path", $token, $body );
		if ( ! is_wp_error( $result ) && empty( $result['success'] ) ) {
			return self::error( 'Cloudflare: ' . ( $result['errors'][0]['message'] ?? 'unexpected answer' ) );
		}
		return $result;
	}

	private static function hostinger( string $method, ?array $body = null ): array|WP_Error {
		$token = (string) AVSN_Settings::get( 'hostinger_token' );
		if ( ! $token ) {
			return self::error( 'Hostinger: API token missing' );
		}
		return self::request( $method, 'https://developers.hostinger.com/api/dns/v1/zones/' . rawurlencode( AVSN_Settings::domain() ), $token, $body );
	}

	private static function request( string $method, string $url, string $token, ?array $body ): array|WP_Error {
		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'        => null === $body ? null : wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::error( $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code > 299 ) {
			$why = is_array( $data ) ? ( $data['errors'][0]['message'] ?? $data['message'] ?? '' ) : '';
			return self::error( trim( "DNS service answered $code. " . ( is_string( $why ) ? $why : '' ) ) );
		}
		// A list that can't be read must not look like "no records".
		if ( ! is_array( $data ) ) {
			return 'GET' === $method ? self::error( 'DNS service sent an unreadable answer' ) : array();
		}
		return $data;
	}

	/** Members see a general message; the network admin sees the reason. */
	private static function error( string $detail ): WP_Error {
		return new WP_Error( 'avsn_dns', __( 'The address could not be updated right now. We will try again.', 'astravita-sites-network' ), $detail );
	}
}
