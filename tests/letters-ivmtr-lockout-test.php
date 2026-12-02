<?php
/**
 * Plain-PHP test: a USPS scan login (IV-MTR, the BCG account that also
 * holds the Mailer ID) that stops working after "Test IV-MTR connection"
 * passed — a changed or expired password — must not be tried again and
 * again.
 *
 * Before the 30 Nov 2026 review, one cron run with 10 open letters sent
 * 10 password logins (one per letter), every hour, and the plugin still
 * said IV-MTR was ready, so the "no scans" / "resend" flags came back.
 * Now:
 *   - the cron run stops at the first login / access error: at most one
 *     password login per run;
 *   - a refused login or refused access turns letter scans off (the
 *     verified mark is cleared), so later runs send nothing, and the
 *     no-scan flags are off again;
 *   - the owner is told once, on the admin screens, what to do;
 *   - a passing "Test IV-MTR connection" turns it back on and clears that.
 * Also: typing the BCG login switches Access method to "IV-MTR API" (one
 * round instead of two), and the test refuses to run with no Mailer ID.
 *
 *   php tests/letters-ivmtr-lockout-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 */

require __DIR__ . '/letters-bootstrap.php';
require_once __DIR__ . '/../includes/carriers/class-fst-carrier.php';
require_once __DIR__ . '/../includes/carriers/class-fst-carrier-usps-letter.php';
require_once __DIR__ . '/../includes/letters/class-fst-ivmtr.php';
require_once __DIR__ . '/../includes/class-fst-shipment.php';

$GLOBALS['fst_transients'] = array();
$GLOBALS['fst_http']       = array();
$GLOBALS['fst_login_ok']   = false;

