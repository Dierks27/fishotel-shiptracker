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
    // The plain-text part of a letter e-mail is handed to PHPMailer later
    // (phpmailer_init), which this capture never reaches: keep it here.
    $atts['text']          = FST_Letters::$alt_body;
    $GLOBALS['e2e_mail'][] = $atts;
    return true;
}, 10, 2 );

/**
 * Every captured e-mail to one address — but not the ones WooCommerce sent
 * while the test made the order ("order received": that is the checkout's
 * e-mail, not the letter's).
 */
function e2e_mail_to( $to ) {
    return array_values( array_filter( $GLOBALS['e2e_mail'], function ( $m ) use ( $to ) {
        return $m['to'] === $to && empty( $m['setup'] );
    } ) );
}

/** Mark the e-mails captured since $from as sent by making an order. */
function e2e_mail_setup( $from ) {
    foreach ( $GLOBALS['e2e_mail'] as $k => $m ) {
        if ( $k >= $from ) {
            $GLOBALS['e2e_mail'][ $k ]['setup'] = true;
        }
    }
}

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
    $mail_before = count( $GLOBALS['e2e_mail'] );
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
    e2e_mail_setup( $mail_before );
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
e2e( 1 === e2e_mail_count( 'customer@example.com', "We've mailed your Test Sticker" ), '"We\'ve mailed your Test Sticker" email sent once (it names the product)' );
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
e2e( 1 === e2e_mail_count( 'customer@example.com', "We've mailed" ), 'no duplicate "we\'ve mailed" email on first scans' );
e2e( 2 === (int) FST_Letters::get( $letter->id )->scan_count, 'scan count recorded on the letter' );

$GLOBALS['e2e_scans'][ $letter->imb ][] = e2e_scan( $now - 6 * HOUR_IN_SECONDS, '895', 'Phase 2 - Destination Processing' );
$GLOBALS['e2e_scans'][ $letter->imb ][] = e2e_scan( $now - 2 * HOUR_IN_SECONDS, '919', 'Phase 3c - Destination Sequenced Carrier Sortation' );
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$ship = FST_Shipment::get( $letter->shipment_id );
e2e( 'out_for_delivery' === $ship->status, 'carrier-route sort → Out for Delivery ("At local post office")' );
e2e( 1 === e2e_mail_count( 'customer@example.com', 'Your local post office has your Test Sticker' ), 'the final local scan sends "Your local post office has your Test Sticker" (on by default)' );
// A later scan at the same post office: never a second one.
$GLOBALS['e2e_scans'][ $letter->imb ][] = e2e_scan( $now - 1 * HOUR_IN_SECONDS, '919', 'Phase 3c - Destination Sequenced Carrier Sortation' );
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
e2e( 1 === e2e_mail_count( 'customer@example.com', 'local post office' ), 'a later scan of the same letter sends no second one' );

// 30 h of silence after the final sort.
foreach ( $GLOBALS['e2e_scans'][ $letter->imb ] as &$sc ) {
    $sc['scan_date_time'] = gmdate( 'Y-m-d\TH:i:s', strtotime( $sc['scan_date_time'] ) - 28 * HOUR_IN_SECONDS );
}
unset( $sc );
FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$ship = FST_Shipment::get( $letter->shipment_id );
e2e( 'likely_delivered' === $ship->status, 'no scans for 24h+ after final sort → Likely Delivered' );
e2e( 0 === e2e_mail_count( 'customer@example.com', 'should be in your mailbox' ), 'no "should be in your mailbox" email a day later (off by default)' );
e2e( 1 === e2e_mail_count( 'customer@example.com', 'local post office' ), '... and still only one "local post office" email' );
e2e( empty( $ship->delivered_date ), 'never recorded as delivered' );
$counted = FST_Letters::get( $letter->id );
e2e( ! empty( $counted->final_scan_at ) && FST_Letters::complete_at( $counted->final_scan_at ) === $counted->delivered_counted_at, 'counted as delivered 24 hours after the final local scan' );
e2e( 'completed' === wc_get_order( $order->get_id() )->get_status(), 'sticker-only order auto-completed 24 hours after the final local scan (from cron)' );
e2e( 2 === count( e2e_mail_to( 'customer@example.com' ) ), 'sticker-only order, start to Completed: exactly two customer emails from the whole site (WooCommerce\'s "Completed order" email is held back)' );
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
// A site that was used before may hold more open flags than the notice
// lists (the 50 oldest): put the earlier ones away first.
$GLOBALS['wpdb']->query( 'UPDATE ' . FST_Letters::table() . " SET flag_dismissed = 1 WHERE flag != '' AND flag_dismissed = 0" );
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
// 10. 30 Nov reviews: no scans → delivered 10 days after mailing; Void notes;
//     a pasted barcode; a USPS scan login that stops working.
// ---------------------------------------------------------------------------
$ago = function ( $days ) {
    return gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - (int) round( $days * DAY_IN_SECONDS ) );
};
$fs_order  = e2e_order();
$fs_letter = FST_Letters::get_or_create_for_order( $fs_order );
FST_Letters::record_print( $fs_letter );
e2e( 'shipped' === wc_get_order( $fs_order->get_id() )->get_status(), 'no-scan letter: Shipped at print' );
FST_Letters::mark_mailed( $fs_letter->id, $ago( 9 ) );
FST_Letters::count_due_delivered();
e2e( 'shipped' === wc_get_order( $fs_order->get_id() )->get_status(), 'mailed 9 days ago, never scanned: not delivered yet (10 days, not 7)' );
FST_Letters::update( $fs_letter->id, array( 'mailed_at' => $ago( 10.1 ) ) );
FST_Letters::count_due_delivered();
e2e( 'completed' === wc_get_order( $fs_order->get_id() )->get_status(), 'mailed 10+ days ago, never scanned: counts as delivered, the sticker-only order completes (cron SQL on MySQL)' );
e2e( '' !== (string) FST_Letters::get( $fs_letter->id )->delivered_counted_at, '... and the moment is kept' );

