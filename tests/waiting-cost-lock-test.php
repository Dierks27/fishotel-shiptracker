<?php
/**
 * Plain-PHP test: every operation that reads and then writes a waiting
 * cost holds one short lock named for the order (MySQL's GET_LOCK, through
 * $wpdb), so two requests on one order run one after the other.
 *
 *   php tests/waiting-cost-lock-test.php
 *
 * Two requests run as Fibers (PHP 8.1+), switched at every point the
 * doubles of tests/bootstrap.php can stop at (each meta read, save, delete
 * and box write), in EVERY order those points allow; a request that asks
 * for a lock another one holds waits until it is free, as MySQL makes it
 * wait. Each run is checked against the two requests done one after the
 * other in the order they got the lock: where the cost is, what waits,
 * what each answer and order note says, fst_waiting_cost_saved. Pairs: a
 * save / change / unchanged re-save / removal against an add that takes the
 * cost, the "use the waiting cost" button on a box, and the removal of the
 * box that took it; two adds; a removal of that box and an add. Both order
 * stores.
 *
 * Then: a change goes through the order object's save (never an update of
 * a meta row by its id, which on the posts store skips WooCommerce's copy
 * to the HPOS tables); no TypeError whatever lands where; a change is never
 * lost; a first save never makes a second cost row; the lock refused in
 * time (nothing written, fst_order_busy); a database without named locks
 * (the operation goes on, one line logged); the lock let go on every path
 * and never two orders' locks at once.
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

$fst_test_order_copies = true;

$wpdb = new FST_Test_WPDB();

$fst_test_options['fst_label_sources'] = array( 'Partner A', 'EverythingAquatic' );

$service = new FST_Order();

const FST_LOCK_BUSY = 'This order is being changed in another window. Try again in a moment.';

/** The box's label cost and source, or null. */
function fst_lock_box( $tracking_number ) {
    $box = FST_Shipment::get_box_cost( $tracking_number );
    return $box && null !== $box['label_cost'] ? array( $box['label_cost'], $box['label_source'] ) : null;
}

/** What waits on an order as array( cost, source ), or null. */
function fst_lock_waits( $order_id ) {
    $waiting = FST_Waiting_Cost::get( $order_id );
    return $waiting ? array( $waiting['label_cost'], $waiting['label_source'] ) : null;
}

/** "$12.50 (EverythingAquatic)". */
function fst_lock_text( array $cost ) {
    return '$' . $cost[0] . ( null !== $cost[1] ? ' (' . $cost[1] . ')' : '' );
}

/** The ShipTracker notes of an order from note $from on. */
function fst_lock_notes( $order_id, $from ) {
    return array_values( array_filter( array_slice( $GLOBALS['fst_test_orders'][ $order_id ]->notes, $from ), function ( $note ) {
        return 0 === strpos( $note, 'ShipTracker:' );
    } ) );
}

/** Clear the lock double between runs. */
function fst_lock_reset() {
    $GLOBALS['fst_test_locks']           = array();
    $GLOBALS['fst_test_lock_log']        = array();
    $GLOBALS['fst_test_lock_waiting']    = array();
    $GLOBALS['fst_test_lock_most_held']  = 0;
    $GLOBALS['fst_test_fiber_waits_for'] = array();
    $GLOBALS['fst_test_lock_mode']       = 'serialize';
}

$fst_lock_hooks = array( 'fst_test_before_meta_read', 'fst_test_after_meta_read', 'fst_test_before_row_update', 'fst_test_after_row_update', 'fst_test_before_meta_save', 'fst_test_before_row_delete', 'fst_test_on_get_meta_data' );

/** Every hook point of the doubles stops the Fiber running there (and stays armed). */
function fst_lock_arm() {
    foreach ( $GLOBALS['fst_lock_hooks'] as $hook ) {
        $GLOBALS[ $hook ] = function () use ( $hook ) {
            fst_lock_arm_one( $hook );
            if ( Fiber::getCurrent() ) {
                Fiber::suspend( $hook );
            }
        };
    }
    foreach ( array( 'before_update', 'after_update' ) as $point ) {
        $GLOBALS['wpdb']->$point = function () use ( $point ) {
            $GLOBALS['wpdb']->$point = $GLOBALS['fst_lock_box_points'][ $point ];
            if ( Fiber::getCurrent() ) {
                Fiber::suspend( 'box ' . $point );
            }
        };
        $GLOBALS['fst_lock_box_points'][ $point ] = $GLOBALS['wpdb']->$point;
    }
}

function fst_lock_arm_one( $hook ) {
    $GLOBALS[ $hook ] = function () use ( $hook ) {
        fst_lock_arm_one( $hook );
        if ( Fiber::getCurrent() ) {
            Fiber::suspend( $hook );
        }
    };
}

function fst_lock_disarm() {
    foreach ( $GLOBALS['fst_lock_hooks'] as $hook ) {
        $GLOBALS[ $hook ] = null;
    }
    $GLOBALS['wpdb']->before_update = null;
    $GLOBALS['wpdb']->after_update  = null;
}

/**
 * Run two requests in every order their stopping points allow.
 *
 * @param callable $setup  Builds the state; returns array( name => callable, name => callable ).
 * @param callable $check  ( results by name, names in the order they first got a lock, label ).
 * @return int How many orders were run.
 */
