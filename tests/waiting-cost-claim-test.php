<?php
/**
 * Plain-PHP test: one waiting shipping cost goes on ONE box, however close
 * together two requests come (two tabs, a double click), and the add's
 * message says what happened to it.
 *
 *   php tests/waiting-cost-claim-test.php
 *
 * The second request comes in from inside the first, at each point between
 * the first one reading the waiting cost and finishing with it: before its
 * claim (the meta row's delete), between the claim and the box write, and
 * after the box write. The first one holds the order's lock there, so the
 * second waits for it (tests/bootstrap.php runs it once the lock is free,
 * as MySQL's GET_LOCK makes it wait); tests/waiting-cost-lock-test.php
 * runs the two in every order. Each request reads its own copy of the order over
 * one stored order and keeps it (tests/bootstrap.php,
 * $fst_test_order_copies, fst_test_as_request()), so a request holds a
 * copy read before the other one took the cost. The order store is the posts store (HPOS off) and
 * the HPOS tables (on). A box write that fails puts the cost back.
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

// Each request (fst_test_as_request()) reads its own copy of the order
// over one stored order and keeps it, as WooCommerce's order cache does:
// a request holds a stale copy once another one has changed the order.
// Outside a request every wc_get_order() call is a fresh copy.
$fst_test_order_copies = true;

$wpdb = new FST_Test_WPDB();

$fst_test_options['fst_label_sources'] = array( 'Partner A', 'EverythingAquatic' );

$service = new FST_Order();

/** The label cost on the box of a tracking number ('' when there is no box). */
function fst_test_box_cost( $tracking_number ) {
    $box = FST_Shipment::get_box_cost( $tracking_number );
    return $box ? $box['label_cost'] : '';
}

/** How many of an order's notes are exactly $text. */
function fst_test_note_count( $order, $text ) {
    return count( array_filter( $order->notes, function ( $note ) use ( $text ) {
        return $note === $text;
    } ) );
}

