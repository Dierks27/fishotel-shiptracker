<?php
/**
 * End-to-end letter lifecycle on a real WordPress + WooCommerce install,
 * with every USPS HTTP call mocked and outgoing mail captured.
 *
 * THROWAWAY SITES ONLY — creates orders and overwrites ShipTracker
 * settings (USPS keys, letter settings, status actions) and never puts them
 * back. It refuses to run unless the site is marked as a throwaway: put
 *   define( 'FST_E2E_THROWAWAY', true );
 * in the throwaway site's wp-config.php, then
 *   wp eval-file wp-content/plugins/fishotel-shiptracker/tests/letters-e2e-wp.php
 * (The install zip never contains tests/: see .gitattributes.)
 *
 * Every name, address and number below is invented.
 */

if ( ! defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) ) {
    exit( "Run with wp eval-file.\n" );
}
if ( ! defined( 'FST_E2E_THROWAWAY' ) || true !== FST_E2E_THROWAWAY ) {
    exit( "Refusing: this test overwrites ShipTracker settings. Only on a throwaway site with define( 'FST_E2E_THROWAWAY', true ); in wp-config.php.\n" );
}

$GLOBALS['e2e_fail'] = 0;
function e2e( $cond, $label ) {
    echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n";
    if ( ! $cond ) {
        $GLOBALS['e2e_fail']++;
    }
}

// ---------------------------------------------------------------------------
// Mocks: USPS HTTP + wp_mail.
// ---------------------------------------------------------------------------
$GLOBALS['e2e_scans']   = array(); // imb => scans[]
$GLOBALS['e2e_mail']    = array();
$GLOBALS['e2e_http']    = array();

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
    $GLOBALS['e2e_http'][] = $url;
    $json = function ( $code, $body ) {
        return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
    };
    if ( false !== strpos( $url, 'apis.usps.com/oauth2/v3/token' ) ) {
        return $json( 200, array( 'access_token' => 'addr-token', 'expires_in' => 3600 ) );
    }
    if ( false !== strpos( $url, 'apis.usps.com/addresses/v3/address' ) ) {
        parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
        if ( false !== stripos( $q['streetAddress'] ?? '', 'nowhere' ) ) {
            return $json( 400, array( 'error' => array( 'message' => 'Address Not Found.' ) ) );
        }
        return $json( 200, array(
            'firm'           => null,
            'address'        => array( 'streetAddress' => '742 EXAMPLE AVE', 'secondaryAddress' => '', 'city' => 'SAMPLETON', 'state' => 'MN', 'ZIPCode' => '55555', 'ZIPPlus4' => '0123' ),
            'additionalInfo' => array( 'deliveryPoint' => '45', 'carrierRoute' => 'C012', 'DPVConfirmation' => 'Y' ),
        ) );
    }
    if ( false !== strpos( $url, 'services.usps.com/oauth/' ) ) {
        $body = json_decode( $args['body'], true );
        if ( false !== strpos( $url, 'authenticate' ) && ( 'bcguser' !== $body['username'] || '687b8a36-db61-42f7-83f7-11c79bf7785e' !== $body['client_id'] ) ) {
            return $json( 401, array( 'error' => 'invalid' ) );
        }
        return $json( 200, array( 'token_type' => 'Bearer', 'access_token' => 'iv-token', 'expires_in' => 900, 'refresh_token' => 'r' ) );
    }
    if ( false !== strpos( $url, 'iv.usps.com/ivws_api/informedvisapi/api/mt/get/piece/imb/' ) ) {
        $imb = basename( $url );
        if ( empty( $GLOBALS['e2e_scans'][ $imb ] ) ) {
            // No piece yet: 200 with no data and no message. (A 404 means the
            // API was not found, and is an error since the 24 Nov review.)
            return $json( 200, array( 'message' => null, 'data' => null ) );
        }
        return $json( 200, array( 'message' => null, 'data' => array( 'imb' => $imb, 'mail_shape' => 'Letter', 'scans' => $GLOBALS['e2e_scans'][ $imb ] ) ) );
    }
    return new WP_Error( 'e2e_blocked', 'Unexpected HTTP in test: ' . $url );
}, PHP_INT_MAX, 3 ); // Last, so a site guard that blocks HTTP does not answer first.