function fst_lock_every_order( callable $setup, callable $check, $label ) {
    $queue = array( array() );
    $runs  = 0;
    while ( $queue ) {
        $prefix = array_shift( $queue );
        fst_lock_reset();
        $requests = $setup();
        $names    = array_keys( $requests );
        $fibers   = array();
        foreach ( $requests as $call ) {
            $fibers[] = new Fiber( function () use ( $call ) {
                try {
                    return $call();
                } catch ( Throwable $e ) {
                    return array( 'throwable' => get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
                }
            } );
        }
        $sessions = array( 'fiber' . spl_object_id( $fibers[0] ), 'fiber' . spl_object_id( $fibers[1] ) );
        $cache    = array( array(), array() );
        $started  = array( false, false );
        $results  = array();
        $step     = 0;
        $branch   = array();
        $stuck    = false;
        fst_lock_arm();
        while ( ! $fibers[0]->isTerminated() || ! $fibers[1]->isTerminated() ) {
            $runnable = array();
            foreach ( array( 0, 1 ) as $i ) {
                if ( $fibers[ $i ]->isTerminated() ) {
                    continue;
                }
                $wants = isset( $GLOBALS['fst_test_fiber_waits_for'][ $sessions[ $i ] ] ) ? $GLOBALS['fst_test_fiber_waits_for'][ $sessions[ $i ] ] : null;
                if ( null !== $wants && isset( $GLOBALS['fst_test_locks'][ $wants ] ) && $GLOBALS['fst_test_locks'][ $wants ][0] !== $sessions[ $i ] ) {
                    continue;
                }
                $runnable[] = $i;
            }
            if ( ! $runnable ) {
                $stuck = true;
                break;
            }
            if ( 2 === count( $runnable ) ) {
                if ( isset( $prefix[ $step ] ) ) {
                    $c = $prefix[ $step ];
                } else {
                    $c        = 0;
                    $branch[] = $step;
                }
                $step++;
            } else {
                $c = $runnable[0];
            }
            $GLOBALS['fst_test_request_cache'] = $cache[ $c ];
            if ( $started[ $c ] ) {
                $fibers[ $c ]->resume();
            } else {
                $started[ $c ] = true;
                $fibers[ $c ]->start();
            }
            $cache[ $c ]                       = $GLOBALS['fst_test_request_cache'];
            $GLOBALS['fst_test_request_cache'] = null;
            if ( $fibers[ $c ]->isTerminated() ) {
                $results[ $names[ $c ] ] = $fibers[ $c ]->getReturn();
            }
        }
        fst_lock_disarm();
        $runs++;

        $decisions = $prefix;
        foreach ( $branch as $b ) {
            $decisions[ $b ] = 0;
        }
        ksort( $decisions );
        foreach ( $branch as $b ) {
            $child   = array_slice( $decisions, 0, $b );
            $child[] = 1;
            $queue[] = $child;
        }

        // Who got the order's lock first.
        $order = array();
        foreach ( $GLOBALS['fst_test_lock_log'] as $entry ) {
            if ( 'get' === $entry[0] && '1' === $entry[3] ) {
                $i = array_search( $entry[2], $sessions, true );
                if ( false !== $i && ! in_array( $names[ $i ], $order, true ) ) {
                    $order[] = $names[ $i ];
                }
            }
        }
        $check( $results, $order, $label . ' #' . $runs . ( $stuck ? ' (stuck: both wait)' : '' ), $stuck );
    }
    return $runs;
}

/** A failure counted once per (label, kind of failure), with the first run that showed it. */
$fst_lock_failures = array();

function fst_lock_expect( $expected, $actual, $what, $label ) {
    global $fst_lock_failures, $fst_test_failed;
    if ( $expected === $actual ) {
        return true;
    }
    $key = preg_replace( '/ #\d+.*$/', '', $label ) . ' | ' . $what;
    if ( ! isset( $fst_lock_failures[ $key ] ) ) {
        $fst_lock_failures[ $key ] = true;
        $fst_test_failed++;
        echo "  FAIL {$label}: {$what}\n";
        echo '       expected: ' . str_replace( "\n", ' ', var_export( $expected, true ) ) . "\n";
        echo '       actual:   ' . str_replace( "\n", ' ', var_export( $actual, true ) ) . "\n";
    }
    return false;
}

// ---------------------------------------------------------------------------
// The model: the requests done one after the other in lock order.
// ---------------------------------------------------------------------------

/**
 * Apply one request to the model state and say what it must answer.
 *
 * @param array  $state waits (array( cost, source ) | null), boxes (tn => array | null), hooks (list).
 * @param string $op    set | add | card | removal.
 * @param array  $args  set: the cost (array( cost, source )) or null (remove); add / card / removal: tn.
 * @return array The expected answer: message, plus waiting_cost / used / back / error.
 */
function fst_lock_model( array &$state, $op, array $args, $order_id ) {
    $waits = $state['waits'];
    if ( 'set' === $op ) {
        $new = $args['cost'];
        if ( null === $new ) {
            if ( ! $waits ) {
                return array( 'message' => 'No shipping cost was waiting.', 'waiting_cost' => null, 'notes' => array() );
            }
            $state['waits']   = null;
            $state['hooks'][] = array( $order_id, null, $waits );
            return array( 'message' => 'Waiting shipping cost removed.', 'waiting_cost' => null, 'notes' => array( 'ShipTracker: the shipping cost ' . fst_lock_text( $waits ) . ' waiting for a tracking number was removed.' ) );
        }
        $notes = array();
        if ( ! $waits ) {
            $notes[] = 'ShipTracker: shipping cost ' . fst_lock_text( $new ) . ' saved. It waits for a tracking number.';
        } elseif ( $waits !== $new ) {
            $notes[] = 'ShipTracker: the shipping cost waiting for a tracking number changed from ' . fst_lock_text( $waits ) . ' to ' . fst_lock_text( $new ) . '.';
        }
        $state['waits']   = $new;
        $state['hooks'][] = array( $order_id, $new, $waits );
        return array( 'message' => 'Shipping cost saved. It waits for a tracking number.', 'waiting_cost' => $new, 'notes' => $notes );
    }
    if ( 'add' === $op ) {
        $tn = $args['tn'];
        if ( $waits ) {
            $state['boxes'][ $tn ] = $waits;
            $state['waits']        = null;
            return array( 'message' => 'Tracking added successfully! The waiting shipping cost $' . $waits[0] . ' is now on this box.', 'used' => true, 'notes' => array( 'ShipTracker: the waiting shipping cost ' . fst_lock_text( $waits ) . ' moved to tracking number ' . $tn . '.' ) );
        }
        $state['boxes'][ $tn ] = null;
        return array( 'message' => 'Tracking added successfully! No shipping cost was waiting any more: this box has no cost yet.', 'used' => false, 'notes' => array() );
    }
    if ( 'card' === $op ) {
        $tn = $args['tn'];
        if ( $waits ) {
            $state['boxes'][ $tn ] = $waits;
            $state['waits']        = null;
            return array( 'message' => 'Label cost saved.', 'used' => true, 'notes' => array( 'ShipTracker: the waiting shipping cost ' . fst_lock_text( $waits ) . ' moved to tracking number ' . $tn . '.' ) );
        }
        return array( 'error' => 'fst_no_waiting_cost', 'notes' => array() );
    }
    // removal of the box that took the cost.
    $tn  = $args['tn'];
    $box = $state['boxes'][ $tn ];
    unset( $state['boxes'][ $tn ] );
    if ( $waits ) {
        return array( 'message' => 'Tracking removed. Its shipping cost ' . fst_lock_text( $box ) . ' went with it: another shipping cost is already waiting on this order.', 'back' => false, 'notes' => array( 'ShipTracker: the box ' . $tn . ' was removed. Its shipping cost ' . fst_lock_text( $box ) . ' went with it: another shipping cost is already waiting on this order.' ) );
    }
    $state['waits']   = $box;
    $state['hooks'][] = array( $order_id, $box, null );
    return array( 'message' => 'Tracking removed. Its shipping cost ' . fst_lock_text( $box ) . ' waits for a tracking number again.', 'back' => true, 'notes' => array( 'ShipTracker: the box ' . $tn . ' was removed. Its shipping cost ' . fst_lock_text( $box ) . ' waits for a tracking number again.' ) );
}

/** What one real answer says, in the model's words. */
function fst_lock_answer( $op, $answer ) {
    if ( is_wp_error( $answer ) ) {
        return array( 'error' => $answer->get_error_code() );
    }
    if ( ! is_array( $answer ) ) {
        return array( 'not an answer' => $answer );
    }
    if ( isset( $answer['throwable'] ) ) {
        return $answer;
    }
    if ( 'set' === $op ) {
        $w = isset( $answer['waiting_cost'] ) ? $answer['waiting_cost'] : null;
        return array( 'message' => $answer['message'], 'waiting_cost' => $w ? array( $w['label_cost'], $w['label_source'] ) : null );
    }
    if ( 'add' === $op || 'card' === $op ) {
        return array( 'message' => $answer['message'], 'used' => $answer['waiting_cost_used'] );
    }
    return array( 'message' => $answer['message'], 'back' => $answer['waiting_cost_back'] );
}

$fst_lock_order_id = 3000;

/**
 * Run one pair in every order and check each run against the model.
 *
 * @param string     $label
 * @param array|null $start_waits What waits before (array( cost, source ) or null).
 * @param array      $ops   name => array( op, args ); the box a card / removal acts on is made in the set-up.
 */
function fst_lock_pair( $label, $start_waits, array $ops ) {
    global $service, $fst_test_orders;
    $ctx   = array();
    $setup = function () use ( &$ctx, $start_waits, $ops ) {
        global $service, $fst_test_orders, $fst_lock_order_id;
        $GLOBALS['wpdb']             = new FST_Test_WPDB();
        $GLOBALS['fst_test_actions'] = array();
        $order_id                    = ++$fst_lock_order_id;
        $fst_test_orders             = array( $order_id => new WC_Order( $order_id, array( $order_id * 10 + 1, $order_id * 10 + 2, $order_id * 10 + 3 ) ) );
        $boxes = array();
        $sid   = array();
        foreach ( $ops as $name => $op ) {
            if ( 'card' === $op[0] ) {
                $made          = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => $op[1]['tn'] . $order_id, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 3 ) ) );
                $sid[ $name ]  = $made['shipment_id'];
                $boxes[ $op[1]['tn'] . $order_id ] = null;
            }
            if ( 'removal' === $op[0] ) {
                $service->set_waiting_cost( $order_id, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
                $made         = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => $op[1]['tn'] . $order_id, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 3 ), 'use_waiting_cost' => '1' ) );
                $sid[ $name ] = $made['shipment_id'];
                $boxes[ $op[1]['tn'] . $order_id ] = array( '12.50', 'EverythingAquatic' );
            }
        }
        if ( $start_waits ) {
            $service->set_waiting_cost( $order_id, array( 'label_cost' => $start_waits[0], 'label_source' => $start_waits[1] ) );
        }
        $ctx = array(
            'order_id' => $order_id,
            'boxes'    => $boxes,
            'notes'    => count( $fst_test_orders[ $order_id ]->notes ),
            'hooks'    => count( fst_test_actions_of( 'fst_waiting_cost_saved' ) ),
        );
        $calls = array();
        foreach ( $ops as $name => $op ) {
            $line = 'add' === $op[0] && isset( $op[1]['line'] ) ? $op[1]['line'] : 1;
            switch ( $op[0] ) {
                case 'set':
                    $args = null === $op[1]['cost'] ? array( 'label_cost' => '' ) : array( 'label_cost' => $op[1]['cost'][0], 'label_source' => $op[1]['cost'][1] );
                    $calls[ $name ] = function () use ( $order_id, $args ) {
                        return $GLOBALS['service']->set_waiting_cost( $order_id, $args );
                    };
                    break;
                case 'add':
                    $tn             = $op[1]['tn'] . $order_id;
                    $calls[ $name ] = function () use ( $order_id, $tn, $line ) {
                        return $GLOBALS['service']->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => $tn, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + $line ), 'use_waiting_cost' => '1' ) );
                    };
                    break;
                case 'card':
                    $id             = $sid[ $name ];
                    $calls[ $name ] = function () use ( $id ) {
                        return $GLOBALS['service']->set_label_cost( $id, array( 'use_waiting_cost' => '1' ) );
                    };
                    break;
                default:
                    $id             = $sid[ $name ];
                    $calls[ $name ] = function () use ( $id ) {
                        return $GLOBALS['service']->remove_tracking( $id );
                    };
            }
        }
        return $calls;
    };

    $orders_seen = array();
    $check       = function ( array $results, array $order, $run, $stuck ) use ( &$ctx, &$orders_seen, $ops, $start_waits ) {
        global $fst_test_orders;
        $orders_seen[ implode( ' then ', $order ) ] = true;
        $order_id = $ctx['order_id'];
        fst_lock_expect( false, $stuck, 'the two requests never wait for each other forever', $run );
        foreach ( $results as $name => $result ) {
            fst_lock_expect( false, is_array( $result ) && isset( $result['throwable'] ), $name . ': no PHP error (' . ( is_array( $result ) && isset( $result['throwable'] ) ? $result['throwable'] : '' ) . ')', $run );
        }
        // Every request that reads and writes the cost held the order's lock.
        $locking = array();
        foreach ( $ops as $name => $op ) {
            $refused_before = 'card' === $op[0] && is_wp_error( $results[ $name ] ) && ! in_array( $name, $order, true );
            if ( ! $refused_before ) {
                $locking[] = $name;
            }
        }
        fst_lock_expect( array(), array_values( array_diff( $locking, $order ) ), 'every request held the order lock', $run );
        fst_lock_expect( array(), $GLOBALS['fst_test_locks'], 'no lock is held at the end', $run );
        fst_lock_expect( true, $GLOBALS['fst_test_lock_most_held'] <= 1, 'never two locks at once', $run );
        fst_lock_expect( array(), $fst_test_orders[ $order_id ]->second_rows, 'no second cost row', $run );

        // The model, in lock order; a card refused before its lock first.
        $state = array( 'waits' => $start_waits, 'boxes' => array(), 'hooks' => array() );
        foreach ( $ctx['boxes'] as $tn => $box ) {
            $state['boxes'][ $tn ] = $box;
        }
        // A card refused before its lock read that nothing waited: after the other request.
        $sequence = $order;
        foreach ( $ops as $name => $op ) {
            if ( ! in_array( $name, $sequence, true ) ) {
                $sequence[] = $name;
            }
        }
        $notes = array();
        foreach ( $sequence as $name ) {
            $op       = $ops[ $name ];
            $args     = $op[1];
            if ( isset( $args['tn'] ) ) {
                $args['tn'] .= $order_id;
            }
            $expected = fst_lock_model( $state, $op[0], $args, $order_id );
            $notes    = array_merge( $notes, $expected['notes'] );
            unset( $expected['notes'] );
            fst_lock_expect( $expected, fst_lock_answer( $op[0], $results[ $name ] ), $name . ' answers what happened', $run );
        }
        fst_lock_expect( $state['waits'], fst_lock_waits( $order_id ), 'what waits', $run );
        foreach ( $state['boxes'] as $tn => $box ) {
            fst_lock_expect( $box, fst_lock_box( $tn ), 'the box ' . preg_replace( '/\d+$/', '', $tn ), $run );
        }
        fst_lock_expect( $notes, fst_lock_notes( $order_id, $ctx['notes'] ), 'the order notes', $run );
        $hooks = array();
        foreach ( array_slice( fst_test_actions_of( 'fst_waiting_cost_saved' ), $ctx['hooks'] ) as $call ) {
            $hooks[] = array( $call[0], $call[1] ? array( $call[1]['label_cost'], $call[1]['label_source'] ) : null, $call[2] ? array( $call[2]['label_cost'], $call[2]['label_source'] ) : null );
        }
        fst_lock_expect( $state['hooks'], $hooks, 'fst_waiting_cost_saved', $run );
    };

    $before = $GLOBALS['fst_test_failed'];
    $runs   = fst_lock_every_order( $setup, $check, $label );
    fst_assert_same( $before, $GLOBALS['fst_test_failed'], "{$label}: {$runs} orders of events, each one as the two requests done one after the other" );
    $both = array_keys( $ops );
    fst_assert_same( true, isset( $orders_seen[ $both[0] . ' then ' . $both[1] ], $orders_seen[ $both[1] . ' then ' . $both[0] ] ), "{$label}: each of the two had the lock first in some run (" . implode( ', ', array_keys( $orders_seen ) ) . ')' );
}

