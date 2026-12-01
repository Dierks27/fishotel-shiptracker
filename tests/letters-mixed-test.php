<?php
/**
 * Plain-PHP test for the owner's answers of 1 Dec 2026 about timing and
 * medication + sticker orders.
 *
 *   A. No scans: a mailed letter with no final local scan counts as
 *      delivered 10 days after Mark mailed (it was 7), and the number is a
 *      Letters setting ("delivered_no_scan_days", whole days, 3 to 60).
 *   B. Medication + sticker: the supplier ships the medication, the owner
 *      adds its tracking number the usual way. Once the letter is printed
 *      AND every line has a shipment, the order is Shipped — in either
 *      order, by every way of adding tracking. It is Completed when the
 *      package is delivered AND the letter counts as delivered — also when
 *      the tracking number was added with every line ticked (the box then
 *      lists the sticker line too; the sticker is still in the letter).
 *   C. The words on the order: the print note, the letter box lines.
 *
 *   php tests/letters-mixed-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed. Every name
 * is invented.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

require_once ABSPATH . 'includes/carriers/class-fst-carrier-usps-letter.php';
require_once ABSPATH . 'includes/letters/class-fst-letters.php';
require_once ABSPATH . 'includes/class-fst-easypost.php';
require_once ABSPATH . 'includes/class-fst-tracker.php';

if ( ! function_exists( 'do_action' ) ) {
    function do_action() {}
}
if ( ! function_exists( 'wp_mail' ) ) {
    function wp_mail() {
        return true;
    }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $s ) {
        return trim( (string) $s );
    }
}

$wpdb = new FST_Test_WPDB();

function fst_mx_call( $class, $method, array $args = array(), $missing = '(missing)' ) {
    if ( ! method_exists( $class, $method ) ) {
        echo "  -- {$class}::{$method}() does not exist\n";
        return $missing;
    }
    $ref = new ReflectionMethod( $class, $method );
    $ref->setAccessible( true );
    return $ref->isStatic() ? $ref->invokeArgs( null, $args ) : $ref->invokeArgs( new $class(), $args );
}

/** A medication + sticker order: line X1 = medication, X2 = sticker. */
function fst_mx_order( $id, $status = 'processing' ) {
    global $fst_test_orders;
    $order = new WC_Order( $id, array( $id * 10 + 1, $id * 10 + 2 ), array( FST_Letters::STICKER_META => '1' ), $status );
    $order->item_meta[ $id * 10 + 2 ] = array( '_fh_sticker' => 'free' );
    $order->item_names               = array( $id * 10 + 1 => 'Invented Medication 100 g', $id * 10 + 2 => 'Blue Tang Sticker' );
    $fst_test_orders[ $id ]          = $order;
    return $order;
}

/** "Print letter label": the letter rows as create_letter() makes them, then the label page's record_print(). */
function fst_mx_print( $order, array $extra = array() ) {
    global $wpdb;
    $fields  = FST_Letters::letter_shipment_fields( $order, 'IMB' . $order->get_id() . 'N' . ( $wpdb->insert_id + 1 ) );
    $ship_id = FST_Shipment::create( $fields );
    $wpdb->insert( 'wp_fst_letters', array_merge( array(
        'shipment_id'          => $ship_id,
        'order_id'             => $order->get_id(),
        'imb'                  => $fields['tracking_number'],
        'tracking_code'        => '',
        'contents'             => 'sticker',
        'state'                => 'active',
        'flag'                 => '',
        'print_count'          => 0,
        'replaces'             => 0,
        'label_printed_at'     => null,
        'mailed_at'            => null,
        'first_scan_at'        => null,
        'final_scan_at'        => null,
        'delivered_counted_at' => null,
        'mailed_emailed_at'    => null,
        'local_emailed_at'     => null,
    ), $extra ) );
    $letter = FST_Letters::get( $wpdb->insert_id );
    FST_Letters::record_print( $letter );
    return FST_Letters::get( $letter->id );
}

