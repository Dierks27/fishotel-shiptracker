<?php
/**
 * Plain-PHP test for "a shipping cost that waits for its tracking number"
 * (1.10.2): a supplier tells the shop what shipping costs when the order is
 * placed and sends the tracking number later. The cost is kept on the order
 * (FST_Waiting_Cost, order meta) until a box takes it.
 *
 *   php tests/waiting-cost-test.php
 *
 * Covers: reading the amount and the source; set / change / remove with the
 * notes and the fst_waiting_cost_saved hook; the two ship-mode refusals;
 * add_tracking() with and without use_waiting_cost (one box, one cost on a
 * fan-out, refusals that write nothing); set_label_cost() with
 * use_waiting_cost; the fst_tracking_added hook; GET /order/{id}/shipments;
 * the REST statuses; the Analytics block.
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

/**
 * The in-memory $wpdb plus the two query shapes the cost report uses: the
 * boxes shipped (`SELECT DISTINCT tracking_number …`, no date range here)
 * and `… WHERE column IN (…)`.
 */
class FST_Test_Report_WPDB extends FST_Test_WPDB {
    public function get_col( $sql ) {
        $sql = trim( preg_replace( '/\s+/', ' ', $sql ) );
        if ( 0 !== strpos( $sql, 'SELECT DISTINCT tracking_number FROM wp_fst_shipments' ) ) {
            throw new Exception( 'FST_Test_Report_WPDB cannot run: ' . $sql );
        }
        $found = array();
        foreach ( isset( $this->tables['wp_fst_shipments'] ) ? $this->tables['wp_fst_shipments'] : array() as $row ) {
            if ( ! in_array( $row['status'], array( 'unknown', 'label_created' ), true ) && 'usps_letter' !== $row['carrier'] ) {
                $found[ $row['tracking_number'] ] = $row['tracking_number'];
            }
        }
        return array_values( $found );
    }

    public function get_results( $sql ) {
        $flat = trim( preg_replace( '/\s+/', ' ', $sql ) );
        if ( ! preg_match( '/^SELECT .+? FROM (\w+) WHERE (\w+) IN \(([^)]*)\)/', $flat, $m ) ) {
            return parent::get_results( $sql );
        }
        $values = array();
        foreach ( explode( ',', $m[3] ) as $value ) {
            $values[] = strtolower( trim( trim( $value ), "'" ) );
        }
        $objects = array();
        foreach ( isset( $this->tables[ $m[1] ] ) ? $this->tables[ $m[1] ] : array() as $row ) {
            if ( ! in_array( strtolower( (string) $row[ $m[2] ] ), $values, true ) ) {
                continue;
            }
            if ( false !== strpos( $flat, "carrier != 'usps_letter'" ) && 'usps_letter' === $row['carrier'] ) {
                continue;
            }
            $objects[] = (object) $row;
        }
        return $objects;
    }
}

// What the REST layer needs, and no more.
class WP_REST_Response {
    public $data;
    public $status;

    public function __construct( $data = null, $status = 200 ) {
        $this->data   = $data;
        $this->status = $status;
    }

    public function get_data() {
        return $this->data;
    }

    public function get_status() {
        return $this->status;
    }
}

class FST_Test_Request implements ArrayAccess {
    private $params;
    private $url;

    public function __construct( array $url, array $params ) {
        $this->url    = $url;
        $this->params = $params;
    }

    public function has_param( $key ) {
        return array_key_exists( $key, $this->params );
    }

    public function get_param( $key ) {
        return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
    }

    #[\ReturnTypeWillChange]
    public function offsetExists( $key ) {
        return isset( $this->url[ $key ] );
    }

    #[\ReturnTypeWillChange]
    public function offsetGet( $key ) {
        return $this->url[ $key ];
    }

    #[\ReturnTypeWillChange]
    public function offsetSet( $key, $value ) {
        $this->url[ $key ] = $value;
    }

    #[\ReturnTypeWillChange]
    public function offsetUnset( $key ) {
        unset( $this->url[ $key ] );
    }
}

require_once ABSPATH . 'includes/class-fst-waiting-cost.php';
require_once ABSPATH . 'includes/class-fst-rest-api.php';

$wpdb = new FST_Test_Report_WPDB();

$fst_test_options['fst_label_sources'] = array( 'Partner A', 'Partner B', 'EverythingAquatic' );

$service = new FST_Order();