$old   = array( '12.50', 'EverythingAquatic' );
$kinds = array(
    'a change'             => array( '13.00', 'Partner A' ),
    'an unchanged re-save' => array( '12.50', 'EverythingAquatic' ),
    'a source-only change' => array( '12.50', 'Partner A' ),
    'a removal'            => null,
);

if ( ! class_exists( 'Fiber' ) ) {
    echo "Every order of events: SKIPPED (Fibers need PHP 8.1)\n";
} else {
    foreach ( array( false, true ) as $hpos ) {
        $fst_test_hpos = $hpos;
        $store         = $hpos ? 'HPOS on' : 'HPOS off';

        // -------------------------------------------------------------------
        echo "Every order of events ({$store})\n";
        // -------------------------------------------------------------------

        foreach ( $kinds as $kind => $cost ) {
            fst_lock_pair( "{$kind} and an add ({$store})", $old, array( 'set' => array( 'set', array( 'cost' => $cost ) ), 'add' => array( 'add', array( 'tn' => '1ZLOCKADD' ) ) ) );
            fst_lock_pair( "{$kind} and the button on a box ({$store})", $old, array( 'set' => array( 'set', array( 'cost' => $cost ) ), 'card' => array( 'card', array( 'tn' => '1ZLOCKCARD' ) ) ) );
            fst_lock_pair( "{$kind} and removing the box that took the cost ({$store})", null, array( 'set' => array( 'set', array( 'cost' => $cost ) ), 'removal' => array( 'removal', array( 'tn' => '1ZLOCKGONE' ) ) ) );
        }
        fst_lock_pair( "a first save and an add ({$store})", null, array( 'set' => array( 'set', array( 'cost' => array( '13.00', 'Partner A' ) ) ), 'add' => array( 'add', array( 'tn' => '1ZLOCKADD' ) ) ) );
        fst_lock_pair( "two adds ({$store})", $old, array( 'one' => array( 'add', array( 'tn' => '1ZLOCKONE' ) ), 'two' => array( 'add', array( 'tn' => '1ZLOCKTWO', 'line' => 2 ) ) ) );
        fst_lock_pair( "removing the box that took the cost and an add ({$store})", null, array( 'removal' => array( 'removal', array( 'tn' => '1ZLOCKGONE' ) ), 'add' => array( 'add', array( 'tn' => '1ZLOCKADD' ) ) ) );
    }
    $fst_test_hpos = false;
}

