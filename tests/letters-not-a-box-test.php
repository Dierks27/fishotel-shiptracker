<?php
/**
 * Plain-PHP test: a USPS letter (carrier `usps_letter`, ShipTracker 1.10.0)
 * is not a box.
 *
 * A letter is a wp_fst_shipments row with no order lines and no cost. Every
 * path that works out boxes must leave it out, and the package paths must
 * not take one in:
 *   (a) FST_Order::get_effective_shipments() ignores letter rows, so a
 *       letter on a fulfillment order does not hide the combined box;
 *   (b) describe_order_shipments() (REST GET /order/{id}/shipments, read by
 *       the label skill) lists letters under `letters`, never in `shipments`;
 *   (c) set_label_cost() refuses a letter, FST_Shipment::get_order_boxes()
 *       skips it, add-tracking refuses carrier usps_letter, and only a
 *       `usps` shipment is ever promoted to EasyPost;
 *   and removing a letter's shipment row voids its letter, so no orphan
 *   letter is left behind.
 *
 *   php tests/letters-not-a-box-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

require_once ABSPATH . 'includes/carriers/class-fst-carrier-usps-letter.php';
require_once ABSPATH . 'includes/letters/class-fst-letters.php';
require_once ABSPATH . 'includes/class-fst-easypost.php';
require_once ABSPATH . 'includes/class-fst-tracker.php';

$wpdb = new FST_Test_WPDB();

/**
 * A shipment row straight into the fake table.
 */
function fst_test_ship( $order_id, $tracking, $carrier, array $line_item_ids = null, $status = 'in_transit' ) {
    return FST_Shipment::create( array(
        'order_id'        => $order_id,
        'tracking_number' => $tracking,
        'carrier'         => $carrier,
        'status'          => $status,
        'line_item_ids'   => null === $line_item_ids ? null : wp_json_encode( $line_item_ids ),
    ) );
}

/** Carriers of a list of rows / summaries. */
function fst_test_carriers( $rows ) {
    $out = array();
    foreach ( (array) $rows as $row ) {
        $row   = (array) $row;
        $out[] = $row['carrier'];
    }
    return $out;
}

$letter_imb = '0031090000000000000155555012345'; // Invented: test MID 900000000, serial 1, ZIP 55555.

// A fulfillment order (600) whose two source orders (601, 602) went in one UPS box.
$fst_test_orders[601] = new WC_Order( 601, array( 61 ), array( '_fishotel_fulfilled_by_order' => '600' ) );
$fst_test_orders[602] = new WC_Order( 602, array( 62 ), array( '_fishotel_fulfilled_by_order' => '600' ) );
$fst_test_orders[600] = new WC_Order( 600, array( 90 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '601,602' ), 'fulfillment' );
fst_test_ship( 601, '1ZTESTBOX0000000001', 'ups', array( 61 ) );
fst_test_ship( 602, '1ZTESTBOX0000000001', 'ups', array( 62 ) );

$service = new FST_Order();

echo "(a) get_effective_shipments() ignores letters\n";
fst_assert_same( array( 'ups' ), fst_test_carriers( $service->get_effective_shipments( 600 ) ), 'fulfillment with no letter: the combined box shows' );

// A sticker letter lands on the fulfillment order itself.
$letter_on_fulfillment = fst_test_ship( 600, $letter_imb, 'usps_letter', null, 'label_created' );
fst_assert_same( array( 'ups' ), fst_test_carriers( $service->get_effective_shipments( 600 ) ), 'a letter on the fulfillment order does not hide the combined box' );

// A plain order with a letter only, then a letter and a box.
$fst_test_orders[700] = new WC_Order( 700, array( 71, 72 ) );
fst_test_ship( 700, '0031090000000000000255555012345', 'usps_letter', null, 'in_transit' );
fst_assert_same( array(), fst_test_carriers( $service->get_effective_shipments( 700 ) ), 'an order with only a letter has no shipments to show as boxes' );
fst_test_ship( 700, '1ZTESTBOX0000000002', 'ups', array( 71 ) );
fst_assert_same( array( 'ups' ), fst_test_carriers( $service->get_effective_shipments( 700 ) ), 'letter + box: only the box' );

echo "\n(b) describe_order_shipments(): letters under their own key\n";
$described = $service->describe_order_shipments( 700 );
fst_assert_same( false, is_wp_error( $described ), 'order 700 described' );
fst_assert_same( array( 'ups' ), fst_test_carriers( is_array( $described ) ? $described['shipments'] : array() ), 'shipments[] holds the box only' );
fst_assert_same( true, is_array( $described ) && isset( $described['letters'] ) && is_array( $described['letters'] ), 'a `letters` key is returned' );
$letters = is_array( $described ) && isset( $described['letters'] ) ? (array) $described['letters'] : array();
fst_assert_same( array( 'usps_letter' ), fst_test_carriers( $letters ), 'letters[] holds the letter' );
fst_assert_same( false, isset( $letters[0] ) && array_key_exists( 'label_cost', (array) $letters[0] ), 'a letter has no label cost field' );
fst_assert_same( false, is_array( $described ) && $described['line_items'][1]['covered'], 'the letter covers no line item' );

$described = $service->describe_order_shipments( 600 );
fst_assert_same( array( 'ups' ), fst_test_carriers( is_array( $described ) ? $described['shipments'] : array() ), 'fulfillment: shipments[] is the combined box' );
fst_assert_same( array( 'usps_letter' ), fst_test_carriers( is_array( $described ) && isset( $described['letters'] ) ? $described['letters'] : array() ), 'fulfillment: its own letter under letters[]' );

