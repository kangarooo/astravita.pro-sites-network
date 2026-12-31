<?php
defined( 'ABSPATH' ) || exit;

/**
 * One row per member name: what the name shows, and which DNS record exists for it.
 *
 * dns_status: none | asked (waits for the admin's approval) | adding (record wanted) | active | removing (record must go)
 * | external (an address that existed before; listed and reserved, never changed or checked).
 * registered: waiting (for the admin's approval) | open. No row = nobody has registered this address.
 * Rows outlive a deleted account while their DNS record still has to be removed.
 */
final class AVSN_Names {

	private const DB_VERSION = '5';

	public static function init(): void {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_install' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'avsn_names';
	}

	public static function maybe_install(): void {
		if ( self::DB_VERSION !== get_site_option( 'avsn_db' ) ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE $table (
			name varchar(63) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			mode varchar(12) NOT NULL DEFAULT 'profile',
			site_id bigint(20) unsigned NOT NULL DEFAULT 0,
			page_id bigint(20) unsigned NOT NULL DEFAULT 0,
			approved varchar(140) NOT NULL DEFAULT '',
			registered varchar(10) NOT NULL DEFAULT '',
			gh_user varchar(39) NOT NULL DEFAULT '',
			gh_repo varchar(100) NOT NULL DEFAULT '',
			dns_target varchar(255) NOT NULL DEFAULT '',
			dns_status varchar(12) NOT NULL DEFAULT 'none',
			told tinyint(1) unsigned NOT NULL DEFAULT 0,
			fails smallint(5) unsigned NOT NULL DEFAULT 0,
			note text NOT NULL,
			dns_error text NOT NULL,
			checked_at datetime DEFAULT NULL,
			menu_fails tinyint(3) unsigned NOT NULL DEFAULT 0,
			menu_checked datetime DEFAULT NULL,
			PRIMARY KEY  (name),
			KEY user_id (user_id),
			KEY dns_status (dns_status)
			) {$wpdb->get_charset_collate()};"
		);
		if ( 0 < (int) get_site_option( 'avsn_db' ) && (int) get_site_option( 'avsn_db' ) < 5 ) {
			// Before 0.7.0 a row was made when somebody only looked. Those nobody chose anything for are not registrations.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "UPDATE $table SET registered = 'waiting' WHERE registered = '' AND dns_status = 'asked'" );
			$wpdb->query( "UPDATE $table SET registered = 'open' WHERE registered = '' AND (mode <> 'profile' OR dns_status <> 'none' OR site_id > 0)" );
			$wpdb->query( "DELETE FROM $table WHERE registered = ''" );
			// phpcs:enable
		}
		update_site_option( 'avsn_db', self::DB_VERSION );
	}