add_filter( 'pre_wp_mail', function ( $null, $atts ) {
    $GLOBALS['e2e_mail'][] = $atts;
    return true;
}, 10, 2 );

function e2e_mail_count( $to, $subject_part ) {
    $n = 0;
    foreach ( $GLOBALS['e2e_mail'] as $m ) {
        if ( $m['to'] === $to && false !== stripos( $m['subject'], $subject_part ) ) {
            $n++;
        }
    }
    return $n;
}

function e2e_scan( $when, $opcode, $phase ) {
    return array(
        'scan_date_time'      => gmdate( 'Y-m-d\TH:i:s', $when ),
        'scan_event_code'     => $opcode,
        'mail_phase'          => $phase,
        'scan_facility_city'  => 'ANYTOWN',
        'scan_facility_state' => 'MN',
        'scan_facility_zip'   => '55550',
        'handling_event_type' => 'A',
    );
}

// ---------------------------------------------------------------------------
// Setup.
// ---------------------------------------------------------------------------
// A throwaway site that was used before may hold cached USPS tokens and letters of its own:
// start from no cached token, and count only this test's letters in the flag list.
delete_transient( 'fst_usps_addresses_token' );
delete_transient( 'fst_usps_access_token' );
function e2e_open_flags( array $order_ids ) {
    return array_values( array_filter( FST_Letters::get_open_flags(), function ( $l ) use ( $order_ids ) {
        return in_array( (int) $l->order_id, $order_ids, true );
    } ) );
}
update_option( 'fst_usps_client_id', 'cid' );
update_option( 'fst_usps_client_secret', 'csecret' );
update_option( 'fst_letter_settings', array(
    'mid'            => '901234567',
    'crid'           => '12345678',
    'stid'           => '310',
    'barcode_id'     => '00',
    'return_address' => "Test Shop\n100 Test Lane\nSampleton MN 55555",
) );

function e2e_order( $street = '742 Example Ave', $sticker = true, $with_med = false ) {
    $o = wc_create_order();
    $p = new WC_Product_Simple();
    $p->set_name( 'Test Sticker' );
    $p->set_regular_price( '5' );
    $p->save();
    $item_id = $o->add_product( $p, 1 );
    if ( $sticker && $item_id ) {
        // A Sticker giveaway line (FisHotel Misc marks them with _fh_sticker).
        wc_update_order_item_meta( $item_id, '_fh_sticker', 'free' );
    }
    if ( $with_med ) {
        // A medication the supplier ships itself: no FisHotel shipment covers it.
        $m = new WC_Product_Simple();
        $m->set_name( 'Test Medication' );
        $m->set_regular_price( '20' );
        $m->save();
        $o->add_product( $m, 1 );
    }
    $o->set_billing_first_name( 'Robin' );
    $o->set_billing_last_name( 'Example' );
    $o->set_billing_email( 'customer@example.com' );
    $o->set_shipping_first_name( 'Robin' );
    $o->set_shipping_last_name( 'Example' );
    $o->set_shipping_address_1( $street );
    $o->set_shipping_city( 'Sampleton' );
    $o->set_shipping_state( 'MN' );
    $o->set_shipping_postcode( '55555' );
    $o->set_shipping_country( 'US' );
    if ( $sticker ) {
        $o->update_meta_data( FST_Letters::STICKER_META, '1' );
    }
    // The FisHotel Batch Manager holds a "fish order without a delivery date"
    // once, at checkout; these test orders skip checkout, so mark that check
    // as done or it puts them On hold here.
    $o->update_meta_data( '_fishotel_shipping_date_checked', '1' );
    $o->set_status( 'processing' );
    $o->calculate_totals();
    $o->save();
    return wc_get_order( $o->get_id() );
}

