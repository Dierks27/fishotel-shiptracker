<?php
/**
 * Plain-PHP test for the 30 Nov 2026 reviews of USPS letters (ShipTracker
 * 1.10.0). Each section is a finding the reviews proved on a test site:
 *
 *   1. A letter USPS never scans at the customer's post office (scans off,
 *      or a hand-sorted letter) still counts as delivered: 10 days after
 *      it was mailed (it was 7 days until the owner's answer of 1 Dec; the
 *      setting is tested in letters-mixed-test.php). Before, a fish +
 *      sticker order stayed Shipped for ever.
 *   2. The hours after the final local scan are the Letters setting
 *      ("likely delivered" after N hours, 24 by default) — one number, not
 *      two that can disagree.
 *   3. Void & regenerate notes only the barcode it really voided, and the
 *      replacement's first print does not add a second "printed" note.
 *   4. A letter's barcode pasted into "Add tracking" is refused (it used to
 *      become a UPS or a USPS package row — and a paid EasyPost tracker).
 *   5. A letter's status reads "At Local Post Office", its carrier "USPS
 *      letter".
 *   6. The package guards the regressions review broke without a test
 *      failing: a letter scan runs no package Status Action, letters stay
 *      out of the package poll queue, the late list, the box cost report
 *      and a fulfillment order's view of its sources.
 *   7. Wording the customer and the owner read: the "mailed" e-mail
 *      promises one more update at most (letters-emails-test.php has the
 *      rest); several stickers are "stickers"; a
 *      missing setting list names everything missing at once; a non-US
 *      address is refused.
 *
 *   php tests/letters-review-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

require_once ABSPATH . 'includes/carriers/class-fst-carrier-usps-letter.php';
require_once ABSPATH . 'includes/letters/class-fst-letters.php';
require_once ABSPATH . 'includes/letters/class-fst-letter-address.php';
require_once ABSPATH . 'includes/class-fst-easypost.php';
require_once ABSPATH . 'includes/class-fst-tracker.php';

if ( ! function_exists( 'do_action' ) ) {
    function do_action() {}
}
if ( ! function_exists( 'wp_mail' ) ) {
    function wp_mail( $to, $subject, $body ) {
        $GLOBALS['fst_review_mail'][] = array( $to, $subject );
        return true;
    }
}

$wpdb = new FST_Test_WPDB();

/** Call a static (or instance) method that may not exist yet: the test then fails, it does not stop. */
function fst_rv_call( $class, $method, array $args = array(), $missing = '(missing)' ) {
    if ( ! method_exists( $class, $method ) ) {
        echo "  -- {$class}::{$method}() does not exist\n";
        return $missing;
    }
    $ref = new ReflectionMethod( $class, $method );
    $ref->setAccessible( true );
    return $ref->isStatic() ? $ref->invokeArgs( null, $args ) : $ref->invokeArgs( new $class(), $args );
}

function fst_rv_ship( $order_id, $tracking, $carrier, $line_item_ids, $status ) {
    return FST_Shipment::create( array(
        'order_id'        => $order_id,
        'tracking_number' => $tracking,
        'carrier'         => $carrier,
        'status'          => $status,
        'line_item_ids'   => null === $line_item_ids ? null : wp_json_encode( $line_item_ids ),
    ) );
}

function fst_rv_letter( $shipment_id, $order_id, array $extra = array() ) {
    global $wpdb;
    $wpdb->insert( 'wp_fst_letters', array_merge( array(
        'shipment_id'          => $shipment_id,
        'order_id'             => $order_id,
        'imb'                  => 'IMB-' . $shipment_id,
        'tracking_code'        => '',
        'contents'             => 'sticker',
        'state'                => 'active',
        'flag'                 => '',
        'print_count'          => 0,
        'replaces'             => 0,
        'label_printed_at'     => null,
        'mailed_at'            => null,
        'final_scan_at'        => null,
        'delivered_counted_at' => null,
    ), $extra ) );
    return FST_Letters::get( $wpdb->insert_id );
}

function fst_rv_order( $id, array $items, $status = 'processing', array $meta = array() ) {
    global $fst_test_orders;
    $order = new WC_Order( $id, array_keys( $items ), array_merge( array( FST_Letters::STICKER_META => '1' ), $meta ), $status );
    foreach ( $items as $item_id => $kind ) {
        if ( 'sticker' === $kind ) {
            $order->item_meta[ $item_id ] = array( '_fh_sticker' => 'free' );
        }
    }
    $fst_test_orders[ $id ] = $order;
    return $order;
}

function fst_rv_notes( $order ) {
    return implode( "\n", array_merge( $order->notes, $order->status_notes ) );
}