// Fish box + sticker letter: the box is delivered, the letter is never scanned.
$fb_order = e2e_order( '742 Example Ave', true, true ); // Sticker + a second line, which the box covers.
$fb_items = array_keys( $fb_order->get_items() );
$fb_letter = FST_Letters::get_or_create_for_order( $fb_order );
$fb_box   = FST_Shipment::create( array( 'order_id' => $fb_order->get_id(), 'tracking_number' => '1ZE2EFISHBOX000001', 'carrier' => 'ups', 'status' => 'in_transit', 'line_item_ids' => wp_json_encode( array( (int) end( $fb_items ) ) ) ) );
FST_Letters::record_print( $fb_letter );
e2e( 'shipped' === wc_get_order( $fb_order->get_id() )->get_status(), 'fish box + sticker letter: Shipped at print' );
FST_Letters::mark_mailed( $fb_letter->id, $ago( 11 ) );
FST_Shipment::update( $fb_box, array( 'status' => 'delivered' ) );
FST()->tracker->process_status_change_external( FST_Shipment::get( $fb_box ), 'in_transit', 'delivered' );
FST_Letters::count_due_delivered();
e2e( 'completed' === wc_get_order( $fb_order->get_id() )->get_status(), 'box delivered + letter mailed 11 days ago with no scans: the order completes (it used to stay Shipped)' );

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

// ---------------------------------------------------------------------------
// 11. The owner's answers of 1 Dec: two e-mails that name and show the
//     products; the last one once and only after a final local scan; the
//     10-day setting; a medication + sticker order through to Completed.
// ---------------------------------------------------------------------------
$GLOBALS['e2e_seq'] = 0;
/**
 * An order with named products. $lines: array( name, quantity, 'sticker' | 'other', picture? ).
 * Returns array( order, item ids in line order, product ids ).
 */