// ---------------------------------------------------------------------------
// 1. Create letter: address validation → 11-digit routing → IMb → shipment.
// ---------------------------------------------------------------------------
$order  = e2e_order();
$letter = FST_Letters::get_or_create_for_order( $order );
e2e( ! is_wp_error( $letter ), 'letter created' . ( is_wp_error( $letter ) ? ': ' . $letter->get_error_message() : '' ) );
e2e( 'validated' === $letter->address_status, 'test address validated (DPV Y)' );
e2e( '55555012345' === $letter->routing_code, 'routing code = 55555 + 0123 + 45' );
e2e( 1 === preg_match( '/^00310901234567\d{6}$/', $letter->tracking_code ), 'tracking code = 00 + 310 + MID + 6-digit serial' );
$serial_after_create = FST_Letters::current_serial();
e2e( 31 === strlen( $letter->imb ), 'IMb is 31 digits' );
e2e( 'sticker' === $letter->contents, 'contents defaults to "sticker" on sticker orders' );

$ship = FST_Shipment::get( $letter->shipment_id );
e2e( $ship && 'usps_letter' === $ship->carrier && 'label_created' === $ship->status && $ship->tracking_number === $letter->imb, 'usps_letter shipment, Label Created, tracking ID = IMb' );
e2e( 'processing' === wc_get_order( $order->get_id() )->get_status(), 'order status untouched by letter creation' );

$again = FST_Letters::get_or_create_for_order( $order );
e2e( (int) $again->id === (int) $letter->id && $again->imb === $letter->imb, 'reprint reuses the same IMb (no new serial)' );
e2e( $serial_after_create === FST_Letters::current_serial(), 'serial counter unchanged by reprint' );

// ---------------------------------------------------------------------------
// 2. Void & regenerate.
// ---------------------------------------------------------------------------
$new = FST_Letters::void_and_regenerate( $letter->id );
e2e( ! is_wp_error( $new ) && (int) $new->serial > (int) $letter->serial && FST_Letters::current_serial() > $serial_after_create, 'void & regenerate assigns a new, higher serial' );
e2e( (int) $new->shipment_id === (int) $letter->shipment_id, 'regenerated letter keeps the same shipment row' );
e2e( 'voided' === FST_Letters::get( $letter->id )->state, 'old letter marked voided' );
e2e( FST_Shipment::get( $letter->shipment_id )->tracking_number === $new->imb, 'shipment tracking ID updated to the new IMb' );
e2e( 1 === count( FST_Shipment::get_by_order( $order->get_id() ) ), 'order still has exactly one letter shipment' );
$letter = $new;
e2e( '[' . implode( ',', array_keys( wc_get_order( $order->get_id() )->get_items() ) ) . ']' === FST_Shipment::get( $letter->shipment_id )->line_item_ids, 'the letter row covers the order\'s sticker line' );

// First print: a sticker-only order goes Processing → Shipped; a reprint changes nothing.
e2e( true === FST_Letters::record_print( $letter ), 'first print' );
e2e( 'shipped' === wc_get_order( $order->get_id() )->get_status(), 'sticker-only order marked Shipped at the first print (never Completed)' );
$tmp = wc_get_order( $order->get_id() );
$tmp->set_status( 'processing' );
$tmp->save();
e2e( false === FST_Letters::record_print( FST_Letters::get( $letter->id ) ), 'a reprint is not a first print' );
e2e( 'processing' === wc_get_order( $order->get_id() )->get_status(), 'a reprint changes no status' );
$tmp->set_status( 'shipped' );
$tmp->save();

$med_order  = e2e_order( '742 Example Ave', true, true );
$med_letter = FST_Letters::get_or_create_for_order( $med_order );
FST_Letters::record_print( $med_letter );
e2e( 'processing' === wc_get_order( $med_order->get_id() )->get_status(), 'sticker + medication the supplier ships: left Processing at print' );

// ---------------------------------------------------------------------------
// 3. Mark mailed → In transit + "on its way" email.
// ---------------------------------------------------------------------------
$r = FST_Letters::mark_mailed( $letter->id );
e2e( true === $r, 'mark mailed' );
$ship = FST_Shipment::get( $letter->shipment_id );
e2e( 'in_transit' === $ship->status, 'status → In Transit after Mark mailed' );
e2e( 1 === e2e_mail_count( 'customer@example.com', 'Your sticker is on its way' ), '"Your sticker is on its way!" email sent once' );
e2e( 'shipped' === wc_get_order( $order->get_id() )->get_status(), 'a letter scan or Mark mailed does not change the order status' );

