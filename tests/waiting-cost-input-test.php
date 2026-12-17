<?php
/**
 * Plain-PHP test: a request value of the waiting-cost feature that is not
 * what it should be (an array, an object, null, true, false) is answered
 * without a single PHP warning or notice, and writes nothing it should not.
 *
 *   php tests/waiting-cost-input-test.php
 *
 * Every new parameter of add_tracking() / set_label_cost() /
 * set_waiting_cost() / remove_tracking(), called directly, through REST and
 * through the AJAX actions: order_id, shipment_id, label_cost, label_source,
 * use_waiting_cost, waiting_from_order_id. PHP's warnings and notices are
 * caught by an error handler and each one is a failure.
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

// What the AJAX actions need: the answer ends the request.
class FST_Test_Json_Answer extends Exception {
    public $success;
    public $data;

    public function __construct( $success, $data ) {
        parent::__construct( 'answered' );
        $this->success = $success;
        $this->data    = $data;
    }
}

function check_ajax_referer( $action = -1, $query_arg = false ) {
    return true;
}

function current_user_can( $capability ) {
    return true;
}

function wp_send_json_success( $data = null ) {
    throw new FST_Test_Json_Answer( true, $data );
}

function wp_send_json_error( $data = null ) {
    throw new FST_Test_Json_Answer( false, $data );
}

require_once ABSPATH . 'includes/class-fst-rest-api.php';

$wpdb = new FST_Test_WPDB();

$fst_test_options['fst_label_sources'] = array( 'Partner A', 'EverythingAquatic' );

$service = new FST_Order();
$rest    = new FST_REST_API();

/** @var string[] PHP warnings and notices seen since the last check. */
$fst_test_php_messages = array();

set_error_handler( function ( $errno, $errstr, $errfile, $errline ) {
    global $fst_test_php_messages;
    $fst_test_php_messages[] = $errstr . ' (' . basename( $errfile ) . ':' . $errline . ')';
    return true;
} );

/**
 * Run $call and fail when PHP said anything while it ran.
 *
 * @return mixed What $call returned (an AJAX answer: the FST_Test_Json_Answer).
 */
function fst_test_quiet( $label, callable $call ) {
    global $fst_test_php_messages;
    $fst_test_php_messages = array();
    try {
        $result = $call();
    } catch ( FST_Test_Json_Answer $answer ) {
        $result = $answer;
    }
    fst_assert_same( array(), $fst_test_php_messages, $label . ': no PHP warning or notice' );
    return $result;
}

/** The odd values a request can carry. */
$odd = array(
    'an array'         => array( 96 ),
    'a nested array'   => array( 'a' => array( 1 ) ),
    'an object'        => (object) array( 'id' => 96 ),
    'null'             => null,
    'true'             => true,
    'false'            => false,
);

/** The values that are neither absent nor a plain value: never an id or an amount. */
$not_plain = array( 'an array', 'a nested array', 'an object', 'true', 'false' );

/** A fresh order with $12.50 (EverythingAquatic) waiting and a box with no cost yet. */
function fst_test_fresh( $order_id ) {
    global $fst_test_orders, $service;
    $fst_test_orders[ $order_id ] = new WC_Order( $order_id, array( $order_id * 10 + 1, $order_id * 10 + 2 ) );
    $service->set_waiting_cost( $order_id, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
    $box = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => '1ZTESTODD' . $order_id, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 1 ) ) );
    return $box['shipment_id'];
}

/** [ the box's label cost, what waits on the order ] */
function fst_test_state( $order_id ) {
    $box     = FST_Shipment::get_box_cost( '1ZTESTODD' . $order_id );
    $waiting = FST_Waiting_Cost::get( $order_id );
    return array( $box ? $box['label_cost'] : 'no box', $waiting ? $waiting['label_cost'] : null );
}

/** The error code of a service result, REST response or AJAX answer ('' when it went through). */
function fst_test_code( $result ) {
    if ( is_wp_error( $result ) ) {
        return $result->get_error_code();
    }
    if ( $result instanceof WP_REST_Response ) {
        $data = $result->get_data();
        return $result->get_status() >= 400 && isset( $data['code'] ) ? $data['code'] : '';
    }
    if ( $result instanceof FST_Test_Json_Answer ) {
        return $result->success ? '' : 'ajax error: ' . $result->data;
    }
    return '';
}

$next = 100;