/** A fresh order with two lines and $12.50 (EverythingAquatic) waiting. */
function fst_test_order_with_cost( $order_id ) {
    global $fst_test_orders, $service;
    $fst_test_orders[ $order_id ] = new WC_Order( $order_id, array( $order_id * 10 + 1, $order_id * 10 + 2 ) );
    $service->set_waiting_cost( $order_id, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
}

/** add_tracking() for one line of the order, asking for the waiting cost. */
function fst_test_add( $order_id, $tracking_number, $line ) {
    return fst_test_as_request( function () use ( $order_id, $tracking_number, $line ) {
        return $GLOBALS['service']->add_tracking( array(
            'order_id'         => $order_id,
            'tracking_number'  => $tracking_number,
            'carrier'          => 'ups',
            'line_item_ids'    => array( $order_id * 10 + $line ),
            'use_waiting_cost' => '1',
        ) );
    } );
}

/**
 * Two adds on one order, the second one run at $point of the first:
 * 'claim' (after the first read the cost, before its claim), 'write'
 * (after the claim, before the box write), 'after' (after the box write).
 *
 * @return array( first result, second result )
 */
function fst_test_two_adds( $order_id, $point, $tn1, $tn2 ) {
    global $wpdb, $fst_test_before_row_delete;
    $second = null;
    $run    = function () use ( &$second, $order_id, $tn2 ) {
        $second = fst_test_add( $order_id, $tn2, 2 );
    };
    if ( 'claim' === $point ) {
        $fst_test_before_row_delete = $run;
    } elseif ( 'write' === $point ) {
        $wpdb->before_update = $run;
    } else {
        $wpdb->after_update = $run;
    }
    $first = fst_test_add( $order_id, $tn1, 1 );
    $fst_test_before_row_delete = null;
    $wpdb->before_update        = null;
    $wpdb->after_update         = null;
    return array( $first, $second );
}

$taken   = 'Tracking added successfully! The waiting shipping cost $12.50 is now on this box.';
$missing = 'Tracking added successfully! No shipping cost was waiting any more: this box has no cost yet.';
$moved   = function ( $tn ) {
    return 'ShipTracker: the waiting shipping cost $12.50 (EverythingAquatic) moved to tracking number ' . $tn . '.';
};

foreach ( array( false, true ) as $hpos ) {
    $fst_test_hpos = $hpos;
    $store         = $hpos ? 'HPOS on' : 'HPOS off';

    // -----------------------------------------------------------------------
    echo "Two adds at the same moment ({$store})\n";
    // -----------------------------------------------------------------------

    $base = $hpos ? 500 : 100;
    foreach ( array( 'claim', 'write', 'after' ) as $n => $point ) {
        $order_id = $base + $n;
        fst_test_order_with_cost( $order_id );
        $tn1 = '1ZTESTRACE' . $order_id . 'A';
        $tn2 = '1ZTESTRACE' . $order_id . 'B';

        $fst_test_row_deletes = array();
        list( $first, $second ) = fst_test_two_adds( $order_id, $point, $tn1, $tn2 );

        $costs = array( fst_test_box_cost( $tn1 ), fst_test_box_cost( $tn2 ) );
        fst_assert_same( false, is_wp_error( $first ) || is_wp_error( $second ), "{$point}: both adds go through" );
        fst_assert_same( 1, count( array_filter( $costs ) ), "{$point}: exactly one box has the cost" );
        fst_assert_same( array( '12.50' ), array_values( array_filter( $costs ) ), "{$point}: and it is the waiting amount" );
        fst_assert_same( array( true, false ), array( $first['waiting_cost_used'] || $second['waiting_cost_used'], $first['waiting_cost_used'] && $second['waiting_cost_used'] ), "{$point}: one result says it was used, never both" );

        // The one that has it says so, the other one says it has none.
        $winner = $first['waiting_cost_used'] ? array( $first, $tn1 ) : array( $second, $tn2 );
        $loser  = $first['waiting_cost_used'] ? array( $second, $tn2 ) : array( $first, $tn1 );
        fst_assert_same( array( '12.50', null ), array( fst_test_box_cost( $winner[1] ), fst_test_box_cost( $loser[1] ) ), "{$point}: the box of the result that says used has it" );
        fst_assert_same( array( $taken, $missing ), array( $winner[0]['message'], $loser[0]['message'] ), "{$point}: each message says the truth" );
        fst_assert_same( null, FST_Waiting_Cost::get( $order_id ), "{$point}: nothing waits any more" );
        fst_assert_same( 1, fst_test_note_count( $GLOBALS['fst_test_orders'][ $order_id ], $moved( $winner[1] ) ), "{$point}: one note names the box that took it" );
        fst_assert_same( 0, fst_test_note_count( $GLOBALS['fst_test_orders'][ $order_id ], $moved( $loser[1] ) ), "{$point}: none names the other" );
        fst_assert_same( $hpos ? 'hpos' : 'cpt', $fst_test_row_deletes ? $fst_test_row_deletes[0][0] : '', "{$point}: claimed through the active store" );
        fst_assert_same( true, $GLOBALS['fst_test_orders'][ $order_id ]->meta_reads > 0 || 'claim' !== $point, "{$point}: the request that lost read the order's meta again" );
    }

    // The second request comes in before the first claims: it waits for
    // the order's lock, which the first holds, and finds nothing.
    fst_test_order_with_cost( $base + 10 );
    list( $first, $second ) = fst_test_two_adds( $base + 10, 'claim', '1ZTESTEARLY' . $base . 'A', '1ZTESTEARLY' . $base . 'B' );
    fst_assert_same( array( true, false ), array( $first['waiting_cost_used'], $second['waiting_cost_used'] ), 'the request that holds the lock has it; the other waits and finds nothing' );

    // -----------------------------------------------------------------------
    echo "The card button and an add at the same moment ({$store})\n";
    // -----------------------------------------------------------------------

    $order_id = $base + 20;
    fst_test_order_with_cost( $order_id );
    $card = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => '1ZTESTCARD' . $base, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 1 ) ) );
    $added = null;
    $fst_test_before_row_delete = function () use ( &$added, $order_id, $base ) {
        $added = fst_test_add( $order_id, '1ZTESTCARDADD' . $base, 2 );
    };
    $button = fst_test_as_request( function () use ( $card ) {
        return $GLOBALS['service']->set_label_cost( $card['shipment_id'], array( 'use_waiting_cost' => '1', 'box_weight' => '3' ) );
    } );
    $fst_test_before_row_delete = null;
    // The button holds the lock: the add that came in waits, then finds nothing.
    fst_assert_same( array( true, '12.50', '3.00' ), array( is_array( $button ) && $button['waiting_cost_used'], FST_Shipment::get_box_cost( '1ZTESTCARD' . $base )['label_cost'], FST_Shipment::get_box_cost( '1ZTESTCARD' . $base )['box_weight'] ), 'the button that holds the lock has it, with its other field' );
    fst_assert_same( array( false, '' ), array( $added['waiting_cost_used'], (string) fst_test_box_cost( '1ZTESTCARDADD' . $base ) ), 'the add that came in waited and found nothing' );

    $order_id = $base + 21;
    fst_test_order_with_cost( $order_id );
    $card   = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => '1ZTESTCARDB' . $base, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 1 ) ) );
    $button = null;
    $wpdb->before_update = function () use ( &$button, $card ) {
        $button = fst_test_as_request( function () use ( $card ) {
            return $GLOBALS['service']->set_label_cost( $card['shipment_id'], array( 'use_waiting_cost' => '1' ) );
        } );
    };
    $added = fst_test_add( $order_id, '1ZTESTCARDBADD' . $base, 2 );
    $wpdb->before_update = null;
    fst_assert_same( array( true, '12.50' ), array( $added['waiting_cost_used'], fst_test_box_cost( '1ZTESTCARDBADD' . $base ) ), 'an add that claimed first keeps it' );
    fst_assert_error( $button, 'fst_no_waiting_cost', 'the button pressed in between finds nothing' );
    fst_assert_same( null, fst_test_box_cost( '1ZTESTCARDB' . $base ), 'and its box has no cost' );
}
$fst_test_hpos = false;