// ---------------------------------------------------------------------------
// 4. IV-MTR: not verified → no polling; verify → polling.
// ---------------------------------------------------------------------------
$GLOBALS['e2e_http'] = array();
FST_Letters::run_cron();
e2e( 0 === count( preg_grep( '/iv\.usps\.com/', $GLOBALS['e2e_http'] ) ), 'no IV-MTR calls while IV-MTR is off' );

$s                   = get_option( 'fst_letter_settings' );
$s['ivmtr_method']   = 'api';
$s['ivmtr_username'] = 'bcguser';
$s['ivmtr_password'] = FST_IVMTR::encrypt( 'bcgpass' );
update_option( 'fst_letter_settings', $s );
FST_Letters::run_cron();
e2e( 0 === count( preg_grep( '/iv\.usps\.com/', $GLOBALS['e2e_http'] ) ), 'no polling until "Test connection" has passed' );

$t = FST_IVMTR::test_connection();
e2e( ! is_wp_error( $t ), 'IV-MTR test connection passes against the documented API shape' );
e2e( FST_IVMTR::is_ready(), 'IV-MTR marked verified' );

// Scans: origin → destination → final.
$now = current_time( 'timestamp' );
$GLOBALS['e2e_scans'][ $letter->imb ] = array(
    e2e_scan( $now - 20 * HOUR_IN_SECONDS, '015', 'Phase 0 - Origin Cancellation' ),
    e2e_scan( $now - 18 * HOUR_IN_SECONDS, '891', 'Phase 1a - Origin Processing' ),
);
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$ship = FST_Shipment::get( $letter->shipment_id );
e2e( 'in_transit' === $ship->status && 2 === count( FST_Shipment::get_events( $ship->id ) ), 'origin scans stored as events, still In Transit' );
e2e( 1 === e2e_mail_count( 'customer@example.com', 'on its way' ), 'no duplicate "on its way" email on first scans' );
e2e( 2 === (int) FST_Letters::get( $letter->id )->scan_count, 'scan count recorded on the letter' );

$GLOBALS['e2e_scans'][ $letter->imb ][] = e2e_scan( $now - 6 * HOUR_IN_SECONDS, '895', 'Phase 2 - Destination Processing' );
$GLOBALS['e2e_scans'][ $letter->imb ][] = e2e_scan( $now - 2 * HOUR_IN_SECONDS, '919', 'Phase 3c - Destination Sequenced Carrier Sortation' );
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$ship = FST_Shipment::get( $letter->shipment_id );
e2e( 'out_for_delivery' === $ship->status, 'carrier-route sort → Out for Delivery ("At local post office")' );
e2e( 0 === e2e_mail_count( 'customer@example.com', 'local post office' ), 'no OFD email by default (setting off)' );

// 30 h of silence after the final sort.
foreach ( $GLOBALS['e2e_scans'][ $letter->imb ] as &$sc ) {
    $sc['scan_date_time'] = gmdate( 'Y-m-d\TH:i:s', strtotime( $sc['scan_date_time'] ) - 28 * HOUR_IN_SECONDS );
}
unset( $sc );
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$ship = FST_Shipment::get( $letter->shipment_id );
e2e( 'likely_delivered' === $ship->status, 'no scans for 24h+ after final sort → Likely Delivered' );
e2e( 1 === e2e_mail_count( 'customer@example.com', 'should be in your mailbox' ), '"should be in your mailbox" email sent' );
e2e( empty( $ship->delivered_date ), 'never recorded as delivered' );
$counted = FST_Letters::get( $letter->id );
e2e( ! empty( $counted->final_scan_at ) && FST_Letters::complete_at( $counted->final_scan_at ) === $counted->delivered_counted_at, 'counted as delivered 24 hours after the final local scan' );
e2e( 'completed' === wc_get_order( $order->get_id() )->get_status(), 'sticker-only order auto-completed 24 hours after the final local scan (from cron)' );
$all_mail = wp_list_pluck( $GLOBALS['e2e_mail'], 'subject' );
e2e( 0 === count( preg_grep( '/delivered/i', $all_mail ) ), 'no email subject ever says "Delivered"' );

$GLOBALS['e2e_http'] = array();
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
e2e( 0 === count( preg_grep( '/iv\.usps\.com/', $GLOBALS['e2e_http'] ) ), 'Likely Delivered letters stop polling' );