function e2e_named_order( array $lines, $first_name = 'Robin' ) {
    $GLOBALS['e2e_seq']++;
    $mail_before = count( $GLOBALS['e2e_mail'] );
    $o     = wc_create_order();
    $items = array();
    $prods = array();
    foreach ( $lines as $line ) {
        $p = new WC_Product_Simple();
        $p->set_name( $line[0] );
        $p->set_regular_price( 'sticker' === $line[2] ? '0' : '20' );
        if ( ! empty( $line[3] ) && function_exists( 'imagecreatetruecolor' ) ) {
            // A small picture made here (nothing is downloaded).
            $upload = wp_upload_dir();
            $file   = trailingslashit( $upload['path'] ) . 'e2e-sticker-' . uniqid() . '.png';
            $im     = imagecreatetruecolor( 300, 300 );
            imagefill( $im, 0, 0, imagecolorallocate( $im, 30, 120, 200 ) );
            imagepng( $im, $file );
            imagedestroy( $im );
            $att = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'e2e sticker picture', 'post_status' => 'inherit' ), $file );
            require_once ABSPATH . 'wp-admin/includes/image.php';
            wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $file ) );
            $p->set_image_id( $att );
        }
        $p->save();
        $item_id = $o->add_product( $p, $line[1] );
        if ( 'sticker' === $line[2] ) {
            wc_update_order_item_meta( $item_id, '_fh_sticker', 'free' );
        }
        $items[] = (int) $item_id;
        $prods[] = $p->get_id();
    }
    $o->set_billing_first_name( $first_name );
    $o->set_billing_last_name( 'Example' );
    $o->set_billing_email( 'customer' . $GLOBALS['e2e_seq'] . '@example.com' );
    $o->set_shipping_first_name( '' !== $first_name ? $first_name : 'Robin' );
    $o->set_shipping_last_name( 'Example' );
    $o->set_shipping_address_1( '742 Example Ave' );
    $o->set_shipping_city( 'Sampleton' );
    $o->set_shipping_state( 'MN' );
    $o->set_shipping_postcode( '55555' );
    $o->set_shipping_country( 'US' );
    $o->update_meta_data( FST_Letters::STICKER_META, '1' );
    $o->update_meta_data( '_fishotel_shipping_date_checked', '1' );
    $o->set_status( 'processing' );
    $o->calculate_totals();
    $o->save();
    e2e_mail_setup( $mail_before );
    return array( wc_get_order( $o->get_id() ), $items, $prods );
}

/** USPS scans the letter at the customer's own post office $hours ago; cron polls. */
function e2e_final_scan( $letter, $hours ) {
    $GLOBALS['e2e_scans'][ $letter->imb ][] = e2e_scan( current_time( 'timestamp' ) - (int) round( $hours * HOUR_IN_SECONDS ), '919', 'Phase 3c - Destination Sequenced Carrier Sortation' );
    FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
    FST_Letters::run_cron();
}

/** $hours pass: every scan of the letter moves back, cron polls. */
function e2e_hours_pass( $letter, $hours ) {
    if ( isset( $GLOBALS['e2e_scans'][ $letter->imb ] ) ) {
        foreach ( $GLOBALS['e2e_scans'][ $letter->imb ] as &$sc ) {
            $sc['scan_date_time'] = gmdate( 'Y-m-d\TH:i:s', strtotime( $sc['scan_date_time'] . ' UTC' ) - (int) round( $hours * HOUR_IN_SECONDS ) );
        }
        unset( $sc );
    }
    FST_Shipment::update( $letter->shipment_id, array( 'last_checked' => null ) );
    FST_Letters::run_cron();
}

e2e( FST_IVMTR::is_ready(), 'section 11 starts with USPS scans on' );
$defaults = FST_Letters::get_settings();
e2e( 'yes' === $defaults['email_out_for_delivery'] && 'no' === $defaults['email_likely_delivered'] && 10 === (int) $defaults['delivered_no_scan_days'], 'defaults with nothing saved: local-post-office email on, "likely delivered" email off, 10 days' );
$cols = $GLOBALS['wpdb']->get_col( 'SHOW COLUMNS FROM ' . FST_Letters::table() );
e2e( in_array( 'mailed_emailed_at', $cols, true ) && in_array( 'local_emailed_at', $cols, true ), 'the letters table has the two "this email went" columns (from the DB upgrade)' );

$wc_completed    = WC()->mailer()->emails['WC_Email_Customer_Completed_Order'];
$wc_completed_on = $wc_completed && $wc_completed->is_enabled();