/** The Shipments box / REST: FST_Order::add_tracking() with the ticked lines. */
function fst_mx_box( $order, array $line_ids ) {
    static $n = 0;
    $n++;
    return ( new FST_Order() )->add_tracking( array(
        'order_id'        => $order->get_id(),
        'tracking_number' => sprintf( '1ZTESTMIX%09d', $n ),
        'carrier'         => 'ups',
        'line_item_ids'   => $line_ids,
    ) );
}

/** The order form's own save: no item list. */
function fst_mx_form( $order ) {
    static $n = 0;
    $n++;
    $_POST = array( 'fst_tracking_nonce_field' => 'valid', 'fst_tracking_number' => sprintf( '1ZTESTFORM%08d', $n ), 'fst_carrier' => 'ups' );
    ( new FST_Order() )->save_tracking_data( $order->get_id() );
    $_POST = array();
}

/** The package is delivered (what a carrier poll or the EasyPost webhook does). */
function fst_mx_package_delivered( $order ) {
    foreach ( FST_Shipment::get_by_order( $order->get_id() ) as $s ) {
        if ( 'usps_letter' === $s->carrier || 'delivered' === $s->status ) {
            continue;
        }
        $old = $s->status;
        FST_Shipment::update( $s->id, array( 'status' => 'delivered' ) );
        ( new FST_Tracker() )->process_status_change_external( FST_Shipment::get( $s->id ), $old, 'delivered' );
    }
}

/** Mark mailed at $when, without the e-mail. */
function fst_mx_mailed( $letter, $when ) {
    global $wpdb;
    $wpdb->update( 'wp_fst_letters', array( 'mailed_at' => $when ), array( 'id' => $letter->id ) );
    FST_Shipment::update( $letter->shipment_id, array( 'status' => 'in_transit' ) );
}

/** The final local scan at $when. */
function fst_mx_final_scan( $letter, $when ) {
    global $wpdb;
    $wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => $when, 'local_emailed_at' => $when ), array( 'id' => $letter->id ) );
    FST_Shipment::update( $letter->shipment_id, array( 'status' => 'out_for_delivery' ) );
}

function fst_mx_cron( $letter ) {
    return FST_Letters::count_delivered( FST_Letters::get( $letter->id ) );
}

function fst_mx_notes( $order ) {
    return implode( "\n", array_merge( $order->notes, $order->status_notes ) );
}

$fst_test_options['fst_auto_complete_orders'] = '1';
$fst_test_options['fst_letter_settings']      = array( 'email_in_transit' => 'no', 'email_out_for_delivery' => 'no', 'email_likely_delivered' => 'no' );
$fst_test_options['fst_status_actions']       = array( 'delivered' => array( 'order_status' => 'completed' ) );
$fst_test_now                                 = '2026-12-20 09:00:00';

// ---------------------------------------------------------------------------
echo "A. No scans: 10 days, and a setting\n";
// ---------------------------------------------------------------------------
fst_assert_same( 10, fst_mx_call( 'FST_Letters', 'no_scan_delivered_days' ), 'the default is 10 days' );
fst_assert_same( 10, FST_Letters::get_settings()['delivered_no_scan_days'] ?? null, 'the Letters setting exists, 10 when never saved' );
fst_assert_same( '2026-12-08 10:00:00', FST_Letters::delivered_at( 'in_transit', '', '2026-11-28 10:00:00', 'active' ), 'mailed, no scans: counts as delivered 10 days after mailing' );
fst_assert_same( false, FST_Letters::counts_as_delivered( 'in_transit', '', '2026-12-08 09:59:59', '2026-11-28 10:00:00' ), 'one second short of 10 days: not yet' );
fst_assert_same( false, FST_Letters::counts_as_delivered( 'in_transit', '', '2026-12-05 10:00:00', '2026-11-28 10:00:00' ), '7 days on: not yet (it was 7)' );
fst_assert_same( true, FST_Letters::counts_as_delivered( 'in_transit', '', '2026-12-08 10:00:00', '2026-11-28 10:00:00' ), '10 days on: counts' );
fst_assert_same( '2026-12-07 08:00:00', FST_Letters::delivered_at( 'out_for_delivery', '2026-12-06 08:00:00', '2026-11-28 10:00:00', 'active' ), 'a final local scan still decides: 24 hours after it' );
fst_assert_same( '', FST_Letters::delivered_at( 'exception', '', '2026-11-28 10:00:00', 'active' ), 'forwarded / returned: never' );