// ---------------------------------------------------------------------------
// 5. Bad address still prints, with a warning.
// ---------------------------------------------------------------------------
$bad_order = e2e_order( '1 Nowhere Rd', false );
$bad       = FST_Letters::get_or_create_for_order( $bad_order );
e2e( ! is_wp_error( $bad ) && 'unvalidated' === $bad->address_status, 'bad address → letter still created, flagged unvalidated' );
e2e( '55555' === $bad->routing_code && 25 === strlen( $bad->imb ), 'bad address uses a 5-digit routing code' );
e2e( '' !== (string) wc_get_order( $bad_order->get_id() )->get_meta( '_fst_letter_address_warning' ), '"address not fully validated" saved on the order' );
e2e( 'letter' === $bad->contents, 'non-sticker order defaults to "letter"' );

// ---------------------------------------------------------------------------
// 6. No-scan path (fake IMb that IV-MTR never sees) + 14-day resend.
// ---------------------------------------------------------------------------
$ns_order  = e2e_order();
$ns        = FST_Letters::get_or_create_for_order( $ns_order );
FST_Letters::mark_mailed( $ns->id, gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 6 * DAY_IN_SECONDS ) );
$mail_before = count( $GLOBALS['e2e_mail'] );
FST_Shipment::update( $ns->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$ns = FST_Letters::get( $ns->id );
e2e( 'no_scan' === $ns->flag, 'no scans 5+ days after mailing → flagged no_scan' );
$new_mail = array_slice( $GLOBALS['e2e_mail'], $mail_before );
e2e( 1 === count( $new_mail ) && get_option( 'admin_email' ) === $new_mail[0]['to'], 'flag emails the admin only (customer not told)' );
e2e( 'in_transit' === FST_Shipment::get( $ns->shipment_id )->status, 'customer-facing status stays In Transit' );
e2e( 1 === count( e2e_open_flags( array( (int) $ns_order->get_id() ) ) ), 'admin notice lists the flagged letter' );

FST_Letters::update( $ns->id, array( 'mailed_at' => gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 15 * DAY_IN_SECONDS ) ) );
FST_Letters::run_cron();
$ns = FST_Letters::get( $ns->id );
e2e( 'stale' === $ns->flag, '14+ days without delivery-type status → flagged stale (resend offered)' );

$resent = FST_Letters::resend( $ns->id );
e2e( ! is_wp_error( $resent ) && (int) $resent->shipment_id !== (int) $ns->shipment_id, 'one-click resend creates a fresh letter shipment' );
e2e( 'resent' === FST_Letters::get( $ns->id )->state && 0 === count( e2e_open_flags( array( (int) $ns_order->get_id() ) ) ), 'old letter marked resent; flag cleared' );
e2e( 2 === count( FST_Shipment::get_by_order( $ns_order->get_id() ) ), 'order now has the original + resend shipments' );

