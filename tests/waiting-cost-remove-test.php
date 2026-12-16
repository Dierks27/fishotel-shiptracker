<?php
/**
 * Plain-PHP test: what happens to a waiting cost after a box took it, and
 * which order's cost a combined order's card takes.
 *
 *   php tests/waiting-cost-remove-test.php
 *
 * Covers: removing the box that took a waiting cost (the remove action,
 * FST_Order::remove_tracking()) brings the cost back to wait on its order,
 * with a note, fst_waiting_cost_saved and the answer saying so — the
 * edited amount when it was changed by hand, nothing back when another
 * cost waits already, a shared box only when its last row goes, a typed
 * cost as before; `waiting_from_order_id` on set_label_cost(); the
 * Shipment Tracking box's Save with no amount (admin.js).
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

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

require_once ABSPATH . 'includes/class-fst-rest-api.php';

$wpdb = new FST_Test_WPDB();

$fst_test_options['fst_label_sources'] = array( 'Partner A', 'EverythingAquatic' );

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

/** Remove a shipment the way the remove action does; null when the service does not exist. */
function fst_test_remove( $shipment_id ) {
    global $service;
    if ( ! method_exists( $service, 'remove_tracking' ) ) {
        FST_Shipment::delete( $shipment_id );
        return null;
    }
    return $service->remove_tracking( $shipment_id );
}

/** A value of an answer, or the string 'no answer'. */
function fst_test_key( $answer, $key ) {
    return is_array( $answer ) && array_key_exists( $key, $answer ) ? $answer[ $key ] : 'no answer';
}

$back = function ( $tn, $text ) {
    return 'ShipTracker: the box ' . $tn . ' was removed. Its shipping cost ' . $text . ' waits for a tracking number again.';
};

// ---------------------------------------------------------------------------
echo "Removing the box that took the waiting cost\n";
// ---------------------------------------------------------------------------

