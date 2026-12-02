<?php
/**
 * Plain-PHP test for the fixes the 24 Nov review asked of USPS letters:
 *   (d) check_flags() raises no flag while IV-MTR is not working, and only
 *       on letters IV-MTR has actually been asked about;
 *   (e) a scan is classified by its opcode before its mail phase (a DPS
 *       sort carrying the coarse "Phase 2" text is still a final sort);
 *       opcode 517 and the PARS forward / return opcodes are known;
 *   (f) Test IV-MTR connection fails on HTTP 404 and on an answer with no
 *       data and a message (a login that cannot see the Mailer ID);
 *   (g) the serial counter row is made with INSERT IGNORE, never with
 *       add_option() (an upsert in WordPress that can put it back to 0);
 *   (h) the IV-MTR refresh token is stored encrypted, and nothing secret
 *       is saved when this PHP has no openssl;
 *   and the privacy and barcode items: customer e-mail not in the log, the
 *   customer's name escaped in the e-mail, a privacy eraser for the letter
 *   address, no raw scan data on the public /track answer, the 203 dpi
 *   quiet zone at least 0.125 in, tests/ left out of the install zip.
 *
 *   php tests/letters-fixes-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 */

// One section runs again in a PHP that has no openssl (see (h)).
$fst_no_openssl_run = in_array( '--no-openssl', $argv, true );

require __DIR__ . '/letters-bootstrap.php';
require_once __DIR__ . '/../includes/carriers/class-fst-carrier.php';
require_once __DIR__ . '/../includes/carriers/class-fst-carrier-usps-letter.php';
require_once __DIR__ . '/../includes/letters/class-fst-ivmtr.php';
require_once __DIR__ . '/../includes/class-fst-shipment.php';

// ---------------------------------------------------------------------------
// Stubs this file needs on top of letters-bootstrap.php.
// ---------------------------------------------------------------------------
$GLOBALS['fst_transients'] = array();
$GLOBALS['fst_http']       = array(); // Requests made: [ method, url, body ].
$GLOBALS['fst_http_piece'] = null;    // What the piece lookup answers: [ code, body ].
$GLOBALS['fst_mail']       = array();