// Scans arriving later clear a no_scan flag automatically.
$ns2_order = e2e_order();
$ns2       = FST_Letters::get_or_create_for_order( $ns2_order );
FST_Letters::mark_mailed( $ns2->id, gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 6 * DAY_IN_SECONDS ) );
FST_Letters::check_flags();
e2e( '' === FST_Letters::get( $ns2->id )->flag, 'a letter IV-MTR was never asked about is not flagged' );
FST_Shipment::update( $ns2->shipment_id, array( 'last_checked' => current_time( 'mysql' ) ) );
FST_Letters::check_flags();
e2e( 'no_scan' === FST_Letters::get( $ns2->id )->flag, 'once IV-MTR was asked and found nothing: flagged no_scan' );
$GLOBALS['e2e_scans'][ $ns2->imb ] = array( e2e_scan( current_time( 'timestamp' ) - HOUR_IN_SECONDS, '891', 'Phase 1a - Origin Processing' ) );
FST_Shipment::update( $ns2->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
e2e( '' === FST_Letters::get( $ns2->id )->flag, 'late scans clear the no_scan flag' );

// Auto-mark mailed on first scan (no "Mark mailed" click).
$am_order = e2e_order();
$am       = FST_Letters::get_or_create_for_order( $am_order );
$GLOBALS['e2e_scans'][ $am->imb ] = array( e2e_scan( current_time( 'timestamp' ) - 3 * HOUR_IN_SECONDS, '015', 'Phase 0 - Origin Cancellation' ) );
FST_Letters::run_cron();
$am = FST_Letters::get( $am->id );
e2e( ! empty( $am->mailed_at ) && 'in_transit' === FST_Shipment::get( $am->shipment_id )->status, 'first scan auto-marks the letter mailed' );

// ---------------------------------------------------------------------------
// 7. Package tracking unaffected.
// ---------------------------------------------------------------------------
$pkg_order = e2e_order( '742 Example Ave', false );
$pkg_id    = FST_Shipment::create( array( 'order_id' => $pkg_order->get_id(), 'tracking_number' => '1Z999AA10123456784', 'carrier' => 'ups', 'status' => 'in_transit' ) );
$due       = FST_Shipment::get_due_for_poll();
$due_carriers = array_unique( wp_list_pluck( $due, 'carrier' ) );
e2e( in_array( 'ups', $due_carriers, true ) && ! in_array( 'usps_letter', $due_carriers, true ), 'package poll queue includes UPS, excludes letters' );
$counts = FST_Shipment::count_by_carrier();
e2e( ! isset( $counts['usps_letter'] ), 'letters excluded from package analytics' );

// Package status change still goes through the package path (status actions).
update_option( 'fst_status_actions', array( 'out_for_delivery' => array( 'email_customer' => true, 'email_admin' => false, 'order_status' => '' ) ) );
$tracker = FST()->tracker;
$tracker->process_status_change_external( FST_Shipment::get( $pkg_id ), 'in_transit', 'out_for_delivery' );
e2e( 1 === e2e_mail_count( 'customer@example.com', 'is out for delivery' ), 'package OFD email still uses the package template' );

e2e( 'addr-token' === get_transient( 'fst_usps_addresses_token' ) && false === get_transient( 'fst_usps_access_token' ), 'address validation uses its own token cache; package USPS token untouched' );

// ---------------------------------------------------------------------------
// 8. Box costs / supplies / ship mode (1.9.17–1.9.18) don't treat letters as boxes.
// ---------------------------------------------------------------------------
if ( method_exists( 'FST_Shipment', 'get_cost_report_rows' ) ) {
    $report       = FST_Shipment::get_cost_report_rows();
    $report_carriers = array_unique( wp_list_pluck( $report['rows'], 'carrier' ) );
    $letter_imbs  = $GLOBALS['wpdb']->get_col( "SELECT imb FROM {$GLOBALS['wpdb']->prefix}fst_letters" );
    e2e( ! array_intersect( $letter_imbs, $report['tracking_numbers'] ) && ! in_array( 'usps_letter', $report_carriers, true ), 'letters are not boxes in the Box Costs report' );
    e2e( in_array( '1Z999AA10123456784', $report['tracking_numbers'], true ), 'package boxes still in the Box Costs report' );
}
if ( method_exists( FST()->order, 'set_ship_mode' ) ) {
    $sm_order = e2e_order();
    $sm_letter = FST_Letters::get_or_create_for_order( $sm_order );
    $sm = FST()->order->set_ship_mode( $sm_order->get_id(), array( 'mode' => 'local' ) );
    e2e( ! is_wp_error( $sm ), 'an order whose only shipment is a sticker letter can still be marked Local pickup' . ( is_wp_error( $sm ) ? ': ' . $sm->get_error_message() : '' ) );
    $box_order = e2e_order( '742 Example Ave', false );
    FST_Shipment::create( array( 'order_id' => $box_order->get_id(), 'tracking_number' => '1ZBOXONLY000001', 'carrier' => 'ups', 'status' => 'in_transit' ) );
    $sm2 = FST()->order->set_ship_mode( $box_order->get_id(), array( 'mode' => 'local' ) );
    e2e( is_wp_error( $sm2 ) && 'fst_order_has_shipments' === $sm2->get_error_code(), 'an order with a real box label is still blocked from Local pickup' );
}

// ---------------------------------------------------------------------------
// 9. A letter is not a box (24 Nov review, must-fix 2-4).
// ---------------------------------------------------------------------------
$nb_order  = e2e_order();
$nb_letter = FST_Letters::get_or_create_for_order( $nb_order );
$nb_cost   = FST()->order->set_label_cost( $nb_letter->shipment_id, array( 'label_cost' => '0.73' ) );
e2e( is_wp_error( $nb_cost ) && 'fst_letter_not_box' === $nb_cost->get_error_code(), 'a label cost cannot be recorded on a letter' );
$nb_desc = FST()->order->describe_order_shipments( $nb_order->get_id() );
e2e( array() === $nb_desc['shipments'] && 1 === count( $nb_desc['letters'] ) && 'usps_letter' === $nb_desc['letters'][0]['carrier'], 'REST order shipments: the letter is under letters[], not shipments[]' );
e2e( array() === FST_Shipment::get_order_boxes( $nb_order->get_id() ), 'get_order_boxes(): a letter is no box' );
$nb_add = FST()->order->add_tracking( array( 'order_id' => $nb_order->get_id(), 'tracking_number' => $nb_letter->imb . '9', 'carrier' => 'usps_letter', 'line_item_ids' => array_keys( $nb_order->get_items() ) ) );
e2e( is_wp_error( $nb_add ) && 'fst_invalid_carrier' === $nb_add->get_error_code(), 'add-tracking refuses carrier usps_letter' );
FST_Shipment::delete( $nb_letter->shipment_id );
e2e( 'voided' === FST_Letters::get( $nb_letter->id )->state, 'removing the letter shipment voids the letter' );

// ---------------------------------------------------------------------------
// 10. 30 Nov reviews: no scans → delivered 7 days after mailing; Void notes;
//     a pasted barcode; a USPS scan login that stops working.
// ---------------------------------------------------------------------------
$ago = function ( $days ) {
    return gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - (int) round( $days * DAY_IN_SECONDS ) );
};
$fs_order  = e2e_order();
$fs_letter = FST_Letters::get_or_create_for_order( $fs_order );
FST_Letters::record_print( $fs_letter );
e2e( 'shipped' === wc_get_order( $fs_order->get_id() )->get_status(), 'no-scan letter: Shipped at print' );
FST_Letters::mark_mailed( $fs_letter->id, $ago( 6 ) );
FST_Letters::count_due_delivered();
e2e( 'shipped' === wc_get_order( $fs_order->get_id() )->get_status(), 'mailed 6 days ago, never scanned: not delivered yet' );
FST_Letters::update( $fs_letter->id, array( 'mailed_at' => $ago( 7.1 ) ) );
FST_Letters::count_due_delivered();
e2e( 'completed' === wc_get_order( $fs_order->get_id() )->get_status(), 'mailed 7+ days ago, never scanned: counts as delivered, the sticker-only order completes (cron SQL on MySQL)' );
e2e( '' !== (string) FST_Letters::get( $fs_letter->id )->delivered_counted_at, '... and the moment is kept' );

