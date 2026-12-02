<?php
/**
 * Plain-PHP test: what a USPS letter does to the WooCommerce order status
 * (the owner's rule, 30 Nov 2026).
 *
 *   1. A letter covers its own order's sticker lines (line_item_ids = the
 *      Sticker giveaway's sticker lines of that order), so it counts toward
 *      coverage like a box does for those lines.
 *   2. The FIRST print of a letter's label applies the coverage rule that
 *      adding tracking already uses: every line covered (boxes + this
 *      letter) and the order is Processing → Shipped (never Completed),
 *      with a note; otherwise the status is left alone and a short note
 *      says the sticker letter was printed and other items are not marked
 *      shipped yet. A reprint changes nothing.
 *   3. USPS gives a stamped letter no "delivered" scan. A letter counts as
 *      delivered 24 hours after its final local scan (the sort at the
 *      customer's own post office), if no later scan came in; a later scan
 *      restarts the 24 hours, a forward / return scan stops it. Then the
 *      existing Auto-Complete rule runs unchanged: Completed only when
 *      EVERY line is in a delivered shipment (boxes delivered, letters past
 *      their 24 hours), and for a letter only from Processing / Shipped.
 *   4. A letter voided or removed after the order went Shipped leaves the
 *      status alone and adds a note.
 *   5. Boxes keep their rules: a delivered box with no item list still
 *      covers its whole order; a letter with no item list covers nothing.
 *
 *   php tests/letters-status-test.php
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

/** Call a static method that may not exist yet (the test then fails, it does not stop). */
function fst_st_call( $class, $method, array $args = array(), $missing = '(missing)' ) {
    if ( ! method_exists( $class, $method ) ) {
        echo "  -- {$class}::{$method}() does not exist\n";
        return $missing;
    }
    $ref = new ReflectionMethod( $class, $method );
    if ( ! $ref->isPublic() ) {
        echo "  -- {$class}::{$method}() is not public\n";
        return $missing;
    }
    return $ref->isStatic() ? $ref->invokeArgs( null, $args ) : $ref->invokeArgs( new $class(), $args );
}

/** A shipment row straight into the fake table. */
function fst_st_ship( $order_id, $tracking, $carrier, $line_item_ids, $status ) {
    return FST_Shipment::create( array(
        'order_id'        => $order_id,
        'tracking_number' => $tracking,
        'carrier'         => $carrier,
        'status'          => $status,
        'line_item_ids'   => null === $line_item_ids ? null : wp_json_encode( $line_item_ids ),
    ) );
}

/** A letter row (wp_fst_letters) for a letter shipment. */
function fst_st_letter( $shipment_id, $order_id, array $extra = array() ) {
    global $wpdb;
    $wpdb->insert( 'wp_fst_letters', array_merge( array(
        'shipment_id'          => $shipment_id,
        'order_id'             => $order_id,
        'imb'                  => 'IMB-' . $shipment_id,
        'contents'             => 'sticker',
        'state'                => 'active',
        'flag'                 => '',
        'print_count'          => 0,
        'label_printed_at'     => null,
        'mailed_at'            => null,
        'final_scan_at'        => null,
        'delivered_counted_at' => null,
    ), $extra ) );
    return FST_Letters::get( $wpdb->insert_id );
}

/** An order: item id => kind ('sticker', 'extra', 'med', 'fish'). */
function fst_st_order( $id, array $items, $status = 'processing' ) {
    global $fst_test_orders;
    $order = new WC_Order( $id, array_keys( $items ), array( FST_Letters::STICKER_META => '1' ), $status );
    foreach ( $items as $item_id => $kind ) {
        if ( 'sticker' === $kind ) {
            $order->item_meta[ $item_id ] = array( '_fh_sticker' => 'free' );
        } elseif ( 'extra' === $kind ) {
            $order->item_meta[ $item_id ] = array( '_fh_sticker' => 'extra' );
        }
    }
    $fst_test_orders[ $id ] = $order;
    return $order;
}

function fst_st_last_note( $order ) {
    $all = array_merge( $order->notes, $order->status_notes );
    return $all ? (string) end( $all ) : '';
}

$fst_test_options['fst_auto_complete_orders'] = '1';