// ---------------------------------------------------------------------------
echo "The box write fails: the cost waits again\n";
// ---------------------------------------------------------------------------

fst_test_order_with_cost( 900 );
$before = FST_Waiting_Cost::get( 900 );
$card   = $service->add_tracking( array( 'order_id' => 900, 'tracking_number' => '1ZTESTFAIL1', 'carrier' => 'ups', 'line_item_ids' => array( 9001 ) ) );
$wpdb->fail_next_update = true;
$failed = $service->set_label_cost( $card['shipment_id'], array( 'use_waiting_cost' => '1' ) );
fst_assert_error( $failed, 'fst_cost_save_failed', 'set_label_cost: the save failed' );
fst_assert_same( $before, FST_Waiting_Cost::get( 900 ), 'the waiting cost is back as it was (amount, source, date, who)' );
fst_assert_same( 0, fst_test_note_count( $fst_test_orders[900], 'ShipTracker: the waiting shipping cost $12.50 (EverythingAquatic) moved to tracking number 1ZTESTFAIL1.' ), 'no note says it moved' );

$wpdb->fail_next_update = true;
$added = fst_test_add( 900, '1ZTESTFAIL2', 2 );
fst_assert_same( array( false, null, '12.50' ), array( $added['waiting_cost_used'], fst_test_box_cost( '1ZTESTFAIL2' ), FST_Waiting_Cost::get( 900 )['label_cost'] ), 'add_tracking: the tracking is added, the cost waits again' );
fst_assert_same( 'Tracking added successfully! The waiting shipping cost could not be put on this box: it still waits.', $added['message'], 'and the message says so' );
fst_assert_same( $before, FST_Waiting_Cost::get( 900 ), 'as it was' );

// ---------------------------------------------------------------------------
echo "The add's message\n";
// ---------------------------------------------------------------------------

fst_test_order_with_cost( 910 );
fst_assert_same( $taken, fst_test_add( 910, '1ZTESTMSG1', 1 )['message'], 'taken: it says so, with the amount' );
fst_assert_same( $missing, fst_test_add( 910, '1ZTESTMSG2', 2 )['message'], 'a stale page asking again: it says there is no cost on the box' );

