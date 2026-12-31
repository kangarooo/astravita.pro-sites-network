<?php
/**
 * Runs in a local subdomain multisite with AstraVita ID active:
 *   wp eval-file wp-content/plugins/astravita.pro-sites-network/tests/test-switch.php
 * GitHub, Cloudflare and Hostinger are faked; nothing leaves the machine.
 * It deletes its own test users and sites. Never run it on a live network.
 */
defined( 'ABSPATH' ) || exit;
if ( ! in_array( wp_parse_url( network_home_url(), PHP_URL_HOST ), array( 'avtest.test' ), true ) ) {
	exit( "Refusing to run: this is not the test network avtest.test\n" );
}
require_once ABSPATH . 'wp-admin/includes/ms.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$GLOBALS['avsn_fails'] = 0; // wp eval-file runs this inside a function, so plain variables are not global.
function check( $got, $want, string $what ): void {
	$ok     = $got === $want;
	$GLOBALS['avsn_fails'] += $ok ? 0 : 1;
	echo $ok ? "PASS $what\n" : "FAIL $what: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n";
}
function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : $r; }
function row( string $n ) { return AVSN_Names::get( $n ); }

/* ---- fake internet ---- */
$GLOBALS['avsn_wild'] = true;
add_filter( 'avsn_wildcard', static fn() => $GLOBALS['avsn_wild'] );
add_filter( 'avsn_menu_url', static fn() => 'https://avtest.test/astravita-bar.js' );
$GLOBALS['avsn_page']  = '<html><head><script src="https://avtest.test/astravita-bar.js" defer></script></head><body>x</body></html>';
$GLOBALS['avsn_pages'] = array();
$gh   = array(); // github.io URL => [status, location].
$cf   = array( array( 'id' => 'keep1', 'type' => 'A', 'name' => 'avtest.test', 'content' => '1.2.3.4' ), array( 'id' => 'keep2', 'type' => 'TXT', 'name' => 'cfuser.avtest.test', 'content' => 'x' ) );
$host = array( array( 'name' => '@', 'type' => 'A', 'records' => array( array( 'content' => '1.2.3.4' ) ) ), array( 'name' => 'mx', 'type' => 'CNAME', 'records' => array( array( 'content' => 'mail.x.' ) ) ) );
$down = false;
$sent = array();
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$gh, &$cf, &$host, &$down, &$sent ) {
	$reply = static fn( int $c, $body = '', array $h = array() ) => array( 'headers' => $h, 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'response' => array( 'code' => $c, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	$h     = wp_parse_url( $url, PHP_URL_HOST );
	if ( 'raw.githubusercontent.com' === $h || str_ends_with( $h, '.avtest.test' ) ) { // A repo's files, or a connected live page.
		$GLOBALS['avsn_pages_asked'][] = $url;
		if ( in_array( $h, $GLOBALS['avsn_live'] ?? array(), true ) ) {
			return $reply( 200, $GLOBALS['avsn_page'], array( 'x-github-request-id' => 'A:B' ) );
		}
		$a = $GLOBALS['avsn_pages'][ $url ] ?? ( str_contains( $url, '/index.html' ) || str_ends_with( $h, '.avtest.test' ) ? $GLOBALS['avsn_page'] : 404 );
		return is_int( $a ) ? ( $a ? $reply( $a ) : new WP_Error( 'x', 'timeout' ) ) : $reply( 200, $a );
	}
	if ( str_ends_with( $h, '.github.io' ) ) {
		$a = $gh[ $url ] ?? array( 404, '' );
		return 0 === $a[0] ? new WP_Error( 'x', 'timeout' ) : $reply( $a[0], '', $a[1] ? array( 'location' => $a[1] ) : array() );
	}
	$sent[] = array( $args['method'], $url, $args['body'] );
	if ( $down ) {
		return $reply( 500, 'oops' );
	}
	$body = json_decode( (string) $args['body'], true );
	if ( 'api.cloudflare.com' === $h ) {
		if ( str_contains( $url, '/zones?' ) ) {
			return $reply( 200, array( 'success' => true, 'result' => $GLOBALS['avsn_zones'] ?? array() ) );
		}
		if ( ! empty( $GLOBALS['avsn_read_only'] ) && 'GET' !== $args['method'] ) {
			return $reply( 403, array( 'success' => false, 'errors' => array( array( 'message' => 'Authentication error' ) ) ) );
		}
		if ( 'GET' === $args['method'] ) {
			return $reply( 200, array( 'success' => true, 'result' => $cf ) ); // Ignores the filter on purpose.
		}
		if ( 'POST' === $args['method'] ) {
			$cf[] = array( 'id' => uniqid( 'new' ) ) + $body;
			return $reply( 200, array( 'success' => true, 'result' => array() ) );
		}
		$cf = array_values( array_filter( $cf, static fn( $r ) => basename( $url ) !== $r['id'] ) );
		return $reply( 200, array( 'success' => true, 'result' => array() ) );
	}
	if ( 'GET' === $args['method'] ) {
		return $reply( 200, $host );
	}
	if ( 'PUT' === $args['method'] ) {
		$host = array_merge( $host, $body['zone'] );
		return $reply( 200, array( 'message' => 'ok' ) );
	}
	$f    = $body['filters'][0];
	$host = array_values( array_filter( $host, static fn( $r ) => ! ( $r['name'] === $f['name'] && $r['type'] === $f['type'] ) ) );
	return $reply( 200, array( 'message' => 'ok' ) );
}, 10, 3 );
$dns = array();
add_filter( 'avsn_lookup_cname', static function ( $x, $h ) use ( &$dns ) { return $dns[ $h ] ?? ''; }, 10, 2 );
add_filter( 'pre_wp_mail', static function ( $x, $m ) use ( &$mails ) { $mails[] = $m['to']; return true; }, 10, 2 );
$mails = array();

/* ---- clean start ---- */
function fresh( string $login, bool $verified = true ): int {
	foreach ( get_sites( array( 'domain' => "$login.avtest.test" ) ) as $s ) { wp_delete_site( (int) $s->blog_id ); }
	$old = get_user_by( 'login', $login );
	if ( $old ) { wpmu_delete_user( $old->ID ); }
	AVSN_Names::delete( $login );
	$id = wp_create_user( $login, 'pw', "$login@example.org" );
	add_user_to_blog( 1, $id, 'subscriber' );
	if ( $verified ) { update_user_meta( $id, 'avid_age_verified', 1 ); }
	return $id;
}
$set = static function ( array $o ) { update_site_option( 'avsn_settings', $o + array( 'allow_github' => 'all' ) ); };
$avid = (array) get_site_option( 'avid_settings', array() );
update_site_option( 'avid_settings', array_merge( $avid, array( 'ms_allow_sites' => 1, 'ms_free_themes' => '' ) ) );
foreach ( array( 'twentytwentyfour', 'twentytwentyfive' ) as $t ) { WP_Theme::network_enable_theme( $t ); }

/* ---- names ---- */
foreach ( array( 'anna' => 'anna', 'a-b1' => 'a-b1', 'www' => '', 'sh' => '', 'an.na' => '', 'an_na' => '', '-a' => '', 'xn--a' => '', "anna\n" => '', str_repeat( 'a', 64 ) => '' ) as $in => $want ) {
	check( AVSN_Names::from_login( (string) $in ), $want, 'name ' . wp_json_encode( $in ) );
}
check( AVSN_GitHub::clean_user( 'Jane-Doe' ), 'jane-doe', 'GitHub user is lowercased' );
foreach ( array( 'a/b', 'a.b', '-a', 'a@evil.com', 'a#', '' ) as $bad ) { check( AVSN_GitHub::clean_user( $bad ), '', "GitHub user refused: $bad" ); }
check( AVSN_GitHub::clean_repo( '../x', 'a' ), null, 'repo with a path refused' );
check( AVSN_GitHub::clean_repo( 'A.github.io', 'a' ), '', 'user.github.io means main site' );

foreach ( array(
	'https://github.com/Anna/my-site'                      => array( 'anna', 'my-site' ),
	' https://github.com/anna/my-site/ '                   => array( 'anna', 'my-site' ),
	'github.com/anna/my-site'                              => array( 'anna', 'my-site' ),
	'http://www.github.com/anna/my-site.git'               => array( 'anna', 'my-site' ),
	'https://github.com/anna/my-site/settings/pages?x=1#a' => array( 'anna', 'my-site' ),
	'git@github.com:anna/my-site.git'                      => array( 'anna', 'my-site' ),
	'anna/my-site'                                         => array( 'anna', 'my-site' ),
	'https://github.com/anna/anna.github.io'               => array( 'anna', '' ),
	'https://anna.github.io/my-site/'                      => array( 'anna', 'my-site' ),
	'https://anna.github.io'                               => array( 'anna', '' ),
	'https://github.com/anna'                              => null,
	'anna'                                                 => null,
	'https://evil.com/anna/my-site'                        => null,
	'https://github.com.evil.com/anna/my-site'             => null,
	'https://github.com@evil.com/anna/my-site'             => null,
	'https://a.b.github.io/x'                              => null,
	'https://github.com/anna/..'                           => null,
	'javascript:alert(1)'                                  => null,
	''                                                     => null,
) as $in => $want ) {
	check( AVSN_GitHub::from_link( $in ), $want, "link: $in" );
}

/* ---- profile and WordPress ---- */
$set( array( 'provider' => 'manual' ) );
$u = fresh( 'manualuser' );
check( AVSN_Names::for_user( $u )->mode, 'profile', 'new member starts with profile' );
check( count( get_sites( array( 'domain' => 'manualuser.avtest.test' ) ) ), 0, 'no WordPress site before choosing one' );
check( code( AVSN_Switcher::to_wordpress( $u, 'not-a-theme' ) ), 'avsn_theme', 'unlisted theme refused' );
check( code( AVSN_Switcher::to_wordpress( $u, 'twentytwentyfour' ) ), true, 'WordPress site created' );
check( wp_installing(), false, 'installing mode is off again' );
$sid = row( 'manualuser' )->site_id;
check( get_blog_option( $sid, 'stylesheet' ), 'twentytwentyfour', 'chosen theme is active' );
switch_to_blog( $sid ); $post = wp_insert_post( array( 'post_title' => 'Keep me', 'post_status' => 'publish' ) ); restore_current_blog();

/* ---- GitHub, manual DNS ---- */
check( code( AVSN_Switcher::to_github( $u, 'octo', 'site' ) ), 'avsn_github_missing', 'no Pages site: refused' );
$gh['https://octo.github.io/site/'] = array( 200, '' );
check( code( AVSN_Switcher::to_github( $u, 'octo', 'site' ) ), 'avsn_github_not_set', 'custom domain not set: refused' );
$gh['https://octo.github.io/site/'] = array( 301, 'https://someone-else.avtest.test/' );
check( code( AVSN_Switcher::to_github( $u, 'octo', 'site' ) ), 'avsn_github_not_set', 'page of another member: refused' );
check( row( 'manualuser' )->mode, 'wordpress', 'refused: WordPress still shown' );
$gh['https://octo.github.io/site/'] = array( 301, 'http://manualuser.avtest.test/' );
check( code( AVSN_Switcher::to_github( $u, 'octo', 'site' ) ), true, 'GitHub confirmed' );
check( array( row( 'manualuser' )->mode, row( 'manualuser' )->dns_status, get_site( $sid )->archived ), array( 'wordpress', 'adding', '0' ), 'WordPress stays until the record exists' );
$dns['manualuser.avtest.test'] = 'octo.github.io.';
AVSN_Switcher::tick();
check( array( row( 'manualuser' )->mode, row( 'manualuser' )->dns_status, get_site( $sid )->archived ), array( 'github', 'active', '1' ), 'record seen: GitHub shown, WordPress hidden' );
check( code( AVSN_Switcher::to_wordpress( $u ) ), true, 'back to WordPress' );
check( array( row( 'manualuser' )->dns_status, row( 'manualuser' )->site_id, get_site( $sid )->archived ), array( 'removing', $sid, '0' ), 'same site shown again, record waits for removal' );
check( get_blog_post( $sid, $post )->post_title, 'Keep me', 'content kept' );
unset( $dns['manualuser.avtest.test'] );
AVSN_Switcher::tick();
check( row( 'manualuser' )->dns_status, 'none', 'removal seen' );

/* ---- admin suspension wins ---- */
update_blog_status( $sid, 'archived', 1 );
check( code( AVSN_Switcher::to_wordpress( $u ) ), 'avsn_suspended', 'member cannot reopen a suspended site' );
check( code( AVSN_Switcher::to_github( $u, 'octo', 'site' ) ), 'avsn_suspended', 'nor leave it for GitHub' );

/* ---- who may choose ---- */
$x = fresh( 'unverified', false );
check( code( AVSN_Switcher::to_github( $x, 'octo', 'site' ) ), 'avsn_github_not_set', 'unverified member may ask, after the same checks' );
check( code( AVSN_Switcher::to_wordpress( $x ) ), 'avsn_not_allowed', 'but gets no WordPress site' );
$o = fresh( 'occupied' );
$oid = wpmu_create_blog( 'occupied.avtest.test', '/', 'Other', 1 );
check( code( AVSN_Switcher::to_github( $o, 'octo', 'site' ) ), 'avsn_occupied', 'address used by another site refused' );
wp_delete_site( $oid );

/* ---- both DNS services ---- */
foreach ( array( 'cloudflare' => 'cfuser', 'hostinger' => 'hguser' ) as $provider => $login ) {
	$set( array( 'provider' => $provider, 'cf_zone_id' => 'abc', 'cf_token' => 't', 'hostinger_token' => 't' ) );
	$id     = fresh( $login );
	$before = 'cloudflare' === $provider ? $cf : $host;
	$gh[ "https://octo.github.io/$login/" ] = array( 301, "https://$login.avtest.test/" );
	if ( 'cloudflare' === $provider ) {
		check( code( AVSN_Switcher::to_github( $id, 'octo', $login ) ), 'avsn_taken', 'cloudflare: name with another record refused' );
		$cf     = array( $cf[0] );
		$before = $cf;
	}
	$down = true;
	check( code( AVSN_Switcher::to_github( $id, 'octo', $login ) ), 'avsn_dns', "$provider: service down" );
	check( array( row( $login )->mode, row( $login )->dns_status ), array( 'profile', 'adding' ), "$provider: old page stays, will retry" );
	$down = false;
	AVSN_Switcher::tick();
	check( array( row( $login )->mode, row( $login )->dns_status, row( $login )->dns_error ), array( 'github', 'active', '' ), "$provider: retry connects" );
	$now = 'cloudflare' === $provider ? $cf : $host;
	check( count( $now ), count( $before ) + 1, "$provider: exactly one record added" );
	if ( 'cloudflare' === $provider ) { check( end( $now )['proxied'], false, 'cloudflare: DNS only' ); }
	check( code( AVSN_Switcher::to_github( $id, 'octo', $login ) ), true, "$provider: saving again is harmless" );
	check( count( 'cloudflare' === $provider ? $cf : $host ), count( $before ) + 1, "$provider: no second record" );
	check( code( AVSN_Switcher::to_profile( $id ) ), true, "$provider: back to profile" );
	check( 'cloudflare' === $provider ? $cf : $host, $before, "$provider: only our record removed" );
	check( row( $login )->dns_status, 'none', "$provider: nothing left" );

	/* page disappears */
	AVSN_Switcher::to_github( $id, 'octo', $login );
	$gh[ "https://octo.github.io/$login/" ] = array( 0, '' );
	AVSN_Switcher::check_connected( row( $login ) ); AVSN_Switcher::check_connected( row( $login ) ); AVSN_Switcher::check_connected( row( $login ) );
	check( row( $login )->mode, 'github', "$provider: GitHub outage changes nothing" );
	$gh[ "https://octo.github.io/$login/" ] = array( 404, '' );
	AVSN_Switcher::check_connected( row( $login ) );
	check( row( $login )->mode, 'github', "$provider: one failed check only warns" );
	AVSN_Switcher::tick();
	check( array( row( $login )->mode, row( $login )->dns_status ), array( 'profile', 'none' ), "$provider: second failed check disconnects" );
	check( 'cloudflare' === $provider ? $cf : $host, $before, "$provider: record removed" );
	check( in_array( "$login@example.org", (array) $mails, true ), true, "$provider: member told by email" );

	/* account deleted while the service is down */
	$gh[ "https://octo.github.io/$login/" ] = array( 301, "https://$login.avtest.test/" );
	AVSN_Switcher::to_github( $id, 'octo', $login );
	$down = true;
	wpmu_delete_user( $id );
	check( row( $login )->dns_status, 'removing', "$provider: deleted account, record still queued" );
	$down = false;
	AVSN_Switcher::tick();
	check( 'cloudflare' === $provider ? $cf : $host, $before, "$provider: deleted account's record removed later" );
}
foreach ( $sent as $s ) {
	if ( 'PUT' === $s[0] && str_contains( (string) $s[2], '"overwrite":true' ) ) { check( true, false, 'overwrite must never be true' ); }
}

/* ---- hidden site and AstraVita ID ---- */
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't' ) );
$z = fresh( 'hiddenuser' );
AVSN_Switcher::to_wordpress( $z );
$zs = row( 'hiddenuser' )->site_id;
AVSN_Switcher::to_profile( $z );
check( get_site( $zs )->archived, '1', 'profile chosen: WordPress hidden' );
check( AVID_Multisite::create_member_site( $z ), 0, 'AstraVita ID cannot make a second site' );
check( code( AVSN_Switcher::to_wordpress( $z ) ), true, 'hidden site comes back' );
check( row( 'hiddenuser' )->site_id, $zs, 'it is the same site' );
wp_delete_site( $zs );
check( array( row( 'hiddenuser' )->mode, row( 'hiddenuser' )->site_id ), array( 'profile', 0 ), 'deleted site: profile shown' );