foreach ( array( 14 => 14, '21' => 21, 3 => 3, 60 => 60, 2 => 3, 0 => 10, -5 => 10, 'abc' => 10, 400 => 60, '12.7' => 12 ) as $typed => $used ) {
    $fst_test_options['fst_letter_settings']['delivered_no_scan_days'] = $typed;
    fst_assert_same( $used, fst_mx_call( 'FST_Letters', 'no_scan_delivered_days' ), 'typed ' . var_export( $typed, true ) . ' → ' . $used . ' days' );
}
$fst_test_options['fst_letter_settings']['delivered_no_scan_days'] = 14;
fst_assert_same( '2026-12-12 10:00:00', FST_Letters::delivered_at( 'in_transit', '', '2026-11-28 10:00:00', 'active' ), 'set to 14: 14 days after mailing' );
fst_assert_same(
    'No scan at the customer\'s post office yet — completes 12-12-26 10:00 AM (14 days after it was mailed)',
    FST_Letters::completion_line( '', '2026-12-01 09:00:00', true, '2026-11-28 10:00:00' ),
    'the letter box line follows the setting'
);
unset( $fst_test_options['fst_letter_settings']['delivered_no_scan_days'] );
fst_assert_same(
    'No scan at the customer\'s post office yet — completes 12-08-26 10:00 AM (10 days after it was mailed)',
    FST_Letters::completion_line( '', '2026-12-01 09:00:00', true, '2026-11-28 10:00:00' ),
    'the letter box line says 10 days'
);
fst_assert_same( 1, preg_match( '/^10 days after it was mailed/', (string) FST_Letters::delivered_reason( (object) array( 'final_scan_at' => null ) ) ), 'the order note says 10 days' );

// Nothing the owner reads still says 7 days.
$stale = array();
foreach ( array( 'includes/letters/class-fst-letters.php', 'includes/letters/class-fst-letters-admin.php', 'includes/letters/class-fst-ivmtr.php', 'includes/class-fst-tracker.php', 'CLAUDE.md', 'CHANGELOG.md', 'tests/README.md' ) as $file ) {
    foreach ( file( ABSPATH . $file ) as $i => $line ) {
        if ( preg_match( '/\b(7|seven) days\b|\ba week\b/i', $line ) && ! preg_match( '/it was 7|was 7 days|instead of 7|not 7|30 Days/i', $line ) ) {
            $stale[] = $file . ':' . ( $i + 1 );
        }
    }
}
fst_assert_same( array(), $stale, 'no "7 days" left in the code, the changelog or the docs' );

// The save keeps the number in bounds and the Letters tab has the field.
$admin = file_get_contents( ABSPATH . 'includes/letters/class-fst-letters-admin.php' );
fst_assert_same( 1, preg_match( '/name="fst_letter\[delivered_no_scan_days\]"/', $admin ), 'the Letters tab has the field' );
fst_assert_same( 1, preg_match( "/'delivered_no_scan_days'\s*=>/", $admin ), 'the save stores it' );

// The cron SQL uses the setting.
$src = file_get_contents( ABSPATH . 'includes/letters/class-fst-letters.php' );
preg_match( '/function count_due_delivered\(.*?\n    \}\n/s', $src, $m );
fst_assert_same( 1, preg_match( '/no_scan_delivered_days\(\)/', isset( $m[0] ) ? $m[0] : '' ), 'the cron query counts with the setting' );