// ---------------------------------------------------------------------------
echo "1. A letter covers its order's sticker lines\n";
// ---------------------------------------------------------------------------
$o = fst_st_order( 800, array( 801 => 'med', 802 => 'sticker', 803 => 'extra', 804 => 'fish' ) );
$o->item_products[804] = array( 5550, 0 );
fst_assert_same( array( 802, 803 ), fst_st_call( 'FST_Letters', 'sticker_line_item_ids', array( $o ) ), 'the Sticker giveaway lines (free + paid add-on) are the sticker lines' );
$fst_test_options['fishotel_sticker_giveaway_settings'] = array( 'sticker_product_ids' => array( 5550 ) );
fst_assert_same( array( 802, 803, 804 ), fst_st_call( 'FST_Letters', 'sticker_line_item_ids', array( $o ) ), 'a sticker design bought as a product (in the giveaway pool) is a sticker line too' );
unset( $fst_test_options['fishotel_sticker_giveaway_settings'] );
$fields = fst_st_call( 'FST_Letters', 'letter_shipment_fields', array( $o, '0031090000000000000155555012345' ), array() );
fst_assert_same( '[802,803]', is_array( $fields ) && isset( $fields['line_item_ids'] ) ? $fields['line_item_ids'] : null, 'the letter shipment row lists the sticker lines as its line_item_ids' );
fst_assert_same( 'usps_letter', is_array( $fields ) && isset( $fields['carrier'] ) ? $fields['carrier'] : null, '... and is a usps_letter row in Label Created' );
$none = fst_st_order( 805, array( 806 => 'med' ) );
$fields = fst_st_call( 'FST_Letters', 'letter_shipment_fields', array( $none, '0031090000000000000255555012345' ), array() );
fst_assert_same( '[]', is_array( $fields ) && isset( $fields['line_item_ids'] ) ? $fields['line_item_ids'] : null, 'an order with no sticker line: the letter covers nothing (an empty list, never NULL = "everything")' );

// ---------------------------------------------------------------------------
echo "\n2. First print: Shipped only when every line is covered\n";
// ---------------------------------------------------------------------------
// Sticker-only order: the letter covers everything.
$o = fst_st_order( 810, array( 811 => 'sticker', 812 => 'extra' ) );
$s = fst_st_ship( 810, 'IMB810', 'usps_letter', array( 811, 812 ), 'label_created' );
$l = fst_st_letter( $s, 810 );
fst_assert_same( true, fst_st_call( 'FST_Letters', 'record_print', array( $l ) ), 'the first print is the first print' );
fst_assert_same( 'shipped', $o->get_status(), 'sticker-only order: Processing → Shipped at the first print' );
fst_assert_same( 1, preg_match( '/printed/i', fst_st_last_note( $o ) ), '... with a note that says the label was printed' );
$row = $wpdb->row( 'wp_fst_letters', $l->id );
fst_assert_same( 1, (int) $row['print_count'], 'print count 1' );
$notes_before = count( $o->notes ) + count( $o->status_notes );
$o->set_status( 'processing' ); // Even if someone moved it back, a reprint does nothing.
fst_assert_same( false, fst_st_call( 'FST_Letters', 'record_print', array( FST_Letters::get( $l->id ) ) ), 'a reprint is not a first print' );
fst_assert_same( 'processing', $o->get_status(), 'a reprint changes no status' );
fst_assert_same( $notes_before, count( $o->notes ) + count( $o->status_notes ), 'a reprint adds no note' );
$row = $wpdb->row( 'wp_fst_letters', $l->id );
fst_assert_same( 2, (int) $row['print_count'], 'print count 2' );

// Medication the supplier ships itself + the sticker: not every line is covered.
$o = fst_st_order( 820, array( 821 => 'med', 822 => 'sticker' ) );
$s = fst_st_ship( 820, 'IMB820', 'usps_letter', array( 822 ), 'label_created' );
$l = fst_st_letter( $s, 820 );
fst_st_call( 'FST_Letters', 'record_print', array( $l ) );
fst_assert_same( 'processing', $o->get_status(), 'medication not covered by any shipment: the status is left alone' );
fst_assert_same( 1, preg_match( '/sticker letter.*printed.*will be marked Shipped when the rest of the order has a tracking number/i', fst_st_last_note( $o ) ), '... with a note: sticker letter printed, Shipped when the rest of the order has a tracking number' );

// Fish in a box already + the sticker by letter: everything covered.
$o = fst_st_order( 830, array( 831 => 'fish', 832 => 'sticker' ) );
fst_st_ship( 830, '1ZTESTBOX0000000830', 'ups', array( 831 ), 'in_transit' );
$s = fst_st_ship( 830, 'IMB830', 'usps_letter', array( 832 ), 'label_created' );
$l = fst_st_letter( $s, 830 );
fst_st_call( 'FST_Letters', 'record_print', array( $l ) );
fst_assert_same( 'shipped', $o->get_status(), 'box covers the fish, the letter the sticker: Shipped at print' );