/* ================================================================ 0.2 */

/* ---- who gets GitHub sites ---- */
delete_site_option( 'avsn_settings' );
$m = fresh( 'plainmember' );
$gh['https://octo.github.io/plain/'] = array( 301, 'https://plainmember.avtest.test/' );
check( code( AVSN_Switcher::to_github( $m, 'octo', 'plain' ) ), true, 'fresh install: a member can ask' );
check( array( row( 'plainmember' )->mode, row( 'plainmember' )->dns_status ), array( 'profile', 'asked' ), 'and nothing is connected before approval' );
AVSN_Switcher::to_profile( $m );
check( row( 'plainmember' )->dns_status, 'none', 'a request can be taken back' );
grant_super_admin( $m );
check( code( AVSN_Switcher::to_github( $m, 'octo', 'plain' ) ), true, 'fresh install: a network admin can test it' );
AVSN_Switcher::to_profile( $m );
revoke_super_admin( $m );

/* ---- manual mode: a failed lookup is not "removed" ---- */
$set( array( 'provider' => 'manual' ) );
$mails = array();
check( code( AVSN_Switcher::to_github( $m, 'octo', 'plain' ) ), true, 'manual: waiting for the record' );
check( in_array( get_site_option( 'admin_email' ), (array) $mails, true ), true, 'manual: admin told a record is waiting' );
$count = count( $mails );
AVSN_Switcher::to_github( $m, 'octo', 'plain' );
AVSN_Switcher::tick();
check( count( $mails ), $count, 'manual: told only once' );
$dns['plainmember.avtest.test'] = 'octo.github.io';
AVSN_Switcher::tick();
check( row( 'plainmember' )->mode, 'github', 'manual: connected' );
$dns['plainmember.avtest.test'] = false; // Resolver failed.
AVSN_Switcher::to_profile( $m );
AVSN_Switcher::tick();
check( row( 'plainmember' )->dns_status, 'removing', 'manual: failed lookup keeps the record on the list' );
unset( $dns['plainmember.avtest.test'] );
AVSN_Switcher::tick();
check( row( 'plainmember' )->dns_status, 'none', 'manual: real removal is seen' );