$cases = array(
    'one sticker'       => array( array( array( 'Blue Tang Sticker', 1, 'sticker', true ) ), 'Robin', "We've mailed your Blue Tang Sticker", 'your Blue Tang Sticker', 'Your local post office has your Blue Tang Sticker' ),
    'three of one'      => array( array( array( 'Blue Tang Sticker', 3, 'sticker', true ) ), 'Robin', "We've mailed your 3 stickers", 'your 3 stickers (3 × Blue Tang Sticker)', 'Your local post office has your 3 stickers' ),
    'two different'     => array( array( array( 'Blue Tang Sticker', 1, 'sticker', true ), array( "Sam's Reef & Fin Sticker", 1, 'sticker', false ) ), '', "We've mailed your 2 stickers", 'your 2 stickers (Blue Tang Sticker, Sam&#039;s Reef &amp; Fin Sticker)', 'Your local post office has your 2 stickers' ),
);
foreach ( $cases as $name => $c ) {
    list( $o, $item_ids, $prod_ids ) = e2e_named_order( $c[0], $c[1] );
    $to = $o->get_billing_email();
    $l  = FST_Letters::get_or_create_for_order( $o );
    FST_Letters::record_print( $l );
    e2e( 'shipped' === wc_get_order( $o->get_id() )->get_status() && 0 === count( e2e_mail_to( $to ) ), "{$name}: Shipped at print, and no email for that" );
    if ( 'two different' === $name ) {
        // The second product is deleted before anything is mailed.
        wp_delete_post( $prod_ids[1], true );
    }
    FST_Letters::mark_mailed( $l->id );
    $mail = e2e_mail_to( $to );
    $a    = $mail ? $mail[0] : array( 'subject' => '', 'message' => '', 'text' => '', 'headers' => array() );
    e2e( 1 === count( $mail ) && $c[2] === $a['subject'], "{$name}: Mark mailed sends \"{$c[2]}\"" );
    e2e( false !== strpos( $a['message'], "We've mailed " . $c[3] ), "{$name}: it names the products where it opens" );
    e2e( false !== strpos( $a['message'], 'In the envelope' ) && ( 1 === substr_count( $a['message'], '<img ' ) ) === function_exists( 'imagecreatetruecolor' ), "{$name}: it shows the list, with a picture only where the product has one" );
    e2e( false !== strpos( $a['message'], '' === $c[1] ? 'Hi there,' : 'Hi Robin,' ) && false === strpos( $a['message'], 'Hi ,' ), "{$name}: greeting" . ( '' === $c[1] ? ' ("Hi there," for no first name)' : '' ) );
    e2e( '' !== (string) $a['text'] && $a['text'] === wp_strip_all_tags( $a['text'] ) && false !== strpos( $a['text'], 'In the envelope:' ), "{$name}: it has a plain-text part with the list" );
    e2e( 1 === count( preg_grep( '/^Reply-To: /', (array) $a['headers'] ) ), "{$name}: it has a Reply-To header" );
    e2e( 0 === preg_match( '/\{[a-z_]+\}/', $a['subject'] . $a['message'] . $a['text'] ), "{$name}: no shortcode left unfilled" );

    // In transit at the regional plant: nothing.
    $GLOBALS['e2e_scans'][ $l->imb ] = array( e2e_scan( current_time( 'timestamp' ) - 20 * HOUR_IN_SECONDS, '891', 'Phase 1a - Origin Processing' ) );
    FST_Shipment::update( $l->shipment_id, array( 'last_checked' => null ) );
    FST_Letters::run_cron();
    e2e( 1 === count( e2e_mail_to( $to ) ), "{$name}: a scan before the local post office sends nothing" );

    e2e_final_scan( $l, 2 );
    $mail = e2e_mail_to( $to );
    $b    = isset( $mail[1] ) ? $mail[1] : array( 'subject' => '', 'message' => '', 'text' => '' );
    e2e( 2 === count( $mail ) && $c[4] === $b['subject'], "{$name}: the final local scan sends \"{$c[4]}\"" );
    e2e( false !== strpos( $b['message'], 'your local post office now has ' . $c[3] ) && false !== strpos( $b['message'], 'In the envelope' ), "{$name}: it names and shows the products" );
    e2e( false !== strpos( $b['message'], 'last update' ) && false === stripos( $b['message'], 'complete' ), "{$name}: it says it is the last update, and never \"complete\"" );
    e2e( false !== strpos( (string) $b['text'], 'local post office' ) && false !== strpos( (string) $b['text'], 'In the envelope:' ), "{$name}: plain-text part" );
    if ( 'two different' === $name ) {
        e2e( false !== strpos( $b['text'], "2 stickers (Blue Tang Sticker, Sam's Reef & Fin Sticker)" ) && false !== strpos( $b['message'], 'Sam&#039;s Reef &amp; Fin Sticker' ) && false === strpos( $b['message'], '&amp;amp;' ), "{$name}: an apostrophe and an ampersand read right in both parts; the deleted product is still named" );
    }

    e2e_final_scan( $l, 1 );
    e2e( 2 === count( e2e_mail_to( $to ) ), "{$name}: a later scan of the same letter: no third email" );
    e2e_hours_pass( $l, 26 );
    e2e( 'likely_delivered' === FST_Shipment::get( $l->shipment_id )->status && 'completed' === wc_get_order( $o->get_id() )->get_status(), "{$name}: a day later the order is Completed" );
    e2e( 2 === count( e2e_mail_to( $to ) ), "{$name}: exactly two customer emails in all, from the whole site" );
    FST_Letters::run_cron();
    e2e( 2 === count( e2e_mail_to( $to ) ), "{$name}: and none on later cron runs" );
}