// ---------------------------------------------------------------------------
echo "\nB. Medication + sticker: Shipped once the letter is printed and every line has a shipment\n";
// ---------------------------------------------------------------------------
// Letter first.
$o = fst_mx_order( 100 );
fst_mx_print( $o );
fst_assert_same( 'processing', $o->get_status(), 'letter printed first: still Processing (the medication has no tracking number yet)' );
fst_assert_same( 1, preg_match( '/will be marked Shipped when the rest of the order has a tracking number/', fst_mx_notes( $o ) ), '... and the note says what happens next, in plain words' );
fst_mx_box( $o, array( 1001 ) );
fst_assert_same( 'shipped', $o->get_status(), '... then the tracking number with the medication line: Shipped' );

// Tracking first.
$o = fst_mx_order( 101 );
fst_mx_box( $o, array( 1011 ) );
fst_assert_same( 'processing', $o->get_status(), 'tracking number first (medication line): still Processing' );
fst_mx_print( $o );
fst_assert_same( 'shipped', $o->get_status(), '... then the letter is printed: Shipped' );

// Every line ticked.
$o = fst_mx_order( 102 );
fst_mx_print( $o );
fst_mx_box( $o, array( 1021, 1022 ) );
fst_assert_same( 'shipped', $o->get_status(), 'letter first, then tracking with every line ticked: Shipped' );
$o = fst_mx_order( 103 );
fst_mx_box( $o, array( 1031, 1032 ) );
fst_assert_same( 'shipped', $o->get_status(), 'tracking with every line ticked first: Shipped' );
fst_mx_print( $o );
fst_assert_same( 'shipped', $o->get_status(), '... the letter printed after: still Shipped' );

// The order form's own save (no item list).
$o = fst_mx_order( 104 );
fst_mx_print( $o );
fst_mx_form( $o );
fst_assert_same( 'shipped', $o->get_status(), 'letter first, then the order form\'s save: Shipped' );
$o = fst_mx_order( 105 );
fst_mx_form( $o );
fst_mx_print( $o );
fst_assert_same( 'shipped', $o->get_status(), 'the order form\'s save first, then the letter: Shipped' );

// Nothing ticked is refused, as on 1.9.18.
$o = fst_mx_order( 106 );
fst_mx_print( $o );
fst_assert_error( fst_mx_box( $o, array() ), 'fst_no_items', 'tracking with nothing ticked is refused, as on 1.9.18' );
fst_assert_same( 'processing', $o->get_status(), '... and the order stays Processing' );

echo "\n   Completed: the package delivered AND the letter counted as delivered, whichever comes last\n";
$tracker   = new FST_Tracker();
$delivered = new ReflectionMethod( 'FST_Tracker', 'is_order_fully_delivered' );
$delivered->setAccessible( true );

// Medication line in the box; scans on; package first.
$o = fst_mx_order( 110 );
$l = fst_mx_print( $o );
fst_mx_box( $o, array( 1101 ) );
fst_mx_mailed( $l, '2026-12-15 10:00:00' );
fst_mx_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'medication line in the box: package delivered, letter in the mail → Shipped' );
fst_mx_final_scan( $l, '2026-12-19 12:00:00' );
fst_assert_same( 'not_yet', fst_mx_cron( $l ), '... 21 hours after the final local scan: not yet' );
$fst_test_now = '2026-12-20 12:00:00';
fst_assert_same( 'completed', fst_mx_cron( $l ), '... 24 hours after it: the letter completes the order' );
fst_assert_same( 'completed', $o->get_status(), '... Completed' );
$fst_test_now = '2026-12-20 09:00:00';