foreach ( $odd as $name => $value ) {
    $plain = ! in_array( $name, $not_plain, true );

    // -----------------------------------------------------------------------
    echo "Sent as {$name}\n";
    // -----------------------------------------------------------------------

    // waiting_from_order_id (set_label_cost, REST): never cast before it is known to be a plain value.
    $id = $next++;
    $shipment_id = fst_test_fresh( $id );
    $result = fst_test_quiet( "set_label_cost waiting_from_order_id {$name}", function () use ( $service, $shipment_id, $value ) {
        return $service->set_label_cost( $shipment_id, array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => $value ) );
    } );
    if ( $plain ) {
        fst_assert_same( array( '', array( '12.50', null ) ), array( fst_test_code( $result ), fst_test_state( $id ) ), 'null: not named, the box\'s own order (as before)' );
    } else {
        fst_assert_same( array( 'fst_invalid_waiting_order', array( null, '12.50' ) ), array( fst_test_code( $result ), fst_test_state( $id ) ), "{$name}: refused, nothing written" );
    }

    $id = $next++;
    $shipment_id = fst_test_fresh( $id );
    $response = fst_test_quiet( "REST POST /shipment/{id}/cost waiting_from_order_id {$name}", function () use ( $rest, $shipment_id, $value ) {
        return $rest->set_shipment_cost( new FST_Test_Request( array( 'id' => (string) $shipment_id ), array( 'use_waiting_cost' => true, 'waiting_from_order_id' => $value ) ) );
    } );
    if ( ! $plain ) {
        fst_assert_same( array( 400, 'fst_invalid_waiting_order', array( null, '12.50' ) ), array( $response->get_status(), fst_test_code( $response ), fst_test_state( $id ) ), "REST {$name}: 400, nothing written" );
    }

    // use_waiting_cost: only a yes says yes.
    $id = $next++;
    $shipment_id = fst_test_fresh( $id );
    $result = fst_test_quiet( "set_label_cost use_waiting_cost {$name}", function () use ( $service, $shipment_id, $value ) {
        return $service->set_label_cost( $shipment_id, array( 'use_waiting_cost' => $value ) );
    } );
    if ( true !== $value ) {
        fst_assert_same( array( 'fst_no_cost_fields', array( null, '12.50' ) ), array( fst_test_code( $result ), fst_test_state( $id ) ), "{$name}: not a yes, nothing to save" );
    }
    $id = $next++;
    $GLOBALS['fst_test_orders'][ $id ] = new WC_Order( $id, array( $id * 10 + 1 ) );
    $service->set_waiting_cost( $id, array( 'label_cost' => '12.50' ) );
    $result = fst_test_quiet( "add_tracking use_waiting_cost {$name}", function () use ( $service, $id, $value ) {
        return $service->add_tracking( array( 'order_id' => $id, 'tracking_number' => '1ZTESTODD' . $id, 'carrier' => 'ups', 'line_item_ids' => array( $id * 10 + 1 ), 'use_waiting_cost' => $value ) );
    } );
    if ( true !== $value ) {
        fst_assert_same( array( '', array( null, '12.50' ) ), array( fst_test_code( $result ), fst_test_state( $id ) ), "{$name}: added without the waiting cost" );
    }
    $id = $next++;
    $GLOBALS['fst_test_orders'][ $id ] = new WC_Order( $id, array( $id * 10 + 1 ) );
    $service->set_waiting_cost( $id, array( 'label_cost' => '12.50' ) );
    fst_test_quiet( "REST POST /shipment use_waiting_cost {$name}", function () use ( $rest, $id, $value ) {
        return $rest->add_shipment( new FST_Test_Request( array(), array( 'order_id' => $id, 'tracking_number' => '1ZTESTODD' . $id, 'carrier' => 'ups', 'line_item_ids' => array( $id * 10 + 1 ), 'use_waiting_cost' => $value ) ) );
    } );

    // label_cost and label_source of a waiting cost.
    $id = $next++;
    fst_test_fresh( $id );
    $result = fst_test_quiet( "set_waiting_cost label_cost {$name}", function () use ( $service, $id, $value ) {
        return $service->set_waiting_cost( $id, array( 'label_cost' => $value ) );
    } );
    if ( ! $plain ) {
        fst_assert_same( array( 'fst_invalid_label_cost', array( null, '12.50' ) ), array( fst_test_code( $result ), fst_test_state( $id ) ), "{$name}: not an amount, nothing changed" );
    }
    $result = fst_test_quiet( "set_waiting_cost label_source {$name}", function () use ( $service, $id, $value ) {
        return $service->set_waiting_cost( $id, array( 'label_cost' => '12.50', 'label_source' => $value ) );
    } );
    fst_test_quiet( "REST POST /order/{id}/waiting-cost {$name}", function () use ( $rest, $id, $value ) {
        $rest->set_order_waiting_cost( new FST_Test_Request( array( 'id' => (string) $id ), array( 'label_cost' => $value ) ) );
        return $rest->set_order_waiting_cost( new FST_Test_Request( array( 'id' => (string) $id ), array( 'label_cost' => '12.50', 'label_source' => $value ) ) );
    } );

    // label_cost / label_source on a box (set_label_cost, add_tracking, REST).
    $id = $next++;
    $shipment_id = fst_test_fresh( $id );
    fst_test_quiet( "set_label_cost label_cost / label_source {$name}", function () use ( $service, $shipment_id, $value ) {
        $service->set_label_cost( $shipment_id, array( 'label_cost' => $value ) );
        return $service->set_label_cost( $shipment_id, array( 'label_source' => $value ) );
    } );
    fst_test_quiet( "REST POST /shipment/{id}/cost label_cost / label_source {$name}", function () use ( $rest, $shipment_id, $value ) {
        $rest->set_shipment_cost( new FST_Test_Request( array( 'id' => (string) $shipment_id ), array( 'label_cost' => $value ) ) );
        return $rest->set_shipment_cost( new FST_Test_Request( array( 'id' => (string) $shipment_id ), array( 'label_source' => $value ) ) );
    } );
    fst_assert_same( '12.50', fst_test_state( $id )[1], "{$name}: the waiting cost is untouched by a box's own fields" );
    $id = $next++;
    $GLOBALS['fst_test_orders'][ $id ] = new WC_Order( $id, array( $id * 10 + 1 ) );
    fst_test_quiet( "add_tracking label_cost / label_source {$name}", function () use ( $service, $id, $value ) {
        $service->add_tracking( array( 'order_id' => $id, 'tracking_number' => '1ZTESTODDA' . $id, 'carrier' => 'ups', 'line_item_ids' => array( $id * 10 + 1 ), 'label_cost' => $value ) );
        return $service->add_tracking( array( 'order_id' => $id, 'tracking_number' => '1ZTESTODDB' . $id, 'carrier' => 'ups', 'line_item_ids' => array( $id * 10 + 1 ), 'label_source' => $value ) );
    } );

    // order_id and shipment_id handed to the services themselves.
    $id = $next++;
    $shipment_id = fst_test_fresh( $id );
    $result = fst_test_quiet( "set_waiting_cost order_id {$name}", function () use ( $service, $value ) {
        return $service->set_waiting_cost( $value, array( 'label_cost' => '3' ) );
    } );
    fst_assert_same( 'fst_order_not_found', fst_test_code( $result ), "set_waiting_cost order_id {$name}: no such order" );
    $result = fst_test_quiet( "add_tracking order_id {$name}", function () use ( $service, $value ) {
        return $service->add_tracking( array( 'order_id' => $value, 'tracking_number' => '1ZTESTODDX', 'carrier' => 'ups', 'line_item_ids' => array( 1 ) ) );
    } );
    fst_assert_same( true, '' !== fst_test_code( $result ), "add_tracking order_id {$name}: refused" );
    fst_test_quiet( "REST POST /shipment order_id {$name}", function () use ( $rest, $value ) {
        return $rest->add_shipment( new FST_Test_Request( array(), array( 'order_id' => $value, 'tracking_number' => '1ZTESTODDY', 'carrier' => 'ups' ) ) );
    } );
    $result = fst_test_quiet( "set_label_cost shipment_id {$name}", function () use ( $service, $value ) {
        return $service->set_label_cost( $value, array( 'use_waiting_cost' => '1' ) );
    } );
    fst_assert_same( 'fst_shipment_not_found', fst_test_code( $result ), "set_label_cost shipment_id {$name}: not found" );
    $result = fst_test_quiet( "remove_tracking shipment_id {$name}", function () use ( $service, $value ) {
        return $service->remove_tracking( $value );
    } );
    fst_assert_same( array( false, array( null, '12.50' ) ), array( $result['waiting_cost_back'], fst_test_state( $id ) ), "remove_tracking shipment_id {$name}: nothing removed" );
}

