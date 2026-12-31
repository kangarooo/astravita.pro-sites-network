<?php
defined( 'ABSPATH' ) || exit;

/** Network-wide settings. API keys can be kept out of the database with constants. */
final class AVSN_Settings {

	private const OPTION = 'avsn_settings';

	/** Names no member can point anywhere: infrastructure, mail and AstraVita's own subdomains. */
	private const RESERVED = 'www,mail,email,webmail,smtp,imap,pop,pop3,mx,ns,ns1,ns2,ns3,ftp,sftp,ssh,cpanel,hpanel,autodiscover,autoconfig,api,app,cdn,static,assets,media,img,admin,administrator,root,login,signin,signup,register,account,accounts,id,auth,sso,secure,security,pay,payment,payments,billing,bank,shop,store,support,help,info,status,blog,news,docs,dev,test,staging,demo,sh,scam,date,maps,links,vote,votes,meetzy,network,sites,events,theatre,astravita,official,localhost';

	public static function defaults(): array {
		return array(
			'provider'        => 'manual', // manual | cloudflare | hostinger.
			'allow_github'    => 'admins', // off | admins | all.
			'cf_zone_id'      => '',
			'cf_token'        => '',
			'hostinger_token' => '',
			'extra_reserved'  => '',
			'testers'         => '', // Usernames that may use everything without Smart-ID.
		);
	}

	public static function get( string $key ) {
		$constants = array(
			'cf_token'        => 'AVSN_CF_TOKEN',
			'hostinger_token' => 'AVSN_HOSTINGER_TOKEN',
		);
		if ( isset( $constants[ $key ] ) && defined( $constants[ $key ] ) ) {
			return (string) constant( $constants[ $key ] );
		}
		$all = array_merge( self::defaults(), (array) get_site_option( self::OPTION, array() ) );
		return $all[ $key ] ?? null;
	}

	public static function from_constant( string $key ): bool {
		return ( 'cf_token' === $key && defined( 'AVSN_CF_TOKEN' ) ) || ( 'hostinger_token' === $key && defined( 'AVSN_HOSTINGER_TOKEN' ) );
	}

	public static function save( array $in ): void {
		$new                 = array_merge( self::defaults(), (array) get_site_option( self::OPTION, array() ) );
		$new['provider']     = in_array( $in['provider'] ?? '', array( 'manual', 'cloudflare', 'hostinger' ), true ) ? $in['provider'] : 'manual';
		$new['allow_github'] = in_array( $in['allow_github'] ?? '', array( 'off', 'admins', 'all' ), true ) ? $in['allow_github'] : 'off';
		$new['cf_zone_id']   = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) ( $in['cf_zone_id'] ?? '' ) ) );
		foreach ( array( 'cf_token', 'hostinger_token' ) as $key ) {
			$value = trim( (string) ( $in[ $key ] ?? '' ) );
			if ( '' !== $value ) { // An empty field keeps the saved key.
				$new[ $key ] = preg_replace( '/[^\x21-\x7e]/', '', $value );
			}
			if ( ! empty( $in[ $key . '_clear' ] ) ) {
				$new[ $key ] = '';
			}
		}
		$words                 = preg_split( '/[\s,]+/', strtolower( (string) ( $in['extra_reserved'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
		$new['extra_reserved'] = implode( ', ', array_map( 'sanitize_key', $words ) );
		$testers        = preg_split( '/[\s,]+/', strtolower( (string) ( $in['testers'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
		$new['testers'] = implode( ', ', array_map( 'sanitize_user', $testers ) );
		update_site_option( self::OPTION, $new );
		if ( 'cloudflare' === $new['provider'] && '' === $new['cf_zone_id'] && '' !== (string) self::get( 'cf_token' ) ) {
			$new['cf_zone_id'] = preg_replace( '/[^a-f0-9]/', '', AVSN_DNS::find_zone() );
			update_site_option( self::OPTION, $new );
		}
	}

	/** Browsers send login cookies to every subdomain, so also to members' GitHub pages. */
	public static function cookies_are_shared(): bool {
		return defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN && str_ends_with( '.' . self::domain(), '.' . ltrim( (string) COOKIE_DOMAIN, '.' ) );
	}

	/** Chosen by the network admin to try things out before Smart-ID or GitHub sites open for everyone. */
	public static function is_tester( int $user_id ): bool {
		$user = get_userdata( $user_id );
		return $user && in_array( $user->user_login, preg_split( '/[\s,]+/', (string) self::get( 'testers' ), -1, PREG_SPLIT_NO_EMPTY ), true );
	}

	private static function github_mode(): string {
		$who = self::get( 'allow_github' );
		return 1 === $who ? 'all' : ( 0 === $who ? 'off' : (string) $who ); // Numbers were saved by 0.1.
	}

	public static function github_off(): bool {
		return 'off' === self::github_mode();
	}

	/** Connects at once, without the admin's approval. */
	public static function github_open( int $user_id ): bool {
		return ! self::github_off() && ( 'all' === self::github_mode() || is_super_admin( $user_id ) || self::is_tester( $user_id ) );
	}

	/** @return list<string> */
	public static function reserved(): array {
		$own   = preg_split( '/[\s,]+/', (string) self::get( 'extra_reserved' ), -1, PREG_SPLIT_NO_EMPTY );
		$names = array_merge( explode( ',', self::RESERVED ), $own, (array) get_site_option( 'illegal_names', array() ) );
		return array_values( array_unique( (array) apply_filters( 'avsn_reserved_names', $names ) ) );
	}

	/** The network's domain without "www.", e.g. astravita.pro. */
	public static function domain(): string {
		return (string) preg_replace( '/^www\./', '', (string) get_network()->domain );
	}
}