$fst_test_options['fst_auto_complete_orders'] = '1';
$fst_test_options['fst_letter_settings']      = array( 'email_in_transit' => 'no', 'email_out_for_delivery' => 'no', 'email_likely_delivered' => 'no' );

// ---------------------------------------------------------------------------
echo "1. A letter with no scan at the customer's post office counts as delivered 10 days after mailing\n";
// ---------------------------------------------------------------------------
fst_assert_same( 10, defined( 'FST_Letters::NO_SCAN_DELIVERED_DAYS' ) ? FST_Letters::NO_SCAN_DELIVERED_DAYS : null, 'the fallback is 10 days' );
fst_assert_same( '2026-12-08 10:00:00', fst_rv_call( 'FST_Letters', 'delivered_at', array( 'in_transit', '', '2026-11-28 10:00:00', 'active' ) ), 'mailed, no scans: counts as delivered 10 days after mailing' );
fst_assert_same( '2026-12-07 08:00:00', fst_rv_call( 'FST_Letters', 'delivered_at', array( 'out_for_delivery', '2026-12-06 08:00:00', '2026-11-28 10:00:00', 'active' ) ), 'a final local scan, when there is one, decides (24 hours after it)' );
fst_assert_same( '', fst_rv_call( 'FST_Letters', 'delivered_at', array( 'exception', '', '2026-11-28 10:00:00', 'active' ) ), 'forwarded / returned, an Exception, never counts' );
fst_assert_same( '', fst_rv_call( 'FST_Letters', 'delivered_at', array( 'in_transit', '', '2026-11-28 10:00:00', 'resent' ) ), 'a letter that was resent because it got lost never counts' );
fst_assert_same( '', fst_rv_call( 'FST_Letters', 'delivered_at', array( 'label_created', '', '', 'active' ) ), 'not mailed yet: never' );
fst_assert_same( false, fst_rv_call( 'FST_Letters', 'counts_as_delivered', array( 'in_transit', '', '2026-12-08 09:59:59', '2026-11-28 10:00:00' ) ), 'one second short of 10 days: not yet' );
fst_assert_same( true, fst_rv_call( 'FST_Letters', 'counts_as_delivered', array( 'in_transit', '', '2026-12-08 10:00:00', '2026-11-28 10:00:00' ) ), '10 days on: counts' );

$fst_test_now = '2026-12-09 09:00:00';
$o  = fst_rv_order( 300, array( 301 => 'fish', 302 => 'sticker' ), 'shipped' );
fst_rv_ship( 300, '1ZTESTBOX0000000300', 'ups', array( 301 ), 'delivered' );
$ls = fst_rv_ship( 300, 'IMB300', 'usps_letter', array( 302 ), 'in_transit' );
$l  = fst_rv_letter( $ls, 300, array( 'mailed_at' => '2026-11-28 10:00:00', 'label_printed_at' => '2026-11-28 09:00:00' ) );
$delivered = new ReflectionMethod( 'FST_Tracker', 'is_order_fully_delivered' );
$delivered->setAccessible( true );
fst_assert_same( true, $delivered->invoke( new FST_Tracker(), $o ), 'fish box delivered + letter mailed 11 days ago with no scans: every line delivered' );
fst_assert_same( 'completed', fst_rv_call( 'FST_Letters', 'count_delivered', array( FST_Letters::get( $l->id ) ) ), 'cron completes the fish + sticker order' );
fst_assert_same( 'completed', $o->get_status(), '... Completed' );
fst_assert_same( 1, preg_match( '/10 days after it was mailed/', fst_rv_notes( $o ) ), '... with a note that says why (10 days after it was mailed)' );
$row = $wpdb->row( 'wp_fst_letters', $l->id );
fst_assert_same( '2026-12-08 10:00:00', $row['delivered_counted_at'], 'the moment it counted is kept (mailed + 10 days)' );

$o  = fst_rv_order( 310, array( 311 => 'sticker' ), 'shipped' );
$ls = fst_rv_ship( 310, 'IMB310', 'usps_letter', array( 311 ), 'in_transit' );
$l  = fst_rv_letter( $ls, 310, array( 'mailed_at' => '2026-12-02 10:00:00' ) );
fst_assert_same( 'not_yet', fst_rv_call( 'FST_Letters', 'count_delivered', array( $l ) ), 'sticker-only, mailed 7 days ago: not yet' );
fst_assert_same( 'shipped', $o->get_status(), '... still Shipped' );