function get_transient( $k ) { return isset( $GLOBALS['fst_transients'][ $k ] ) ? $GLOBALS['fst_transients'][ $k ] : false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['fst_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['fst_transients'][ $k ] ); return true; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function __( $t, $d = 'default' ) { return $t; }
function absint( $n ) { return abs( (int) $n ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function get_bloginfo( $what = '' ) { return 'Invented Reef Shop'; }
function home_url() { return 'https://shop.example'; }
function is_email( $s ) { return (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[a-z]+$/i', (string) $s ); }
function date_i18n( $f, $t ) { return gmdate( 'Y-m-d', $t ); }
function apply_filters( $hook, $value ) { return $value; }
function add_action() { return true; }
function add_filter( $hook, $cb = null ) { $GLOBALS['fst_filters'][ $hook ][] = $cb; return true; }
function wp_mail( $to, $subject, $body ) { $GLOBALS['fst_mail'][] = compact( 'to', 'subject', 'body' ); return true; }
function wp_remote_post( $url, $args ) {
    $GLOBALS['fst_http'][] = array( 'POST', $url, json_decode( $args['body'], true ) );
    return array( 'code' => 200, 'body' => json_encode( array( 'access_token' => 'iv-token', 'expires_in' => 900, 'refresh_token' => 'refresh-SECRET-123' ) ) );
}
function wp_remote_get( $url, $args ) {
    $GLOBALS['fst_http'][] = array( 'GET', $url, null );
    return array( 'code' => $GLOBALS['fst_http_piece'][0], 'body' => json_encode( $GLOBALS['fst_http_piece'][1] ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

/** FST_Email stand-in: the letter e-mail only needs these two. */
class FST_Email {
    public static function wrap( $html, $status, $fluid = false ) { return '<html>' . $html . '</html>'; }
    public static function render_events( $shipment_id ) { return '<ul class="events"></ul>'; }
}

/** $wpdb that records SQL and answers nothing (no MySQL needed). */
class FST_Test_Recorder {
    public $prefix    = 'wp_';
    public $options   = 'wp_options';
    public $insert_id = 0;
    public $sql       = array();
    public $var       = '1';
    public function prepare( $q, ...$a ) {
        $a = ( 1 === count( $a ) && is_array( $a[0] ) ) ? $a[0] : $a;
        $i = 0;
        return preg_replace_callback( '/%%|%d|%s/', function ( $m ) use ( &$i, $a ) {
            return '%%' === $m[0] ? '%' : ( '%d' === $m[0] ? (string) (int) $a[ $i++ ] : "'" . addslashes( (string) $a[ $i++ ] ) . "'" );
        }, $q );
    }
    public function query( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', trim( $q ) ); return 1; }
    public function get_results( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', trim( $q ) ); return array(); }
    public function get_row( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', trim( $q ) ); return null; }
    public function get_var( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', trim( $q ) ); return $this->var; }
    public function get_col( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', trim( $q ) ); return array(); }
    public function update( $t, $d, $w ) { $this->sql[] = 'UPDATE ' . $t . ' ' . json_encode( $d ) . ' WHERE ' . json_encode( $w ); return 1; }
    public function insert( $t, $d ) { $this->sql[] = 'INSERT ' . $t . ' ' . json_encode( $d ); return 1; }
    public function delete( $t, $w ) { $this->sql[] = 'DELETE ' . $t . ' ' . json_encode( $w ); return 1; }
}

/** IV-MTR switched on and verified (made-up login). */
function fst_ivmtr_on( array $extra = array() ) {
    update_option( 'fst_letter_settings', array_merge( array(
        'mid'               => '900000000',
        'stid'              => '310',
        'ivmtr_method'      => 'api',
        'ivmtr_username'    => 'test-bcg-user',
        'ivmtr_password'    => FST_IVMTR::encrypt( 'not-a-real-password' ),
        'ivmtr_verified_at' => '2026-11-01 10:00:00',
    ), $extra ) );
}

if ( $fst_no_openssl_run ) {
    // -----------------------------------------------------------------------
    // (h, second half) Run by the main pass with openssl switched off.
    // -----------------------------------------------------------------------
    fst_assert( ! function_exists( 'openssl_encrypt' ), '[no openssl] this PHP really has no openssl_encrypt' );
    $enc = FST_IVMTR::encrypt( 'not-a-real-password' );
    fst_assert( is_wp_error( $enc ), '[no openssl] encrypt() refuses instead of returning the password as it is' );
    $saved = FST_IVMTR::sanitize_settings( array( 'ivmtr_method' => 'api', 'ivmtr_username' => 'test-bcg-user', 'ivmtr_password' => 'not-a-real-password' ), array() );
    fst_assert( '' === $saved['ivmtr_password'], '[no openssl] the BCG password is not saved' );
    fst_assert( false !== get_transient( 'fst_letter_settings_error' ), '[no openssl] the Letters tab is told why' );
    update_option( 'fst_letter_settings', array( 'ivmtr_method' => 'api', 'ivmtr_username' => 'test-bcg-user', 'ivmtr_password' => 'legacy-plain', 'mid' => '900000000', 'stid' => '310' ) );
    delete_option( FST_IVMTR::REFRESH_OPTION );
    FST_IVMTR::get_token( true );
    fst_assert( false === get_option( FST_IVMTR::REFRESH_OPTION ), '[no openssl] the refresh token is not stored in plain text' );
    echo empty( $fst_fail ) ? "\nALL PASSED\n" : "\n{$fst_fail} FAILED\n";
    exit( empty( $fst_fail ) ? 0 : 1 );
}

// ---------------------------------------------------------------------------
echo "(d) check_flags() needs a working IV-MTR and a letter it has asked about\n";
// ---------------------------------------------------------------------------
$GLOBALS['wpdb'] = new FST_Test_Recorder();
update_option( 'fst_letter_settings', array( 'mid' => '900000000', 'stid' => '310' ) );
FST_Letters::check_flags();
fst_assert( array() === $GLOBALS['wpdb']->sql, 'IV-MTR off: no letter is even looked at for flags' );

fst_ivmtr_on( array( 'ivmtr_verified_at' => '' ) );
FST_Letters::check_flags();
fst_assert( array() === $GLOBALS['wpdb']->sql, 'IV-MTR set up but never verified: no flags' );

fst_ivmtr_on();
FST_Letters::check_flags();
$flag_sql = $GLOBALS['wpdb']->sql;
fst_assert( 2 === count( $flag_sql ), 'IV-MTR verified: both flag queries run' );
fst_assert( 2 === count( array_filter( $flag_sql, function ( $q ) { return false !== strpos( $q, 'last_checked IS NOT NULL' ); } ) ), 'both flag queries only take letters IV-MTR was asked about (last_checked set)' );

// ---------------------------------------------------------------------------
echo "\n(e) opcode before mail phase; 517 and PARS opcodes\n";
// ---------------------------------------------------------------------------
update_option( 'fst_letter_settings', array( 'mid' => '900000000', 'stid' => '310', 'opcode_map' => '' ) );
fst_assert( 'final' === FST_Carrier_USPS_Letter::classify( '898', 'Phase 2 - Destination Processing' ), 'opcode 898 (DPS) with the coarse "Phase 2" text is a final sort' );
fst_assert( 'destination' === FST_Carrier_USPS_Letter::classify( '895', 'Phase 1 - Origin Processing' ), 'the opcode table wins over the mail phase' );
fst_assert( 'final' === FST_Carrier_USPS_Letter::classify( '123', 'Phase 3c - Destination Sequenced Carrier Sortation' ), 'an opcode not in the table still falls back to its mail phase' );
fst_assert( 'final' === FST_Carrier_USPS_Letter::classify( '517' ), 'opcode 517 (logical delivery) is known: final' );
fst_assert( 'origin' === FST_Carrier_USPS_Letter::classify( '066' ) && 'origin' === FST_Carrier_USPS_Letter::classify( '067' ), '066/067 stay origin cancellations' );
foreach ( array( '037', '052', '058', '059', '086', '090', '099' ) as $pars ) {
    fst_assert( 'redirect' === FST_Carrier_USPS_Letter::classify( $pars ), "PARS opcode {$pars} (forward / return) is known: redirect" );
}
update_option( 'fst_letter_settings', array( 'mid' => '900000000', 'stid' => '310', 'opcode_map' => '898=destination' ) );
fst_assert( 'destination' === FST_Carrier_USPS_Letter::classify( '898', 'Phase 3c - x' ), 'an override still beats both' );
update_option( 'fst_letter_settings', array( 'mid' => '900000000', 'stid' => '310', 'opcode_map' => '' ) );

// USPS's own toolkit sample: a DPS scan (898) whose mail_phase reads "Phase 2".
$toolkit = FST_IVMTR::normalize_scans( array( 'scans' => array(
    array( 'scan_date_time' => '2026-11-18T09:00:00', 'scan_event_code' => '891', 'mail_phase' => 'Phase 1a - Origin Processing', 'scan_facility_city' => 'ANYTOWN', 'scan_facility_state' => 'MN' ),
    array( 'scan_date_time' => '2026-11-19T09:00:00', 'scan_event_code' => '898', 'mail_phase' => 'Phase 2 - Destination Processing', 'scan_facility_city' => 'ANYTOWN', 'scan_facility_state' => 'MN' ),
) ) );
$r = FST_Carrier_USPS_Letter::interpret( $toolkit, strtotime( '2026-11-21 09:00:00' ), 24 );
fst_assert( 'likely_delivered' === $r['status'], 'toolkit-shaped DPS scan + 48 h silence → likely delivered' );

$logical = FST_IVMTR::normalize_scans( array( 'scans' => array(
    array( 'scan_date_time' => '2026-11-20T08:00:00', 'scan_event_code' => '894', 'mail_phase' => '' ),
    array( 'scan_date_time' => '2026-11-20T10:00:00', 'scan_event_code' => '517', 'mail_phase' => 'Phase 4c - Delivery' ),
) ) );
$r = FST_Carrier_USPS_Letter::interpret( $logical, strtotime( '2026-11-20 11:00:00' ), 24 );
fst_assert( 'likely_delivered' === $r['status'], 'a 517 logical delivery event → likely delivered at once' );
fst_assert( '' === $r['delivered_date'] && 'delivered' !== $r['status'], '517 still never says "delivered"' );

$forwarded = FST_IVMTR::normalize_scans( array( 'scans' => array(
    array( 'scan_date_time' => '2026-11-18T08:00:00', 'scan_event_code' => '891', 'mail_phase' => '' ),
    array( 'scan_date_time' => '2026-11-19T08:00:00', 'scan_event_code' => '052', 'mail_phase' => 'Phase 2 - Destination Processing' ),
) ) );
$r = FST_Carrier_USPS_Letter::interpret( $forwarded, strtotime( '2026-11-21 08:00:00' ), 24 );
fst_assert( 'exception' === $r['status'], 'a PARS scan (forwarded / returned) → exception for the shop to look at' );
fst_assert( false !== stripos( $r['status_detail'], 'forward' ), 'its detail says it is being forwarded or returned' );

// ---------------------------------------------------------------------------
echo "\n(f) Test IV-MTR connection: 404 and no-data-with-a-message fail\n";
// ---------------------------------------------------------------------------
$GLOBALS['wpdb'] = null;
fst_ivmtr_on( array( 'ivmtr_verified_at' => '' ) );
$probe = function ( $code, $body ) {
    $GLOBALS['fst_http_piece'] = array( $code, $body );
    fst_ivmtr_on( array( 'ivmtr_verified_at' => '' ) );
    return FST_IVMTR::test_connection();
};
$r = $probe( 404, array( 'message' => 'Not Found' ) );
fst_assert( is_wp_error( $r ), 'HTTP 404 on the piece lookup fails the test' );
fst_assert( '' === FST_Letters::setting( 'ivmtr_verified_at' ), '… and polling stays off' );
$r = $probe( 200, array( 'data' => null, 'message' => 'User is not authorized to view data' ) );
fst_assert( is_wp_error( $r ), 'HTTP 200 with no data and "not authorized" fails the test' );
fst_assert( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'not authorized' ), "… and shows USPS's message" );
$r = $probe( 200, array( 'data' => null, 'message' => 'Something else went wrong' ) );
fst_assert( is_wp_error( $r ), 'HTTP 200 with no data and any other message fails the test' );
$r = $probe( 200, 'plain text, not the piece answer' );
fst_assert( is_wp_error( $r ), 'an answer without data / message keys fails the test' );
$r = $probe( 200, array( 'data' => null, 'message' => null ) );
fst_assert( is_string( $r ), 'HTTP 200, no data, no message (no such piece yet) passes' );
fst_assert( '' !== (string) FST_Letters::setting( 'ivmtr_verified_at' ), '… and turns polling on' );

// The same answers on a normal poll.
fst_ivmtr_on();
$GLOBALS['fst_http_piece'] = array( 404, array( 'message' => 'Not Found' ) );
fst_assert( is_wp_error( FST_IVMTR::get_piece( '0031090000000000000155555012345' ) ), 'a poll answered 404 is an error, not "no scans yet"' );
$GLOBALS['fst_http_piece'] = array( 200, array( 'data' => null, 'message' => 'User is not authorized to view data' ) );
$p = FST_IVMTR::get_piece( '0031090000000000000155555012345' );
fst_assert( is_wp_error( $p ) && 'fst_ivmtr_forbidden' === $p->get_error_code(), 'a poll answered "not authorized" is a forbidden error' );
$GLOBALS['fst_http_piece'] = array( 200, array( 'data' => null, 'message' => null ) );
$p = FST_IVMTR::get_piece( '0031090000000000000155555012345' );
fst_assert( is_array( $p ) && false === $p['found'], 'a poll with no data and no message: no scans yet' );

// ---------------------------------------------------------------------------
echo "\n(g) serial counter: INSERT IGNORE, never add_option()\n";
// ---------------------------------------------------------------------------
$GLOBALS['wpdb'] = new FST_Test_Recorder();
$GLOBALS['wpdb']->var = '7';
unset( $GLOBALS['fst_test_options']['fst_letter_serial'] );
$serial = FST_Letters::next_serial( 6 );
$seed   = array_values( array_filter( $GLOBALS['wpdb']->sql, function ( $q ) { return false !== stripos( $q, 'fst_letter_serial' ) && 0 === stripos( $q, 'INSERT' ); } ) );
fst_assert( 7 === $serial, 'next_serial() returns the counter value' );
fst_assert( 1 === count( $seed ) && 0 === stripos( $seed[0], 'INSERT IGNORE INTO wp_options' ), 'the counter row is made with INSERT IGNORE' );
fst_assert( ! array_key_exists( 'fst_letter_serial', $GLOBALS['fst_test_options'] ), 'add_option() is not used for the counter' );
fst_assert( 1 === count( $seed ) && false !== strpos( $seed[0], "'no'" ), 'the counter row is never autoloaded' );
$GLOBALS['wpdb']->sql = array();
if ( is_callable( array( 'FST_Letters', 'seed_serial_counter' ) ) ) {
    FST_Letters::seed_serial_counter();
}
fst_assert( 1 === count( $GLOBALS['wpdb']->sql ) && 0 === stripos( $GLOBALS['wpdb']->sql[0], 'INSERT IGNORE INTO wp_options' ), 'seed_serial_counter() is one INSERT IGNORE (safe to run twice)' );
$activator = file_get_contents( __DIR__ . '/../includes/class-fst-activator.php' );
$fn_body   = function ( $src, $name ) {
    return preg_match( '/function\s+' . $name . '\s*\(.*?\n    \}\n/s', $src, $m ) ? $m[0] : '';
};
fst_assert( false !== strpos( $fn_body( $activator, 'activate' ), 'self::seed_letter_serial()' ), 'activation seeds the counter' );
fst_assert( (bool) preg_match( "/version_compare\( \\\$current_version, '1\\.5\\.0', '<' \) \) \{\s*self::seed_letter_serial\(\);/", $fn_body( $activator, 'maybe_update' ) ), 'the DB 1.4.0 → 1.5.0 upgrade (no activation hook) seeds it too' );
fst_assert( false !== strpos( $fn_body( $activator, 'seed_letter_serial' ), 'FST_Letters::seed_serial_counter()' ) && false === strpos( $activator, "add_option( 'fst_letter_serial'" ), '… both through seed_serial_counter(), never add_option()' );

// ---------------------------------------------------------------------------
echo "\n(h) IV-MTR secrets\n";
// ---------------------------------------------------------------------------
$GLOBALS['wpdb'] = null;
$GLOBALS['fst_transients'] = array();
delete_option( FST_IVMTR::REFRESH_OPTION );
fst_ivmtr_on();
$token = FST_IVMTR::get_token( true );
$stored = (string) get_option( FST_IVMTR::REFRESH_OPTION );
fst_assert( 'iv-token' === $token, 'login answers a token' );
fst_assert( 0 === strpos( $stored, 'enc1:' ) && false === strpos( $stored, 'refresh-SECRET-123' ), 'the refresh token is stored encrypted' );
$GLOBALS['fst_transients'] = array();
$GLOBALS['fst_http']       = array();
FST_IVMTR::get_token();
$last = end( $GLOBALS['fst_http'] );
fst_assert( $last && false !== strpos( $last[1], '/oauth/token' ) && 'refresh-SECRET-123' === $last[2]['refresh_token'], 'the refresh token is decrypted before it is sent back to USPS' );

$cmd = escapeshellarg( PHP_BINARY ) . ' -d disable_functions=openssl_encrypt,openssl_decrypt ' . escapeshellarg( __FILE__ ) . ' --no-openssl 2>&1';
exec( $cmd, $out, $rc );
echo '  ' . implode( "\n  ", $out ) . "\n";
fst_assert( 0 === $rc, 'without openssl: nothing secret is saved (run above)' );

// ---------------------------------------------------------------------------
echo "\nPrivacy\n";
// ---------------------------------------------------------------------------
class FST_Test_Letter_Order {
    public $meta = array();
    public function get_billing_email() { return 'robin.example@example.com'; }
    public function get_billing_first_name() { return '<b>Robin</b> & Co'; }
    public function get_order_number() { return '9001'; }
    public function get_id() { return 9001; }
    public function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
}
$shipment = (object) array( 'id' => 5, 'order_id' => 9001, 'tracking_number' => '0031090000000000000155555012345', 'status' => 'in_transit', 'status_detail' => 'Mailed', 'ship_date' => '2026-11-20 10:00:00' );
$letter   = (object) array( 'id' => 3, 'contents' => 'sticker' );
$GLOBALS['fst_test_log'] = array();
FST_Letters::send_customer_email( $shipment, new FST_Test_Letter_Order(), 'in_transit', $letter );
$mail = end( $GLOBALS['fst_mail'] );
fst_assert( 1 === count( $GLOBALS['fst_mail'] ) && 'robin.example@example.com' === $mail['to'], 'the letter e-mail goes to the customer' );
fst_assert( 0 === count( preg_grep( '/@/', $GLOBALS['fst_test_log'] ) ), 'the log names the order, not the e-mail address' );
fst_assert( 1 === count( preg_grep( '/order 9001/', $GLOBALS['fst_test_log'] ) ), '… and says which order' );
fst_assert( false === strpos( $mail['body'], '<b>Robin</b>' ) && false !== strpos( $mail['body'], '&lt;b&gt;Robin&lt;/b&gt; &amp; Co' ), "the customer's name is escaped in the e-mail body" );
// The default e-mails have no progress bar; an owner's own text may still use one.
$GLOBALS['fst_test_options']['fst_letter_email_templates'] = array( 'likely_delivered' => array( 'subject' => 'Your {letter_contents}', 'body' => 'Hi {customer_name}, {tracking_progress}' ) );
FST_Letters::send_customer_email( $shipment, new FST_Test_Letter_Order(), 'likely_delivered', $letter );
$mail = end( $GLOBALS['fst_mail'] );
fst_assert( false !== strpos( $mail['body'], '<table role="presentation"' ), 'the progress bar is still real HTML' );
fst_assert( false !== strpos( $mail['body'], '&lt;b&gt;Robin&lt;/b&gt; &amp; Co' ), '… and the name beside it is still escaped' );
unset( $GLOBALS['fst_test_options']['fst_letter_email_templates'] );

$erasers = isset( $GLOBALS['fst_filters']['wp_privacy_personal_data_erasers'] ) ? $GLOBALS['fst_filters']['wp_privacy_personal_data_erasers'] : array();
new FST_Letters();
$erasers = isset( $GLOBALS['fst_filters']['wp_privacy_personal_data_erasers'] ) ? $GLOBALS['fst_filters']['wp_privacy_personal_data_erasers'] : array();
fst_assert( 1 === count( $erasers ), 'a personal-data eraser is registered' );
$list = is_callable( $erasers ? $erasers[0] : null ) ? call_user_func( $erasers[0], array() ) : array();
fst_assert( isset( $list['fishotel-shiptracker-letters']['callback'] ) && is_callable( $list['fishotel-shiptracker-letters']['callback'] ), '… named, with a callback' );
$GLOBALS['wpdb'] = new FST_Test_Recorder();
$erased = is_callable( array( 'FST_Letters', 'erase_recipients' ) ) ? FST_Letters::erase_recipients( array( 9001, 9002 ) ) : null;
$upd    = implode( "\n", $GLOBALS['wpdb']->sql );
fst_assert( 1 === count( $GLOBALS['wpdb']->sql ) && false !== strpos( $upd, 'UPDATE wp_fst_letters' ) && false !== strpos( $upd, 'recipient' ) && false !== strpos( $upd, 'order_id IN (9001,9002)' ), 'the eraser blanks the letter address of those orders in one UPDATE' );

$events = ! is_callable( array( 'FST_Shipment', 'public_events' ) ) ? array( array( 'raw_data' => 'x' ) ) : FST_Shipment::public_events( array( (object) array( 'id' => 1, 'shipment_id' => 5, 'status' => 'in_transit', 'description' => 'Processed', 'location' => 'ANYTOWN, MN', 'event_time' => '2026-11-20 10:00:00', 'raw_data' => '{"scan":"raw"}', 'created_at' => '2026-11-20 10:05:00' ) ) );
fst_assert( 1 === count( $events ) && ! array_key_exists( 'raw_data', (array) $events[0] ) && 'Processed' === $events[0]['description'], 'public /track events carry no raw_data' );
$rest = file_get_contents( __DIR__ . '/../includes/class-fst-rest-api.php' );
fst_assert( false !== strpos( $rest, "FST_Shipment::public_events( FST_Shipment::get_events( \$s->id ) )" ), '/track uses public_events()' );

// ---------------------------------------------------------------------------
echo "\nBarcode and install zip\n";
// ---------------------------------------------------------------------------
foreach ( array( 203, 300, 600 ) as $dpi ) {
    $svg = FST_IMb::render_svg( FST_IMb::encode( '00310900000000000001', '55555012345' ), array( 'dpi' => $dpi ) );
    preg_match( '/<rect x="(\d+)" y="(\d+)" width="(\d+)" height="(\d+)"\/>/', $svg, $first );
    fst_assert( isset( $first[1] ) && (int) $first[1] / $dpi >= 0.125, sprintf( 'quiet zone at %d dpi is at least 0.125 in (%.4f in)', $dpi, isset( $first[1] ) ? (int) $first[1] / $dpi : 0 ) );
}
$attributes = is_readable( __DIR__ . '/../.gitattributes' ) ? file( __DIR__ . '/../.gitattributes', FILE_IGNORE_NEW_LINES ) : array();
fst_assert( in_array( '/tests export-ignore', array_map( 'trim', $attributes ), true ), '.gitattributes leaves tests/ out of GitHub zips' );
$serial_test = file_get_contents( __DIR__ . '/letters-serial-mysql.php' );
fst_assert( false !== strpos( $serial_test, 'fst_scratch_db_or_exit(' ) && strpos( $serial_test, 'fst_scratch_db_or_exit(' ) < strpos( $serial_test, 'DROP TABLE' ), 'letters-serial-mysql.php checks the database is a scratch one before it drops anything' );
$e2e = file_get_contents( __DIR__ . '/letters-e2e-wp.php' );
fst_assert( false !== strpos( $e2e, "FST_E2E_THROWAWAY" ), 'letters-e2e-wp.php refuses to run unless the site is marked throwaway' );

echo empty( $fst_fail ) ? "\nALL PASSED\n" : "\n{$fst_fail} FAILED\n";
exit( empty( $fst_fail ) ? 0 : 1 );