/* ---- two changes at the same time ---- */
$other = new mysqli( '127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME );
$other->query( "SELECT GET_LOCK('" . AVSN_Names::lock_key( 'plainmember' ) . "', 0)" );
add_filter( 'avsn_lock_wait', '__return_zero' );
check( code( AVSN_Switcher::to_github( $m, 'octo', 'plain' ) ), 'avsn_busy', 'second change at the same time is refused' );
AVSN_Names::save( 'plainmember', array( 'dns_status' => 'adding', 'dns_target' => 'octo.github.io', 'gh_user' => 'octo', 'gh_repo' => 'plain' ) );
$dns['plainmember.avtest.test'] = 'octo.github.io';
AVSN_Switcher::tick();
check( row( 'plainmember' )->dns_status, 'adding', 'hourly check leaves a busy name alone' );
$other->close();
AVSN_Switcher::tick();
check( row( 'plainmember' )->dns_status, 'active', 'and handles it next time' );

/* ---- verification withdrawn ---- */
delete_user_meta( $m, 'avid_age_verified' );
AVSN_Names::save( 'plainmember', array( 'checked_at' => null ) );
unset( $dns['plainmember.avtest.test'] );
AVSN_Switcher::tick();
check( array( row( 'plainmember' )->mode, row( 'plainmember' )->dns_status ), array( 'profile', 'none' ), 'no longer verified: disconnected' );

/* ---- too many tries ---- */
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't' ) );
$r = fresh( 'fastmember' );
delete_site_transient( "avsn_rate_$r" );
for ( $i = 0; $i < 10; $i++ ) { $last = code( AVSN_Switcher::to_github( $r, 'octo', 'nothing' ) ); }
check( $last, 'avsn_github_missing', 'ten tries are fine' );
check( code( AVSN_Switcher::to_github( $r, 'octo', 'nothing' ) ), 'avsn_rate', 'the eleventh has to wait' );
check( code( AVSN_Switcher::to_profile( $r ) ), true, 'other choices still work' );