// ---------------------------------------------------------------------------
// The four faults of the last version, by name.
// ---------------------------------------------------------------------------

/** A fresh order with $12.50 (EverythingAquatic) waiting. */
function fst_lock_order( $order_id, $with_cost = true ) {
    global $fst_test_orders, $service;
    fst_lock_reset();
    $fst_test_orders[ $order_id ] = new WC_Order( $order_id, array( $order_id * 10 + 1, $order_id * 10 + 2 ) );
    if ( $with_cost ) {
        $service->set_waiting_cost( $order_id, array( 'label_cost' => '12.50', 'label_source' => 'EverythingAquatic' ) );
    }
}

/** A request of its own. */
function fst_lock_request( callable $call ) {
    return fst_test_as_request( function () use ( $call ) {
        try {
            return $call();
        } catch ( FST_Test_Lock_Wait $wait ) {
            throw $wait; // It waits for the lock: run again once it is free.
        } catch ( Throwable $e ) {
            return array( 'throwable' => get_class( $e ) . ': ' . $e->getMessage() );
        }
    } );
}

function fst_lock_add( $order_id, $tn, $line = 1 ) {
    return fst_lock_request( function () use ( $order_id, $tn, $line ) {
        return $GLOBALS['service']->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => $tn, 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + $line ), 'use_waiting_cost' => '1' ) );
    } );
}