fst_assert_same(
    'No scan at the customer\'s post office yet — completes 12-12-26 10:00 AM (10 days after it was mailed)',
    fst_rv_call( 'FST_Letters', 'completion_line', array( '', '2026-12-06 09:00:00', true, '2026-12-02 10:00:00' ) ),
    'the letter box says when a letter with no scans completes'
);
fst_assert_same(
    'Final local scan 11-30-26 2:14 PM (post office time) — completes 12-01-26 2:14 PM',
    fst_rv_call( 'FST_Letters', 'completion_line', array( '2026-11-30 14:14:00', '2026-12-01 09:00:00', true, '2026-11-28 10:00:00' ) ),
    'with a final local scan: as before, and whose clock the time is'
);
fst_assert_same( '', fst_rv_call( 'FST_Letters', 'completion_line', array( '', '2026-12-06 09:00:00', true, '' ) ), 'not mailed: no line' );
fst_assert_same(
    'No scan at the customer\'s post office yet — counts as delivered 12-12-26 10:00 AM (10 days after it was mailed). The order completes once the rest of the order has a tracking number and is delivered.',
    fst_rv_call( 'FST_Letters', 'completion_line', array( '', '2026-12-06 09:00:00', true, '2026-12-02 10:00:00', false ) ),
    'medication the supplier ships + the sticker, no tracking number on the order yet: the box says what the order waits for'
);

// ---------------------------------------------------------------------------
echo "\n2. One number for the hours after the final local scan\n";
// ---------------------------------------------------------------------------
fst_assert_same( '2026-12-01 14:14:00', fst_rv_call( 'FST_Letters', 'complete_at', array( '2026-11-30 14:14:00' ) ), 'default: 24 hours' );
$fst_test_options['fst_letter_settings']['likely_delivered_hours'] = 48;
fst_assert_same( '2026-12-02 14:14:00', fst_rv_call( 'FST_Letters', 'complete_at', array( '2026-11-30 14:14:00' ) ), 'the Letters setting set to 48: completion follows it' );
unset( $fst_test_options['fst_letter_settings']['likely_delivered_hours'] );

// ---------------------------------------------------------------------------
echo "\n3. Void & regenerate: one true \"voided\" note, one \"printed\" note\n";
// ---------------------------------------------------------------------------
$o   = fst_rv_order( 320, array( 321 => 'sticker' ), 'shipped' );
$tmp = fst_rv_ship( 320, 'NEWIMB0000000000000000000000004', 'usps_letter', array( 321 ), 'label_created' );
// The new letter was already moved to the original shipment row (as void_and_regenerate() does).
fst_rv_letter( 9999, 320, array( 'imb' => 'NEWIMB0000000000000000000000004' ) );
FST_Shipment::delete( $tmp );
fst_assert_same( 0, preg_match( '/NEWIMB.*voided/', fst_rv_notes( $o ) ), 'removing the temporary row of a regenerated letter does not call the new barcode voided' );
$src = file_get_contents( ABSPATH . 'includes/letters/class-fst-letters.php' );
preg_match( '/function void_and_regenerate\(.*?\n    \}\n/s', $src, $m );
fst_assert_same( 0, preg_match( '/FST_Shipment::delete\(/', isset( $m[0] ) ? $m[0] : 'FST_Shipment::delete(' ), 'void_and_regenerate() removes its temporary row directly, not through FST_Shipment::delete()' );

$o   = fst_rv_order( 330, array( 331 => 'med', 332 => 'sticker' ), 'processing' );
$s1  = fst_rv_ship( 330, 'IMB330A', 'usps_letter', array( 332 ), 'label_created' );
$old = fst_rv_letter( $s1, 330, array( 'state' => 'voided', 'label_printed_at' => '2026-12-06 08:00:00', 'print_count' => 1 ) );
$new = fst_rv_letter( $s1, 330, array( 'replaces' => $old->id ) );
$notes_before = count( $o->notes ) + count( $o->status_notes );
fst_rv_call( 'FST_Letters', 'record_print', array( $new ) );
fst_assert_same( $notes_before, count( $o->notes ) + count( $o->status_notes ), 'the regenerated label\'s first print adds no second "printed" note' );

$o   = fst_rv_order( 335, array( 336 => 'sticker' ), 'processing' );
$s2  = fst_rv_ship( 335, 'IMB335', 'usps_letter', array( 336 ), 'label_created' );
$old = fst_rv_letter( $s2, 335, array( 'state' => 'voided' ) ); // Voided before it was ever printed.
$new = fst_rv_letter( $s2, 335, array( 'replaces' => $old->id ) );
fst_rv_call( 'FST_Letters', 'record_print', array( $new ) );
fst_assert_same( 'shipped', $o->get_status(), 'voided before any print: the replacement\'s first print is the first print (Shipped)' );