// The letter now counts for the box path too (adding tracking uses the same coverage).
$o = fst_st_order( 835, array( 836 => 'fish', 837 => 'sticker' ) );
fst_st_ship( 835, 'IMB835', 'usps_letter', array( 837 ), 'label_created' );
fst_st_ship( 835, '1ZTESTBOX0000000835', 'ups', array( 836 ), 'unknown' );
fst_assert_same( true, fst_st_call( 'FST_Order', 'is_order_fully_shipped', array( $o ) ), 'coverage (the rule add-tracking uses) counts the letter for its sticker line' );

// Not Processing: left alone.
$o = fst_st_order( 840, array( 841 => 'sticker' ), 'on-hold' );
$s = fst_st_ship( 840, 'IMB840', 'usps_letter', array( 841 ), 'label_created' );
fst_st_call( 'FST_Letters', 'record_print', array( fst_st_letter( $s, 840 ) ) );
fst_assert_same( 'on-hold', $o->get_status(), 'an On hold order is left On hold (like adding tracking)' );
$o = fst_st_order( 845, array( 846 => 'sticker' ), 'refunded' );
$s = fst_st_ship( 845, 'IMB845', 'usps_letter', array( 846 ), 'label_created' );
fst_st_call( 'FST_Letters', 'record_print', array( fst_st_letter( $s, 845 ) ) );
fst_assert_same( 'refunded', $o->get_status(), 'a refunded order is never moved' );
fst_assert_same( 0, preg_match( '/completed/i', implode( ' ', $fst_test_orders[810]->status_notes ) ), 'printing never says Completed' );

// ---------------------------------------------------------------------------
echo "\n3. A letter counts as delivered 24 hours after its final local scan\n";
// ---------------------------------------------------------------------------
$scan = function ( $opcode, $time ) {
    return array( 'opcode' => $opcode, 'mail_phase' => '', 'timestamp' => strtotime( $time . ' UTC' ), 'event_time' => $time, 'location' => '', 'raw' => array() );
};
fst_assert_same( '2026-11-30 14:14:00', fst_st_call( 'FST_Carrier_USPS_Letter', 'final_scan_time', array( array( $scan( '891', '2026-11-28 09:00:00' ), $scan( '898', '2026-11-30 14:14:00' ) ) ) ), 'final local scan = the DPS sort' );
fst_assert_same( '2026-11-30 20:00:00', fst_st_call( 'FST_Carrier_USPS_Letter', 'final_scan_time', array( array( $scan( '891', '2026-11-28 09:00:00' ), $scan( '898', '2026-11-30 14:14:00' ), $scan( '894', '2026-11-30 20:00:00' ) ) ) ), 'a later scan restarts the 24 hours' );
fst_assert_same( '', fst_st_call( 'FST_Carrier_USPS_Letter', 'final_scan_time', array( array( $scan( '891', '2026-11-28 09:00:00' ), $scan( '898', '2026-11-30 14:14:00' ), $scan( '089', '2026-12-01 08:00:00' ) ) ) ), 'a forward / return scan stops it' );
fst_assert_same( '', fst_st_call( 'FST_Carrier_USPS_Letter', 'final_scan_time', array( array( $scan( '891', '2026-11-28 09:00:00' ), $scan( '894', '2026-11-29 09:00:00' ) ) ) ), 'not at the local post office yet: no final scan' );