function fst_lock_set( $order_id, array $args ) {
    return fst_lock_request( function () use ( $order_id, $args ) {
        return $GLOBALS['service']->set_waiting_cost( $order_id, $args );
    } );
}

foreach ( array( false, true ) as $hpos ) {
    $fst_test_hpos = $hpos;
    $store         = $hpos ? 'HPOS on' : 'HPOS off';
    $base          = $hpos ? 4100 : 4000;

    // -----------------------------------------------------------------------
    echo "1. A change goes through the order object's save ({$store})\n";
    // -----------------------------------------------------------------------

    // On the posts store with WooCommerce's compatibility sync on, only an
    // order save copies the order to the HPOS tables: an update of the meta
    // row by its id would leave the old amount there.
    fst_lock_order( $base );
    $fst_test_row_updates = array();
    $saves                = $fst_test_orders[ $base ]->saves;
    $changed              = fst_lock_set( $base, array( 'label_cost' => '13.00', 'label_source' => 'Partner A' ) );
    fst_assert_same( array(), $fst_test_row_updates, "no meta row updated by its id ({$store})" );
    fst_assert_same( true, $fst_test_orders[ $base ]->saves > $saves, "the order was saved ({$store})" );
    fst_assert_same( array( '13.00', 'Partner A' ), fst_lock_waits( $base ), "and holds the new amount ({$store})" );
    fst_assert_same( 'Shipping cost saved. It waits for a tracking number.', is_array( $changed ) && isset( $changed['message'] ) ? $changed['message'] : $changed, "the answer ({$store})" );

    // -----------------------------------------------------------------------
    echo "2. No PHP error, whatever lands where ({$store})\n";
    // -----------------------------------------------------------------------

    // An add run at each point of a change (the last version: a TypeError
    // when the add's delete landed between the change's check and reload).
    $errors = array();
    $points = 0;
    for ( $k = 1; $k <= 30; $k++ ) {
        $order_id = $base + 10 + $k;
        fst_lock_order( $order_id );
        $count   = 0;
        $fired   = false;
        $added   = null;
        $arm_all = null;
        $arm_all = function () use ( &$arm_all, &$count, &$fired, &$added, $k, $order_id ) {
            foreach ( $GLOBALS['fst_lock_hooks'] as $hook ) {
                $GLOBALS[ $hook ] = function () use ( &$arm_all, &$count, &$fired, &$added, $k, $order_id ) {
                    $count++;
                    if ( ! $fired && $count === $k ) {
                        $fired = true;
                        fst_lock_disarm();
                        fst_test_call_hook( function () use ( &$added, $order_id ) {
                            $added = fst_lock_add( $order_id, '1ZLOCKPT' . $order_id );
                        } );
                        return;
                    }
                    $arm_all();
                };
            }
        };
        $arm_all();
        $answer = fst_lock_set( $order_id, array( 'label_cost' => '13.00', 'label_source' => 'Partner A' ) );
        fst_lock_disarm();
        if ( ! $fired ) {
            break;
        }
        $points++;
        foreach ( array( 'change' => $answer, 'add' => $added ) as $who => $result ) {
            if ( is_array( $result ) && isset( $result['throwable'] ) ) {
                $errors[] = "point {$k}, {$who}: " . $result['throwable'];
            }
        }
        $box   = fst_lock_box( '1ZLOCKPT' . $order_id );
        $waits = fst_lock_waits( $order_id );
        if ( ! ( ( array( '13.00', 'Partner A' ) === $box && null === $waits ) || ( array( '12.50', 'EverythingAquatic' ) === $box && array( '13.00', 'Partner A' ) === $waits ) ) ) {
            $errors[] = "point {$k}: box " . var_export( $box, true ) . ', waits ' . var_export( $waits, true );
        }
    }
    fst_assert_same( array(), $errors, "an add at each of the change's {$points} points: no PHP error, and the box and what waits are one of the two orders ({$store})" );

    // -----------------------------------------------------------------------
    echo "3. A change is never lost ({$store})\n";
    // -----------------------------------------------------------------------

    // The change comes in after the add read the cost row and before its
    // delete (the last version: the change was lost, and the add's answer
    // named 13.00 while the box had 12.50). With the lock it waits for the add.
    $order_id = $base + 60;
    fst_lock_order( $order_id );
    $changed                    = null;
    $fst_test_before_row_delete = function () use ( &$changed, $order_id ) {
        $changed = fst_lock_set( $order_id, array( 'label_cost' => '13.00', 'label_source' => 'Partner A' ) );
    };
    $added                      = fst_lock_add( $order_id, '1ZLOCKLOST' . $order_id );
    $fst_test_before_row_delete = null;
    fst_assert_same( true, null !== $changed, "the change came in between the add's read and its delete ({$store})" );
    fst_assert_same( array( array( '12.50', 'EverythingAquatic' ), array( '13.00', 'Partner A' ) ), array( fst_lock_box( '1ZLOCKLOST' . $order_id ), fst_lock_waits( $order_id ) ), "the box has what it took, the change waits ({$store})" );
    fst_assert_same( 'Tracking added successfully! The waiting shipping cost $12.50 is now on this box.', is_array( $added ) && isset( $added['message'] ) ? $added['message'] : $added, "the add's answer names what is on its box ({$store})" );
    fst_assert_same( array( '13.00', 'Partner A' ), is_array( $changed ) && isset( $changed['waiting_cost']['label_cost'] ) ? array( $changed['waiting_cost']['label_cost'], $changed['waiting_cost']['label_source'] ) : $changed, "the change's answer names what waits ({$store})" );

    // -----------------------------------------------------------------------
    echo "4. A first save never makes a second cost row ({$store})\n";
    // -----------------------------------------------------------------------

    // The box that took the cost is removed (its cost comes back) while a
    // first save of another cost is being made on the same order.
    $order_id = $base + 70;
    fst_lock_order( $order_id );
    $took                      = fst_lock_add( $order_id, '1ZLOCKTWO' . $order_id );
    $saved                     = null;
    $fst_test_before_meta_save = function () use ( &$saved, $order_id ) {
        $saved = fst_lock_set( $order_id, array( 'label_cost' => '9.00', 'label_source' => 'Partner A' ) );
    };
    $removed                   = fst_lock_request( function () use ( $took ) {
        return $GLOBALS['service']->remove_tracking( $took['shipment_id'] );
    } );
    $fst_test_before_meta_save = null;
    fst_assert_same( array(), $fst_test_orders[ $order_id ]->second_rows, "no second cost row ({$store})" );
    fst_assert_same( array( array( '9.00', 'Partner A' ), true ), array( fst_lock_waits( $order_id ), is_array( $removed ) && isset( $removed['waiting_cost_back'] ) ? $removed['waiting_cost_back'] : $removed ), "the cost came back, then the save changed it ({$store})" );
    fst_assert_same( 1, count( array_filter( $fst_test_orders[ $order_id ]->notes, function ( $note ) {
        return 'ShipTracker: the shipping cost waiting for a tracking number changed from $12.50 (EverythingAquatic) to $9.00 (Partner A).' === $note;
    } ) ), "and its note is the one of a change ({$store})" );

    // The other way round: the first save is made, then the removal finds
    // another cost waiting ("went with it").
    $order_id = $base + 71;
    fst_lock_order( $order_id );
    $took                      = fst_lock_add( $order_id, '1ZLOCKTWO' . $order_id );
    $removed                   = null;
    $fst_test_before_meta_save = function () use ( &$removed, $took ) {
        $removed = fst_lock_request( function () use ( $took ) {
            return $GLOBALS['service']->remove_tracking( $took['shipment_id'] );
        } );
    };
    $saved                     = fst_lock_set( $order_id, array( 'label_cost' => '9.00', 'label_source' => 'Partner A' ) );
    $fst_test_before_meta_save = null;
    fst_assert_same( array(), $fst_test_orders[ $order_id ]->second_rows, "the other way round: no second cost row ({$store})" );
    fst_assert_same( array( array( '9.00', 'Partner A' ), false ), array( fst_lock_waits( $order_id ), is_array( $removed ) && isset( $removed['waiting_cost_back'] ) ? $removed['waiting_cost_back'] : $removed ), "the other way round: the save waits, the box's cost went with it ({$store})" );
}
$fst_test_hpos = false;