// Fish box + sticker letter: the box is delivered, the letter is never scanned.
$fb_order = e2e_order( '742 Example Ave', true, true ); // Sticker + a second line, which the box covers.
$fb_items = array_keys( $fb_order->get_items() );
$fb_letter = FST_Letters::get_or_create_for_order( $fb_order );
$fb_box   = FST_Shipment::create( array( 'order_id' => $fb_order->get_id(), 'tracking_number' => '1ZE2EFISHBOX000001', 'carrier' => 'ups', 'status' => 'in_transit', 'line_item_ids' => wp_json_encode( array( (int) end( $fb_items ) ) ) ) );
FST_Letters::record_print( $fb_letter );
e2e( 'shipped' === wc_get_order( $fb_order->get_id() )->get_status(), 'fish box + sticker letter: Shipped at print' );
FST_Letters::mark_mailed( $fb_letter->id, $ago( 8 ) );
FST_Shipment::update( $fb_box, array( 'status' => 'delivered' ) );
FST()->tracker->process_status_change_external( FST_Shipment::get( $fb_box ), 'in_transit', 'delivered' );
FST_Letters::count_due_delivered();
e2e( 'completed' === wc_get_order( $fb_order->get_id() )->get_status(), 'box delivered + letter mailed 8 days ago with no scans: the order completes (it used to stay Shipped)' );