$fst_test_orders[100] = new WC_Order( 100, array( 1001, 1002 ) );
$service->set_waiting_cost( 100, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$added = $service->add_tracking( array( 'order_id' => 100, 'tracking_number' => '1ZTESTTYPO1', 'carrier' => 'ups', 'line_item_ids' => array( 1001 ), 'use_waiting_cost' => '1' ) );
fst_assert_same( null, FST_Waiting_Cost::get( 100 ), 'the box took it' );

$fst_test_now = '2026-11-03 10:00:00';
$saved_before = count( fst_test_actions_of( 'fst_waiting_cost_saved' ) );
$answer       = fst_test_remove( $added['shipment_id'] );
$waiting      = FST_Waiting_Cost::get( 100 );
fst_assert_same( array( '12.50', 'EverythingAquatic' ), array( $waiting ? $waiting['label_cost'] : null, $waiting ? $waiting['label_source'] : null ), 'removed again: the cost waits on the order again' );
fst_assert_same( array( '2026-11-03 10:00:00', 7 ), array( $waiting ? $waiting['date'] : null, $waiting ? $waiting['by'] : null ), 'saved now, by whoever removed the box' );
fst_assert_same( true, in_array( $back( '1ZTESTTYPO1', '$12.50 (EverythingAquatic)' ), $fst_test_orders[100]->notes, true ), 'a private note says so' );
fst_assert_same(
    array( 'Tracking removed. Its shipping cost $12.50 (EverythingAquatic) waits for a tracking number again.', true, 100, '12.50' ),
    array( fst_test_key( $answer, 'message' ), fst_test_key( $answer, 'waiting_cost_back' ), fst_test_key( $answer, 'waiting_cost_order_id' ), fst_test_key( fst_test_key( $answer, 'waiting_cost' ), 'label_cost' ) ),
    'the answer says so'
);
$saved = fst_test_actions_of( 'fst_waiting_cost_saved' );
fst_assert_same( $saved_before + 1, count( $saved ), 'fst_waiting_cost_saved runs once (a cost that comes back is a set)' );
fst_assert_same( array( 100, $waiting, null ), end( $saved ), 'with ( order id, now, before = null )' );

// It can be taken again, and goes once more when that box is removed.
$again = $service->add_tracking( array( 'order_id' => 100, 'tracking_number' => '1ZTESTRIGHT1', 'carrier' => 'ups', 'line_item_ids' => array( 1001 ), 'use_waiting_cost' => '1' ) );
fst_assert_same( array( true, '12.50' ), array( $again['waiting_cost_used'], FST_Shipment::get_box_cost( '1ZTESTRIGHT1' )['label_cost'] ), 'the right tracking number takes it' );

// ---------------------------------------------------------------------------
echo "Changed by hand after it was taken\n";
// ---------------------------------------------------------------------------

$fst_test_orders[110] = new WC_Order( 110, array( 1101 ) );
$service->set_waiting_cost( 110, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$added = $service->add_tracking( array( 'order_id' => 110, 'tracking_number' => '1ZTESTEDIT', 'carrier' => 'ups', 'line_item_ids' => array( 1101 ), 'use_waiting_cost' => '1' ) );
$service->set_label_cost( $added['shipment_id'], array( 'label_cost' => '13.75', 'label_source' => 'Partner A' ) );
$answer = fst_test_remove( $added['shipment_id'] );
fst_assert_same( array( '13.75', 'Partner A' ), array( FST_Waiting_Cost::get( 110 ) ? FST_Waiting_Cost::get( 110 )['label_cost'] : null, FST_Waiting_Cost::get( 110 ) ? FST_Waiting_Cost::get( 110 )['label_source'] : null ), 'the edited amount and source come back' );
fst_assert_same( true, in_array( $back( '1ZTESTEDIT', '$13.75 (Partner A)' ), $fst_test_orders[110]->notes, true ), 'and the note names them' );

// ---------------------------------------------------------------------------
echo "Another cost already waits\n";
// ---------------------------------------------------------------------------

$fst_test_orders[120] = new WC_Order( 120, array( 1201, 1202 ) );
$service->set_waiting_cost( 120, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$added = $service->add_tracking( array( 'order_id' => 120, 'tracking_number' => '1ZTESTOTHER', 'carrier' => 'ups', 'line_item_ids' => array( 1201 ), 'use_waiting_cost' => '1' ) );
$service->set_waiting_cost( 120, array( 'label_cost' => '6.25', 'label_source' => 'EverythingAquatic' ) );
$saved_before = count( fst_test_actions_of( 'fst_waiting_cost_saved' ) );
$answer       = fst_test_remove( $added['shipment_id'] );
fst_assert_same( '6.25', FST_Waiting_Cost::get( 120 )['label_cost'], 'the cost that waits stays as it is' );
fst_assert_same( true, in_array( 'ShipTracker: the box 1ZTESTOTHER was removed. Its shipping cost $12.50 (EverythingAquatic) went with it: another shipping cost is already waiting on this order.', $fst_test_orders[120]->notes, true ), 'the note says the box\'s cost went with it' );
fst_assert_same(
    array( 'Tracking removed. Its shipping cost $12.50 (EverythingAquatic) went with it: another shipping cost is already waiting on this order.', false ),
    array( fst_test_key( $answer, 'message' ), fst_test_key( $answer, 'waiting_cost_back' ) ),
    'the answer says so'
);
fst_assert_same( $saved_before, count( fst_test_actions_of( 'fst_waiting_cost_saved' ) ), 'nothing was saved: no fst_waiting_cost_saved' );

// ---------------------------------------------------------------------------
echo "A typed cost: as before\n";
// ---------------------------------------------------------------------------

$fst_test_orders[130] = new WC_Order( 130, array( 1301 ) );
$added        = $service->add_tracking( array( 'order_id' => 130, 'tracking_number' => '1ZTESTTYPED', 'carrier' => 'ups', 'line_item_ids' => array( 1301 ), 'label_cost' => '18.40' ) );
$notes_before = count( $fst_test_orders[130]->notes );
$saves_before = $fst_test_orders[130]->saves;
$answer       = fst_test_remove( $added['shipment_id'] );
fst_assert_same( array( null, $notes_before, $saves_before, array() ), array( FST_Waiting_Cost::get( 130 ), count( $fst_test_orders[130]->notes ), $fst_test_orders[130]->saves, fst_test_rows_of( '1ZTESTTYPED' ) ), 'the box goes; no waiting cost, no note, the order untouched' );
fst_assert_same( array( 'Tracking removed.', false, null ), array( fst_test_key( $answer, 'message' ), fst_test_key( $answer, 'waiting_cost_back' ), fst_test_key( $answer, 'waiting_cost' ) ), 'the answer is the plain one' );

// A box whose cost was taken and then cleared by hand: nothing to bring back.
$fst_test_orders[131] = new WC_Order( 131, array( 1311 ) );
$service->set_waiting_cost( 131, array( 'label_cost' => '4' ) );
$added = $service->add_tracking( array( 'order_id' => 131, 'tracking_number' => '1ZTESTCLEARED', 'carrier' => 'ups', 'line_item_ids' => array( 1311 ), 'use_waiting_cost' => '1' ) );
$service->set_label_cost( $added['shipment_id'], array( 'label_cost' => '' ) );
$answer = fst_test_remove( $added['shipment_id'] );
fst_assert_same( array( null, 'Tracking removed.' ), array( FST_Waiting_Cost::get( 131 ), fst_test_key( $answer, 'message' ) ), 'a cost cleared by hand does not come back' );

// ---------------------------------------------------------------------------
echo "A combined order's box\n";
// ---------------------------------------------------------------------------

$fst_test_orders[200] = new WC_Order( 200, array( 2000 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '201,202' ), 'fulfillment' );
$fst_test_orders[201] = new WC_Order( 201, array( 2011 ), array( '_fishotel_fulfilled_by_order' => 200 ) );
$fst_test_orders[202] = new WC_Order( 202, array( 2021 ), array( '_fishotel_fulfilled_by_order' => 200 ) );
$service->set_waiting_cost( 200, array( 'label_cost' => '16', 'label_source' => 'EverythingAquatic' ) );
$fan  = $service->add_tracking( array( 'order_id' => 200, 'tracking_number' => '1ZTESTFANRM', 'carrier' => 'ups', 'line_item_ids' => array( 2011, 2021 ), 'use_waiting_cost' => '1' ) );
$rows = fst_test_rows_of( '1ZTESTFANRM' );
$first = fst_test_remove( $rows[0]['id'] );
fst_assert_same( array( null, '16.00', false ), array( FST_Waiting_Cost::get( 200 ), FST_Shipment::get_box_cost( '1ZTESTFANRM' )['label_cost'], fst_test_key( $first, 'waiting_cost_back' ) ), 'one row of a shared box: the box is still there with its cost' );
$last = fst_test_remove( $rows[1]['id'] );
fst_assert_same( array( '16.00', true, 200 ), array( FST_Waiting_Cost::get( 200 ) ? FST_Waiting_Cost::get( 200 )['label_cost'] : null, fst_test_key( $last, 'waiting_cost_back' ), fst_test_key( $last, 'waiting_cost_order_id' ) ), 'its last row: the cost waits on the combined order again' );
fst_assert_same( true, in_array( $back( '1ZTESTFANRM', '$16.00 (EverythingAquatic)' ), $fst_test_orders[200]->notes, true ), 'the note is on the combined order' );

// ---------------------------------------------------------------------------
echo "waiting_from_order_id: the order whose cost the card showed\n";
// ---------------------------------------------------------------------------

$fst_test_orders[300] = new WC_Order( 300, array( 3000 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '301' ), 'fulfillment' );
$fst_test_orders[301] = new WC_Order( 301, array( 3011, 3012 ), array( '_fishotel_fulfilled_by_order' => 300 ) );
$fst_test_orders[399] = new WC_Order( 399, array( 3991 ) );
$box = $service->add_tracking( array( 'order_id' => 300, 'tracking_number' => '1ZTESTFROM', 'carrier' => 'ups', 'line_item_ids' => array( 3011 ) ) );
$service->set_waiting_cost( 300, array( 'label_cost' => '16', 'label_source' => 'EverythingAquatic' ) );
$service->set_waiting_cost( 301, array( 'label_cost' => '5', 'label_source' => 'Partner A' ) );
$service->set_waiting_cost( 399, array( 'label_cost' => '9' ) );

$refused = $service->set_label_cost( $box['shipment_id'], array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => 399 ) );
fst_assert_error( $refused, 'fst_invalid_waiting_order', 'another order\'s cost: refused' );
fst_assert_same( array( null, '16.00', '5.00', '9.00' ), array( FST_Shipment::get_box_cost( '1ZTESTFROM' )['label_cost'], FST_Waiting_Cost::get( 300 )['label_cost'], FST_Waiting_Cost::get( 301 )['label_cost'], FST_Waiting_Cost::get( 399 )['label_cost'] ), 'nothing written' );
$rest     = new FST_REST_API();
$response = $rest->set_shipment_cost( new FST_Test_Request( array( 'id' => (string) $box['shipment_id'] ), array( 'use_waiting_cost' => true, 'waiting_from_order_id' => 399 ) ) );
fst_assert_same( array( 400, 'fst_invalid_waiting_order' ), array( $response->get_status(), $response->get_data()['code'] ), 'REST: 400 fst_invalid_waiting_order' );
fst_assert_error( $service->set_label_cost( $box['shipment_id'], array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => 'abc' ) ), 'fst_invalid_waiting_order', 'not an order id: refused' );

$taken = $service->set_label_cost( $box['shipment_id'], array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => 300 ) );
fst_assert_same(
    array( '16.00', 'EverythingAquatic', true, null, '5.00' ),
    array( fst_test_key( $taken, 'label_cost' ), fst_test_key( $taken, 'label_source' ), fst_test_key( $taken, 'waiting_cost_used' ), FST_Waiting_Cost::get( 300 ), FST_Waiting_Cost::get( 301 ) ? FST_Waiting_Cost::get( 301 )['label_cost'] : null ),
    'the combined order\'s cost (the one the card named) is the one moved; the source\'s own stays'
);