	/** A username that works as one DNS label and isn't reserved. Empty string = not usable. */
	public static function from_login( string $login ): string {
		$ok = preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $login ) && ! str_starts_with( $login, 'xn--' );
		return $ok && ! in_array( $login, AVSN_Settings::reserved(), true ) ? $login : '';
	}

	public static function host( string $name ): string {
		return $name . '.' . AVSN_Settings::domain();
	}

	public static function get( string $name ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE name = %s', $name ) );
		return $row ? self::cast( $row ) : null;
	}

	public static function by_site( int $site_id ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $site_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE site_id = %d', $site_id ) ) : null;
		return $row ? self::cast( $row ) : null;
	}

	public static function by_page( int $page_id ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $page_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE page_id = %d', $page_id ) ) : null;
		return $row ? self::cast( $row ) : null;
	}

	/** The member's row, or an unsaved one when they have not registered their address. Null = name not usable. */
	public static function for_user( int $user_id ): ?object {
		$user = get_userdata( $user_id );
		$name = $user ? self::from_login( $user->user_login ) : '';
		if ( ! $name ) {
			return null;
		}
		$row = self::get( $name );
		if ( $row && $row->user_id === $user_id && ! $row->page_id ) {
			return $row;
		}
		if ( $row ) { // Left by a deleted account with the same name: usable once its record is gone.
			if ( 'none' !== $row->dns_status || get_userdata( $row->user_id ) ) {
				return null;
			}
			self::delete( $name );
		}
		$site_id = class_exists( 'AVID_Multisite' ) ? AVID_Multisite::own_site_id( $user_id ) : 0;
		$site    = $site_id ? get_site( $site_id ) : null;
		$own     = $site && self::host( $name ) === $site->domain;
		return self::blank( $name, array( 'user_id' => $user_id, 'mode' => $own ? 'wordpress' : 'profile', 'site_id' => $own ? $site_id : 0 ) );
	}

	/** What an address nobody has registered looks like. */
	private static function blank( string $name, array $data ): object {
		$row        = self::cast( (object) ( $data + array( 'name' => $name, 'user_id' => 0, 'mode' => 'profile', 'site_id' => 0, 'page_id' => 0, 'approved' => '', 'registered' => '', 'gh_user' => '', 'gh_repo' => '', 'dns_target' => '', 'dns_status' => 'none', 'told' => 0, 'fails' => 0, 'note' => '', 'dns_error' => '', 'checked_at' => null, 'menu_fails' => 0, 'menu_checked' => null ) ) );
		$row->saved = false;
		return $row;
	}

	/** Saves such a row. */
	public static function keep( object $row ): object {
		if ( ! $row->saved ) {
			self::save( $row->name, array( 'user_id' => $row->user_id, 'page_id' => $row->page_id, 'mode' => $row->mode, 'site_id' => $row->site_id ) );
		}
		return self::get( $row->name );
	}

	/** Waiting for the network admin: a new registration, or a new GitHub page. @return list<object> */
	public static function to_approve(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( array( __CLASS__, 'cast' ), $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE registered = 'waiting' OR dns_status = 'asked' ORDER BY name LIMIT 200" ) );
	}

	/** Approved addresses, for the public list. @return list<object> */
	public static function open(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( array( __CLASS__, 'cast' ), $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE registered = 'open' AND user_id > 0 ORDER BY name LIMIT 1000" ) );
	}

	/** Addresses to show on a member's Sites tab. @return list<object> */
	public static function sites_of( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( __CLASS__, 'cast' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE user_id = %d AND registered <> '' ORDER BY name", $user_id ) ) );
	}

	/** The row of an AstraVita Page; $user_id is the owner who opens it. Null = its name can't be an address. */
	public static function for_page( int $page_id, int $user_id ): ?object {
		$name = self::from_login( AVPG_People::name_of( $page_id ) );
		if ( ! $name ) {
			return null;
		}
		$row = self::get( $name );
		if ( $row && ! $row->page_id && $row->user_id === $user_id && 'external' === $row->dns_status ) {
			// An address the admin had already added for this owner: from now on it belongs to the page.
			$known = '' !== $row->gh_user;
			self::save(
				$name,
				array(
					'page_id'    => $page_id,
					'mode'       => $known ? 'github' : 'profile',
					'dns_status' => $known ? 'active' : 'none',
					'dns_target' => $known ? AVSN_GitHub::target( $row->gh_user ) : '',
					'approved'   => $known ? "$row->gh_user/$row->gh_repo" : '',
				)
			);
			return self::get( $name );
		}
		if ( $row ) {
			return $row->page_id === $page_id ? $row : null;
		}
		if ( get_user_by( 'login', $name ) ) { // A username's address is chosen on that member's own profile.
			return null;
		}
		return self::blank( $name, array( 'user_id' => $user_id, 'page_id' => $page_id ) );
	}

	/** @return list<string> */
	public static function names_not_of( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_col( $wpdb->prepare( 'SELECT name FROM ' . self::table() . ' WHERE user_id <> %d', $user_id ) );
	}

	public static function save( string $name, array $data ): void {
		global $wpdb;
		if ( self::get( $name ) ) {
			$wpdb->update( self::table(), $data, array( 'name' => $name ) );
			return;
		}
		$wpdb->insert( self::table(), array_merge( array( 'note' => '', 'dns_error' => '' ), $data, array( 'name' => $name ) ) );
	}

	public static function lock_key( string $name ): string {
		global $wpdb;
		return 'avsn_' . md5( DB_NAME . $wpdb->base_prefix . $name );
	}

	/** Only one change per name at a time, or a slow DNS call could leave a record nobody tracks. */
	public static function lock( string $name, int $wait = 0 ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_key( $name ), $wait ) );
	}

	public static function unlock( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_key( $name ) ) );
	}

	public static function count_dns( string $where ): int {
		global $wpdb;
		$sql = array(
			'active'  => "dns_status = 'active'",
			'waiting' => "dns_status IN ('adding','removing','asked') OR registered = 'waiting'",
		);
		// phpcs:ignore WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $sql[ $where ] );
	}

	public static function delete( string $name ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'name' => $name ) );
	}

	/** @return list<object> */
	public static function with_dns( array $statuses ): array {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( array( __CLASS__, 'cast' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE dns_status IN ($marks) ORDER BY checked_at, name", $statuses ) ) );
	}

	/** Connected names to check now: every 6 hours, or every hour after a failed check. @return list<object> */
	public static function due( int $limit ): array {
		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', time() - 5 * HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( __CLASS__, 'cast' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE dns_status = 'active' AND (fails > 0 OR checked_at IS NULL OR checked_at < %s) ORDER BY fails DESC, checked_at LIMIT %d", $before, $limit ) ) );
	}

	/** Connected names whose menu code was not looked at yet since $since (UTC). @return list<object> */
	public static function menu_due( string $since, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( __CLASS__, 'cast' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE dns_status = 'active' AND (menu_checked IS NULL OR menu_checked < %s) ORDER BY menu_checked LIMIT %d", $since, $limit ) ) );
	}

	/** @return array{0:list<object>,1:int} Rows of one page, and the total. */
	public static function page( int $page, int $per_page, string $search = '' ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE name LIKE %s ORDER BY FIELD(dns_status,'removing','adding') DESC, name LIMIT %d OFFSET %d", $like, $per_page, ( max( 1, $page ) - 1 ) * $per_page ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE name LIKE %s', $like ) );
		// phpcs:enable
		return array( array_map( array( __CLASS__, 'cast' ), $rows ), $total );
	}

	private static function cast( object $row ): object {
		$row->user_id = (int) $row->user_id;
		$row->site_id = (int) $row->site_id;
		$row->page_id = (int) $row->page_id;
		$row->fails   = (int) $row->fails;
		$row->saved   = true;
		$row->told    = (int) $row->told;
		$row->menu_fails = (int) $row->menu_fails;
		return $row;
	}
}