/* ---- GitHub answers wrongly for everyone ---- */
$ids = array();
for ( $i = 1; $i <= 6; $i++ ) {
	$ids[ $i ] = fresh( "many$i" );
	delete_site_transient( "avsn_rate_{$ids[$i]}" );
	$gh[ "https://octo.github.io/many$i/" ] = array( 301, "https://many$i.avtest.test/" );
	AVSN_Switcher::to_github( $ids[ $i ], 'octo', "many$i" );
	$gh[ "https://octo.github.io/many$i/" ] = array( 404, '' );
}
$old   = static function () { for ( $i = 1; $i <= 6; $i++ ) { AVSN_Names::save( "many$i", array( 'checked_at' => '2020-01-01 00:00:00' ) ); } };
$modes = static fn() => implode( ',', array_map( static fn( $i ) => row( "many$i" )->mode, range( 1, 6 ) ) );
$mails = array();
delete_site_transient( 'avsn_outage' );
$old(); AVSN_Switcher::tick(); $old(); AVSN_Switcher::tick(); $old(); AVSN_Switcher::tick();
check( $modes(), 'github,github,github,github,github,github', 'everyone failing at once disconnects nobody' );
check( count( $mails ), 1, 'the admin gets one warning' );
for ( $i = 3; $i <= 6; $i++ ) { $gh[ "https://octo.github.io/many$i/" ] = array( 301, "https://many$i.avtest.test/" ); }
$old(); AVSN_Switcher::tick(); AVSN_Switcher::tick();
check( $modes(), 'profile,profile,github,github,github,github', 'only the two really broken pages are disconnected' );

/* ---- admin disconnects one name ---- */
check( AVSN_Switcher::disconnect( 'many3' ), true, 'admin disconnects a name' );
check( array( row( 'many3' )->mode, row( 'many3' )->dns_status ), array( 'profile', 'none' ), 'it shows the profile' );

/* ================================================================ 0.3: the menu code */
$tag = '<script src="https://avtest.test/astravita-bar.js" defer></script>';
foreach ( array(
	"<head>$tag</head>"                                                        => true,
	"<SCRIPT defer SRC='//avtest.test/astravita-bar.js?x=1'></SCRIPT>"         => true,
	"<!-- $tag -->"                                                            => false,
	'<p>&lt;script src="https://avtest.test/astravita-bar.js"&gt;</p>'         => false,
	"<textarea>$tag</textarea>"                                                => false,
	'<script type="text/plain" src="https://avtest.test/astravita-bar.js"></script>' => false,
	'<script src="https://evil.test/astravita-bar.js"></script>'               => false,
	'<script src="https://avtest.test.evil.com/astravita-bar.js"></script>'    => false,
	'<script>var a = "https://avtest.test/astravita-bar.js"</script>'          => false,
	''                                                                         => false,
) as $html => $want ) {
	check( AVSN_GitHub::has_menu( $html ), $want, 'menu code: ' . substr( $html, 0, 60 ) );
}