$box2 = $service->add_tracking( array( 'order_id' => 300, 'tracking_number' => '1ZTESTFROM2', 'carrier' => 'ups', 'line_item_ids' => array( 3012 ) ) );
fst_assert_error( $service->set_label_cost( $box2['shipment_id'], array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => 300 ) ), 'fst_no_waiting_cost', 'the named order has nothing waiting: refused' );
fst_assert_same( '5.00', FST_Waiting_Cost::get( 301 )['label_cost'], 'and the source\'s own cost is not taken instead' );
$own = $service->set_label_cost( $box2['shipment_id'], array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => '301' ) );
fst_assert_same( array( '5.00', 'Partner A', null ), array( fst_test_key( $own, 'label_cost' ), fst_test_key( $own, 'label_source' ), FST_Waiting_Cost::get( 301 ) ), 'the shipment\'s own order may be named' );

// Without it: as before (the shipment's own order first).
$fst_test_orders[310] = new WC_Order( 310, array( 3100 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '311' ), 'fulfillment' );
$fst_test_orders[311] = new WC_Order( 311, array( 3111 ), array( '_fishotel_fulfilled_by_order' => 310 ) );
$box3 = $service->add_tracking( array( 'order_id' => 310, 'tracking_number' => '1ZTESTFROM3', 'carrier' => 'ups', 'line_item_ids' => array( 3111 ) ) );
$service->set_waiting_cost( 310, array( 'label_cost' => '16' ) );
$service->set_waiting_cost( 311, array( 'label_cost' => '5' ) );
fst_assert_same( '5.00', $service->set_label_cost( $box3['shipment_id'], array( 'use_waiting_cost' => '1' ) )['label_cost'], 'not sent: the shipment\'s own order first, as before' );
fst_assert_same( '3.00', $service->set_label_cost( $box3['shipment_id'], array( 'label_cost' => '3', 'waiting_from_order_id' => 399 ) )['label_cost'], 'sent without use_waiting_cost: ignored' );

// ---------------------------------------------------------------------------
echo "The Shipment Tracking box: Save with no amount\n";
// ---------------------------------------------------------------------------

$js    = file_get_contents( ABSPATH . 'admin/js/admin.js' );
$start = strpos( $js, 'saveWaitingCost: function' );
$body  = false === $start ? '' : substr( $js, $start, strpos( $js, '$.ajax(', $start ) - $start );
fst_assert_same( true, false !== strpos( $body, "'Type the amount, or use Remove.'" ), 'Save with the amount empty says "Type the amount, or use Remove."' );
fst_assert_same( true, (bool) preg_match( '/if \(!remove && amount === \'\'\) \{[^}]*Type the amount, or use Remove\.[^}]*return false;/s', $body ), 'and returns before anything is sent' );

fst_test_finish();