// EVERY line in the box (the theme's box with all lines ticked, REST with every line): the sticker is still in the letter.
foreach ( array( 'box' => 'every line ticked', 'form' => 'the order form\'s save' ) as $route => $what ) {
    foreach ( array( 'letter first', 'tracking first' ) as $sequence ) {
        $id = 'box' === $route ? ( 'letter first' === $sequence ? 120 : 121 ) : ( 'letter first' === $sequence ? 122 : 123 );
        $o  = fst_mx_order( $id );
        if ( 'letter first' === $sequence ) {
            $l = fst_mx_print( $o );
        }
        'box' === $route ? fst_mx_box( $o, array( $id * 10 + 1, $id * 10 + 2 ) ) : fst_mx_form( $o );
        if ( 'tracking first' === $sequence ) {
            $l = fst_mx_print( $o );
        }
        fst_mx_mailed( $l, '2026-12-15 10:00:00' );
        fst_assert_same( false, $delivered->invoke( $tracker, $o ), "{$what}, {$sequence}: package not delivered yet → not fully delivered" );
        fst_mx_package_delivered( $o );
        fst_assert_same( 'shipped', $o->get_status(), "{$what}, {$sequence}: package delivered while the letter is in the mail → stays Shipped" );
        fst_assert_same( 1, preg_match( '/still pending|letter/i', fst_mx_notes( $o ) ), '... with a note' );
        fst_assert_same( 'not_yet', fst_mx_cron( $l ), '... 5 days after mailing, no scans: not yet' );
        $fst_test_now = '2026-12-25 10:00:00';
        fst_assert_same( 'completed', fst_mx_cron( $l ), '... 10 days after mailing with no scans: the letter completes the order' );
        fst_assert_same( 'completed', $o->get_status(), '... Completed' );
        $fst_test_now = '2026-12-20 09:00:00';
    }
}

// The letter counts first, the package comes last.
$o = fst_mx_order( 130 );
fst_mx_box( $o, array( 1301, 1302 ) );
$l = fst_mx_print( $o );
fst_mx_mailed( $l, '2026-12-01 10:00:00' );
fst_assert_same( 'partial', fst_mx_cron( $l ), 'every line ticked: the letter counts first (mailed 19 days ago) → the order waits for the package' );
fst_assert_same( 'shipped', $o->get_status(), '... Shipped' );
fst_mx_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), '... then the package is delivered: Completed (by the package rule, unchanged)' );

// The box was delivered before any letter existed: the order waits for the
// sticker letter (the reviews of 1 Dec: it used to complete here, with the
// sticker never mailed and the order gone from the "Stickers to mail by
// letter" line). letters-review2-test.php has the rule in full.
$o = fst_mx_order( 140 );
fst_mx_box( $o, array( 1401, 1402 ) );
fst_mx_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'every line ticked and delivered before any letter was printed: stays Shipped (the sticker is still to mail)' );
$l = fst_mx_print( $o );
fst_assert_same( 'shipped', $o->get_status(), '... the letter printed afterwards: still Shipped' );
fst_mx_mailed( $l, '2026-12-09 10:00:00' );
fst_assert_same( 'completed', fst_mx_cron( $l ), '... mailed, 11 days on: the letter completes the order (the same end as letter first)' );

// An order that was completed by hand stays Completed whatever the letter does.
$o = fst_mx_order( 141 );
fst_mx_box( $o, array( 1411, 1412 ) );
fst_mx_package_delivered( $o );
$o->update_status( 'completed', 'by hand' );
$l = fst_mx_print( $o );
fst_assert_same( 'completed', $o->get_status(), 'Completed by hand before any letter: a letter printed afterwards does not knock it back' );
fst_mx_mailed( $l, '2026-12-19 10:00:00' );
fst_assert_same( 'completed', $o->get_status(), '... nor does Mark mailed' );

// A letter that was never marked mailed keeps the order open, and the box says why.
$o = fst_mx_order( 150 );
fst_mx_box( $o, array( 1501, 1502 ) );
$l = fst_mx_print( $o );
fst_mx_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'letter printed but never marked mailed, package delivered: Shipped' );
fst_assert_same( 1, preg_match( '/Mark mailed/', (string) fst_mx_call( 'FST_Letters', 'unmailed_line', array( true, 'shipped', true ) ) ), '... and the letter box says to click Mark mailed' );