$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't' ) );
$n = fresh( 'menumember' );
$gh['https://octo.github.io/menu/'] = array( 301, 'https://menumember.avtest.test/' );
$raw  = 'https://raw.githubusercontent.com/octo/menu/main/index.html';
$live = 'https://menumember.avtest.test/';
$records = count( $cf );
$GLOBALS['avsn_pages'] = array( $raw => '<html>no menu</html>' );
check( code( AVSN_Switcher::to_github( $n, 'octo', 'menu' ) ), 'avsn_github_no_menu', 'no menu code: refused' );
check( array( count( $cf ), row( 'menumember' )->mode, row( 'menumember' )->dns_status ), array( $records, null, null ), 'no menu code: DNS untouched' );
$GLOBALS['avsn_pages'] = array( $raw => 0 );
check( code( AVSN_Switcher::to_github( $n, 'octo', 'menu' ) ), 'avsn_github_unknown', 'repo cannot be read right now: try later' );
$GLOBALS['avsn_pages'] = array( $raw => 404, 'https://raw.githubusercontent.com/octo/menu/main/_layouts/default.html' => "<html>$tag" );
check( code( AVSN_Switcher::to_github( $n, 'octo', 'menu' ) ), true, 'menu code in a Jekyll layout counts' );
check( array( count( $cf ), row( 'menumember' )->mode ), array( $records + 1, 'github' ), 'menu code found: connected' );
$GLOBALS['avsn_pages'] = array();
AVSN_Switcher::to_profile( $n );
delete_site_transient( "avsn_rate_$n" );
AVSN_Switcher::to_github( $n, 'octo', 'menu' );

$day = static function () { global $wpdb; $wpdb->query( 'UPDATE ' . AVSN_Names::table() . " SET menu_checked = '2020-01-01 00:00:00'" ); $GLOBALS['avsn_pages_asked'] = array(); AVSN_Switcher::menu_day(); };
$day();
check( row( 'menumember' )->menu_fails, 0, 'midday: code still there' );
check( in_array( $live, $GLOBALS['avsn_pages_asked'], true ), true, 'midday: the live page is read' );
$asked = count( $GLOBALS['avsn_pages_asked'] );
AVSN_Switcher::menu_day();
check( count( $GLOBALS['avsn_pages_asked'] ), $asked, 'only once a day' );
$GLOBALS['avsn_pages'] = array( $live => 0, $raw => 0 );
$day();
check( row( 'menumember' )->menu_fails, 0, 'page unreachable: nothing happens' );
$GLOBALS['avsn_pages'] = array( $live => '<html>removed</html>', $raw => '<html>removed</html>' );
$mails = array();
$day();
check( array( row( 'menumember' )->mode, row( 'menumember' )->menu_fails, $mails ), array( 'github', 1, array( 'menumember@example.org' ) ), 'code removed: first day a warning by email' );
wp_set_current_user( $n );
check( str_contains( AVSN_My_Site::shortcode(), 'menu code is missing' ), true, 'and on My Site' );
wp_set_current_user( 0 );
$GLOBALS['avsn_pages'] = array();
$day();
check( row( 'menumember' )->menu_fails, 0, 'code put back: warning gone' );
$GLOBALS['avsn_pages'] = array( $live => '<html>removed</html>', $raw => '<html>removed</html>' );
$day(); $day();
check( array( row( 'menumember' )->mode, row( 'menumember' )->dns_status, count( $cf ) ), array( 'profile', 'none', $records ), 'still missing the next day: disconnected' );
$GLOBALS['avsn_pages'] = array();
$next = new DateTimeImmutable( '@' . AVSN_Switcher::next_midday() );
check( array( $next->setTimezone( wp_timezone() )->format( 'H:i' ), $next->getTimestamp() > time() ), array( '12:00', true ), 'next check is at midday, site time' );
add_filter( 'avsn_menu_url', '__return_empty_string', 20 );
delete_site_transient( "avsn_rate_$n" );
check( code( AVSN_Switcher::to_github( $n, 'octo', 'menu' ) ), 'avsn_no_menu_plugin', 'menu plugin missing: nobody can connect' );
$day();
check( row( 'many5' )->menu_fails, 0, 'menu plugin missing: nobody is blamed' );
remove_filter( 'avsn_menu_url', '__return_empty_string', 20 );

/* ================================================================ 0.4: the Sites tab */
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't', 'allow_github' => 'admins', 'testers' => 'testmember' ) );
$t = fresh( 'testmember', false );
$gh['https://octo.github.io/tester/'] = array( 301, 'https://testmember.avtest.test/' );
check( code( AVSN_Switcher::to_github( $t, 'octo', 'tester' ) ), true, 'a tester can connect GitHub without Smart-ID' );
AVSN_Names::save( 'testmember', array( 'checked_at' => null ) );
AVSN_Switcher::tick();
check( row( 'testmember' )->mode, 'github', 'and stays connected' );
AVSN_Switcher::to_profile( $t );
$GLOBALS['avsn_wild'] = false;
$w = fresh( 'nowildcard' );
check( code( AVSN_Switcher::to_wordpress( $w ) ), 'avsn_no_wildcard', 'no * DNS record: no WordPress site that nobody can open' );
check( count( get_sites( array( 'domain' => 'nowildcard.avtest.test' ) ) ), 0, 'and none was made' );
$GLOBALS['avsn_wild'] = null;
check( code( AVSN_Switcher::to_wordpress( $w ) ), true, 'DNS could not be asked: do not block' );
$GLOBALS['avsn_wild'] = true;