fst_assert_same( '2026-12-01 14:14:00', fst_st_call( 'FST_Letters', 'complete_at', array( '2026-11-30 14:14:00' ) ), 'completes 24 hours after the final local scan' );
fst_assert_same( false, fst_st_call( 'FST_Letters', 'counts_as_delivered', array( 'likely_delivered', '2026-11-30 14:14:00', '2026-12-01 14:13:59' ) ), 'one second short of 24 hours: not yet' );
fst_assert_same( true, fst_st_call( 'FST_Letters', 'counts_as_delivered', array( 'likely_delivered', '2026-11-30 14:14:00', '2026-12-01 14:14:00' ) ), '24 hours on: counts as delivered' );
fst_assert_same( true, fst_st_call( 'FST_Letters', 'counts_as_delivered', array( 'out_for_delivery', '2026-11-30 14:14:00', '2026-12-02 09:00:00' ) ), '"At local post office" for 24 hours also counts' );
fst_assert_same( false, fst_st_call( 'FST_Letters', 'counts_as_delivered', array( 'exception', '2026-11-30 14:14:00', '2026-12-05 09:00:00' ) ), 'forwarded or returned, an Exception, never counts' );
fst_assert_same( false, fst_st_call( 'FST_Letters', 'counts_as_delivered', array( 'in_transit', '', '2026-12-05 09:00:00' ) ), 'no final local scan: never' );
fst_assert_same(
    'Final local scan 11-30-26 2:14 PM (post office time) — completes 12-01-26 2:14 PM',
    fst_st_call( 'FST_Letters', 'completion_line', array( '2026-11-30 14:14:00', '2026-12-01 09:00:00', true ) ),
    'the letter box says it plainly'
);
fst_assert_same(
    'Final local scan 11-30-26 2:14 PM (post office time) — counted as delivered 12-01-26 2:14 PM',
    fst_st_call( 'FST_Letters', 'completion_line', array( '2026-11-30 14:14:00', '2026-12-01 15:00:00', true ) ),
    'after the 24 hours'
);
fst_assert_same(
    'Final local scan 11-30-26 2:14 PM (post office time) — counts as delivered 12-01-26 2:14 PM (Auto-Complete Orders is off)',
    fst_st_call( 'FST_Letters', 'completion_line', array( '2026-11-30 14:14:00', '2026-12-01 09:00:00', false ) ),
    'with Auto-Complete Orders off'
);

// ---------------------------------------------------------------------------
echo "\n4. Auto-complete: every line delivered, letters past their 24 hours\n";
// ---------------------------------------------------------------------------
$fst_test_now = '2026-12-01 15:00:00';
$delivered = new ReflectionMethod( 'FST_Tracker', 'is_order_fully_delivered' );
$delivered->setAccessible( true );
$tracker = new FST_Tracker();

$o   = fst_st_order( 850, array( 851 => 'fish', 852 => 'sticker' ), 'shipped' );
fst_st_ship( 850, '1ZTESTBOX0000000850', 'ups', array( 851 ), 'delivered' );
$ls  = fst_st_ship( 850, 'IMB850', 'usps_letter', array( 852 ), 'likely_delivered' );
$l   = fst_st_letter( $ls, 850, array( 'final_scan_at' => '2026-11-30 16:00:00', 'mailed_at' => '2026-11-28 10:00:00' ) );
fst_assert_same( false, $delivered->invoke( $tracker, $o ), 'box delivered, letter 23 hours after its final scan: not every line delivered yet' );
$wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => '2026-11-30 14:14:00' ), array( 'id' => $l->id ) );
fst_assert_same( true, $delivered->invoke( $tracker, $o ), 'letter 24+ hours after its final scan: every line delivered' );
FST_Shipment::update( $ls, array( 'status' => 'exception' ) );
fst_assert_same( false, $delivered->invoke( $tracker, $o ), 'letter forwarded / returned: its sticker line is not delivered' );
FST_Shipment::update( $ls, array( 'status' => 'likely_delivered' ) );

// A letter with no item list never stands for the whole order.
$o2 = fst_st_order( 860, array( 861 => 'fish' ), 'shipped' );
fst_st_ship( 860, '1ZTESTBOX0000000860', 'ups', array( 861 ), 'in_transit' );
$ls2 = fst_st_ship( 860, 'IMB860', 'usps_letter', null, 'likely_delivered' );
fst_st_letter( $ls2, 860, array( 'final_scan_at' => '2026-11-29 10:00:00' ) );
fst_assert_same( false, $delivered->invoke( $tracker, $o2 ), 'a letter with no item list covers nothing (the box is still on its way)' );
// Boxes keep their rule.
$o3 = fst_st_order( 865, array( 866 => 'fish', 867 => 'fish' ), 'shipped' );
fst_st_ship( 865, '1ZTESTBOX0000000865', 'ups', null, 'delivered' );
fst_assert_same( true, $delivered->invoke( $tracker, $o3 ), 'a delivered box with no item list still covers its whole order (unchanged)' );

// The cron step for one letter.
fst_assert_same( 'completed', fst_st_call( 'FST_Letters', 'count_delivered', array( FST_Letters::get( $l->id ) ) ), 'cron: the letter counts as delivered and the order completes' );
fst_assert_same( 'completed', $o->get_status(), 'fish delivered + sticker letter past 24 hours: Completed' );
fst_assert_same( 1, preg_match( '/24 hours/', fst_st_last_note( $o ) ), '... with a note that says why' );
$row = $wpdb->row( 'wp_fst_letters', $l->id );
fst_assert_same( '2026-12-01 14:14:00', $row['delivered_counted_at'], 'the moment it counted is kept (final scan + 24 hours)' );