// A letter on a source order shows under that source's letters, not its shipments.
fst_test_ship( 601, '0031090000000000000355555012345', 'usps_letter', null, 'in_transit' );
$described = $service->describe_order_shipments( 600 );
$source    = is_array( $described ) ? $described['source_orders'][0] : array( 'shipments' => array() );
fst_assert_same( array( 'ups' ), fst_test_carriers( $source['shipments'] ), 'source order: shipments[] is the box only' );
fst_assert_same( array( 'usps_letter' ), fst_test_carriers( isset( $source['letters'] ) ? $source['letters'] : array() ), 'source order: the letter under letters[]' );

echo "\n(c) a letter has no cost, is no box, cannot be added as tracking, never goes to EasyPost\n";
fst_assert_error( $service->set_label_cost( $letter_on_fulfillment, array( 'label_cost' => '0.73' ) ), 'fst_letter_not_box', 'set_label_cost refuses a letter' );
fst_assert_error( $service->set_label_cost( $letter_on_fulfillment, array( 'materials' => array( 'lines' => array() ) ) ), 'fst_letter_not_box', 'set_label_cost refuses materials on a letter' );
$letter_row = $wpdb->row( 'wp_fst_shipments', $letter_on_fulfillment );
fst_assert_same( null, $letter_row['label_cost'], 'nothing was written on the letter row' );

fst_assert_same( array( 'ups' ), array_map( function ( $box ) { return $box['carrier']; }, FST_Shipment::get_order_boxes( array( 700 ) ) ), 'get_order_boxes() skips the letter' );
fst_assert_same( array( 'ups' ), array_map( function ( $box ) { return $box['carrier']; }, FST_Shipment::get_order_boxes( array( 600, 601, 602 ) ) ), 'get_order_boxes() on a combined box: one box, no letters' );

fst_assert_error(
    FST_Order::normalize_add_tracking_args( array( 'order_id' => 700, 'tracking_number' => '0031090000000000000455555012345', 'carrier' => 'usps_letter', 'line_item_ids' => array( 72 ) ) ),
    'fst_invalid_carrier',
    'add-tracking refuses carrier usps_letter'
);
fst_assert_error(
    FST_Order::normalize_add_tracking_args( array( 'order_id' => 700, 'tracking_number' => '0031090000000000000455555012345', 'carrier' => ' USPS_LETTER ', 'line_item_ids' => array( 72 ) ) ),
    'fst_invalid_carrier',
    'add-tracking refuses usps_letter in any letter case'
);
$ok = FST_Order::normalize_add_tracking_args( array( 'order_id' => 700, 'tracking_number' => '9400100000000000000001', 'carrier' => 'usps', 'line_item_ids' => array( 72 ) ) );
fst_assert_same( 'usps', is_array( $ok ) ? $ok['carrier'] : $ok, 'add-tracking still takes usps' );
$ok = FST_Order::normalize_add_tracking_args( array( 'order_id' => 700, 'tracking_number' => '1ZTESTBOX0000000009', 'carrier' => 'auto', 'line_item_ids' => array( 72 ) ) );
fst_assert_same( 'ups', is_array( $ok ) ? $ok['carrier'] : $ok, 'add-tracking still auto-detects ups' );

// EasyPost: configured, but a letter (or any non-usps row) is never sent to it.
$fst_test_options['fst_easypost_production_key'] = 'EZTEST-not-a-real-key';
$fst_test_options['fst_easypost_test_mode']      = 'no';
$promote = new ReflectionMethod( 'FST_Tracker', 'maybe_promote_to_easypost' );
$promote->setAccessible( true );
foreach ( array( 'usps_letter', 'ups' ) as $carrier ) {
    $row = (object) array( 'id' => 999, 'order_id' => 700, 'tracking_number' => $letter_imb, 'carrier' => $carrier, 'status' => 'in_transit' );
    try {
        $result = $promote->invoke( new FST_Tracker(), $row );
    } catch ( Throwable $e ) {
        $result = 'reached EasyPost: ' . $e->getMessage();
    }
    fst_assert_error( $result, 'fst_easypost_not_usps', "a {$carrier} shipment is never promoted to EasyPost" );
}
unset( $fst_test_options['fst_easypost_production_key'], $fst_test_options['fst_easypost_test_mode'] );

echo "\nRemoving a letter's shipment row voids the letter\n";
$wpdb->insert( 'wp_fst_letters', array( 'shipment_id' => $letter_on_fulfillment, 'order_id' => 600, 'imb' => $letter_imb, 'state' => 'active', 'flag' => '' ) );
$letter_id = $wpdb->insert_id;
$box_id    = fst_test_ship( 702, '1ZTESTBOX0000000003', 'ups', array( 1 ) );
$wpdb->insert( 'wp_fst_letters', array( 'shipment_id' => 4242, 'order_id' => 702, 'imb' => 'untouched', 'state' => 'active', 'flag' => '' ) );
$other_id = $wpdb->insert_id;
FST_Shipment::delete( $letter_on_fulfillment );
$letter = $wpdb->row( 'wp_fst_letters', $letter_id );
fst_assert_same( 'voided', $letter['state'], 'the letter is voided with its shipment row' );
FST_Shipment::delete( $box_id );
$other = $wpdb->row( 'wp_fst_letters', $other_id );
fst_assert_same( 'active', $other['state'], 'removing a box touches no letter' );

fst_test_finish();