foreach ( array( 'giftsite', 'othergift' ) as $x ) { AVSN_Names::delete( $x ); }
$records = $cf;
check( code( AVSN_Switcher::add_external( 'giftsite', 'nobody-here', '' ) ), 'avsn_input', 'existing address: member must exist' );
check( code( AVSN_Switcher::add_external( 'gift.site', 'testmember', '' ) ), 'avsn_input', 'existing address: must be one name' );
check( code( AVSN_Switcher::add_external( 'giftsite', 'testmember', 'https://github.com/octo/gift' ) ), true, 'existing address added to a member' );
check( code( AVSN_Switcher::add_external( 'giftsite', 'testmember', '' ) ), 'avsn_occupied', 'not twice' );
check( code( AVSN_Switcher::add_external( 'nowildcard', 'testmember', '' ) ), 'avsn_occupied', 'not over somebody\'s own address' );
$gift = fresh( 'somebody' );
check( AVSN_Switcher::disconnect( 'giftsite' ), false, 'the plugin does not disconnect what it did not connect' );
AVSN_Switcher::tick(); $day();
check( array( row( 'giftsite' )->dns_status, $cf ), array( 'external', $records ), 'checks and DNS leave it alone' );
$new = wp_create_user( 'giftsite', 'pw', 'giftsite@example.org' );
check( AVSN_Names::for_user( $new ), null, 'nobody can take the name by registering it' );
wpmu_delete_user( $new );
check( row( 'giftsite' )->dns_status, 'external', 'and that account cannot remove it' );
$list = AVSN_My_Site::site_list( $t );
check( str_contains( $list, 'giftsite.avtest.test' ), true, 'it is on the member\'s Sites tab' );
check( str_contains( AVSN_My_Site::site_list( $w ), 'nowildcard.avtest.test' ), true, 'a WordPress site is listed too' );
check( str_contains( AVSN_My_Site::site_list( $gift ), 'avtest.test' ), false, 'a member without sites has an empty list' );
check( AVSN_Switcher::remove_external( 'nowildcard' ), false, 'only added addresses can be removed from the list' );
check( AVSN_Switcher::remove_external( 'giftsite' ), true, 'added address removed from the list' );
check( $cf, $records, 'its DNS record stays' );
$no = fresh( 'notverified', false );
wp_set_current_user( $no );
check( str_contains( AVSN_My_Site::shortcode(), 'Smart-ID' ), true, 'an unverified member reads what WordPress needs' );
check( str_contains( AVSN_My_Site::shortcode(), 'approve' ), true, 'and that GitHub pages are approved by hand' );
wp_set_current_user( 0 );
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't' ) );

/* ================================================================ 0.5: approval and Pages */
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't', 'allow_github' => 'admins' ) );
$q = fresh( 'askmember', false );
$gh['https://octo.github.io/ask/'] = array( 301, 'https://askmember.avtest.test/' );
$records = $cf;
$mails   = array();
check( code( AVSN_Switcher::to_github( $q, 'octo', 'ask' ) ), true, 'unverified member asks' );
check( array( row( 'askmember' )->dns_status, $cf, in_array( get_site_option( 'admin_email' ), $mails, true ) ), array( 'asked', $records, true ), 'DNS untouched, admin told' );
AVSN_Switcher::tick();
check( row( 'askmember' )->dns_status, 'asked', 'the hourly check does not approve anything' );
$mails = array();
check( code( AVSN_Switcher::decline( 'askmember' ) ), true, 'declined' );
check( array( row( 'askmember' ), $mails ), array( null, array( 'askmember@example.org' ) ), 'member told, registration taken away' );
AVSN_Switcher::to_github( $q, 'octo', 'ask' );
$mails = array();
check( code( AVSN_Switcher::approve( 'askmember' ) ), true, 'approved' );
check( array( row( 'askmember' )->mode, count( $cf ), $mails ), array( 'github', count( $records ) + 1, array( 'askmember@example.org' ) ), 'connected and told' );
AVSN_Names::save( 'askmember', array( 'checked_at' => null ) );
AVSN_Switcher::tick();
check( row( 'askmember' )->mode, 'github', 'stays connected without Smart-ID: approval counts' );
AVSN_Switcher::to_profile( $q );
check( code( AVSN_Switcher::to_github( $q, 'octo', 'ask' ) ), true, 'same repository again' );
check( row( 'askmember' )->mode, 'github', 'needs no second approval' );
$gh['https://evil.github.io/ask/'] = array( 301, 'https://askmember.avtest.test/' );
AVSN_Switcher::to_github( $q, 'evil', 'ask' );
check( array( row( 'askmember' )->mode, row( 'askmember' )->dns_status, $cf ), array( 'profile', 'asked', $records ), 'another repository does' );
check( code( AVSN_Switcher::approve( 'plainmember' ) ), 'avsn_input', 'only a request can be approved' );
update_user_meta( $q, 'avid_kid', 1 );
check( code( AVSN_Switcher::to_github( $q, 'octo', 'ask' ) ), 'avsn_not_allowed', 'children\'s accounts cannot ask' );
$set( array( 'allow_github' => 'off' ) );
delete_user_meta( $q, 'avid_kid' );
check( code( AVSN_Switcher::to_github( $q, 'octo', 'ask' ) ), 'avsn_off', 'switched off: nobody can ask' );