// ---------------------------------------------------------------------------
echo "The AJAX actions, one field at a time, with order 1 and shipment 1 there\n";
// ---------------------------------------------------------------------------

// absint() reads an array, and "1" followed by letters, as 1: order 1 and
// shipment 1 exist here, so a value read that way would act on them.
$fst_test_orders[1] = new WC_Order( 1, array( 11 ) );
$service->set_waiting_cost( 1, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
$shipment_one = FST_Shipment::get( 1 );
fst_assert_same( true, (bool) $shipment_one, 'shipment 1 is there' );
$shipment_one_box = FST_Shipment::get_box_cost( $shipment_one->tracking_number );

$bad = array(
    'an array'             => array( 96 ),
    'an object-like array' => array( 'id' => 96 ),
    'a 100 kB string'      => '1' . str_repeat( 'x', 102400 ),
);
$refused_holder = 'That shipping cost does not belong to this box\'s order or its combined order.';

foreach ( $bad as $name => $value ) {
    $_POST  = array( 'nonce' => 'valid', 'order_id' => $value, 'label_cost' => '3' );
    $answer = fst_test_quiet( "ajax_set_waiting_cost order_id {$name}", function () use ( $service ) {
        $service->ajax_set_waiting_cost();
    } );
    fst_assert_same( array( false, 'Order ID required.' ), array( $answer->success, $answer->data ), "ajax_set_waiting_cost order_id {$name}: refused" );
    fst_assert_same( '12.50', FST_Waiting_Cost::get( 1 )['label_cost'], "ajax_set_waiting_cost order_id {$name}: order 1 untouched" );

    $_POST  = array( 'nonce' => 'valid', 'shipment_id' => $value, 'label_cost' => '7' );
    $answer = fst_test_quiet( "ajax_set_label_cost shipment_id {$name}", function () use ( $service ) {
        $service->ajax_set_label_cost();
    } );
    fst_assert_same( array( false, 'Shipment ID required.' ), array( $answer->success, $answer->data ), "ajax_set_label_cost shipment_id {$name}: refused" );
    fst_assert_same( $shipment_one_box, FST_Shipment::get_box_cost( $shipment_one->tracking_number ), "ajax_set_label_cost shipment_id {$name}: shipment 1's box untouched" );

    $_POST  = array( 'nonce' => 'valid', 'shipment_id' => $value );
    $answer = fst_test_quiet( "ajax_remove_tracking shipment_id {$name}", function () use ( $service ) {
        $service->ajax_remove_tracking();
    } );
    fst_assert_same( array( false, 'Shipment ID required.' ), array( $answer->success, $answer->data ), "ajax_remove_tracking shipment_id {$name}: refused" );
    fst_assert_same( true, (bool) FST_Shipment::get( 1 ), "ajax_remove_tracking shipment_id {$name}: shipment 1 still there" );

    $id          = $next++;
    $shipment_id = fst_test_fresh( $id );
    $_POST       = array( 'nonce' => 'valid', 'shipment_id' => (string) $shipment_id, 'use_waiting_cost' => '1', 'waiting_from_order_id' => $value );
    $answer      = fst_test_quiet( "ajax_set_label_cost waiting_from_order_id {$name}", function () use ( $service ) {
        $service->ajax_set_label_cost();
    } );
    fst_assert_same( array( false, $refused_holder ), array( $answer->success, $answer->data ), "ajax_set_label_cost waiting_from_order_id {$name}: refused, as REST refuses it" );
    fst_assert_same( array( null, '12.50' ), fst_test_state( $id ), "ajax_set_label_cost waiting_from_order_id {$name}: the box has no cost, the cost still waits" );
}
$_POST = array();

// ---------------------------------------------------------------------------
echo "The AJAX actions with arrays in every field\n";
// ---------------------------------------------------------------------------

$id          = $next++;
$shipment_id = fst_test_fresh( $id );
$arrays      = array( 'nonce' => 'valid', 'order_id' => array( $id ), 'shipment_id' => array( $shipment_id ), 'label_cost' => array( '3' ), 'label_source' => array( 'x' ), 'use_waiting_cost' => array( '1' ), 'waiting_from_order_id' => array( $id ), 'tracking_number' => '1ZTESTODDAJAX', 'carrier' => 'ups', 'line_item_ids' => array( $id * 10 + 2 ) );
foreach ( array( 'ajax_set_waiting_cost', 'ajax_set_label_cost', 'ajax_add_tracking', 'ajax_remove_tracking' ) as $action ) {
    $_POST  = $arrays;
    $answer = fst_test_quiet( $action, function () use ( $service, $action ) {
        $service->$action();
        return null;
    } );
    fst_assert_same( true, $answer instanceof FST_Test_Json_Answer, "{$action}: answered" );
}
$_POST = array();
fst_assert_same( '12.50', fst_test_state( $id )[1], 'the waiting cost is still there' );

restore_error_handler();

fst_test_finish();