// Sticker-only order, Shipped since print.
$o = fst_st_order( 870, array( 871 => 'sticker' ), 'shipped' );
$ls = fst_st_ship( 870, 'IMB870', 'usps_letter', array( 871 ), 'likely_delivered' );
$l  = fst_st_letter( $ls, 870, array( 'final_scan_at' => '2026-11-30 10:00:00' ) );
fst_assert_same( 'completed', fst_st_call( 'FST_Letters', 'count_delivered', array( $l ) ), 'sticker-only: completes 24 hours after the final local scan' );
fst_assert_same( 'completed', $o->get_status(), 'sticker-only order Completed' );

// Medication not covered: no Completed.
$o = fst_st_order( 880, array( 881 => 'med', 882 => 'sticker' ), 'processing' );
$ls = fst_st_ship( 880, 'IMB880', 'usps_letter', array( 882 ), 'likely_delivered' );
$l  = fst_st_letter( $ls, 880, array( 'final_scan_at' => '2026-11-30 10:00:00' ) );
fst_assert_same( 'partial', fst_st_call( 'FST_Letters', 'count_delivered', array( $l ) ), 'medication not in any shipment: not every line delivered' );
fst_assert_same( 'processing', $o->get_status(), '... the order stays Processing' );

// Only from Processing / Shipped; only with Auto-Complete on.
$o = fst_st_order( 890, array( 891 => 'sticker' ), 'on-hold' );
$ls = fst_st_ship( 890, 'IMB890', 'usps_letter', array( 891 ), 'likely_delivered' );
fst_st_call( 'FST_Letters', 'count_delivered', array( fst_st_letter( $ls, 890, array( 'final_scan_at' => '2026-11-30 10:00:00' ) ) ) );
fst_assert_same( 'on-hold', $o->get_status(), 'On hold stays On hold' );
$fst_test_options['fst_auto_complete_orders'] = '0';
$o = fst_st_order( 895, array( 896 => 'sticker' ), 'shipped' );
$ls = fst_st_ship( 895, 'IMB895', 'usps_letter', array( 896 ), 'likely_delivered' );
fst_st_call( 'FST_Letters', 'count_delivered', array( fst_st_letter( $ls, 895, array( 'final_scan_at' => '2026-11-30 10:00:00' ) ) ) );
fst_assert_same( 'shipped', $o->get_status(), 'Auto-Complete Orders off: stays Shipped' );
$fst_test_options['fst_auto_complete_orders'] = '1';

// Not yet 24 hours: the cron step does nothing.
$o = fst_st_order( 897, array( 898 => 'sticker' ), 'shipped' );
$ls = fst_st_ship( 897, 'IMB897', 'usps_letter', array( 898 ), 'out_for_delivery' );
fst_assert_same( 'not_yet', fst_st_call( 'FST_Letters', 'count_delivered', array( fst_st_letter( $ls, 897, array( 'final_scan_at' => '2026-12-01 09:00:00' ) ) ) ), 'final scan 6 hours ago: not yet' );
fst_assert_same( 'shipped', $o->get_status(), '... still Shipped' );

// ---------------------------------------------------------------------------
echo "\n5. A letter voided after the order went Shipped\n";
// ---------------------------------------------------------------------------
$o = fst_st_order( 900, array( 901 => 'sticker' ), 'shipped' );
$ls = fst_st_ship( 900, 'IMB900', 'usps_letter', array( 901 ), 'label_created' );
fst_st_letter( $ls, 900 );
FST_Shipment::delete( $ls );
fst_assert_same( 'shipped', $o->get_status(), 'removing the letter leaves the order Shipped' );
fst_assert_same( 1, preg_match( '/voided.*left/i', fst_st_last_note( $o ) ), '... and notes it' );
$o = fst_st_order( 905, array( 906 => 'sticker' ), 'processing' );
$ls = fst_st_ship( 905, 'IMB905', 'usps_letter', array( 906 ), 'label_created' );
fst_st_letter( $ls, 905 );
$notes = count( $o->notes );
FST_Shipment::delete( $ls );
fst_assert_same( $notes, count( $o->notes ), 'an order that never went Shipped gets no such note' );

fst_test_finish();