if ( class_exists( 'AVPG_Page' ) ) { // The Pages plugin is private, so GitHub's own test run skips this.
	foreach ( array( 'jumtins', 'othertown', 'www', 'second-one', 'third-one', 'fourth-one' ) as $x ) {
		$old_page = AVPG_People::page_of( $x );
		if ( $old_page ) { wp_delete_post( $old_page, true ); }
		AVPG_People::free( $x );
		AVSN_Names::delete( $x );
	}
	$set( array( 'provider' => 'manual', 'allow_github' => 'admins' ) );
	$o1 = fresh( 'pageowner', false );
	$o2 = fresh( 'stranger', false );
	wp_set_current_user( $o1 );
	check( code( AVSN_Guide::make( $o1, 'Www', 'www', 'group', 'x' ) ), 'avpg_name', 'page: reserved address refused' );
	check( code( AVSN_Guide::make( $o1, 'Jumtins', '', 'place', '' ) ), 'avsn_input', 'page: needs a few words' );
	add_filter( 'avsn_smart_id_ready', '__return_true' );
	check( code( AVSN_Guide::make( $o1, 'Jumtins', '', 'place', 'x' ) ), 'avsn_verify', 'page: once Smart-ID works, it is needed again' );
	check( code( AVSN_Switcher::to_github( $o1, 'octo', 'x' ) ), 'avsn_verify', 'and for asking about GitHub too' );
	remove_filter( 'avsn_smart_id_ready', '__return_true' );
	$pg = AVSN_Guide::make( $o1, 'Jumtiņš', '', 'place', 'Culture' );
	check( array( is_int( $pg ), AVPG_People::name_of( (int) $pg ), get_post_status( $pg ) ), array( true, 'jumtins', 'publish' ), 'page made from its title and open at once' );
	AVSN_My_Site::render( $pg );
	check( array( row( 'jumtins' ), str_contains( AVSN_My_Site::own_list( $o1 ), 'jumtins.avtest.test' ), str_contains( AVSN_My_Site::own_list( $o1 ), 'Register its website' ) ), array( null, false, true ), 'page: looking registers nothing; its owner is offered to' );
	$mails = array();
	check( code( AVSN_Switcher::to_profile( $o1, $pg ) ), true, 'page: website registered' );
	check( array( row( 'jumtins' )->registered, $mails, count( AVSN_Names::to_approve() ) > 0 ), array( 'waiting', array( get_site_option( 'admin_email' ) ), true ), 'page: waits, and the admin is told' );
	check( str_contains( AVSN_Websites::show(), 'jumtins' ), false, 'page: not on the public list yet' );
	check( str_contains( AVSN_My_Site::own_list( $o1 ), 'waits for approval' ), true, 'page: its owner sees that it waits' );
	AVSN_Switcher::decline( 'jumtins' );
	check( row( 'jumtins' ), null, 'page: declined, nothing left' );
	AVSN_Switcher::to_profile( $o1, $pg );
	check( code( AVSN_Switcher::approve( 'jumtins' ) ), true, 'page: registration approved' );
	check( array( row( 'jumtins' )->registered, str_contains( AVSN_Websites::show(), 'jumtins.avtest.test' ), str_contains( AVSN_My_Site::site_list( $o1 ), 'jumtins.avtest.test' ) ), array( 'open', true, true ), 'page: on the public list and its owner\'s profile' );
	check( AVSN_Switcher::unregister( 'jumtins' ) && null === row( 'jumtins' ), true, 'page: the admin can remove a registration' );
	check( AVPG_Page::may_edit( $pg, $o1 ), true, 'page: its owner can edit it before Smart-ID is set up' );
	check( apply_filters( 'avpg_new_url', '' ), AVSN_Guide::url(), 'page: the Pages plugin sends people to the guide' );
	check( is_int( AVSN_Guide::make( $o1, 'Second one', '', 'ngo', 'x' ) ) && is_int( AVSN_Guide::make( $o1, 'Third one', '', 'ngo', 'x' ) ) ? code( AVSN_Guide::make( $o1, 'Fourth one', '', 'ngo', 'x' ) ) : 'not made', 'avsn_three', 'page: three pages without Smart-ID' );
	foreach ( array( 'second-one', 'third-one' ) as $x ) { wp_delete_post( AVPG_People::page_of( $x ), true ); }
	check( code( AVSN_Switcher::to_github( $o2, 'octo', 'jumtins', $pg ) ), 'avsn_not_allowed', 'page: only its owner chooses the website' );
	$gh['https://octo.github.io/jumtins/'] = array( 301, 'http://jumtins.avtest.test/' );
	$GLOBALS['avsn_live'] = array( 'jumtins.avtest.test' ); // Already works; DNS shows no CNAME because of the proxy.
	check( code( AVSN_Switcher::to_github( $o1, 'octo', 'jumtins', $pg ) ), true, 'page: owner asks' );
	check( array( row( 'jumtins' )->page_id, row( 'jumtins' )->dns_status ), array( $pg, 'asked' ), 'page: request belongs to the page' );
	$mails = array();
	check( code( AVSN_Switcher::approve( 'jumtins' ) ), true, 'page: approved' );
	check( array( get_post_status( $pg ), row( 'jumtins' )->mode, row( 'jumtins' )->dns_status ), array( 'publish', 'github', 'active' ), 'page: opened, and the working address connected without a DNS change' );
	check( str_contains( implode( ' ', array_column( AVSN_Guide::page_tools( array(), $pg ), 'label' ) ), 'jumtins.avtest.test' ), true, 'page: shows its website' );
	check( str_contains( AVSN_My_Site::site_list( $o1 ), 'jumtins.avtest.test' ), true, 'page: website on the owner\'s Sites tab' );
	wp_set_current_user( $o2 );
	check( count( AVSN_Guide::page_tools( array(), $pg ) ), 1, 'page: others see no settings link' );
	check( in_array( 'jumtins', AVSN_Guide::taken_names( array() ), true ), true, 'page: its address is taken for others' );
	AVSN_Switcher::to_profile( $o1, $pg );
	check( row( 'jumtins' )->dns_status, 'removing', 'page: while GitHub still answers, the record is not called removed' );
	$GLOBALS['avsn_live'] = array();
	AVSN_Switcher::tick();
	check( row( 'jumtins' )->dns_status, 'none', 'page: record gone' );
	wp_trash_post( $pg );
	check( code( AVSN_Switcher::to_github( $o1, 'octo', 'jumtins', $pg ) ), 'avsn_not_allowed', 'page: not after it was deleted' );
	wp_delete_post( $pg, true );
	check( row( 'jumtins' ), null, 'page: nothing left after deletion' );
	AVSN_Switcher::add_external( 'othertown', 'pageowner', 'https://github.com/octo/town' );
	wp_set_current_user( $o1 );
	$pg2 = AVSN_Guide::make( $o1, 'Othertown', '', 'place', 'Town' );
	check( AVSN_Names::for_page( (int) $pg2, $o1 )->mode, 'github', 'page: takes over the address its owner already had' );
	wp_delete_post( $pg2, true );
	wp_set_current_user( $o1 );
	$_GET['for'] = '';
	if ( function_exists( 'bp_is_active' ) && bp_is_active( 'groups' ) ) {
		$bpg             = groups_create_group( array( 'creator_id' => $o1, 'name' => 'Test runners', 'description' => 'x', 'status' => 'public' ) );
		$GLOBALS['post'] = get_post( (int) get_option( 'avsn_guide_page' ) ); // As on the guide itself.
		check( count( AVSN_Guide::own_groups( $o1 ) ), 1, 'a BuddyPress group without a page is offered one' );
		groups_update_groupmeta( $bpg, 'avsn_page', $GLOBALS['post']->ID );
		check( count( AVSN_Guide::own_groups( $o1 ) ), 0, 'and not again once it has one' );
		groups_delete_group( $bpg );
	}
	check( str_contains( AVSN_Guide::show(), 'kind=business' ), true, 'guide: kinds of pages to choose from' );
	$_GET['for'] = 'me';
	check( str_contains( AVSN_Guide::show(), 'value="github"' ), true, 'guide: choice for me' );
	unset( $_GET['for'] );
} else {
	echo "SKIP Pages plugin is not here\n";
}
wp_set_current_user( 0 );
check( str_contains( AVSN_Guide::show(), 'account' ), true, 'guide: visitors are asked to register' );
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't' ) );