function get_transient( $k ) { return isset( $GLOBALS['fst_transients'][ $k ] ) ? $GLOBALS['fst_transients'][ $k ] : false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['fst_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['fst_transients'][ $k ] ); return true; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function apply_filters( $hook, $value ) { return $value; }
function add_action() { return true; }
function add_filter() { return true; }
function wp_remote_post( $url, $args ) {
    $body = json_decode( $args['body'], true );
    $GLOBALS['fst_http'][] = isset( $body['password'] ) ? 'password' : 'refresh';
    if ( $GLOBALS['fst_login_ok'] ) {
        return array( 'code' => 200, 'body' => json_encode( array( 'access_token' => 'iv-token', 'expires_in' => 900 ) ) );
    }
    return array( 'code' => 401, 'body' => json_encode( array( 'error' => 'invalid_grant' ) ) );
}
function wp_remote_get( $url, $args ) {
    $GLOBALS['fst_http'][] = 'GET';
    if ( ! empty( $GLOBALS['fst_piece_429'] ) ) {
        return array( 'code' => 429, 'body' => '{}' );
    }
    return array( 'code' => 200, 'body' => json_encode( array( 'data' => null, 'message' => null ) ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

/** $wpdb: the due-letters query answers 10 open letters; everything else nothing. */
class FST_Lockout_DB {
    public $prefix  = 'wp_';
    public $options = 'wp_options';
    public function prepare( $q, ...$a ) { return $q; }
    public function get_results( $q ) {
        $rows = array();
        for ( $i = 1; $i <= 10; $i++ ) {
            $rows[] = (object) array( 'id' => $i, 'order_id' => 500 + $i, 'carrier' => 'usps_letter', 'status' => 'in_transit', 'check_count' => 0, 'tracking_number' => '00310900000000' . str_pad( (string) $i, 6, '0', STR_PAD_LEFT ) . '55555012399' );
        }
        return $rows;
    }
    public function get_row( $q ) { return null; }
    public function get_var( $q ) { return null; }
    public function query( $q ) { return 1; }
    public function update() { return 1; }
}

/** The tracker's poll as FST_Tracker::poll_shipment() runs it for a letter: the carrier's error comes back. */
class FST_Lockout_Tracker {
    public function poll_shipment( $shipment ) {
        $carrier = new FST_Carrier_USPS_Letter();
        if ( ! $carrier->has_credentials() ) {
            return new WP_Error( 'fst_no_credentials', 'Carrier credentials not configured.' );
        }
        $r = $carrier->track( $shipment->tracking_number );
        return is_wp_error( $r ) ? $r : true;
    }
}
function FST() {
    static $fst = null;
    if ( null === $fst ) {
        $fst          = new stdClass();
        $fst->tracker = new FST_Lockout_Tracker();
    }
    return $fst;
}

function fst_lockout_settings( array $extra = array() ) {
    update_option( 'fst_letter_settings', array_merge( array(
        'mid'               => '900000000',
        'stid'              => '310',
        'ivmtr_method'      => 'api',
        'ivmtr_username'    => 'invented-bcg-user',
        'ivmtr_password'    => FST_IVMTR::encrypt( 'invented-old-password' ),
        'ivmtr_verified_at' => '2026-11-01 10:00:00',
    ), $extra ) );
}

// The real $wpdb shim needs MySQL; this test needs none.
$GLOBALS['wpdb'] = new FST_Lockout_DB();

echo "A login that stopped working, 10 open letters, one cron run\n";
fst_lockout_settings();
update_option( FST_IVMTR::REFRESH_OPTION, FST_IVMTR::encrypt( 'invented-refresh-token' ) );
fst_assert( FST_IVMTR::is_ready(), 'before: IV-MTR is verified and ready' );

FST_Letters::poll_due_letters();
$passwords = count( array_keys( $GLOBALS['fst_http'], 'password', true ) );
fst_assert( $passwords <= 1, "at most one password login in the run (sent: {$passwords})" );
fst_assert( ! FST_IVMTR::is_ready(), 'scans are switched off (not verified any more): no more logins, no false flags' );
$broken = get_option( 'fst_ivmtr_broken', '' );
fst_assert( is_array( $broken ) && ! empty( $broken['message'] ), 'the reason is kept for the admin notice' );

$GLOBALS['fst_http'] = array();
FST_Letters::poll_due_letters();
fst_assert( array() === $GLOBALS['fst_http'], 'the next cron run sends nothing to USPS' );

echo "\nThe owner fixes the password and tests again\n";
$GLOBALS['fst_login_ok'] = true;
$ok = FST_IVMTR::test_connection();
fst_assert( ! is_wp_error( $ok ), 'Test IV-MTR connection passes' );
fst_assert( FST_IVMTR::is_ready(), 'scans are on again' );
fst_assert( '' === get_option( 'fst_ivmtr_broken', '' ), 'the "stopped working" notice is cleared' );

echo "\nOther errors stop the run too, without switching scans off\n";
$GLOBALS['fst_http'] = array();
fst_lockout_settings();
$GLOBALS['fst_transients'] = array( FST_IVMTR::TOKEN_TRANSIENT => 'iv-token' );
// Every piece lookup answers 429 (too many requests).
$GLOBALS['fst_piece_429'] = true;
FST_Letters::poll_due_letters();
fst_assert( 1 === count( array_keys( $GLOBALS['fst_http'], 'GET', true ) ), 'a "too many requests" answer stops the run after one lookup' );
fst_assert( FST_IVMTR::is_ready(), '... and leaves scans on (it is not a login problem)' );
$GLOBALS['fst_piece_429'] = false;

echo "\nSetting it up takes one round\n";
$out = FST_IVMTR::sanitize_settings( array( 'ivmtr_method' => 'none', 'ivmtr_username' => 'invented-bcg-user', 'ivmtr_password' => 'invented-new-password' ), array( 'ivmtr_method' => 'none', 'ivmtr_username' => '', 'ivmtr_password' => '' ) );
fst_assert( 'api' === $out['ivmtr_method'], 'typing the BCG username and password turns Access method to "IV-MTR API"' );
$out = FST_IVMTR::sanitize_settings( array( 'ivmtr_method' => 'none', 'ivmtr_username' => 'invented-bcg-user', 'ivmtr_password' => '' ), array( 'ivmtr_method' => 'api', 'ivmtr_username' => 'invented-bcg-user', 'ivmtr_password' => 'enc1:x' ) );
fst_assert( 'none' === $out['ivmtr_method'], 'choosing Off with the login already saved keeps it Off' );

update_option( 'fst_letter_settings', array( 'mid' => '', 'stid' => '', 'ivmtr_method' => 'api', 'ivmtr_username' => 'invented-bcg-user', 'ivmtr_password' => FST_IVMTR::encrypt( 'x' ) ) );
$GLOBALS['fst_http'] = array();
$r = FST_IVMTR::test_connection();
fst_assert( is_wp_error( $r ) && array() === $GLOBALS['fst_http'], 'with no Mailer ID the test refuses before calling USPS (it would prove nothing)' );

echo empty( $fst_fail ) ? "\nALL PASSED\n" : "\n{$fst_fail} FAILED\n";
exit( empty( $fst_fail ) ? 0 : 1 );