// ---------------------------------------------------------------------------
echo "\n4. A letter's barcode is never added as a package\n";
// ---------------------------------------------------------------------------
$service = new FST_Order();
$o       = fst_rv_order( 340, array( 341 => 'fish', 342 => 'sticker' ), 'processing' );
$imb     = '0031090000000000000755555012345'; // Invented: test MID 900000000.
$ls      = fst_rv_ship( 340, $imb, 'usps_letter', array( 342 ), 'label_created' );
fst_rv_letter( $ls, 340, array( 'imb' => $imb, 'tracking_code' => '00310900000000000007' ) );
foreach ( array(
    $imb                                     => 'the whole barcode',
    '00310900000000000007'                   => 'its 20-digit tracking code',
    '00 310 900000000 000007 55555-0123-45'  => 'the barcode as printed under the bars',
) as $number => $what ) {
    foreach ( array( 'auto', 'usps', 'ups' ) as $carrier ) {
        fst_assert_error(
            $service->add_tracking( array( 'order_id' => 340, 'tracking_number' => $number, 'carrier' => $carrier, 'line_item_ids' => array( 341 ) ) ),
            'fst_letter_barcode',
            "{$what}, carrier {$carrier}: refused"
        );
    }
}
fst_assert_same( 1, count( FST_Shipment::get_by_order( 340 ) ), 'no package row was made' );

// ---------------------------------------------------------------------------
echo "\n5. Words on screen\n";
// ---------------------------------------------------------------------------
fst_assert_same( 'At Local Post Office', FST_Carrier::get_status_label( 'out_for_delivery', 'usps_letter' ), 'a letter at its local post office says so' );
fst_assert_same( 'Out for Delivery', FST_Carrier::get_status_label( 'out_for_delivery', 'ups' ), 'a box still says Out for Delivery' );
fst_assert_same( 'Out for Delivery', FST_Carrier::get_status_label( 'out_for_delivery' ), '... also with no carrier given' );
fst_assert_same( 'USPS letter', FST_Carrier::get_carrier_label( 'usps_letter' ), 'carrier: USPS letter' );
fst_assert_same( 'UPS', FST_Carrier::get_carrier_label( 'ups' ), 'carrier: UPS' );
$r = FST_Carrier_USPS_Letter::interpret( array( array( 'opcode' => '894', 'mail_phase' => '', 'timestamp' => strtotime( '2026-11-29 09:00:00 UTC' ), 'event_time' => '2026-11-29 09:00:00', 'location' => '', 'raw' => array() ) ), strtotime( '2026-11-29 10:00:00 UTC' ) );
fst_assert_same( 'in_transit', $r['status'], 'a scan at the regional plant is still In Transit (not "At local post office")' );
fst_assert_same( 1, preg_match( '/plant/i', $r['status_detail'] ), '... "at the USPS plant that serves your area"' );

// ---------------------------------------------------------------------------
echo "\n6. Package guards keep letters out\n";
// ---------------------------------------------------------------------------
// A letter scan runs no package Status Action (no package e-mail, no order status change).
$fst_test_options['fst_status_actions'] = array(
    'in_transit'       => array( 'email_customer' => 1, 'email_admin' => 1, 'order_status' => 'completed' ),
    'out_for_delivery' => array( 'email_customer' => 1, 'order_status' => 'completed' ),
);
$o  = fst_rv_order( 350, array( 351 => 'sticker' ), 'processing' );
$ls = fst_rv_ship( 350, 'IMB350', 'usps_letter', array( 351 ), 'out_for_delivery' );
fst_rv_letter( $ls, 350, array( 'mailed_at' => '2026-12-01 10:00:00' ) );
$GLOBALS['fst_review_mail'] = array();
fst_rv_call( 'FST_Tracker', 'process_status_change', array( FST_Shipment::get( $ls ), 'in_transit', 'out_for_delivery' ) );
fst_assert_same( 'processing', $o->get_status(), 'a letter scan never runs the package "change order status" action' );
fst_assert_same( array(), $GLOBALS['fst_review_mail'], '... nor a package e-mail' );
fst_assert_same( 0, preg_match( '/^Shipment /m', fst_rv_notes( $o ) ), '... nor the package status note' );
unset( $fst_test_options['fst_status_actions'] );