// A Resend makes a new letter, which gets its own two.
$rs = FST_Letters::resend( $l->id );
FST_Letters::record_print( $rs );
FST_Letters::mark_mailed( $rs->id );
e2e_final_scan( $rs, 2 );
e2e( 4 === count( e2e_mail_to( $to ) ) && 'completed' === wc_get_order( $o->get_id() )->get_status(), 'a Resend on the Completed order: the new letter sends its own two emails, the order stays Completed' );

// No final local scan: one email only; the 10 days are a setting.
list( $o, , ) = e2e_named_order( array( array( 'Blue Tang Sticker', 1, 'sticker', false ) ) );
$to = $o->get_billing_email();
$l  = FST_Letters::get_or_create_for_order( $o );
FST_Letters::record_print( $l );
FST_Letters::mark_mailed( $l->id, $ago( 9.9 ) );
FST_Shipment::update( $l->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
e2e( 'shipped' === wc_get_order( $o->get_id() )->get_status(), 'no scans, mailed 9.9 days ago: still Shipped' );
$s = get_option( 'fst_letter_settings' );
$s['delivered_no_scan_days'] = 12;
update_option( 'fst_letter_settings', $s );
FST_Letters::update( $l->id, array( 'mailed_at' => $ago( 10.5 ) ) );
FST_Letters::run_cron();
e2e( 'shipped' === wc_get_order( $o->get_id() )->get_status(), 'the setting at 12 days: mailed 10.5 days ago is not delivered yet' );
unset( $s['delivered_no_scan_days'] );
update_option( 'fst_letter_settings', $s );
FST_Letters::run_cron();
e2e( 'completed' === wc_get_order( $o->get_id() )->get_status(), 'back at the default (10): mailed 10.5 days ago counts, the order is Completed' );
$mail = e2e_mail_to( $to );
e2e( 1 === count( $mail ) && 0 === strpos( $mail[0]['subject'], "We've mailed" ), 'a letter with no final local scan: one customer email in all ("we\'ve mailed"), nothing about a post office, no "Completed order" email' );

// The owner completing a sticker-only order by hand still sends WooCommerce's email.
list( $o, , ) = e2e_named_order( array( array( 'Blue Tang Sticker', 1, 'sticker', false ) ) );
$to = $o->get_billing_email();
$l  = FST_Letters::get_or_create_for_order( $o );
FST_Letters::record_print( $l );
wc_get_order( $o->get_id() )->update_status( 'completed', 'by hand', true );
e2e( ( $wc_completed_on ? 1 : 0 ) === count( e2e_mail_to( $to ) ), 'the owner sets a sticker-only order Completed by hand: WooCommerce\'s own email goes as always (' . ( $wc_completed_on ? 'on' : 'off' ) . ' on this site)' );

// Medication + sticker: the supplier's tracking number is added the usual way.
update_option( 'fst_status_actions', array(
    'in_transit' => array( 'email_customer' => true, 'email_admin' => false, 'order_status' => '' ),
    'delivered'  => array( 'email_customer' => true, 'email_admin' => false, 'order_status' => 'completed' ),
) );
foreach ( array( 'letter first, medication line ticked' => array( true, false ), 'tracking first, every line ticked' => array( false, true ) ) as $name => $how ) {
    list( $o, $item_ids, ) = e2e_named_order( array( array( 'Invented Medication 100 g', 1, 'other', false ), array( 'Blue Tang Sticker', 1, 'sticker', false ) ) );
    $to   = $o->get_billing_email();
    $id   = $o->get_id();
    $tick = $how[1] ? $item_ids : array( $item_ids[0] );
    if ( $how[0] ) {
        $l = FST_Letters::get_or_create_for_order( $o );
        FST_Letters::record_print( $l );
        e2e( 'processing' === wc_get_order( $id )->get_status(), "{$name}: letter printed, the medication has no tracking number yet: Processing" );
        $notes = implode( ' | ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
        e2e( false !== strpos( $notes, 'will be marked Shipped when the rest of the order has a tracking number' ), "{$name}: the note says so in plain words" );
    }
    $added = FST()->order->add_tracking( array( 'order_id' => $id, 'tracking_number' => '1ZE2EMED' . str_pad( (string) $id, 10, '0', STR_PAD_LEFT ), 'carrier' => 'ups', 'line_item_ids' => $tick ) );
    e2e( ! is_wp_error( $added ), "{$name}: the supplier's tracking number is added" . ( is_wp_error( $added ) ? ': ' . $added->get_error_message() : '' ) );
    if ( ! $how[0] ) {
        $l = FST_Letters::get_or_create_for_order( wc_get_order( $id ) );
        FST_Letters::record_print( $l );
    }
    e2e( 'shipped' === wc_get_order( $id )->get_status(), "{$name}: letter printed and tracking number on the order: Shipped" );
    $pkg = null;
    foreach ( FST_Shipment::without_letters( FST_Shipment::get_by_order( $id ) ) as $row ) {
        $pkg = $row;
    }
    FST_Shipment::update( $pkg->id, array( 'status' => 'in_transit' ) );
    FST()->tracker->process_status_change_external( FST_Shipment::get( $pkg->id ), 'unknown', 'in_transit' );
    FST_Letters::mark_mailed( $l->id );
    FST_Shipment::update( $pkg->id, array( 'status' => 'delivered', 'delivered_date' => current_time( 'mysql' ) ) );
    FST()->tracker->process_status_change_external( FST_Shipment::get( $pkg->id ), 'in_transit', 'delivered' );
    e2e( 'shipped' === wc_get_order( $id )->get_status(), "{$name}: package delivered, the letter still in the mail: stays Shipped" );
    e2e( 3 === count( e2e_mail_to( $to ) ), "{$name}: so far three emails (package shipped, letter mailed, package delivered)" );
    e2e_final_scan( $l, 2 );
    e2e( 'shipped' === wc_get_order( $id )->get_status() && 4 === count( e2e_mail_to( $to ) ), "{$name}: the final local scan sends the fourth email; still Shipped" );
    e2e_hours_pass( $l, 26 );
    e2e( 'completed' === wc_get_order( $id )->get_status(), "{$name}: 24 hours after the final local scan: Completed" );
    $subjects = wp_list_pluck( e2e_mail_to( $to ), 'subject' );
    e2e( 2 === count( preg_grep( '/mailed your Blue Tang Sticker|post office has your Blue Tang Sticker/', $subjects ) ) && 2 === count( preg_grep( '/order #' . $id . '/', $subjects ) ), "{$name}: the package's two emails and the letter's two" );
    e2e( 4 + ( $wc_completed_on ? 1 : 0 ) === count( $subjects ), "{$name}: " . ( $wc_completed_on ? 'plus WooCommerce\'s "Completed order" email once, as a plain package order gets it (5 in all)' : 'four customer emails in all (WooCommerce\'s "Completed order" email is off on this site)' ) );
    FST_Letters::run_cron();
    e2e( count( $subjects ) === count( e2e_mail_to( $to ) ), "{$name}: nothing more on a later cron run" );
}

// ---------------------------------------------------------------------------
// 12. The reviews of 1 Dec: a counted letter stays delivered; a flagged
//     order waits for its letter; a forwarded letter is flagged; the
//     "Completed order" e-mail setting for an order with a package and a
//     letter (exactly four e-mails); Remove letter; the upgrade marker.
// ---------------------------------------------------------------------------
e2e( FST_Activator::LETTERS_SCHEMA === (string) get_option( 'fst_letters_schema' ) && (int) get_option( 'fst_letters_since' ) > 0, 'the upgrade left its two markers (letters table shape, when letters arrived)' );

$e2e_med_order = function () {
    list( $o, $item_ids, ) = e2e_named_order( array( array( 'Invented Medication 100 g', 1, 'other', false ), array( 'Blue Tang Sticker', 1, 'sticker', false ) ) );
    return array( $o, $item_ids, $o->get_billing_email(), $o->get_id() );
};
$e2e_track = function ( $id, array $tick ) {
    $added = FST()->order->add_tracking( array( 'order_id' => $id, 'tracking_number' => '1ZE2ER2' . str_pad( (string) $id, 11, '0', STR_PAD_LEFT ), 'carrier' => 'ups', 'line_item_ids' => $tick ) );
    return is_wp_error( $added ) ? null : FST_Shipment::get( $added['shipment_id'] );
};
$e2e_pkg = function ( $pkg, $from, $to_status ) {
    FST_Shipment::update( $pkg->id, array( 'status' => $to_status ) );
    FST()->tracker->process_status_change_external( FST_Shipment::get( $pkg->id ), $from, $to_status );
};

// (a) Counted once, then the days box is raised, then the package arrives.
list( $o, $item_ids, $to, $id ) = $e2e_med_order();
$l = FST_Letters::get_or_create_for_order( $o );
FST_Letters::record_print( $l );
$pkg = $e2e_track( $id, array( $item_ids[0] ) );
FST_Letters::update( $l->id, array( 'mailed_at' => $ago( 10.5 ), 'mailed_emailed_at' => $ago( 10.5 ) ) );
FST_Shipment::update( $l->shipment_id, array( 'status' => 'in_transit', 'last_checked' => current_time( 'mysql' ) ) );
FST_Letters::run_cron();
e2e( ! empty( FST_Letters::get( $l->id )->delivered_counted_at ) && 'shipped' === wc_get_order( $id )->get_status(), 'medication + sticker: the letter is counted after 10 days, the order waits for the package' );
$s = get_option( 'fst_letter_settings' );
$s['delivered_no_scan_days'] = 20;
update_option( 'fst_letter_settings', $s );
$e2e_pkg( $pkg, 'unknown', 'delivered' );
e2e( 'completed' === wc_get_order( $id )->get_status(), '... the days box is raised to 20, then the package is delivered: Completed (a counted letter stays delivered)' );
unset( $s['delivered_no_scan_days'] );
update_option( 'fst_letter_settings', $s );

// (b) Tracking with every line ticked and the package delivered before any letter is made.
list( $o, $item_ids, $to, $id ) = $e2e_med_order();
$pkg = $e2e_track( $id, $item_ids );
e2e( 'shipped' === wc_get_order( $id )->get_status(), 'sticker goes by letter, tracking with every line ticked, no letter yet: Shipped' );
$e2e_pkg( $pkg, 'unknown', 'delivered' );
e2e( 'shipped' === wc_get_order( $id )->get_status(), '... the package is delivered before any letter was made: the order waits (not Completed)' );
e2e( array( $item_ids[1] ) === FST_Letters::lines_waiting_for_a_letter( wc_get_order( $id ) ), '... its sticker line waits for a letter' );
$l = FST_Letters::get_or_create_for_order( wc_get_order( $id ) );
FST_Letters::record_print( $l );
FST_Letters::mark_mailed( $l->id );
e2e_final_scan( $l, 2 );
e2e_hours_pass( $l, 26 );
e2e( 'completed' === wc_get_order( $id )->get_status(), '... the letter is printed, mailed and counted: Completed, the same end as letter first' );

// (c) USPS forwards the letter after the last e-mail: the owner is told.
list( $o, , ) = e2e_named_order( array( array( 'Blue Tang Sticker', 1, 'sticker', false ) ) );
$to = $o->get_billing_email();
$l  = FST_Letters::get_or_create_for_order( $o );
FST_Letters::record_print( $l );
FST_Letters::mark_mailed( $l->id );
e2e_final_scan( $l, 3 );
$admin_before = e2e_mail_count( get_option( 'admin_email' ), 'needs a look' );
$GLOBALS['e2e_scans'][ $l->imb ][] = e2e_scan( current_time( 'timestamp' ) - HOUR_IN_SECONDS, '091', 'Phase 4c - PARS' );
FST_Shipment::update( $l->shipment_id, array( 'last_checked' => null ) );
FST_Letters::run_cron();
$fl = FST_Letters::get( $l->id );
e2e( 'exception' === FST_Shipment::get( $l->shipment_id )->status && 'exception' === $fl->flag, 'a forward / return scan after the last e-mail: Exception, and the letter is flagged for the owner' );
e2e( 1 === count( e2e_open_flags( array( (int) $o->get_id() ) ) ) && $admin_before + 1 === e2e_mail_count( get_option( 'admin_email' ), 'needs a look' ), '... in the admin notice and by one e-mail to the shop' );
e2e( 2 === count( e2e_mail_to( $to ) ), '... the customer is not written to' );
e2e_hours_pass( $l, 30 );
e2e( 'shipped' === wc_get_order( $o->get_id() )->get_status(), '... and the order does not complete by itself' );
FST_Letters::update( $l->id, array( 'flag_dismissed' => 1 ) );

// (d) A package and a sticker letter with "do not send the Completed order e-mail" ticked: exactly four.
$s = get_option( 'fst_letter_settings' );
$s['quiet_completed_with_package'] = 'yes';
update_option( 'fst_letter_settings', $s );
foreach ( array( 'the letter finishes last' => true, 'the package finishes last' => false ) as $name => $letter_last ) {
    list( $o, $item_ids, $to, $id ) = $e2e_med_order();
    $l = FST_Letters::get_or_create_for_order( $o );
    FST_Letters::record_print( $l );
    $pkg = $e2e_track( $id, array( $item_ids[0] ) );
    $e2e_pkg( $pkg, 'unknown', 'in_transit' );
    FST_Letters::mark_mailed( $l->id );
    if ( $letter_last ) {
        $e2e_pkg( $pkg, 'in_transit', 'delivered' );
    }
    e2e_final_scan( $l, 2 );
    e2e_hours_pass( $l, 26 );
    if ( ! $letter_last ) {
        e2e( 'shipped' === wc_get_order( $id )->get_status(), "setting ticked, {$name}: the letter counted, the order waits for the package" );
        $e2e_pkg( $pkg, 'in_transit', 'delivered' );
    }
    $subjects = wp_list_pluck( e2e_mail_to( $to ), 'subject' );
    e2e( 'completed' === wc_get_order( $id )->get_status() && 4 === count( $subjects ), "setting ticked, {$name}: Completed, and exactly four customer e-mails from the whole site (" . implode( ' | ', $subjects ) . ')' );
}
// ... a plain package order still gets WooCommerce's e-mail, and so does a by-hand change.
list( $o, $item_ids, $to, $id ) = $e2e_med_order();
$plain = wc_get_order( $id );
$plain->delete_meta_data( FST_Letters::STICKER_META );
$plain->save();
$pkg = $e2e_track( $id, $item_ids );
$e2e_pkg( $pkg, 'unknown', 'in_transit' );
$e2e_pkg( $pkg, 'in_transit', 'delivered' );
e2e( 'completed' === wc_get_order( $id )->get_status() && 2 + ( $wc_completed_on ? 1 : 0 ) === count( e2e_mail_to( $to ) ), 'setting ticked, an order with no letter: untouched (its two package e-mails' . ( $wc_completed_on ? ' and WooCommerce\'s "Completed order" e-mail' : '' ) . ')' );
unset( $s['quiet_completed_with_package'] );
update_option( 'fst_letter_settings', $s );

// (e) Remove letter: a label made by mistake no longer holds the order.
list( $o, $item_ids, $to, $id ) = $e2e_med_order();
$plain = wc_get_order( $id );
$plain->delete_meta_data( FST_Letters::STICKER_META ); // The sticker goes in the shop's own box.
$plain->save();
$pkg = $e2e_track( $id, $item_ids );
$l   = FST_Letters::get_or_create_for_order( wc_get_order( $id ) );
FST_Letters::record_print( $l );
$e2e_pkg( $pkg, 'unknown', 'delivered' );
e2e( 'shipped' === wc_get_order( $id )->get_status(), 'a letter label made by mistake on a box order: the order waits at Shipped after the box arrived' );
$mail_before = count( e2e_mail_to( $to ) );
e2e( true === FST_Letters::remove_unmailed( $l->id ) && 'voided' === FST_Letters::get( $l->id )->state, 'Remove letter: the barcode is voided' );
e2e( 'completed' === wc_get_order( $id )->get_status(), '... and the order completes (its box was delivered)' );
e2e( is_wp_error( FST_Letters::remove_unmailed( $fl->id ) ), 'a mailed letter cannot be removed' );

// (f) The words.
list( $o, , ) = e2e_named_order( array( array( 'Blue Tang Sticker', 2, 'sticker', false ) ) );
$plain = wc_get_order( $o->get_id() );
$plain->delete_meta_data( FST_Letters::STICKER_META ); // A sticker-only order bought in the shop: Misc does not flag it.
$plain->save();
$to = $o->get_billing_email();
$l  = FST_Letters::get_or_create_for_order( wc_get_order( $o->get_id() ) );
e2e( 'stickers' === $l->contents, 'a sticker-only order that is not flagged: the word is "stickers", not "letter"' );
FST_Letters::record_print( $l );
FST_Letters::mark_mailed( $l->id );
$mail = e2e_mail_to( $to );
e2e( 1 === count( $mail ) && "We've mailed your 2 stickers" === $mail[0]['subject'] && false !== strpos( $mail[0]['message'], 'at most one more update about this envelope' ), '... its e-mail says "your 2 stickers" and "at most one more update about this envelope"' );

echo $GLOBALS['e2e_fail'] ? "\n{$GLOBALS['e2e_fail']} FAILED\n" : "\nALL PASSED\n";