$fst_test_orders[911] = new WC_Order( 911, array( 9111 ) );
fst_assert_same( 'Tracking added successfully!', $service->add_tracking( array( 'order_id' => 911, 'tracking_number' => '1ZTESTMSG3', 'carrier' => 'ups', 'line_item_ids' => array( 9111 ) ) )['message'], 'without use_waiting_cost: the message as before' );

// A box (tracking number) that already has a cost keeps it; the waiting one stays.
fst_test_order_with_cost( 912 );
$fst_test_orders[913] = new WC_Order( 913, array( 9131 ) );
$service->add_tracking( array( 'order_id' => 913, 'tracking_number' => '1ZTESTMSG4', 'carrier' => 'ups', 'line_item_ids' => array( 9131 ), 'label_cost' => '20' ) );
$shared = fst_test_add( 912, '1ZTESTMSG4', 1 );
fst_assert_same( 'Tracking added successfully! This box already has a cost, so the waiting shipping cost still waits.', $shared['message'], 'a box with a cost: it says the waiting cost still waits' );
fst_assert_same( array( '20.00', '12.50' ), array( fst_test_box_cost( '1ZTESTMSG4' ), FST_Waiting_Cost::get( 912 )['label_cost'] ), 'and it does' );

// A fan-out: the message counts the orders and still says where the cost went.
$fst_test_orders[920] = new WC_Order( 920, array( 9200 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '921,922' ), 'fulfillment' );
$fst_test_orders[921] = new WC_Order( 921, array( 9211 ), array( '_fishotel_fulfilled_by_order' => 920 ) );
$fst_test_orders[922] = new WC_Order( 922, array( 9221 ), array( '_fishotel_fulfilled_by_order' => 920 ) );
$service->set_waiting_cost( 920, array( 'label_cost' => '16', 'label_source' => 'EverythingAquatic' ) );
$fan = $service->add_tracking( array( 'order_id' => 920, 'tracking_number' => '1ZTESTMSGFAN', 'carrier' => 'ups', 'line_item_ids' => array( 9211, 9221 ), 'use_waiting_cost' => '1' ) );
fst_assert_same( 'Tracking added to 2 source orders. The waiting shipping cost $16.00 is now on this box.', $fan['message'], 'a fan-out' );

/** A key of an answer, or 'no answer'. */
function fst_test_key_of( $answer, $key ) {
    return is_array( $answer ) && array_key_exists( $key, $answer ) ? $answer[ $key ] : 'no answer';
}

/** All the cents of one waiting cost: on the boxes of $tracking_numbers plus what waits on the order. */
function fst_test_cents( $order_id, array $tracking_numbers ) {
    $cents = 0;
    foreach ( $tracking_numbers as $tn ) {
        $cost   = fst_test_box_cost( $tn );
        $cents += '' === (string) $cost ? 0 : (int) round( 100 * (float) $cost );
    }
    $waits = FST_Waiting_Cost::get( $order_id );
    return $cents + ( $waits ? (int) round( 100 * (float) $waits['label_cost'] ) : 0 );
}

/**
 * set_waiting_cost() as a request of its own, with an add of the order's
 * first line coming in from the hook $hook (a global of tests/bootstrap.php,
 * or 'fst_waiting_cost_saved': the set's own action, under its lock).
 *
 * @return array( set answer, add result or null, fst_waiting_cost_saved calls during the set )
 */
function fst_test_set_with_add( $order_id, $tn, $hook, array $args ) {
    global $fst_test_action_callbacks;
    $added = null;
    $run   = function () use ( &$added, $order_id, $tn ) {
        $added = fst_test_add( $order_id, $tn, 1 );
    };
    if ( 'fst_waiting_cost_saved' === $hook ) {
        $fst_test_action_callbacks[ $hook ] = function () use ( &$run, $hook ) {
            unset( $GLOBALS['fst_test_action_callbacks'][ $hook ] );
            $run();
        };
    } else {
        $GLOBALS[ $hook ] = $run;
    }
    $saved_before = count( fst_test_actions_of( 'fst_waiting_cost_saved' ) );
    $answer       = fst_test_as_request( function () use ( $order_id, $args ) {
        return $GLOBALS['service']->set_waiting_cost( $order_id, $args );
    } );
    $GLOBALS[ $hook ] = null;
    unset( $fst_test_action_callbacks['fst_waiting_cost_saved'] );
    $calls = array_slice( fst_test_actions_of( 'fst_waiting_cost_saved' ), $saved_before );
    return array( $answer, $added, $calls );
}