// ---------------------------------------------------------------------------
echo "The lock not had in time\n";
// ---------------------------------------------------------------------------

/** The stored order's meta, its notes and the shipment rows. */
function fst_lock_snapshot( $order_id ) {
    global $fst_test_orders, $wpdb;
    return array(
        json_encode( $fst_test_orders[ $order_id ]->get_meta_data() ),
        $fst_test_orders[ $order_id ]->notes,
        isset( $wpdb->tables[ $wpdb->prefix . 'fst_shipments' ] ) ? $wpdb->tables[ $wpdb->prefix . 'fst_shipments' ] : array(),
        count( fst_test_actions_of( 'fst_waiting_cost_saved' ) ),
        count( fst_test_actions_of( 'fst_tracking_added' ) ),
    );
}

$order_id = 4500;
fst_lock_order( $order_id );
$card = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => '1ZLOCKBUSYCARD', 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 2 ) ) );
$took = null;
$fst_test_orders[4501] = new WC_Order( 4501, array( 45011 ) );
$service->set_waiting_cost( 4501, array( 'label_cost' => '7.00' ) );
$took = $service->add_tracking( array( 'order_id' => 4501, 'tracking_number' => '1ZLOCKBUSYGONE', 'carrier' => 'ups', 'line_item_ids' => array( 45011 ), 'use_waiting_cost' => '1' ) );