// A voided letter no longer holds the order; a letter replaced by a Resend does not either.
$o = fst_mx_order( 160 );
fst_mx_box( $o, array( 1601, 1602 ) );
$l = fst_mx_print( $o );
$wpdb->update( 'wp_fst_letters', array( 'state' => 'voided' ), array( 'id' => $l->id ) );
$wpdb->delete( 'wp_fst_shipments', array( 'id' => $l->shipment_id ) );
fst_mx_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'the letter was removed (voided), the package is delivered: the order waits for a new letter (its sticker is still to mail)' );
$o = fst_mx_order( 161 );
unset( $fst_test_orders[161] );
$o = new WC_Order( 161, array( 1611, 1612 ), array(), 'processing' ); // Not flagged: the sticker goes in the shop's box.
$o->item_meta[1612]   = array( '_fh_sticker' => 'free' );
$fst_test_orders[161] = $o;
fst_mx_box( $o, array( 1611, 1612 ) );
$l = fst_mx_print( $o );
$wpdb->update( 'wp_fst_letters', array( 'state' => 'voided' ), array( 'id' => $l->id ) );
$wpdb->delete( 'wp_fst_shipments', array( 'id' => $l->shipment_id ) );
fst_mx_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), 'an order that was never flagged for a letter: a letter made by mistake and removed no longer holds it' );

$o   = fst_mx_order( 170 );
fst_mx_box( $o, array( 1701 ) );
$old = fst_mx_print( $o );
fst_mx_mailed( $old, '2026-12-01 10:00:00' );
$wpdb->update( 'wp_fst_letters', array( 'state' => 'resent' ), array( 'id' => $old->id ) );
$new = fst_mx_print( $o, array( 'replaces' => $old->id ) );
fst_mx_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'Resend: the lost letter does not count, the new one is not mailed yet → Shipped' );
fst_mx_mailed( $new, '2026-12-09 10:00:00' );
fst_assert_same( 'completed', fst_mx_cron( $new ), '... the new letter, mailed 11 days ago: completes the order' );

// The lost letter turns up after all (a final local scan on the resent one): that counts too.
$o   = fst_mx_order( 180 );
fst_mx_box( $o, array( 1801, 1802 ) );
$old = fst_mx_print( $o );
fst_mx_mailed( $old, '2026-12-01 10:00:00' );
$wpdb->update( 'wp_fst_letters', array( 'state' => 'resent' ), array( 'id' => $old->id ) );
$new = fst_mx_print( $o, array( 'replaces' => $old->id ) );
fst_mx_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'Resend, every line in the box: waits for a letter' );
fst_mx_final_scan( $old, '2026-12-18 12:00:00' );
fst_assert_same( 'completed', fst_mx_cron( $old ), '... the first letter is scanned at the local post office after all: 24 hours on, Completed' );

// Packages alone are exactly as before.
$o = fst_mx_order( 190 );
unset( $o->item_meta[1902] );
$fst_test_orders[190] = $o;
fst_mx_box( $o, array( 1901, 1902 ) );
fst_assert_same( 'shipped', $o->get_status(), 'no letter at all: Shipped from the box' );
fst_mx_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), '... Completed when it is delivered' );
$o = fst_mx_order( 191 );
$o->delete_meta_data( FST_Letters::STICKER_META ); // A package order: no sticker by letter.
fst_mx_form( $o );
fst_mx_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), 'a delivered box with every line and no letter: Completed' );
$wpdb->insert( 'wp_fst_shipments', array( 'order_id' => 192, 'tracking_number' => '1ZTESTOLD0000000192', 'carrier' => 'ups', 'status' => 'delivered', 'line_item_ids' => null ) );
$o = fst_mx_order( 192, 'shipped' );
$o->delete_meta_data( FST_Letters::STICKER_META );
fst_assert_same( true, $delivered->invoke( $tracker, $o ), 'an old delivered box with no item list still covers its whole order' );