foreach ( array( false, true ) as $hpos ) {
    $fst_test_hpos = $hpos;
    $store         = $hpos ? 'HPOS on' : 'HPOS off';
    $base          = $hpos ? 960 : 940;

    // -----------------------------------------------------------------------
    echo "A change comes in while an add takes the cost ({$store})\n";
    // -----------------------------------------------------------------------

    // The add holds the order's lock: the change waits, then finds nothing
    // waiting, so it is a first save of the new amount.
    $order_id = $base;
    fst_test_order_with_cost( $order_id );
    $changed                   = null;
    $fst_test_on_get_meta_data = function () use ( &$changed, $order_id ) {
        $changed = fst_test_as_request( function () use ( $order_id ) {
            return $GLOBALS['service']->set_waiting_cost( $order_id, array( 'label_cost' => '13.00', 'label_source' => 'Partner A' ) );
        } );
    };
    $added = fst_test_add( $order_id, '1ZTESTCHG' . $base, 1 );
    $fst_test_on_get_meta_data = null;
    $box   = FST_Shipment::get_box_cost( '1ZTESTCHG' . $base );
    $waits = FST_Waiting_Cost::get( $order_id );
    fst_assert_same( array( true, '12.50', 'EverythingAquatic' ), array( $added['waiting_cost_used'], $box['label_cost'], $box['label_source'] ), "the box has what waited when the add held the lock ({$store})" );
    fst_assert_same( 'Tracking added successfully! The waiting shipping cost $12.50 is now on this box.', $added['message'], "and the message names that amount ({$store})" );
    fst_assert_same( 1, fst_test_note_count( $fst_test_orders[ $order_id ], 'ShipTracker: the waiting shipping cost $12.50 (EverythingAquatic) moved to tracking number 1ZTESTCHG' . $base . '.' ), "and so does the note ({$store})" );
    fst_assert_same( array( '13.00', 'Partner A' ), array( $waits ? $waits['label_cost'] : null, $waits ? $waits['label_source'] : null ), "the change waits, as a first save ({$store})" );
    fst_assert_same( array( 'Shipping cost saved. It waits for a tracking number.', '13.00' ), array( fst_test_key_of( $changed, 'message' ), fst_test_key_of( fst_test_key_of( $changed, 'waiting_cost' ), 'label_cost' ) ), "the change's answer says so ({$store})" );
    fst_assert_same( 1, fst_test_note_count( $fst_test_orders[ $order_id ], 'ShipTracker: shipping cost $13.00 (Partner A) saved. It waits for a tracking number.' ), "with the note of a first save ({$store})" );

    // -----------------------------------------------------------------------
    echo "An add comes in while a change, a re-save or a removal holds the lock ({$store})\n";
    // -----------------------------------------------------------------------

    $cases = array(
        'a change'             => array( array( 'label_cost' => '13.00', 'label_source' => 'Partner A' ), 'fst_test_before_meta_save', array( '13.00', 'Partner A' ), 'ShipTracker: the shipping cost waiting for a tracking number changed from $12.50 (EverythingAquatic) to $13.00 (Partner A).' ),
        'a source-only change' => array( array( 'label_cost' => '12.50', 'label_source' => 'Partner A' ), 'fst_test_before_meta_save', array( '12.50', 'Partner A' ), 'ShipTracker: the shipping cost waiting for a tracking number changed from $12.50 (EverythingAquatic) to $12.50 (Partner A).' ),
        'an unchanged re-save' => array( array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ), 'fst_waiting_cost_saved', array( '12.50', 'EverythingAquatic' ), null ),
        'a removal'            => array( array( 'label_cost' => '' ), 'fst_test_before_row_delete', null, 'ShipTracker: the shipping cost $12.50 (EverythingAquatic) waiting for a tracking number was removed.' ),
    );
    $n = 0;
    foreach ( $cases as $what => $case ) {
        $order_id = $base + 1 + $n++;
        fst_test_order_with_cost( $order_id );
        $tn           = '1ZTESTWAIT' . $order_id;
        $notes_before = count( $fst_test_orders[ $order_id ]->notes );
        $saves_before = $fst_test_orders[ $order_id ]->saves;
        $fst_test_row_updates = array();
        list( $answer, $added, $calls ) = fst_test_set_with_add( $order_id, $tn, $case[1], $case[0] );
        $box = FST_Shipment::get_box_cost( $tn );
        // The set finished first, then the add took what it left.
        fst_assert_same( array( null !== $case[2], $case[2] ? $case[2][0] : null, $case[2] ? $case[2][1] : null, null ), array( $added ? $added['waiting_cost_used'] : 'no add', $box ? $box['label_cost'] : null, $box ? $box['label_source'] : null, FST_Waiting_Cost::get( $order_id ) ), "{$what}: the add waited, then took what the set left ({$store})" );
        fst_assert_same( $case[2] ? (int) round( 100 * (float) $case[2][0] ) : 0, fst_test_cents( $order_id, array( $tn ) ), "{$what}: the amount once, on the box or waiting ({$store})" );
        if ( $case[2] ) {
            fst_assert_same( array( 'Shipping cost saved. It waits for a tracking number.', $case[2][0] ), array( fst_test_key_of( $answer, 'message' ), fst_test_key_of( fst_test_key_of( $answer, 'waiting_cost' ), 'label_cost' ) ), "{$what}: the set's answer names what it left waiting ({$store})" );
        } else {
            fst_assert_same( array( 'Waiting shipping cost removed.', null ), array( fst_test_key_of( $answer, 'message' ), fst_test_key_of( $answer, 'waiting_cost' ) ), "{$what}: the set's answer ({$store})" );
        }
        $set_notes = array_values( array_filter( array_slice( $fst_test_orders[ $order_id ]->notes, $notes_before ), function ( $note ) {
            return 0 === strpos( $note, 'ShipTracker:' ) && false === strpos( $note, 'moved to tracking number' );
        } ) );
        fst_assert_same( null === $case[3] ? array() : array( $case[3] ), $set_notes, "{$what}: its note ({$store})" );
        fst_assert_same( 1, count( $calls ), "{$what}: fst_waiting_cost_saved once ({$store})" );
        fst_assert_same( array(), $fst_test_row_updates, "{$what}: no meta row updated by its id ({$store})" );
    }
}
$fst_test_hpos = false;