/* ---- Cloudflare with only a token, and its test ---- */
$set( array( 'provider' => 'manual' ) );
$GLOBALS['avsn_zones'] = array( array( 'id' => 'aaa111', 'name' => 'other.test' ), array( 'id' => 'bbb222', 'name' => 'avtest.test' ) );
AVSN_Settings::save( array( 'provider' => 'cloudflare', 'allow_github' => 'admins', 'cf_token' => 'tok' ) );
check( AVSN_Settings::get( 'cf_zone_id' ), 'bbb222', 'zone ID found from the token' );
AVSN_Settings::save( array( 'provider' => 'cloudflare', 'allow_github' => 'admins', 'cf_zone_id' => 'ccc333' ) );
check( AVSN_Settings::get( 'cf_zone_id' ), 'ccc333', 'a zone ID typed by hand is kept' );
$GLOBALS['avsn_zones'] = array();
AVSN_Settings::save( array( 'provider' => 'cloudflare', 'allow_github' => 'admins', 'cf_zone_id' => '' ) );
check( AVSN_Settings::get( 'cf_zone_id' ), '', 'not found: stays empty' );
check( code( AVSN_DNS::test() ), 'avsn_dns', 'test: says that something is missing' );
$set( array( 'provider' => 'cloudflare', 'cf_zone_id' => 'abc', 'cf_token' => 't' ) );
$records = $cf;
$sent    = array();
check( code( AVSN_DNS::test() ), true, 'test: works' );
check( array( $cf, array_column( $sent, 0 ) ), array( $records, array( 'GET', 'POST', 'GET', 'DELETE' ) ), 'test: adds one record and deletes it again' );
$GLOBALS['avsn_read_only'] = true;
check( str_contains( (string) AVSN_DNS::test()->get_error_data(), 'Authentication error' ), true, 'test: a token that may only read is noticed' );
$GLOBALS['avsn_read_only'] = false;
$own = fresh( 'domainowner' );
wp_set_current_user( $own );
check( str_contains( AVSN_My_Site::render(), 'avsn-own' ), true, 'own domain: instructions are shown' );

/* ---- 0.7: only registered addresses exist ---- */
$looker = fresh( 'justlooking', false );
wp_set_current_user( $looker );
AVSN_My_Site::render();
AVSN_My_Site::own_list( $looker );
check( row( 'justlooking' ), null, 'opening the page registers nothing' );
check( str_contains( AVSN_My_Site::render(), 'Register this website' ), true, 'the button says what it does' );
AVSN_Switcher::to_profile( $looker );
check( row( 'justlooking' )->registered, 'waiting', 'a member registers and waits' );
$sure = fresh( 'surelyverified' );
AVSN_Switcher::to_profile( $sure );
check( row( 'surelyverified' )->registered, 'open', 'Smart-ID verified members need no approval' );
wp_set_current_user( 0 );
check( array( str_contains( AVSN_Websites::show(), 'surelyverified.' ), str_contains( AVSN_Websites::show(), 'justlooking.' ), str_contains( AVSN_Websites::show(), '@example.org' ) ), array( true, false, false ), 'visitors see approved websites and no emails' );
update_user_meta( $sure, 'avid_kid', 1 );
check( str_contains( AVSN_Websites::show(), 'surelyverified.' ), false, 'never children' );
global $wpdb;
AVSN_Names::save( 'automatic1', array( 'user_id' => $looker ) );
AVSN_Names::save( 'connected1', array( 'user_id' => $looker, 'mode' => 'github', 'dns_status' => 'active' ) );
update_site_option( 'avsn_db', '4' );
AVSN_Names::maybe_install();
check( array( row( 'automatic1' ), row( 'connected1' )->registered, row( 'justlooking' )->registered ), array( null, 'open', 'waiting' ), 'update: automatic rows go, real ones stay' );
AVSN_Names::delete( 'connected1' );

/* ---- nothing personal is kept ---- */
wpmu_delete_user( $ids[4] );
check( row( 'many4' ), null, 'deleted account: its row is gone too' );
check( get_site_option( 'avsn_last_tick' ) > time() - 60, true, 'time of the last check is stored' );
foreach ( array( 5, 6 ) as $i ) { AVSN_Switcher::to_profile( $ids[ $i ] ); }

/* ---- what the member reads ---- */
wp_set_current_user( $r );
set_site_transient( "avsn_msg_$r", array( 'ok' => false, 'code' => 'avsn_github_missing', 'text' => 'T', 'mode' => 'github', 'link' => '"><script>x</script>' ), 60 );
$html = AVSN_My_Site::shortcode();
check( str_contains( $html, 'astravita-bar.js' ), true, 'the line to paste is shown' );
check( str_contains( $html, 'Under Branch choose main' ), true, 'steps say to use the main branch' );
check( substr_count( $html, 'type="text"' ), 1, 'one field for the repository link' );
check( str_contains( $html, 'aria-invalid="true"' ), true, 'wrong fields are marked for screen readers' );
check( str_contains( $html, '<script>x' ), false, 'typed text is escaped' );
$translate = static fn( $t, $text, $domain ) => 'astravita-sites-network' === $domain ? "[$text]" : $t;
add_filter( 'gettext', $translate, 10, 3 );
check( str_contains( AVSN_My_Site::shortcode(), '[What should your address show?]' ), true, 'texts can be translated by a translation plugin' );
remove_filter( 'gettext', $translate, 10 );
wp_set_current_user( 0 );

update_site_option( 'avid_settings', $avid );
delete_site_option( 'avsn_settings' );
$failed = $GLOBALS['avsn_fails'];
echo $failed ? "\n$failed FAILED\n" : "\nALL PASSED\n";
exit( $failed ? 1 : 0 );