// A fulfillment order's view of its sources leaves a source's letter out.
$GLOBALS['fst_test_orders'][361] = new WC_Order( 361, array( 3611 ), array( '_fishotel_fulfilled_by_order' => '360' ) );
$GLOBALS['fst_test_orders'][360] = new WC_Order( 360, array( 3601 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '361' ), 'fulfillment' );
fst_rv_ship( 361, '1ZTESTBOX0000000361', 'ups', array( 3611 ), 'in_transit' );
fst_rv_ship( 361, 'IMB361', 'usps_letter', array(), 'in_transit' );
$carriers = array();
foreach ( $service->get_effective_shipments( 360 ) as $row ) {
    $carriers[] = $row->carrier;
}
fst_assert_same( array( 'ups' ), $carriers, 'a fulfillment order shows its source\'s box, not the source\'s letter' );

// The SQL of the package queries keeps letters out.
class FST_Review_Recorder {
    public $prefix = 'wp_';
    public $sql    = array();
    public function prepare( $q, ...$a ) {
        $a = ( 1 === count( $a ) && is_array( $a[0] ) ) ? $a[0] : $a;
        $i = 0;
        return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $a ) {
            $v = $a[ $i++ ];
            return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
        }, $q );
    }
    public function get_results( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', $q ); return array( (object) array( 'order_id' => 1 ) ); }
    public function get_col( $q ) { $this->sql[] = preg_replace( '/\s+/', ' ', $q ); return array( '1ZTESTBOX0000000001' ); }
}
$real = $wpdb;
foreach ( array(
    'get_due_for_poll'     => array(),
    'get_late_shipments'   => array(),
    'get_cost_report_rows' => array( '2026-01-01', '2026-12-31' ),
) as $method => $args ) {
    $GLOBALS['wpdb'] = $wpdb = new FST_Review_Recorder();
    call_user_func_array( array( 'FST_Shipment', $method ), $args );
    $all = $wpdb->sql;
    $ok  = ! empty( $all );
    foreach ( $all as $q ) {
        $ok = $ok && false !== strpos( $q, "carrier != 'usps_letter'" );
    }
    fst_assert_same( true, $ok, "FST_Shipment::{$method}(): every query leaves letters out (" . count( $all ) . ' queries)' );
}
$GLOBALS['wpdb'] = $wpdb = $real;

// ---------------------------------------------------------------------------
echo "\n7. Words the customer and the owner read\n";
// ---------------------------------------------------------------------------
$tpl = FST_Letters::default_templates();
fst_assert_same( 0, preg_match( '/when it\'s close/i', $tpl['in_transit']['body'] ), 'the "mailed" e-mail no longer promises a note "when it\'s close"' );
fst_assert_same( 1, preg_match( '/at most one more update about this envelope/i', $tpl['in_transit']['body'] ), '... it says there is one more update at most (true with scans on or off)' );
fst_assert_same( 0, preg_match( '/\{tracking_progress\}/', $tpl['in_transit']['body'] ), '... and shows no step-by-step progress bar' );

$two = fst_rv_order( 370, array( 371 => 'sticker' ), 'processing', array( FST_Letters::STICKER_META => '2' ) );
fst_assert_same( 'stickers', FST_Letters::default_contents( $two ), 'two stickers: "stickers"' );
fst_assert_same( 'sticker', FST_Letters::default_contents( $fst_test_orders[310] ), 'one sticker: "sticker"' );

$fst_test_options['fst_letter_settings'] = array( 'mid' => '', 'stid' => '' );
$err = FST_Letters::validate_barcode_settings();
fst_assert_same( true, is_wp_error( $err ), 'nothing set: an error' );
$msg = is_wp_error( $err ) ? $err->get_error_message() : '';
fst_assert_same( 1, preg_match( '/Service Type ID/', $msg ) && preg_match( '/Mailer ID/', $msg ) ? 1 : 0, 'it names every missing setting at once (STID and Mailer ID)' );
fst_assert_same( 1, preg_match( '/type 310/i', $msg ), '... and says what to type for the STID' );
$fst_test_options['fst_letter_settings'] = array( 'email_in_transit' => 'no' );

$check = fst_rv_call( 'FST_Letters', 'check_destination', array( array( 'country' => 'CA', 'zip' => 'K1A 0B1' ) ) );
fst_assert_error( $check, 'fst_letter_not_us', 'a Canadian address is refused (domestic barcode, Forever stamp, wrong label)' );
fst_assert_same( true, fst_rv_call( 'FST_Letters', 'check_destination', array( array( 'country' => 'US', 'zip' => '55555' ) ) ), 'a US address is fine' );
fst_assert_same( true, fst_rv_call( 'FST_Letters', 'check_destination', array( array( 'country' => '', 'zip' => '55555' ) ) ), 'no country (US shops leave it out): fine' );
fst_assert_same( 1, preg_match( '/check_destination\(/', $src ), 'create_letter() runs the check' );

fst_test_finish();