$busy_calls = array(
    'a save'                           => function () use ( $order_id ) {
        return $GLOBALS['service']->set_waiting_cost( $order_id, array( 'label_cost' => '13.00' ) );
    },
    'a removal of the cost'            => function () use ( $order_id ) {
        return $GLOBALS['service']->set_waiting_cost( $order_id, array( 'label_cost' => '' ) );
    },
    'an add with the waiting cost'     => function () use ( $order_id ) {
        return $GLOBALS['service']->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => '1ZLOCKBUSYADD', 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 1 ), 'use_waiting_cost' => '1' ) );
    },
    'the button on a box'              => function () use ( $card ) {
        return $GLOBALS['service']->set_label_cost( $card['shipment_id'], array( 'use_waiting_cost' => '1', 'box_weight' => '3' ) );
    },
    'removing the box that took a cost' => function () use ( $took ) {
        return $GLOBALS['service']->remove_tracking( $took['shipment_id'] );
    },
);
foreach ( $busy_calls as $what => $call ) {
    $snapshots = array( fst_lock_snapshot( $order_id ), fst_lock_snapshot( 4501 ) );
    fst_lock_reset();
    $fst_test_lock_mode = 'busy';
    $answer             = fst_lock_request( $call );
    $fst_test_lock_mode = 'serialize';
    fst_assert_error( $answer, 'fst_order_busy', "{$what}: refused as busy" );
    fst_assert_same( FST_LOCK_BUSY, is_wp_error( $answer ) ? $answer->get_error_message() : '', "{$what}: the sentence" );
    fst_assert_same( $snapshots, array( fst_lock_snapshot( $order_id ), fst_lock_snapshot( 4501 ) ), "{$what}: nothing written" );
    $released = array_filter( $fst_test_lock_log, function ( $entry ) {
        return 'release' === $entry[0];
    } );
    fst_assert_same( array(), array_values( $released ), "{$what}: no lock to let go" );
}
fst_assert_same( array( '12.50', 'EverythingAquatic' ), fst_lock_waits( $order_id ), 'the cost still waits' );

// ---------------------------------------------------------------------------
echo "A database without named locks\n";
// ---------------------------------------------------------------------------

$order_id = 4600;
fst_lock_order( $order_id );
$fst_test_log_lines = array();
fst_lock_reset();
$fst_test_lock_mode = 'none';
$answer             = fst_lock_set( $order_id, array( 'label_cost' => '13.00', 'label_source' => 'Partner A' ) );
$added              = fst_lock_add( $order_id, '1ZLOCKNONE' );
$fst_test_lock_mode = 'serialize';
fst_assert_same( 'Shipping cost saved. It waits for a tracking number.', is_array( $answer ) && isset( $answer['message'] ) ? $answer['message'] : $answer, 'the save goes on' );
fst_assert_same( array( true, array( '13.00', 'Partner A' ), null ), array( is_array( $added ) && ! empty( $added['waiting_cost_used'] ), fst_lock_box( '1ZLOCKNONE' ), fst_lock_waits( $order_id ) ), 'the add goes on and takes it' );
$lines = array_values( array_filter( $fst_test_log_lines, function ( $line ) {
    return 'shiptracker' === $line[2];
} ) );
fst_assert_same( 1, count( $lines ), 'one line is logged' );
fst_assert_same( 'warning', $lines ? $lines[0][0] : '', 'as a warning' );
fst_assert_same( array(), array_values( array_filter( $fst_test_lock_log, function ( $entry ) {
    return 'release' === $entry[0];
} ) ), 'and no lock is let go that was never had' );

// ---------------------------------------------------------------------------
echo "The lock is let go on every path\n";
// ---------------------------------------------------------------------------

/** GET_LOCK / RELEASE_LOCK pairs of the log: every lock had is let go once, and nothing else is let go. */
function fst_lock_balanced() {
    $held = array();
    foreach ( $GLOBALS['fst_test_lock_log'] as $entry ) {
        if ( 'get' === $entry[0] && '1' === $entry[3] ) {
            $held[ $entry[1] ] = isset( $held[ $entry[1] ] ) ? $held[ $entry[1] ] + 1 : 1;
        } elseif ( 'release' === $entry[0] ) {
            if ( empty( $held[ $entry[1] ] ) || '1' !== $entry[3] ) {
                return false;
            }
            $held[ $entry[1] ]--;
        }
    }
    return array() === array_filter( $held ) && array() === $GLOBALS['fst_test_locks'];
}