// ---------------------------------------------------------------------------
echo "\nC. The words on the order\n";
// ---------------------------------------------------------------------------
fst_assert_same(
    'Sticker letter printed. The order will be marked Shipped when the rest of the order has a tracking number.',
    fst_mx_call( 'FST_Letters', 'unmailed_line', array( true, 'processing', false, 'sticker' ) ),
    'letter box, printed, medication without tracking yet'
);
fst_assert_same(
    'Click Mark mailed once it is in the mail: the customer is told then, and the order can only complete after that.',
    fst_mx_call( 'FST_Letters', 'unmailed_line', array( true, 'shipped', true, 'sticker' ) ),
    'letter box, printed, everything has a shipment: what to do next'
);
fst_assert_same( '', fst_mx_call( 'FST_Letters', 'unmailed_line', array( false, 'processing', false, 'sticker' ) ), 'not printed yet: no line' );

fst_assert_same(
    'Final local scan 12-19-26 12:00 PM (post office time) — completes 12-20-26 12:00 PM',
    FST_Letters::completion_line( '2026-12-19 12:00:00', '2026-12-20 09:00:00', true, '2026-12-15 10:00:00', true ),
    'sticker-only (or the rest is delivered): "completes"'
);
fst_assert_same(
    'Final local scan 12-19-26 12:00 PM (post office time) — counts as delivered 12-20-26 12:00 PM. The order completes when the package is delivered too.',
    FST_Letters::completion_line( '2026-12-19 12:00:00', '2026-12-20 09:00:00', true, '2026-12-15 10:00:00', 'package' ),
    'the package is still on its way: the box says the order waits for it'
);
fst_assert_same(
    'No scan at the customer\'s post office yet — counts as delivered 12-25-26 10:00 AM (10 days after it was mailed). The order completes once the rest of the order has a tracking number and is delivered.',
    FST_Letters::completion_line( '', '2026-12-20 09:00:00', true, '2026-12-15 10:00:00', false ),
    'the medication has no tracking number yet: the box says so'
);
fst_assert_same(
    'Final local scan 12-18-26 12:00 PM (post office time) — counted as delivered 12-19-26 12:00 PM. The order completes when the package is delivered too.',
    FST_Letters::completion_line( '2026-12-18 12:00:00', '2026-12-20 09:00:00', true, '2026-12-15 10:00:00', 'package' ),
    'the letter has counted, the package has not arrived: the box still says what the order waits for'
);

// What the letter box should say about the rest of the order.
$o = fst_mx_order( 200 );
$l = fst_mx_print( $o );
fst_assert_same( false, fst_mx_call( 'FST_Letters', 'rest_of_order', array( $o ) ), 'rest of the order: no tracking number yet' );
fst_mx_box( $o, array( 2001 ) );
fst_assert_same( 'package', fst_mx_call( 'FST_Letters', 'rest_of_order', array( $o ) ), 'rest of the order: a package on its way' );
fst_mx_package_delivered( $o );
fst_assert_same( true, fst_mx_call( 'FST_Letters', 'rest_of_order', array( $o ) ), 'rest of the order: delivered' );

// A letter's status in the order notes reads as it does everywhere else.
$o = fst_mx_order( 210, 'shipped' );
$l = fst_mx_print( $o );
fst_mx_mailed( $l, '2026-12-19 10:00:00' );
fst_mx_final_scan( $l, '2026-12-20 08:00:00' );
FST_Letters::handle_status_change( FST_Shipment::get( $l->shipment_id ), 'in_transit', 'out_for_delivery' );
fst_assert_same( 1, preg_match( '/status changed: In Transit → At Local Post Office/', fst_mx_notes( $o ) ), 'the order note says "At Local Post Office", not "Out for Delivery"' );

fst_test_finish();