/** The shipment rows of a tracking number, straight from the table. */
function fst_test_rows_of( $tracking_number ) {
    global $wpdb;
    $rows = array();
    foreach ( isset( $wpdb->tables['wp_fst_shipments'] ) ? $wpdb->tables['wp_fst_shipments'] : array() as $row ) {
        if ( $row['tracking_number'] === $tracking_number ) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/** The last entry of a list. */
function fst_test_last( array $list ) {
    return empty( $list ) ? null : $list[ count( $list ) - 1 ];
}

/** How many shipment rows exist. */
function fst_test_row_count() {
    global $wpdb;
    return isset( $wpdb->tables['wp_fst_shipments'] ) ? count( $wpdb->tables['wp_fst_shipments'] ) : 0;
}

/** The waiting-cost meta of an order, as stored. */
function fst_test_waiting_meta( $order ) {
    return array(
        $order->get_meta( '_fst_waiting_cost' ),
        $order->get_meta( '_fst_waiting_cost_source' ),
        $order->get_meta( '_fst_waiting_cost_date' ),
        $order->get_meta( '_fst_waiting_cost_by' ),
    );
}

/** A REST error's status and code, through the plugin's own mapping. */
function fst_test_rest_status( $code ) {
    $method = new ReflectionMethod( 'FST_REST_API', 'error_response' );
    $method->setAccessible( true );
    $response = $method->invoke( new FST_REST_API(), new WP_Error( $code, 'x' ) );
    return $response->get_status();
}

// ---------------------------------------------------------------------------
echo "Reading the amount and the source\n";
// ---------------------------------------------------------------------------

$spellings = array(
    '12.50'      => '12.50',
    '$12.5'      => '12.50',
    '$1,018.4'   => '1018.40',
    ' 12.505 '   => '12.51',
    'USD 7'      => '7.00',
    '0'          => '0.00',
    '0.00'       => '0.00',
);
foreach ( $spellings as $typed => $expected ) {
    $read = FST_Waiting_Cost::normalize_args( array( 'label_cost' => $typed ) );
    fst_assert_same( $expected, is_array( $read ) ? $read['label_cost'] : $read, 'amount "' . $typed . '" reads as ' . $expected );
}
fst_assert_same( array( 'label_cost' => '12.50', 'label_source' => null ), FST_Waiting_Cost::normalize_args( array( 'label_cost' => 12.5 ) ), 'a number is read like a box\'s cost; no source = null' );
fst_assert_same( '0.00', FST_Waiting_Cost::normalize_args( array( 'label_cost' => 0 ) )['label_cost'], '0 is a real cost, not "nothing"' );
fst_assert_same( null, FST_Waiting_Cost::normalize_args( array( 'label_cost' => '' ) )['label_cost'], 'an empty amount means: remove the waiting cost' );
fst_assert_same( null, FST_Waiting_Cost::normalize_args( array( 'label_cost' => null ) )['label_cost'], 'so does null' );
fst_assert_same( null, FST_Waiting_Cost::normalize_args( array( 'label_cost' => '   ' ) )['label_cost'], 'and spaces only' );
foreach ( array( '-1', 'abc', '$', '12.50.1' ) as $bad ) {
    fst_assert_error( FST_Waiting_Cost::normalize_args( array( 'label_cost' => $bad ) ), 'fst_invalid_label_cost', 'amount "' . $bad . '" is refused as for a box' );
}
fst_assert_error( FST_Waiting_Cost::normalize_args( array( 'label_cost' => array( 12 ) ) ), 'fst_invalid_label_cost', 'a list is refused' );
fst_assert_error( FST_Waiting_Cost::normalize_args( array( 'label_cost' => true ) ), 'fst_invalid_label_cost', 'true is refused' );
fst_assert_error( FST_Waiting_Cost::normalize_args( array( 'label_source' => 'Partner A' ) ), 'fst_invalid_label_cost', 'no amount sent at all is refused (an empty one removes)' );

fst_assert_same( 'EverythingAquatic', FST_Waiting_Cost::normalize_args( array( 'label_cost' => '1', 'label_source' => ' everythingaquatic ' ) )['label_source'], 'a source matching a saved one takes its spelling' );
fst_assert_same( 'Partner A', FST_Waiting_Cost::normalize_args( array( 'label_cost' => '1', 'label_source' => '<b>partner a</b>' ) )['label_source'], 'tags are dropped first' );
fst_assert_same( str_repeat( 'q', 40 ), FST_Waiting_Cost::normalize_args( array( 'label_cost' => '1', 'label_source' => str_repeat( 'q', 41 ) ) )['label_source'], 'free text is cut at 40 characters' );
fst_assert_same( null, FST_Waiting_Cost::normalize_args( array( 'label_cost' => '1', 'label_source' => '' ) )['label_source'], 'an empty source is none' );
fst_assert_same( 'Some Shop', FST_Waiting_Cost::normalize_args( array( 'label_cost' => '1', 'label_source' => 'Some Shop' ) )['label_source'], 'free text is kept' );

foreach ( array( '1', 1, true, 'true', 'yes', 'on', ' 1 ' ) as $yes ) {
    fst_assert_same( true, FST_Waiting_Cost::is_truthy( $yes ), 'use_waiting_cost ' . json_encode( $yes ) . ' is yes' );
}
foreach ( array( '0', 0, false, '', null, 'no', 'off', array( 1 ) ) as $no ) {
    fst_assert_same( false, FST_Waiting_Cost::is_truthy( $no ), 'use_waiting_cost ' . json_encode( $no ) . ' is no' );
}
fst_assert_same( '12-16-26', FST_Waiting_Cost::show_date( '2026-12-16 10:15:00' ), 'a date is shown MM-DD-YY' );
fst_assert_same( '', FST_Waiting_Cost::show_date( '' ), 'no date shows nothing' );

// ---------------------------------------------------------------------------
echo "Set, change, remove\n";
// ---------------------------------------------------------------------------

$fst_test_now         = '2026-12-16 10:15:00';
$fst_test_orders[1000] = new WC_Order( 1000, array( 1, 2 ) );
$order                = $fst_test_orders[1000];

fst_assert_same( null, FST_Waiting_Cost::describe( $order ), 'an order starts with nothing waiting' );
fst_assert_same( null, FST_Waiting_Cost::get( 1000 ), 'read by id too' );

$result = $service->set_waiting_cost( 1000, array( 'label_cost' => '12.50', 'label_source' => 'everythingaquatic' ) );
$first  = array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic', 'date' => '2026-12-16 10:15:00', 'by' => 7 );
fst_assert_same(
    array( 'message' => 'Shipping cost saved. It waits for a tracking number.', 'order_id' => 1000, 'waiting_cost' => $first ),
    $result,
    'a waiting cost is saved: amount, source, when and by whom'
);
fst_assert_same( array( '12.50', 'EverythingAquatic', '2026-12-16 10:15:00', 7 ), fst_test_waiting_meta( $order ), 'as order meta, through the order object' );
fst_assert_same( true, $order->saves > 0, 'and the order is saved' );
fst_assert_same( array( 'ShipTracker: shipping cost $12.50 (EverythingAquatic) saved. It waits for a tracking number.' ), $order->notes, 'a private note says so' );
fst_assert_same( array( array( 1000, $first, null ) ), fst_test_actions_of( 'fst_waiting_cost_saved' ), 'fst_waiting_cost_saved( order id, now, before )' );
fst_assert_same( 0, fst_test_row_count(), 'no shipment row is made' );
fst_assert_same( 'processing', $order->get_status(), 'the status is left alone' );
fst_assert_same( $first, FST_Waiting_Cost::get( 1000 ), 'get() reads it back' );

$fst_test_now     = '2026-12-17 08:00:00';
$fst_test_user_id = 9;
$result           = $service->set_waiting_cost( 1000, array( 'label_cost' => '13' ) );
$second           = array( 'label_cost' => '13.00', 'label_source' => null, 'date' => '2026-12-17 08:00:00', 'by' => 9 );
fst_assert_same( $second, $result['waiting_cost'], 'changed: a new amount, no source, a new date and who' );
fst_assert_same( '', $order->get_meta( '_fst_waiting_cost_source' ), 'no source is stored as empty' );
fst_assert_same( 'ShipTracker: the shipping cost waiting for a tracking number changed from $12.50 (EverythingAquatic) to $13.00.', end( $order->notes ), 'the note names both' );
fst_assert_same( array( 1000, $second, $first ), fst_test_last( fst_test_actions_of( 'fst_waiting_cost_saved' ) ), 'the hook gets the new and the old' );

$notes                = count( $order->notes );
$fst_test_now         = '2026-12-18 08:00:00';
$fst_test_user_id     = 7;
$result               = $service->set_waiting_cost( 1000, array( 'label_cost' => '$13.00' ) );
fst_assert_same( $second, $result['waiting_cost'], 'saved again unchanged: it keeps its day and who saved it' );
fst_assert_same( $notes, count( $order->notes ), 'and adds no note' );
fst_assert_same( 3, count( fst_test_actions_of( 'fst_waiting_cost_saved' ) ), 'the hook still runs (a save is a save)' );

$fst_test_orders[1000]->saves = 0;
fst_assert_error( $service->set_waiting_cost( 1000, array( 'label_cost' => 'abc' ) ), 'fst_invalid_label_cost', 'a bad amount is refused' );
fst_assert_same( array( '13.00', '', '2026-12-17 08:00:00', 9 ), fst_test_waiting_meta( $order ), 'and changes nothing' );
fst_assert_same( array( 0, 3 ), array( $order->saves, count( fst_test_actions_of( 'fst_waiting_cost_saved' ) ) ), 'no save, no hook' );
fst_assert_error( $service->set_waiting_cost( 9999, array( 'label_cost' => '1' ) ), 'fst_order_not_found', 'an order that does not exist' );

$result = $service->set_waiting_cost( 1000, array( 'label_cost' => '' ) );
fst_assert_same( array( 'message' => 'Waiting shipping cost removed.', 'order_id' => 1000, 'waiting_cost' => null ), $result, 'an empty amount removes it' );
fst_assert_same( array( '', '', '', '' ), fst_test_waiting_meta( $order ), 'all four meta rows go' );
fst_assert_same( false, $order->has_meta( '_fst_waiting_cost' ), 'none is left behind' );
fst_assert_same( 'ShipTracker: the shipping cost $13.00 waiting for a tracking number was removed.', end( $order->notes ), 'a note says so' );
fst_assert_same( array( 1000, null, $second ), fst_test_last( fst_test_actions_of( 'fst_waiting_cost_saved' ) ), 'the hook gets null and what was there' );

$notes   = count( $order->notes );
$actions = count( fst_test_actions_of( 'fst_waiting_cost_saved' ) );
$result  = $service->set_waiting_cost( 1000, array( 'label_cost' => null ) );
fst_assert_same( 'No shipping cost was waiting.', $result['message'], 'removing when nothing waits says so' );
fst_assert_same( array( $notes, $actions ), array( count( $order->notes ), count( fst_test_actions_of( 'fst_waiting_cost_saved' ) ) ), 'with no note and no hook' );

fst_assert_same( '0.00', $service->set_waiting_cost( 1000, array( 'label_cost' => '0' ) )['waiting_cost']['label_cost'], 'a cost of 0 can wait' );
$service->set_waiting_cost( 1000, array( 'label_cost' => '' ) );

// ---------------------------------------------------------------------------
echo "Local pickup and another order's box\n";
// ---------------------------------------------------------------------------

$fst_test_orders[1100] = new WC_Order( 1100, array( 3 ) );
$fst_test_orders[1101] = new WC_Order( 1101, array( 4 ) );
$fst_test_orders[1102] = new WC_Order( 1102, array( 5 ) );
$service->set_ship_mode( 1100, array( 'mode' => 'local' ) );
$service->set_ship_mode( 1101, array( 'mode' => 'with_order', 'with_order_id' => 1000 ) );

$refused = $service->set_waiting_cost( 1100, array( 'label_cost' => '5' ) );
fst_assert_error( $refused, 'fst_order_has_ship_mode', 'a local pickup has no box to put a cost on' );
fst_assert_same( 'This order is marked as a local pickup, so it has no box of its own to put a shipping cost on. Change "How it went out" first.', $refused->get_error_message(), 'in a plain sentence' );
$refused = $service->set_waiting_cost( 1101, array( 'label_cost' => '5' ) );
fst_assert_error( $refused, 'fst_order_has_ship_mode', 'nor has an order that went in another order\'s box' );
fst_assert_same( 'This order is marked as gone in the box of order #1000, so it has no box of its own to put a shipping cost on. Change "How it went out" first.', $refused->get_error_message(), 'which names that order' );
fst_assert_same( array( '', '' ), array( $fst_test_orders[1100]->get_meta( '_fst_waiting_cost' ), $fst_test_orders[1101]->get_meta( '_fst_waiting_cost' ) ), 'nothing is stored' );

$service->set_waiting_cost( 1102, array( 'label_cost' => '8.25' ) );
$refused = $service->set_ship_mode( 1102, array( 'mode' => 'local' ) );
fst_assert_error( $refused, 'fst_cost_waiting', 'an order with a waiting cost cannot become a local pickup' );
fst_assert_same( 'A shipping cost is waiting for a tracking number on this order. Remove it first.', $refused->get_error_message(), 'the sentence' );
fst_assert_error( $service->set_ship_mode( 1102, array( 'mode' => 'with_order', 'with_order_id' => 1000 ) ), 'fst_cost_waiting', 'nor go in another order\'s box' );
fst_assert_same( array( 'label', '8.25' ), array( FST_Ship_Mode::get( 1102 )['mode'], $fst_test_orders[1102]->get_meta( '_fst_waiting_cost' ) ), 'it stays as it was' );
fst_assert_same( 'label', $service->set_ship_mode( 1102, array( 'mode' => 'label' ) )['mode'], 'clearing the mode is always allowed' );

// ---------------------------------------------------------------------------
echo "An order with boxes\n";
// ---------------------------------------------------------------------------

$fst_test_orders[1200] = new WC_Order( 1200, array( 10, 11 ) );
$service->add_tracking( array( 'order_id' => 1200, 'tracking_number' => '1ZTESTBOX1', 'carrier' => 'ups', 'line_item_ids' => array( 10 ) ) );
$result = $service->set_waiting_cost( 1200, array( 'label_cost' => '9.75', 'label_source' => 'Partner B' ) );
fst_assert_same( '9.75', $result['waiting_cost']['label_cost'], 'an order that already has a box may get a waiting cost (the backordered rest)' );

// ---------------------------------------------------------------------------
echo "Adding tracking without use_waiting_cost\n";
// ---------------------------------------------------------------------------

$result = $service->add_tracking( array( 'order_id' => 1200, 'tracking_number' => '1ZTESTBOX2', 'carrier' => 'ups', 'line_item_ids' => array( 11 ) ) );
fst_assert_same( array( false, '9.75' ), array( $result['waiting_cost_used'], $result['waiting_cost']['label_cost'] ), 'the result says nothing moved and what still waits' );
fst_assert_same( null, FST_Shipment::get_box_cost( '1ZTESTBOX2' )['label_cost'], 'the new box has no cost' );
fst_assert_same( '9.75', FST_Waiting_Cost::get( 1200 )['label_cost'], 'the cost still waits' );

$fst_test_orders[1300] = new WC_Order( 1300, array( 20, 21, 22 ) );
$service->set_waiting_cost( 1300, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$service->add_tracking( array( 'order_id' => 1300, 'tracking_number' => '1ZTEST3', 'carrier' => 'ups', 'line_item_ids' => array( 20 ), 'label_cost' => '18.40' ) );
fst_assert_same( array( '18.40', null ), array( FST_Shipment::get_box_cost( '1ZTEST3' )['label_cost'], FST_Shipment::get_box_cost( '1ZTEST3' )['label_source'] ), 'a typed cost goes on the box as before' );
fst_assert_same( '12.50', FST_Waiting_Cost::get( 1300 )['label_cost'], 'and the waiting cost is not touched' );

// ---------------------------------------------------------------------------
echo "Adding tracking with use_waiting_cost\n";
// ---------------------------------------------------------------------------

$fst_test_action_callbacks['fst_tracking_added'] = function ( $rows ) {
    // The moment the hook runs everything is written.
    $GLOBALS['fst_seen_at_hook'] = array(
        FST_Shipment::get_box_cost( $rows[0]['tracking_number'] )['label_cost'],
        null === FST_Waiting_Cost::get( $rows[0]['order_id'] ),
    );
};

$before_hooks = count( fst_test_actions_of( 'fst_tracking_added' ) );
$args         = array( 'order_id' => 1300, 'tracking_number' => '1ZTEST4', 'carrier' => 'ups', 'line_item_ids' => array( 21 ), 'use_waiting_cost' => '1' );
$result       = $service->add_tracking( $args );
$box          = FST_Shipment::get_box_cost( '1ZTEST4' );
fst_assert_same( array( '12.50', 'EverythingAquatic' ), array( $box['label_cost'], $box['label_source'] ), 'the waiting cost and its source land on the new box' );
fst_assert_same( $result['shipment_id'], $box['cost_shipment_id'], 'on the row this call made' );
fst_assert_same( array( true, null ), array( $result['waiting_cost_used'], $result['waiting_cost'] ), 'the result says it moved and nothing waits now' );
fst_assert_same( array( null, false ), array( FST_Waiting_Cost::get( 1300 ), $fst_test_orders[1300]->has_meta( '_fst_waiting_cost' ) ), 'it is gone from the order' );
fst_assert_same( 1, count( array_filter( $fst_test_orders[1300]->notes, function ( $note ) { return 'ShipTracker: the waiting shipping cost $12.50 (EverythingAquatic) moved to tracking number 1ZTEST4.' === $note; } ) ), 'one note says where it went' );
$hooks = fst_test_actions_of( 'fst_tracking_added' );
fst_assert_same( $before_hooks + 1, count( $hooks ), 'fst_tracking_added runs once' );
fst_assert_same(
    array( array( array( 'order_id' => 1300, 'shipment_id' => $result['shipment_id'], 'tracking_number' => '1ZTEST4', 'line_item_ids' => array( 21 ) ) ), $result, $args ),
    end( $hooks ),
    'with ( rows, result, args ): the row, its order and the lines it covers'
);
fst_assert_same( array( '12.50', true ), $GLOBALS['fst_seen_at_hook'], 'after everything was written' );

// A source the call sends wins over the waiting one.
$fst_test_orders[1301] = new WC_Order( 1301, array( 23 ) );
$service->set_waiting_cost( 1301, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$service->add_tracking( array( 'order_id' => 1301, 'tracking_number' => '1ZTEST5', 'carrier' => 'ups', 'line_item_ids' => array( 23 ), 'use_waiting_cost' => true, 'label_source' => 'partner a' ) );
fst_assert_same( array( '12.50', 'Partner A' ), array( FST_Shipment::get_box_cost( '1ZTEST5' )['label_cost'], FST_Shipment::get_box_cost( '1ZTEST5' )['label_source'] ), 'the source sent with the tracking wins' );

// A cost typed as well: refused, nothing written.
$fst_test_orders[1302] = new WC_Order( 1302, array( 24 ) );
$service->set_waiting_cost( 1302, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$rows_before  = fst_test_row_count();
$saves_before = $fst_test_orders[1302]->saves;
$notes_before = count( $fst_test_orders[1302]->notes );
$hooks_before = count( fst_test_actions_of( 'fst_tracking_added' ) );
$refused      = $service->add_tracking( array( 'order_id' => 1302, 'tracking_number' => '1ZTEST6', 'carrier' => 'ups', 'line_item_ids' => array( 24 ), 'use_waiting_cost' => '1', 'label_cost' => '5' ) );
fst_assert_error( $refused, 'fst_two_costs', 'a typed cost and the waiting one: refused' );
fst_assert_same( 'Type a cost or use the waiting one, not both.', $refused->get_error_message(), 'the sentence' );
fst_assert_same(
    array( $rows_before, $saves_before, $notes_before, $hooks_before, '12.50' ),
    array( fst_test_row_count(), $fst_test_orders[1302]->saves, count( $fst_test_orders[1302]->notes ), count( fst_test_actions_of( 'fst_tracking_added' ) ), FST_Waiting_Cost::get( 1302 )['label_cost'] ),
    'nothing is written: no row, no save, no note, no hook, the cost still waits'
);
$result = $service->add_tracking( array( 'order_id' => 1302, 'tracking_number' => '1ZTEST6', 'carrier' => 'ups', 'line_item_ids' => array( 24 ), 'use_waiting_cost' => '1', 'label_cost' => '' ) );
fst_assert_same( array( true, '12.50' ), array( $result['waiting_cost_used'], FST_Shipment::get_box_cost( '1ZTEST6' )['label_cost'] ), 'an empty typed cost is no cost: the waiting one is used' );

// Nothing waits (a page from before the cost moved).
$fst_test_orders[1303] = new WC_Order( 1303, array( 25 ) );
$result                = $service->add_tracking( array( 'order_id' => 1303, 'tracking_number' => '1ZTEST7', 'carrier' => 'ups', 'line_item_ids' => array( 25 ), 'use_waiting_cost' => '1' ) );
fst_assert_same( array( false, null, null ), array( $result['waiting_cost_used'], $result['waiting_cost'], FST_Shipment::get_box_cost( '1ZTEST7' )['label_cost'] ), 'nothing waits: the tracking is added, nothing moves' );

// The box (tracking number) already has a cost from an earlier call.
$fst_test_orders[1304] = new WC_Order( 1304, array( 26 ) );
$fst_test_orders[1305] = new WC_Order( 1305, array( 27 ) );
$service->add_tracking( array( 'order_id' => 1304, 'tracking_number' => '1ZTESTSHARED', 'carrier' => 'ups', 'line_item_ids' => array( 26 ), 'label_cost' => '20' ) );
$service->set_waiting_cost( 1305, array( 'label_cost' => '12.50' ) );
$result = $service->add_tracking( array( 'order_id' => 1305, 'tracking_number' => '1ZTESTSHARED', 'carrier' => 'ups', 'line_item_ids' => array( 27 ), 'use_waiting_cost' => '1' ) );
fst_assert_same( array( false, '20.00', '12.50' ), array( $result['waiting_cost_used'], FST_Shipment::get_box_cost( '1ZTESTSHARED' )['label_cost'], FST_Waiting_Cost::get( 1305 )['label_cost'] ), 'a box that has a cost keeps it; the waiting cost stays waiting' );

// Refused adds leave the waiting cost in place.
$fst_test_orders[1306] = new WC_Order( 1306, array( 28 ) );
$service->add_tracking( array( 'order_id' => 1306, 'tracking_number' => '1ZTEST8', 'carrier' => 'ups', 'line_item_ids' => array( 28 ) ) );
$service->set_waiting_cost( 1306, array( 'label_cost' => '4.40' ) );
$hooks_before = count( fst_test_actions_of( 'fst_tracking_added' ) );
fst_assert_error( $service->add_tracking( array( 'order_id' => 1306, 'tracking_number' => '1ZTEST8', 'carrier' => 'ups', 'line_item_ids' => array( 28 ), 'use_waiting_cost' => '1' ) ), 'fst_duplicate_tracking', 'the same tracking number again is refused' );
fst_assert_error( $service->add_tracking( array( 'order_id' => 1306, 'tracking_number' => '1ZTEST9', 'carrier' => 'ups', 'use_waiting_cost' => '1' ) ), 'fst_no_items', 'no line ticked is refused' );
fst_assert_error( $service->add_tracking( array( 'order_id' => 1306, 'tracking_number' => '1ZTEST9', 'carrier' => 'usps_letter', 'line_item_ids' => array( 28 ), 'use_waiting_cost' => '1' ) ), 'fst_invalid_carrier', 'a letter is not added as tracking' );
fst_assert_same( array( '4.40', null ), array( FST_Waiting_Cost::get( 1306 )['label_cost'], FST_Shipment::get_box_cost( '1ZTEST8' )['label_cost'] ), 'the waiting cost stays in place' );
fst_assert_same( $hooks_before, count( fst_test_actions_of( 'fst_tracking_added' ) ), 'and fst_tracking_added does not run for a refused call' );

// A fan-out: the cost of the combined order, stored once.
$fst_test_orders[1400] = new WC_Order( 1400, array( 400 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '1401,1402' ), 'fulfillment' );
$fst_test_orders[1401] = new WC_Order( 1401, array( 40, 41 ), array( '_fishotel_fulfilled_by_order' => 1400 ) );
$fst_test_orders[1402] = new WC_Order( 1402, array( 42 ), array( '_fishotel_fulfilled_by_order' => 1400 ) );
$service->set_waiting_cost( 1400, array( 'label_cost' => '30', 'label_source' => 'Partner A' ) );
$service->set_waiting_cost( 1402, array( 'label_cost' => '5' ) );
$result = $service->add_tracking( array( 'order_id' => 1400, 'tracking_number' => '1ZTESTFAN', 'carrier' => 'ups', 'line_item_ids' => array( 40, 41, 42 ), 'use_waiting_cost' => '1' ) );
$rows   = fst_test_rows_of( '1ZTESTFAN' );
$held   = array_values( array_filter( $rows, function ( $row ) { return null !== $row['label_cost']; } ) );
fst_assert_same( array( 2, 1, (int) $result['shipment_ids'][0] ), array( count( $rows ), count( $held ), (int) $held[0]['id'] ), 'one row per source order, the cost on one of them only (the first)' );
fst_assert_same( array( '30.00', 'Partner A' ), array( FST_Shipment::get_box_cost( '1ZTESTFAN' )['label_cost'], FST_Shipment::get_box_cost( '1ZTESTFAN' )['label_source'] ), 'the combined order\'s cost' );
fst_assert_same( array( null, '5.00' ), array( FST_Waiting_Cost::get( 1400 ), FST_Waiting_Cost::get( 1402 )['label_cost'] ), 'is taken from the order the call names; a source\'s own stays' );
fst_assert_same( true, in_array( 'ShipTracker: the waiting shipping cost $30.00 (Partner A) moved to tracking number 1ZTESTFAN.', $fst_test_orders[1400]->notes, true ), 'the note is on the combined order' );
fst_assert_same(
    array(
        array( 'order_id' => 1401, 'shipment_id' => (int) $rows[0]['id'], 'tracking_number' => '1ZTESTFAN', 'line_item_ids' => array( 40, 41 ) ),
        array( 'order_id' => 1402, 'shipment_id' => (int) $rows[1]['id'], 'tracking_number' => '1ZTESTFAN', 'line_item_ids' => array( 42 ) ),
    ),
    fst_test_last( fst_test_actions_of( 'fst_tracking_added' ) )[0],
    'fst_tracking_added lists a row per source order with its own lines'
);

// Kill switch: the row lands on the combined order and covers all of it (null).
$fst_test_options['fst_fulfillment_fanout_enabled'] = '0';
$fst_test_orders[1420] = new WC_Order( 1420, array( 90 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '1401' ), 'fulfillment' );
$result                = $service->add_tracking( array( 'order_id' => 1420, 'tracking_number' => '1ZTESTSELF', 'carrier' => 'ups', 'line_item_ids' => array( 41 ) ) );
fst_assert_same(
    array( array( 'order_id' => 1420, 'shipment_id' => $result['shipment_id'], 'tracking_number' => '1ZTESTSELF', 'line_item_ids' => null ) ),
    fst_test_last( fst_test_actions_of( 'fst_tracking_added' ) )[0],
    'a row that covers every line of its order says null'
);
unset( $fst_test_options['fst_fulfillment_fanout_enabled'] );

// ---------------------------------------------------------------------------
echo "The order form's own save\n";
// ---------------------------------------------------------------------------

$fst_test_orders[1500] = new WC_Order( 1500, array( 50, 51 ) );
$hooks_before          = count( fst_test_actions_of( 'fst_tracking_added' ) );
$_POST                 = array( 'fst_tracking_nonce_field' => 'valid', 'fst_tracking_number' => '1ZTESTFORM', 'fst_carrier' => 'ups' );
$service->save_tracking_data( 1500 );
$hooks = fst_test_actions_of( 'fst_tracking_added' );
$made  = fst_test_rows_of( '1ZTESTFORM' );
fst_assert_same( $hooks_before + 1, count( $hooks ), 'fst_tracking_added runs once' );
fst_assert_same(
    array( array( 'order_id' => 1500, 'shipment_id' => (int) $made[0]['id'], 'tracking_number' => '1ZTESTFORM', 'line_item_ids' => array( 50, 51 ) ) ),
    end( $hooks )[0],
    'with the row it made (every line of the order)'
);
fst_assert_same( array( (int) $made[0]['id'] ), end( $hooks )[1]['shipment_ids'], 'the result names the rows' );
fst_assert_same( array( 1500, '1ZTESTFORM', 'ups' ), array( end( $hooks )[2]['order_id'], end( $hooks )[2]['tracking_number'], end( $hooks )[2]['carrier'] ), 'the args name the order, number and carrier' );

$service->save_tracking_data( 1500 );
fst_assert_same( $hooks_before + 1, count( fst_test_actions_of( 'fst_tracking_added' ) ), 'saved again (nothing new): it does not run' );

// The form's tick box takes the waiting cost too.
$fst_test_orders[1501] = new WC_Order( 1501, array( 52 ) );
$service->set_waiting_cost( 1501, array( 'label_cost' => '6.10', 'label_source' => 'EverythingAquatic' ) );
$_POST = array( 'fst_tracking_nonce_field' => 'valid', 'fst_tracking_number' => '1ZTESTFORM2', 'fst_carrier' => 'ups', 'fst_use_waiting_cost' => '1' );
$service->save_tracking_data( 1501 );
fst_assert_same( array( '6.10', 'EverythingAquatic', null ), array( FST_Shipment::get_box_cost( '1ZTESTFORM2' )['label_cost'], FST_Shipment::get_box_cost( '1ZTESTFORM2' )['label_source'], FST_Waiting_Cost::get( 1501 ) ), 'the order form\'s tick box moves the waiting cost onto the box' );
$_POST = array();

// ---------------------------------------------------------------------------
echo "Using the waiting cost on a box that has no cost yet\n";
// ---------------------------------------------------------------------------

$fst_test_orders[1600] = new WC_Order( 1600, array( 60 ) );
$added                 = $service->add_tracking( array( 'order_id' => 1600, 'tracking_number' => '1ZTESTSLC1', 'carrier' => 'ups', 'line_item_ids' => array( 60 ) ) );
$service->set_waiting_cost( 1600, array( 'label_cost' => '11', 'label_source' => 'EverythingAquatic' ) );
$result = $service->set_label_cost( $added['shipment_id'], array( 'use_waiting_cost' => '1', 'box_weight' => '3' ) );
fst_assert_same(
    array( '11.00', 'EverythingAquatic', '3.00', true, null ),
    array( $result['label_cost'], $result['label_source'], $result['box_weight'], $result['waiting_cost_used'], $result['waiting_cost'] ),
    'the waiting cost goes on the box, with what else was sent'
);
fst_assert_same( null, FST_Waiting_Cost::get( 1600 ), 'and is gone from the order' );
fst_assert_same( 'ShipTracker: the waiting shipping cost $11.00 (EverythingAquatic) moved to tracking number 1ZTESTSLC1.', end( $fst_test_orders[1600]->notes ), 'with the note' );

// Reached from a source order's row: the combined order's cost.
$fst_test_orders[1700] = new WC_Order( 1700, array( 700 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '1701' ), 'fulfillment' );
$fst_test_orders[1701] = new WC_Order( 1701, array( 70 ), array( '_fishotel_fulfilled_by_order' => 1700 ) );
$added                 = $service->add_tracking( array( 'order_id' => 1700, 'tracking_number' => '1ZTESTSLC2', 'carrier' => 'ups', 'line_item_ids' => array( 70 ) ) );
$service->set_waiting_cost( 1700, array( 'label_cost' => '20', 'label_source' => 'Partner B' ) );
$result = $service->set_label_cost( $added['shipment_id'], array( 'use_waiting_cost' => 1 ) );
fst_assert_same( array( '20.00', 'Partner B', true, null ), array( $result['label_cost'], $result['label_source'], $result['waiting_cost_used'], FST_Waiting_Cost::get( 1700 ) ), 'a source order\'s box takes its combined order\'s waiting cost' );
fst_assert_same( 'ShipTracker: the waiting shipping cost $20.00 (Partner B) moved to tracking number 1ZTESTSLC2.', end( $fst_test_orders[1700]->notes ), 'the note is on the combined order' );

// The refusals.
$fst_test_orders[1601] = new WC_Order( 1601, array( 61 ) );
$with_cost             = $service->add_tracking( array( 'order_id' => 1601, 'tracking_number' => '1ZTESTSLC3', 'carrier' => 'ups', 'line_item_ids' => array( 61 ), 'label_cost' => '18.40' ) );
$service->set_waiting_cost( 1601, array( 'label_cost' => '7' ) );
fst_assert_error( $service->set_label_cost( $with_cost['shipment_id'], array( 'use_waiting_cost' => '1' ) ), 'fst_box_has_cost', 'a box that has a label cost keeps it' );
fst_assert_same( array( '18.40', '7.00' ), array( FST_Shipment::get_box_cost( '1ZTESTSLC3' )['label_cost'], FST_Waiting_Cost::get( 1601 )['label_cost'] ), 'nothing moves' );
fst_assert_error( $service->set_label_cost( $with_cost['shipment_id'], array( 'use_waiting_cost' => '1', 'label_cost' => '' ) ), 'fst_two_costs', 'with label_cost as well: refused' );
$fst_test_orders[1602] = new WC_Order( 1602, array( 62 ) );
$no_cost               = $service->add_tracking( array( 'order_id' => 1602, 'tracking_number' => '1ZTESTSLC4', 'carrier' => 'ups', 'line_item_ids' => array( 62 ) ) );
fst_assert_error( $service->set_label_cost( $no_cost['shipment_id'], array( 'use_waiting_cost' => '1' ) ), 'fst_no_waiting_cost', 'nothing waits' );
fst_assert_error( $service->set_label_cost( $no_cost['shipment_id'], array( 'use_waiting_cost' => '0' ) ), 'fst_no_cost_fields', 'use_waiting_cost "0" is not a request' );
$letter_id = FST_Shipment::create( array( 'order_id' => 1601, 'tracking_number' => '00310123456123456789', 'carrier' => 'usps_letter', 'line_item_ids' => '[]' ) );
fst_assert_error( $service->set_label_cost( $letter_id, array( 'use_waiting_cost' => '1' ) ), 'fst_letter_not_box', 'a letter is not a box' );
fst_assert_same( '7.00', FST_Waiting_Cost::get( 1601 )['label_cost'], 'the waiting cost stays through every refusal' );

$fst_test_orders[1603] = new WC_Order( 1603, array( 63 ) );
$plain_box             = $service->add_tracking( array( 'order_id' => 1603, 'tracking_number' => '1ZTESTSLC5', 'carrier' => 'ups', 'line_item_ids' => array( 63 ) ) );
$plain                 = $service->set_label_cost( $plain_box['shipment_id'], array( 'label_cost' => '3' ) );
fst_assert_same( array( false, null ), array( $plain['waiting_cost_used'], $plain['waiting_cost'] ), 'a plain cost change says nothing moved' );

// ---------------------------------------------------------------------------
echo "REST\n";
// ---------------------------------------------------------------------------

$rest     = new FST_REST_API();
$response = $rest->set_order_waiting_cost( new FST_Test_Request( array( 'id' => '1602' ), array( 'label_cost' => '$2.20', 'label_source' => 'everythingaquatic' ) ) );
fst_assert_same( array( 200, '2.20', 'EverythingAquatic', 1602 ), array( $response->get_status(), $response->get_data()['waiting_cost']['label_cost'], $response->get_data()['waiting_cost']['label_source'], $response->get_data()['order_id'] ), 'POST /order/{id}/waiting-cost saves it' );
$response = $rest->set_order_waiting_cost( new FST_Test_Request( array( 'id' => '1100' ), array( 'label_cost' => '2' ) ) );
fst_assert_same( array( 409, 'fst_order_has_ship_mode' ), array( $response->get_status(), $response->get_data()['code'] ), 'a local pickup: 409' );
$response = $rest->set_order_waiting_cost( new FST_Test_Request( array( 'id' => '1602' ), array( 'label_cost' => null ) ) );
fst_assert_same( array( 200, null ), array( $response->get_status(), $response->get_data()['waiting_cost'] ), 'JSON null removes it' );

$described = $service->describe_order_shipments( 1601 );
fst_assert_same( array( 'label_cost' => '7.00', 'label_source' => null, 'date' => $fst_test_now, 'by' => 7 ), $described['waiting_cost'], 'GET /order/{id}/shipments carries waiting_cost' );
fst_assert_same( null, $service->describe_order_shipments( 1602 )['waiting_cost'], 'null when nothing waits' );
$response = $rest->get_order_shipments( new FST_Test_Request( array( 'id' => '1601' ), array() ) );
fst_assert_same( '7.00', $response->get_data()['waiting_cost']['label_cost'], 'through the REST handler too' );

$response = $rest->set_shipment_cost( new FST_Test_Request( array( 'id' => (string) $no_cost['shipment_id'] ), array( 'use_waiting_cost' => true ) ) );
fst_assert_same( array( 400, 'fst_no_waiting_cost' ), array( $response->get_status(), $response->get_data()['code'] ), 'POST /shipment/{id}/cost takes use_waiting_cost' );

foreach ( array( 'fst_order_has_ship_mode' => 409, 'fst_cost_waiting' => 409, 'fst_box_has_cost' => 409, 'fst_order_busy' => 409, 'fst_two_costs' => 400, 'fst_no_waiting_cost' => 400, 'fst_invalid_label_cost' => 400, 'fst_order_not_found' => 404 ) as $code => $status ) {
    fst_assert_same( $status, fst_test_rest_status( $code ), $code . ' is HTTP ' . $status );
}

// ---------------------------------------------------------------------------
echo "Removing the box that took it, row by row (the model only)\n";
// ---------------------------------------------------------------------------

foreach ( fst_test_rows_of( '1ZTEST4' ) as $row ) {
    FST_Shipment::delete( $row['id'] );
}
fst_assert_same( array( null, null ), array( FST_Shipment::get_box_cost( '1ZTEST4' ), FST_Waiting_Cost::get( 1300 ) ), 'FST_Shipment::delete() alone leaves the order alone (the remove action, FST_Order::remove_tracking(), brings it back: waiting-cost-remove-test.php)' );

// ---------------------------------------------------------------------------
echo "Analytics: costs waiting for a tracking number\n";
// ---------------------------------------------------------------------------

$fst_test_orders = array();
$wpdb            = new FST_Test_Report_WPDB();

$empty = FST_Label_Cost::get_report();
fst_assert_same( array( 'orders' => 0, 'total' => '0.00', 'list' => array(), 'more' => 0 ), $empty['waiting_costs'], 'no order: an empty block' );

// One box shipped, so the rest of the report has figures to compare.
$fst_test_orders[2000]                 = new WC_Order( 2000, array( 200 ) );
$fst_test_orders[2000]->shipping_total = '15.00';
$service->add_tracking( array( 'order_id' => 2000, 'tracking_number' => '1ZTESTREPORT', 'carrier' => 'ups', 'line_item_ids' => array( 200 ), 'label_cost' => '10' ) );
$wpdb->update( 'wp_fst_shipments', array( 'status' => 'delivered' ), array( 'tracking_number' => '1ZTESTREPORT' ) );
$without = FST_Label_Cost::get_report();
fst_assert_same( array( 1, '10.00' ), array( $without['summary']['boxes'], $without['summary']['total_cost'] ), 'the box is in the report' );

$fst_test_orders[2001] = new WC_Order( 2001, array( 201 ) );
$fst_test_orders[2002] = new WC_Order( 2002, array( 202 ) );
$fst_test_now          = '2026-12-10 09:00:00';
$service->set_waiting_cost( 2001, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$fst_test_now = '2026-12-05 09:00:00';
$service->set_waiting_cost( 2002, array( 'label_cost' => '4.25' ) );
$fst_test_now = '2026-12-12 09:00:00';
$service->set_waiting_cost( 2000, array( 'label_cost' => '1.10' ) );

$with = FST_Label_Cost::get_report();
fst_assert_same(
    array(
        'orders' => 3,
        'total'  => '17.85',
        'list'   => array(
            array( 'order_id' => 2002, 'number' => '2002', 'url' => $fst_test_orders[2002]->get_edit_order_url(), 'label_cost' => '4.25', 'label_source' => null, 'date' => '2026-12-05 09:00:00' ),
            array( 'order_id' => 2001, 'number' => '2001', 'url' => $fst_test_orders[2001]->get_edit_order_url(), 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic', 'date' => '2026-12-10 09:00:00' ),
            array( 'order_id' => 2000, 'number' => '2000', 'url' => $fst_test_orders[2000]->get_edit_order_url(), 'label_cost' => '1.10', 'label_source' => null, 'date' => '2026-12-12 09:00:00' ),
        ),
        'more'   => 0,
    ),
    $with['waiting_costs'],
    'three orders: how many, the total, the oldest first'
);
$compare_with    = $with;
$compare_without = $without;
unset( $compare_with['waiting_costs'], $compare_without['waiting_costs'] );
fst_assert_same( $compare_without, $compare_with, 'no other figure of the report moves while a cost only waits' );
$in_range = FST_Label_Cost::get_report( '2027-01-01', '2027-01-31' );
fst_assert_same( 3, $in_range['waiting_costs']['orders'], 'the block does not follow the date range' );

for ( $i = 1; $i <= 21; $i++ ) {
    $fst_test_orders[ 2100 + $i ] = new WC_Order( 2100 + $i, array( 3000 + $i ) );
    $fst_test_now                 = sprintf( '2026-11-%02d 09:00:00', $i );
    $service->set_waiting_cost( 2100 + $i, array( 'label_cost' => '1' ) );
}
$block = FST_Label_Cost::get_report()['waiting_costs'];
fst_assert_same( array( 24, '38.85', 20, 4, 2101, 2120 ), array( $block['orders'], $block['total'], count( $block['list'] ), $block['more'], $block['list'][0]['order_id'], $block['list'][19]['order_id'] ), 'more than 20: the 20 oldest listed, the rest counted' );

// Read the way the live store does: by meta, each order checked again.
$fst_test_orders[2200] = new WC_Order( 2200, array( 220 ), array( '_fst_waiting_cost' => 'rubbish' ) );
fst_assert_same( 24, FST_Label_Cost::get_report()['waiting_costs']['orders'], 'a meta row that does not read as an amount is not counted' );

fst_test_finish();