// Void & regenerate after Shipped: one "voided" note, naming the OLD barcode.
$vd_order  = e2e_order();
$vd_letter = FST_Letters::get_or_create_for_order( $vd_order );
FST_Letters::record_print( $vd_letter );
$vd_new    = FST_Letters::void_and_regenerate( $vd_letter->id );
FST_Letters::record_print( $vd_new );
$vd_notes  = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $vd_order->get_id() ) ), 'content' );
$voided    = preg_grep( '/was voided after/', $vd_notes );
e2e( 1 === count( $voided ) && false !== strpos( implode( '', $voided ), $vd_letter->imb ) && false === strpos( implode( '', $voided ), $vd_new->imb ), 'Void & regenerate after Shipped: one "voided" note, naming the old barcode only' );
e2e( 1 === count( preg_grep( '/label was printed/', $vd_notes ) ), '... and one "label was printed" note (the replacement\'s print adds none)' );
e2e( null !== FST_Shipment::get( $vd_new->shipment_id ) && 1 === count( FST_Shipment::get_by_order( $vd_order->get_id() ) ), '... and the order still has one letter row' );

// A letter barcode pasted into Add tracking.
$pt = FST()->order->add_tracking( array( 'order_id' => $vd_order->get_id(), 'tracking_number' => $vd_new->imb, 'carrier' => 'auto', 'line_item_ids' => array_keys( $vd_order->get_items() ) ) );
e2e( is_wp_error( $pt ) && 'fst_letter_barcode' === $pt->get_error_code(), 'a letter barcode pasted into Add tracking is refused' );
$pt = FST()->order->add_tracking( array( 'order_id' => $vd_order->get_id(), 'tracking_number' => $vd_new->tracking_code, 'carrier' => 'auto', 'line_item_ids' => array_keys( $vd_order->get_items() ) ) );
e2e( is_wp_error( $pt ) && 'fst_letter_barcode' === $pt->get_error_code(), '... and so is its 20-digit code (would have been a USPS package)' );

// A USPS scan login that stops working: one try per cron run, then scans off.
$lk_orders = array();
for ( $i = 0; $i < 4; $i++ ) {
    $lk_order = e2e_order();
    $lk       = FST_Letters::get_or_create_for_order( $lk_order );
    FST_Letters::mark_mailed( $lk->id, $ago( 1 ) );
    FST_Shipment::update( $lk->shipment_id, array( 'last_checked' => null ) );
}
$s = get_option( 'fst_letter_settings' );
$s['ivmtr_username'] = 'changed-elsewhere'; // The mock refuses any other user than bcguser.
update_option( 'fst_letter_settings', $s );
delete_transient( FST_IVMTR::TOKEN_TRANSIENT );
delete_option( FST_IVMTR::REFRESH_OPTION );
e2e( FST_IVMTR::is_ready(), 'before: scans on' );
$GLOBALS['e2e_http'] = array();
FST_Letters::run_cron();
e2e( 1 === count( preg_grep( '/oauth\/authenticate/', $GLOBALS['e2e_http'] ) ), 'one cron run with 4+ open letters sends ONE password login, not one per letter' );
e2e( ! FST_IVMTR::is_ready() && is_array( get_option( FST_IVMTR::BROKEN_OPTION ) ), 'scans switched off and the reason kept for the admin notice' );
$GLOBALS['e2e_http'] = array();
FST_Letters::run_cron();
e2e( 0 === count( preg_grep( '/usps\.com/', $GLOBALS['e2e_http'] ) ), 'the next cron run sends nothing to USPS' );
$s['ivmtr_username'] = 'bcguser';
update_option( 'fst_letter_settings', $s );
$t = FST_IVMTR::test_connection();
e2e( ! is_wp_error( $t ) && FST_IVMTR::is_ready() && '' === get_option( FST_IVMTR::BROKEN_OPTION, '' ), 'after the login is fixed, Test IV-MTR connection turns scans back on and clears the notice' );

echo $GLOBALS['e2e_fail'] ? "\n{$GLOBALS['e2e_fail']} FAILED\n" : "\nALL PASSED\n";