// Success.
$order_id = 4700;
fst_lock_order( $order_id );
fst_lock_reset();
fst_lock_set( $order_id, array( 'label_cost' => '13.00' ) );
fst_assert_same( array( true, 1 ), array( fst_lock_balanced(), count( $fst_test_lock_log ) / 2 ), 'a save: had once, let go once' );

// A refusal inside (a local pickup).
$fst_test_orders[4701] = new WC_Order( 4701, array( 47011 ), array( '_fst_ship_mode' => 'local' ) );
fst_lock_reset();
$refused = fst_lock_set( 4701, array( 'label_cost' => '13.00' ) );
fst_assert_error( $refused, 'fst_order_has_ship_mode', 'a local pickup: refused' );
fst_assert_same( true, fst_lock_balanced(), 'a refusal: the lock is let go' );

// An exception thrown inside.
$order_id = 4702;
fst_lock_order( $order_id );
fst_lock_reset();
WC_Order::$on_save = function () {
    throw new RuntimeException( 'the database went away' );
};
$thrown = fst_lock_set( $order_id, array( 'label_cost' => '13.00' ) );
WC_Order::$on_save = null;
fst_assert_same( true, is_array( $thrown ) && isset( $thrown['throwable'] ) && false !== strpos( $thrown['throwable'], 'the database went away' ), 'an exception inside: it goes on up' );
fst_assert_same( true, fst_lock_balanced(), 'an exception inside: the lock is let go' );

// Every operation, and the lock name.
$order_id = 4703;
fst_lock_order( $order_id );
fst_lock_reset();
$card  = $service->add_tracking( array( 'order_id' => $order_id, 'tracking_number' => '1ZLOCKPATHCARD', 'carrier' => 'ups', 'line_item_ids' => array( $order_id * 10 + 2 ) ) );
$used  = $service->set_label_cost( $card['shipment_id'], array( 'use_waiting_cost' => '1' ) );
$back  = $service->remove_tracking( $card['shipment_id'] );
$added = fst_lock_add( $order_id, '1ZLOCKPATHADD' );
fst_assert_same( array( true, true, true ), array( $used['waiting_cost_used'], $back['waiting_cost_back'], $added['waiting_cost_used'] ), 'the button, a removal that brings the cost back, an add' );
fst_assert_same( true, fst_lock_balanced(), 'each one let its lock go' );
$names = array_values( array_unique( array_map( function ( $entry ) {
    return $entry[1];
}, $fst_test_lock_log ) ) );
fst_assert_same( array( 'fst_waiting_cost_wp_' . $order_id ), $names, 'one lock name: the table prefix and the order id' );
$has_name = method_exists( 'FST_Waiting_Cost', 'lock_name' );
fst_assert_same( true, $has_name && strlen( FST_Waiting_Cost::lock_name( PHP_INT_MAX ) ) <= 64, 'a name within MySQL\'s 64 characters' );
$wpdb->prefix = str_repeat( 'long_prefix_', 8 );
fst_assert_same( true, $has_name && strlen( FST_Waiting_Cost::lock_name( PHP_INT_MAX ) ) <= 64, 'also with a long table prefix' );
fst_assert_same( true, $has_name && FST_Waiting_Cost::lock_name( 1 ) !== FST_Waiting_Cost::lock_name( 2 ), 'and one name per order' );
$wpdb->prefix = 'wp_';

// ---------------------------------------------------------------------------
echo "Never two orders' locks at once\n";
// ---------------------------------------------------------------------------

// A source order's card takes its combined order's cost: only the combined
// order is locked. A removed box gives its cost back to another order: only
// that order is locked.
$fst_test_orders[4800] = new WC_Order( 4800, array( 48000 ), array( '_fishotel_is_fulfillment' => '1', '_fishotel_fulfillment_sources' => '4801,4802' ), 'fulfillment' );
$fst_test_orders[4801] = new WC_Order( 4801, array( 48011 ), array( '_fishotel_fulfilled_by_order' => 4800 ) );
$fst_test_orders[4802] = new WC_Order( 4802, array( 48021 ), array( '_fishotel_fulfilled_by_order' => 4800 ) );
$service->set_waiting_cost( 4800, array( 'label_cost' => '16.00', 'label_source' => 'EverythingAquatic' ) );
$fan = $service->add_tracking( array( 'order_id' => 4800, 'tracking_number' => '1ZLOCKFAN', 'carrier' => 'ups', 'line_item_ids' => array( 48011, 48021 ) ) );
fst_lock_reset();
$used = $service->set_label_cost( $fan['shipment_ids'][0], array( 'use_waiting_cost' => '1', 'waiting_from_order_id' => '4800' ) );
fst_assert_same( true, is_array( $used ) && $used['waiting_cost_used'], 'a source order\'s box took its combined order\'s cost' );
fst_assert_same( array( array( 'fst_waiting_cost_wp_4800' ), 1 ), array( array_values( array_unique( array_map( function ( $entry ) {
    return $entry[1];
}, $fst_test_lock_log ) ) ), $fst_test_lock_most_held ), 'only the combined order was locked, one lock at a time' );

fst_lock_reset();
$service->remove_tracking( $fan['shipment_ids'][0] );
$back = $service->remove_tracking( $fan['shipment_ids'][1] );
fst_assert_same( array( true, 4800 ), array( $back['waiting_cost_back'], $back['waiting_cost_order_id'] ), 'removing the shared box gave the cost back to the combined order' );
fst_assert_same( array( true, 1 ), array( fst_lock_balanced(), $fst_test_lock_most_held ), 'one lock at a time, each let go' );

fst_test_finish();