// ---------------------------------------------------------------------------
echo "The order form's own save\n";
// ---------------------------------------------------------------------------

fst_test_order_with_cost( 930 );
$second = null;
$fst_test_before_row_delete = function () use ( &$second ) {
    $second = fst_test_add( 930, '1ZTESTFORMB', 2 );
};
$_POST = array( 'fst_tracking_nonce_field' => 'valid', 'fst_tracking_number' => '1ZTESTFORMA', 'fst_carrier' => 'ups', 'fst_use_waiting_cost' => '1' );
$service->save_tracking_data( 930 );
$_POST = array();
$fst_test_before_row_delete = null;
fst_assert_same( array( '12.50', null, false ), array( fst_test_box_cost( '1ZTESTFORMA' ), fst_test_box_cost( '1ZTESTFORMB' ), $second['waiting_cost_used'] ), 'the order form\'s save holds the lock too: its box has the cost, the add that came in waited and found nothing' );
fst_assert_same( true, fst_test_last_form_used(), 'and its fst_tracking_added result says it used it' );

/** waiting_cost_used of the last fst_tracking_added that came from the order form. */
function fst_test_last_form_used() {
    $used = null;
    foreach ( fst_test_actions_of( 'fst_tracking_added' ) as $call ) {
        if ( isset( $call[2]['source'] ) && 'order_form' === $call[2]['source'] ) {
            $used = $call[1]['waiting_cost_used'];
        }
    }
    return $used;
}

fst_test_finish();
