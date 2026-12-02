<?php
/**
 * Plain-PHP test for what the three reviews of 1 Dec 2026 found.
 *
 *   1. A letter that was counted as delivered stays delivered: a setting
 *      changed since, or a scan seen late, must not leave a medication +
 *      sticker order at Shipped for good.
 *   2. An order whose sticker goes by letter (FisHotel Misc's flag) waits
 *      for that letter, also when the supplier's tracking number was added
 *      with every line ticked before any letter was made.
 *   3. The words: "one more update about this envelope", "stickers" on a
 *      sticker-only order, "Sticker letter printed", "and 3 more", the
 *      optional third e-mail, a Completed order's letter box, "Mailed"
 *      with USPS scans off, the flag notes.
 *   4. A letter USPS forwards or returns raises a flag for the owner.
 *   5. The Letters setting that holds back WooCommerce's "Completed order"
 *      e-mail on an order with a package and a sticker letter (off unless
 *      ticked; nothing changes for packages while it is off).
 *   6. The upgrade makes the two e-mail columns whatever 1.10.0 build ran
 *      before; the install zip leaves CLAUDE.md out.
 *   7. Guards the earlier tests did not notice being switched off.
 *   8. "Remove letter": a label made by mistake no longer holds its order.
 *
 *   php tests/letters-review2-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed. Every name
 * is invented.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

function esc_html( $s ) {
    return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false );
}
function esc_attr( $s ) {
    return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false );
}
function esc_url( $s ) {
    return str_replace( array( '"', "'", '<', '>' ), '', (string) $s );
}
function wp_strip_all_tags( $s ) {
    return trim( strip_tags( (string) $s ) );
}
function date_i18n( $f, $t ) {
    return gmdate( 'Y-m-d', $t );
}
function get_bloginfo( $what = '' ) {
    return 'Invented Reef Shop';
}
function home_url() {
    return 'https://shop.example';
}
function is_email( $s ) {
    return (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[a-z]+$/i', (string) $s );
}
function do_action() {}
function sanitize_textarea_field( $s ) {
    return trim( (string) $s );
}
function wp_mail( $to, $subject, $body, $headers = '' ) {
    $GLOBALS['fst_mail'][] = array( 'to' => $to, 'subject' => $subject, 'body' => $body );
    return true;
}

require_once ABSPATH . 'includes/class-fst-email.php';
require_once ABSPATH . 'includes/carriers/class-fst-carrier-usps-letter.php';
require_once ABSPATH . 'includes/letters/class-fst-letters.php';
require_once ABSPATH . 'includes/class-fst-easypost.php';
require_once ABSPATH . 'includes/class-fst-tracker.php';

$wpdb                = new FST_Test_WPDB();
$GLOBALS['fst_mail'] = array();

function fst_r2_call( $class, $method, array $args = array(), $missing = '(missing)' ) {
    if ( ! method_exists( $class, $method ) ) {
        echo "  -- {$class}::{$method}() does not exist\n";
        return $missing;
    }
    $ref = new ReflectionMethod( $class, $method );
    $ref->setAccessible( true );
    return $ref->isStatic() ? $ref->invokeArgs( null, $args ) : $ref->invokeArgs( new $class(), $args );
}

/** A medication + sticker order: line X1 = medication, X2 = sticker. $flagged = FisHotel Misc's "sticker goes by letter". */
function fst_r2_order( $id, $status = 'processing', $flagged = true ) {
    global $fst_test_orders;
    $order = new WC_Order( $id, array( $id * 10 + 1, $id * 10 + 2 ), $flagged ? array( FST_Letters::STICKER_META => '1' ) : array(), $status );
    $order->item_meta[ $id * 10 + 2 ] = array( '_fh_sticker' => 'free' );
    $order->item_names               = array( $id * 10 + 1 => 'Invented Medication 100 g', $id * 10 + 2 => 'Blue Tang Sticker' );
    $order->billing_first_name       = 'Rory';
    $order->billing_email            = 'customer' . $id . '@example.com';
    $fst_test_orders[ $id ]          = $order;
    return $order;
}

/** "Print letter label": the rows as create_letter() makes them, then the label page's record_print(). */
function fst_r2_print( $order, array $extra = array(), $contents = 'sticker' ) {
    global $wpdb;
    $fields  = FST_Letters::letter_shipment_fields( $order, 'IMB' . $order->get_id() . 'N' . ( $wpdb->insert_id + 1 ) );
    $ship_id = FST_Shipment::create( $fields );
    $wpdb->insert( 'wp_fst_letters', array_merge( array(
        'shipment_id'          => $ship_id,
        'order_id'             => $order->get_id(),
        'imb'                  => $fields['tracking_number'],
        'tracking_code'        => '',
        'contents'             => $contents,
        'state'                => 'active',
        'flag'                 => '',
        'flag_dismissed'       => 0,
        'print_count'          => 0,
        'scan_count'           => 0,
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

function fst_r2_box( $order, array $line_ids ) {
    static $n = 0;
    $n++;
    return ( new FST_Order() )->add_tracking( array(
        'order_id'        => $order->get_id(),
        'tracking_number' => sprintf( '1ZTESTREV%09d', $n ),
        'carrier'         => 'ups',
        'line_item_ids'   => $line_ids,
    ) );
}

function fst_r2_package_delivered( $order ) {
    foreach ( FST_Shipment::get_by_order( $order->get_id() ) as $s ) {
        if ( 'usps_letter' === $s->carrier || 'delivered' === $s->status ) {
            continue;
        }
        $old = $s->status;
        FST_Shipment::update( $s->id, array( 'status' => 'delivered' ) );
        ( new FST_Tracker() )->process_status_change_external( FST_Shipment::get( $s->id ), $old, 'delivered' );
    }
}

function fst_r2_mailed( $letter, $when ) {
    global $wpdb;
    $wpdb->update( 'wp_fst_letters', array( 'mailed_at' => $when, 'mailed_emailed_at' => $when ), array( 'id' => $letter->id ) );
    FST_Shipment::update( $letter->shipment_id, array( 'status' => 'in_transit' ) );
}

function fst_r2_final_scan( $letter, $when ) {
    global $wpdb;
    $wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => $when, 'local_emailed_at' => $when ), array( 'id' => $letter->id ) );
    FST_Shipment::update( $letter->shipment_id, array( 'status' => 'out_for_delivery' ) );
}

function fst_r2_cron( $letter ) {
    return FST_Letters::count_delivered( FST_Letters::get( $letter->id ) );
}

function fst_r2_notes( $order ) {
    return implode( "\n", array_merge( $order->notes, $order->status_notes ) );
}

function fst_r2_has( $needle, $haystack, $label ) {
    fst_assert_same( true, is_string( $haystack ) && false !== strpos( $haystack, $needle ), $label );
}

function fst_r2_lacks( $needle, $haystack, $label ) {
    fst_assert_same( true, is_string( $haystack ) && false === stripos( $haystack, $needle ), $label );
}

$quiet_settings = array( 'email_in_transit' => 'no', 'email_out_for_delivery' => 'no', 'email_likely_delivered' => 'no', 'email_admin_flags' => 'no' );

$fst_test_options['fst_auto_complete_orders'] = '1';
$fst_test_options['fst_letter_settings']      = $quiet_settings;
$fst_test_options['fst_status_actions']       = array( 'delivered' => array( 'order_status' => 'completed' ) );
$fst_test_now                                 = '2026-12-20 09:00:00';

$src_letters = file_get_contents( ABSPATH . 'includes/letters/class-fst-letters.php' );
$src_admin   = file_get_contents( ABSPATH . 'includes/letters/class-fst-letters-admin.php' );
$fn_body     = static function ( $src, $name ) {
    return preg_match( '/function ' . preg_quote( $name, '/' ) . '\(.*?\n    \}\n/s', $src, $m ) ? $m[0] : '';
};

// ---------------------------------------------------------------------------
echo "1. Counted as delivered once: it stays delivered\n";
// ---------------------------------------------------------------------------
// The days box is raised after the count.
$o = fst_r2_order( 300 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3001 ) );
fst_r2_mailed( $l, '2026-12-09 10:00:00' ); // 11 days ago.
fst_assert_same( 'partial', fst_r2_cron( $l ), 'no scans, 11 days after mailing: the letter is counted, the order waits for the package' );
$fst_test_options['fst_letter_settings']['delivered_no_scan_days'] = 20;
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), '... the days box is raised to 20, then the package is delivered: Completed (the letter was counted)' );
unset( $fst_test_options['fst_letter_settings']['delivered_no_scan_days'] );

// The hours box is raised after the count.
$o = fst_r2_order( 301 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3011 ) );
fst_r2_mailed( $l, '2026-12-15 10:00:00' );
fst_r2_final_scan( $l, '2026-12-19 08:00:00' ); // 25 hours ago.
fst_assert_same( 'partial', fst_r2_cron( $l ), 'final local scan 25 hours ago: counted, the order waits for the package' );
$fst_test_options['fst_letter_settings']['likely_delivered_hours'] = 72;
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), '... the hours box is raised to 72, then the package is delivered: Completed' );
unset( $fst_test_options['fst_letter_settings']['likely_delivered_hours'] );

// A later scan is seen after the count (the 24 hours would start again).
$o = fst_r2_order( 302 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3021 ) );
fst_r2_mailed( $l, '2026-12-15 10:00:00' );
fst_r2_final_scan( $l, '2026-12-19 08:00:00' );
fst_assert_same( 'partial', fst_r2_cron( $l ), 'counted 24 hours after the final local scan' );
$wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => '2026-12-20 08:30:00' ), array( 'id' => $l->id ) );
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), '... a later scan shows up, then the package is delivered: Completed' );

// Still not for a letter USPS forwarded / returned after the count.
$o = fst_r2_order( 303 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3031 ) );
fst_r2_mailed( $l, '2026-12-15 10:00:00' );
fst_r2_final_scan( $l, '2026-12-19 08:00:00' );
fst_r2_cron( $l );
FST_Shipment::update( $l->shipment_id, array( 'status' => 'exception' ) );
$wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => null ), array( 'id' => $l->id ) );
fst_r2_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'counted, then forwarded / returned: the order waits (Resend)' );

// A letter that was never counted still waits its time.
$o = fst_r2_order( 304 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3041 ) );
fst_r2_mailed( $l, '2026-12-15 10:00:00' );
fst_r2_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'not counted yet (mailed 5 days ago): the order waits for the letter' );

// ---------------------------------------------------------------------------
echo "\n2. The sticker goes by letter: the order waits for that letter, also before one is made\n";
// ---------------------------------------------------------------------------
$fst_test_options['fst_letters_since'] = strtotime( '2026-12-01 00:00:00 UTC' );

$o = fst_r2_order( 310 );
fst_r2_box( $o, array( 3101, 3102 ) );
fst_assert_same( 'shipped', $o->get_status(), 'tracking with every line ticked, no letter yet: Shipped (the medication is on its way)' );
fst_r2_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), '... the package is delivered before any letter was made: NOT Completed (the sticker is still to mail)' );
$l = fst_r2_print( $o );
fst_assert_same( 'shipped', $o->get_status(), '... the letter is printed: still Shipped' );
fst_r2_mailed( $l, '2026-12-09 10:00:00' );
fst_assert_same( 'completed', fst_r2_cron( $l ), '... mailed, 11 days on with no scans: the letter completes the order' );
fst_assert_same( 'completed', $o->get_status(), '... Completed: the same end as printing the letter first' );

fst_assert_same( array( 3112 ), fst_r2_call( 'FST_Letters', 'lines_waiting_for_a_letter', array( fst_r2_order( 311 ) ) ), 'a flagged order with no letter: its sticker line waits for a letter' );
$o = fst_r2_order( 312 );
fst_r2_print( $o );
fst_assert_same( array(), fst_r2_call( 'FST_Letters', 'lines_waiting_for_a_letter', array( $o ) ), 'once a letter is made nothing "waits for a letter" (the letter itself decides)' );
fst_assert_same( array(), fst_r2_call( 'FST_Letters', 'lines_waiting_for_a_letter', array( fst_r2_order( 313, 'processing', false ) ) ), 'an order Misc did not flag (the sticker goes in the shop\'s box): nothing waits' );

// An order Misc did not flag is a package order: as on 1.9.18.
$o = fst_r2_order( 314, 'processing', false );
fst_r2_box( $o, array( 3141, 3142 ) );
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), 'not flagged, every line in the box, delivered: Completed, as on 1.9.18' );

// A flagged order placed before 1.10.0 was installed keeps the old rule (its sticker may have been mailed by hand).
class FST_R2_Dated_Order extends WC_Order {
    public $created = 0;
    public function get_date_created() {
        return new DateTime( '@' . $this->created );
    }
}
$o = new FST_R2_Dated_Order( 315, array( 3151, 3152 ), array( FST_Letters::STICKER_META => '1' ), 'processing' );
$o->item_meta[3152]   = array( '_fh_sticker' => 'free' );
$o->created           = strtotime( '2026-11-29 12:00:00 UTC' );
$fst_test_orders[315] = $o;
fst_r2_box( $o, array( 3151, 3152 ) );
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), 'flagged, but placed before the letters were installed: Completed at package delivery, as it was' );
$o = new FST_R2_Dated_Order( 316, array( 3161, 3162 ), array( FST_Letters::STICKER_META => '1' ), 'processing' );
$o->item_meta[3162]   = array( '_fh_sticker' => 'free' );
$o->created           = strtotime( '2026-12-02 12:00:00 UTC' );
$fst_test_orders[316] = $o;
fst_r2_box( $o, array( 3161, 3162 ) );
fst_r2_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'flagged and placed after: waits for its letter' );

// The letter box says so while no letter is made.
fst_assert_same(
    'The order can only complete after this sticker letter is mailed.',
    fst_r2_call( 'FST_Letters', 'no_letter_line', array( array( 3112 ), 'shipped' ) ),
    'letter box, no letter yet on a flagged order: what the order waits for'
);
fst_assert_same( '', fst_r2_call( 'FST_Letters', 'no_letter_line', array( array(), 'shipped' ) ), '... nothing on an order that does not wait' );
fst_assert_same( '', fst_r2_call( 'FST_Letters', 'no_letter_line', array( array( 3112 ), 'completed' ) ), '... nothing on a Completed order' );
fst_assert_same( 1, preg_match( '/no_letter_line\(/', $src_admin ), 'the order box prints that line' );

// ---------------------------------------------------------------------------
echo "\n3. The words\n";
// ---------------------------------------------------------------------------
$tpl = FST_Letters::default_templates();
fst_r2_has( 'at most one more update about this envelope', $tpl['in_transit']['body'], 'e-mail 1: "at most one more update about this envelope" (true on an order with a package too)' );
fst_r2_lacks( 'one more update from us', $tpl['in_transit']['body'], '... not "from us" (a package sends its own)' );
fst_r2_has( 'The envelope with your {letter_item_names}', $tpl['likely_delivered']['body'], 'optional third e-mail: "The envelope with your … hasn\'t been scanned since" (right for one and for several)' );
fst_r2_lacks( 'a day ago', $tpl['likely_delivered']['body'], '... and no fixed "a day ago" (the hours are a setting)' );

// "and N more" counts stickers, like the number in front.
$items = array(
    array( 'name' => 'FisHotel Logo Sticker', 'qty' => 2, 'image' => '' ),
    array( 'name' => 'Clownfish Sticker', 'qty' => 1, 'image' => '' ),
    array( 'name' => 'Blue Tang Sticker', 'qty' => 1, 'image' => '' ),
    array( 'name' => 'Royal Gramma Sticker', 'qty' => 2, 'image' => '' ),
    array( 'name' => 'Yellow Tang Sticker', 'qty' => 1, 'image' => '' ),
);
fst_assert_same(
    '7 stickers (2 × FisHotel Logo Sticker, Clownfish Sticker, Blue Tang Sticker and 3 more)',
    FST_Letters::item_names_phrase( $items, 'stickers' ),
    'five designs, seven stickers: "… and 3 more" (4 named + 3 = 7)'
);

// A sticker-only order bought in the shop (Misc does not flag it) is still stickers.
$o = fst_r2_order( 320, 'processing', false );
fst_assert_same( 'sticker', FST_Letters::default_contents( $o ), 'not flagged, one sticker line: the word is "sticker"' );
$o->quantities[3202] = 3;
fst_assert_same( 'stickers', FST_Letters::default_contents( $o ), 'not flagged, three of a sticker: "stickers"' );
$o = new WC_Order( 321, array( 3211 ), array(), 'processing' );
$fst_test_orders[321] = $o;
fst_assert_same( 'letter', FST_Letters::default_contents( $o ), 'no sticker line at all: "letter"' );
fst_assert_same( 0, preg_match( '/for notes; the emails name/', $src_admin ), 'the box label no longer says the word is only for notes' );

// "Sticker letter printed", never "Stickers letter printed".
fst_assert_same(
    'Sticker letter printed. The order will be marked Shipped when the rest of the order has a tracking number.',
    fst_r2_call( 'FST_Letters', 'unmailed_line', array( true, 'processing', false, 'stickers' ) ),
    'two stickers: the box still says "Sticker letter printed."'
);
$o = fst_r2_order( 322 );
fst_r2_print( $o, array(), 'stickers' );
fst_r2_has( 'the sticker letter label was printed', fst_r2_notes( $o ), '... and the note "the sticker letter label was printed"' );

// A Completed order: the box does not talk about the order completing.
fst_assert_same(
    'No scan at the customer\'s post office yet — counts as delivered 12-25-26 10:00 AM (10 days after it was mailed)',
    FST_Letters::completion_line( '', '2026-12-20 09:00:00', true, '2026-12-15 10:00:00', true, true ),
    'a Resend on a Completed order: "counts as delivered", not "completes"'
);
fst_assert_same(
    'Click Mark mailed once it is in the mail: the customer is told then.',
    fst_r2_call( 'FST_Letters', 'unmailed_line', array( true, 'completed', true, 'sticker' ) ),
    '... and before Mark mailed nothing about the order completing'
);

// With USPS scans off a mailed letter is "Mailed", not "waiting for the first USPS scan".
$o = fst_r2_order( 323, 'shipped' );
$l = fst_r2_print( $o );
FST_Letters::mark_mailed( $l->id, '2026-12-20 08:00:00' );
fst_assert_same( 'Mailed', FST_Shipment::get( $l->shipment_id )->status_detail, 'USPS scans off: the letter reads "Mailed"' );

// A letter counted after the days with no scan: the box says so instead of "In Transit".
fst_assert_same( 1, preg_match( "/delivered_counted_at \) \)\s*\? __\( 'Counted as delivered'/", $src_admin ), 'a letter counted as delivered with no scans: the box badge says "Counted as delivered"' );

// In the e-mail list a product with no picture lines up with the ones that have one (an empty cell, never an image).
$with    = array( 'name' => 'FisHotel Logo Sticker', 'qty' => 2, 'image' => 'https://shop.example/logo.png' );
$without = array( 'name' => 'Plain Text Sticker', 'qty' => 1, 'image' => '' );
$list    = FST_Letters::render_items_html( array( $with, $without ) );
fst_assert_same( 1, substr_count( $list, '<img ' ), 'the list shows a picture only for the product that has one' );
fst_assert_same( 2, substr_count( $list, 'width="60"' ), '... and the other row keeps the same indent (an empty cell)' );
fst_assert_same( 0, substr_count( FST_Letters::render_items_html( array( $without ) ), 'width="60"' ), '... no empty cell when no product has a picture' );

fst_assert_same( 0, preg_match( '/hand-sorted|invisible to IV-MTR|delivery-type scan/', $src_letters ), 'the flag notes use plain words (no "hand-sorted (invisible to IV-MTR)", no "delivery-type scan")' );
fst_assert_same( 0, preg_match( '/refused the IV-MTR login/', $src_admin ), 'the red notice says "scan login", not "IV-MTR login"' );
fst_assert_same( 1, preg_match( '/rows="12"/', $src_admin ), 'the e-mail text boxes are tall enough to show the whole default wording' );
fst_assert_same( 1, preg_match( '/fst-letter-use-default/', $src_admin ), '... and "Start from this wording" copies it into the box' );

// ---------------------------------------------------------------------------
echo "\n4. A letter USPS forwards or returns: the owner is told\n";
// ---------------------------------------------------------------------------
$o = fst_r2_order( 330, 'shipped' );
$l = fst_r2_print( $o );
fst_r2_mailed( $l, '2026-12-15 10:00:00' );
fst_r2_final_scan( $l, '2026-12-19 08:00:00' );
FST_Shipment::update( $l->shipment_id, array( 'status' => 'exception' ) );
FST_Letters::handle_status_change( FST_Shipment::get( $l->shipment_id ), 'out_for_delivery', 'exception' );
$l = FST_Letters::get( $l->id );
fst_assert_same( 'exception', $l->flag, 'forwarded / returned: the letter is flagged for the owner' );
fst_r2_has( 'forwarding this letter to a new address or returning it', fst_r2_notes( $o ), '... with a note in plain words' );
fst_assert_same( 1, preg_match( "/'exception' === \\\$letter->flag/", $src_admin ), '... and the notice and the box have words for it' );
fst_assert_same( 1, preg_match( "/l\.flag NOT IN \('stale','exception'\)/", $fn_body( $src_letters, 'check_flags' ) ), '... and the 14-day check does not overwrite it with "no scan after 14 days"' );

// ---------------------------------------------------------------------------
echo "\n5. \"Completed order\" e-mail on an order with a package and a sticker letter: a Letters setting\n";
// ---------------------------------------------------------------------------
$seen = array();
WC_Order::$on_save = function ( $order ) use ( &$seen ) {
    $seen[ $order->get_id() ][] = array( 'status' => $order->get_status(), 'send' => FST_Letters::hold_back_email( true, $order ) );
};
$last = function ( $order_id ) use ( &$seen ) {
    return isset( $seen[ $order_id ] ) ? end( $seen[ $order_id ] ) : null;
};
fst_assert_same( 'no', FST_Letters::get_settings()['quiet_completed_with_package'] ?? null, 'the setting exists and is off when never saved' );
fst_assert_same( 1, preg_match( '/name="fst_letter\[quiet_completed_with_package\]"/', $src_admin ), 'the Letters tab has the tick box' );
fst_assert_same( 1, preg_match( "/'quiet_completed_with_package'\s*=>/", $fn_body( $src_admin, 'save_settings' ) ), '... and saves it' );

// Off (the default): exactly as a package order.
$o = fst_r2_order( 340 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3401 ) );
fst_r2_mailed( $l, '2026-12-09 10:00:00' );
fst_r2_cron( $l );
fst_r2_package_delivered( $o );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 340 ), 'setting off, the package finishes last: the "Completed order" e-mail goes, as for any package order' );
$o = fst_r2_order( 341 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3411 ) );
fst_r2_package_delivered( $o );
fst_r2_mailed( $l, '2026-12-09 10:00:00' );
fst_r2_cron( $l );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 341 ), 'setting off, the letter finishes last: it goes too' );

// On: held back for the automatic completion, whichever finishes last.
$fst_test_options['fst_letter_settings']['quiet_completed_with_package'] = 'yes';
$o = fst_r2_order( 342 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3421 ) );
fst_r2_mailed( $l, '2026-12-09 10:00:00' );
fst_r2_cron( $l );
fst_r2_package_delivered( $o );
fst_assert_same( array( 'status' => 'completed', 'send' => false ), $last( 342 ), 'setting on, the package finishes last: held back' );
fst_assert_same( true, FST_Letters::hold_back_email( true, $o ), '... for that change only' );
$o = fst_r2_order( 343 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3431 ) );
fst_r2_package_delivered( $o );
fst_r2_mailed( $l, '2026-12-09 10:00:00' );
fst_r2_cron( $l );
fst_assert_same( array( 'status' => 'completed', 'send' => false ), $last( 343 ), 'setting on, the letter finishes last: held back' );
// Only the auto-complete option, no Status Action.
unset( $fst_test_options['fst_status_actions'] );
$o = fst_r2_order( 344 );
$l = fst_r2_print( $o );
fst_r2_box( $o, array( 3441 ) );
fst_r2_mailed( $l, '2026-12-09 10:00:00' );
fst_r2_cron( $l );
fst_r2_package_delivered( $o );
fst_assert_same( array( 'status' => 'completed', 'send' => false ), $last( 344 ), 'setting on, completed by "Auto-Complete Orders" alone: held back too' );
$fst_test_options['fst_status_actions'] = array( 'delivered' => array( 'order_status' => 'completed' ) );
// A plain package order is never touched, whatever the setting.
$o = fst_r2_order( 345, 'processing', false );
fst_r2_box( $o, array( 3451, 3452 ) );
fst_r2_package_delivered( $o );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 345 ), 'setting on, an order with no letter: nothing held back' );
// By hand: never held back.
$o = fst_r2_order( 346, 'shipped' );
fst_r2_print( $o );
fst_r2_box( $o, array( 3461 ) );
$o->update_status( 'completed', 'by hand' );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 346 ), 'setting on, the owner completes by hand: the usual e-mail goes' );
unset( $fst_test_options['fst_letter_settings']['quiet_completed_with_package'] );
WC_Order::$on_save = null;

// ---------------------------------------------------------------------------
echo "\n6. The upgrade and the zip\n";
// ---------------------------------------------------------------------------
$activator = file_get_contents( ABSPATH . 'includes/class-fst-activator.php' );
$update    = $fn_body( $activator, 'maybe_update' );
fst_assert_same( 1, preg_match( "/get_option\( 'fst_letters_schema'/", $update ), 'maybe_update() looks at a marker of its own, so a site that ran an older 1.10.0 build (DB already 1.5.0) still gets the two e-mail columns' );
fst_assert_same( 1, preg_match( "/fst_letters_schema.*?self::create_tables\(\);/s", $update ), '... by running the table definitions once more (they only add)' );
fst_assert_same( 1, preg_match( "/add_option\( 'fst_letters_since'/", $activator ), 'the upgrade keeps when letters arrived (orders placed before keep the old completion rule)' );
fst_assert_same( 1, preg_match( '#^/CLAUDE\.md export-ignore$#m', (string) file_get_contents( ABSPATH . '.gitattributes' ) ), 'the install zip leaves CLAUDE.md out' );

// ---------------------------------------------------------------------------
echo "\n7. Guards\n";
// ---------------------------------------------------------------------------
// Cron runs the count, once per letter, and never for a resent or unmailed letter with no scans.
fst_assert_same( 1, preg_match( '/self::count_due_delivered\(\);/', $fn_body( $src_letters, 'run_cron' ) ), 'cron runs the "counts as delivered" step' );
$due = $fn_body( $src_letters, 'count_due_delivered' );
fst_assert_same( 1, preg_match( '/l\.delivered_counted_at IS NULL/', $due ), '... only for letters not counted yet' );
fst_assert_same( 1, preg_match( "/l\.final_scan_at IS NULL AND l\.state = 'active'\s+AND l\.mailed_at IS NOT NULL/", $due ), '... and, with no scans, only the letter in use that was mailed' );

// A resent letter that never counted holds nothing and delivers nothing.
$o   = fst_r2_order( 350 );
$old = fst_r2_print( $o );
fst_r2_mailed( $old, '2026-12-01 10:00:00' );
$wpdb->update( 'wp_fst_letters', array( 'state' => 'resent' ), array( 'id' => $old->id ) );
fst_assert_same( 'none', FST_Letters::shipment_delivery_state( FST_Shipment::get( $old->shipment_id ) ), 'a letter replaced by a Resend, no scans, 19 days on: neither delivered nor holding the order' );
fst_assert_same( 1, preg_match( "/'state'\s*=>\s*'resent'/", $fn_body( $src_letters, 'resend' ) ), 'Resend takes the old letter out of use' );
fst_assert_same( 1, preg_match( "/'state'\s*=>\s*'voided'/", $fn_body( $src_letters, 'void_and_regenerate' ) ), 'Void & regenerate voids the old barcode' );

// Void & regenerate is refused once mailed; Mark mailed is refused on a voided letter and a second time.
$o = fst_r2_order( 351, 'shipped' );
$l = fst_r2_print( $o );
fst_r2_mailed( $l, '2026-12-19 10:00:00' );
fst_assert_error( FST_Letters::void_and_regenerate( $l->id ), 'fst_letter_mailed', 'Void & regenerate on a mailed letter is refused' );
fst_assert_error( FST_Letters::mark_mailed( $l->id ), 'fst_letter_mailed', 'Mark mailed a second time is refused' );
$o = fst_r2_order( 352, 'shipped' );
$l = fst_r2_print( $o );
$wpdb->update( 'wp_fst_letters', array( 'state' => 'voided' ), array( 'id' => $l->id ) );
fst_assert_error( FST_Letters::mark_mailed( $l->id ), 'fst_letter_missing', 'Mark mailed on a voided letter is refused' );
fst_assert_same( null, FST_Letters::get( $l->id )->mailed_at, '... and nothing is written' );

// The first scan marks a letter mailed; a change back to Label Created does not.
$o = fst_r2_order( 353, 'shipped' );
$l = fst_r2_print( $o );
$wpdb->update( 'wp_fst_letters', array( 'first_scan_at' => '2026-12-19 07:00:00' ), array( 'id' => $l->id ) );
FST_Shipment::update( $l->shipment_id, array( 'status' => 'in_transit' ) );
FST_Letters::handle_status_change( FST_Shipment::get( $l->shipment_id ), 'label_created', 'in_transit' );
fst_assert_same( '2026-12-19 07:00:00', FST_Letters::get( $l->id )->mailed_at, 'never marked mailed: the first scan marks it mailed, at the scan\'s time' );
$o = fst_r2_order( 354, 'shipped' );
$l = fst_r2_print( $o );
FST_Letters::handle_status_change( FST_Shipment::get( $l->shipment_id ), 'unknown', 'label_created' );
fst_assert_same( null, FST_Letters::get( $l->id )->mailed_at, 'a change to Label Created does not mark it mailed' );

// A later scan at the local post office restarts the hours; a forward scan clears them.
$scan = function ( $opcode, $time ) {
    return array( 'opcode' => $opcode, 'mail_phase' => '', 'timestamp' => strtotime( $time . ' UTC' ), 'event_time' => $time, 'location' => '', 'raw' => array() );
};
$o = fst_r2_order( 355, 'shipped' );
$l = fst_r2_print( $o );
FST_Letters::record_scans( $l->imb, array( $scan( '891', '2026-12-17 09:00:00' ), $scan( '898', '2026-12-18 14:14:00' ) ) );
fst_assert_same( '2026-12-18 14:14:00', FST_Letters::get( $l->id )->final_scan_at, 'the final local scan is kept on the letter' );
FST_Letters::record_scans( $l->imb, array( $scan( '891', '2026-12-17 09:00:00' ), $scan( '898', '2026-12-18 14:14:00' ), $scan( '894', '2026-12-19 06:00:00' ) ) );
fst_assert_same( '2026-12-19 06:00:00', FST_Letters::get( $l->id )->final_scan_at, 'a later scan there moves it (the hours start again)' );
FST_Letters::record_scans( $l->imb, array( $scan( '891', '2026-12-17 09:00:00' ), $scan( '898', '2026-12-18 14:14:00' ), $scan( '089', '2026-12-19 08:00:00' ) ) );
fst_assert_same( null, FST_Letters::get( $l->id )->final_scan_at, 'a forward / return scan clears it' );

// Two letters on one order: the one that counts delivers its lines, whatever the other does.
$o  = fst_r2_order( 356, 'shipped' );
$l1 = fst_r2_print( $o );
fst_r2_box( $o, array( 3561 ) );
fst_r2_mailed( $l1, '2026-12-01 10:00:00' );
$l2 = fst_r2_print( $o );
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), 'a second envelope that is not mailed yet does not take back what the first letter delivered' );

// The order form's own save refuses a letter barcode pasted in as tracking.
$o = fst_r2_order( 357 );
$l = fst_r2_print( $o, array( 'imb' => '0031090123456700000155555' ) );
FST_Shipment::update( $l->shipment_id, array( 'tracking_number' => '0031090123456700000155555' ) );
$before = count( FST_Shipment::get_by_order( 357 ) );
$_POST  = array( 'fst_tracking_nonce_field' => 'valid', 'fst_tracking_number' => '0031090123456700000155555', 'fst_carrier' => 'usps' );
( new FST_Order() )->save_tracking_data( 357 );
$_POST = array();
fst_assert_same( $before, count( FST_Shipment::get_by_order( 357 ) ), 'the order form\'s save refuses a letter barcode pasted in as a tracking number' );

// ---------------------------------------------------------------------------
echo "\n8. A letter label made by mistake can be removed\n";
// ---------------------------------------------------------------------------
// A fish order (not flagged) with one mistaken click on "Print letter label".
$o = fst_r2_order( 360, 'processing', false );
fst_r2_box( $o, array( 3601, 3602 ) );
$l = fst_r2_print( $o );
fst_r2_package_delivered( $o );
fst_assert_same( 'shipped', $o->get_status(), 'a letter printed by mistake holds the order at Shipped after the box arrived' );
fst_assert_same( true, fst_r2_call( 'FST_Letters', 'remove_unmailed', array( $l->id ) ), 'Remove letter on an unmailed letter works' );
fst_assert_same( 'voided', FST_Letters::get( $l->id )->state, '... its barcode is voided' );
fst_assert_same( 'completed', $o->get_status(), '... and the order, whose box was delivered meanwhile, completes' );
fst_r2_has( 'was removed before it was mailed', fst_r2_notes( $o ), '... with a note' );

// Removed before the box arrives: the box completes the order as usual.
$o = fst_r2_order( 361, 'processing', false );
fst_r2_box( $o, array( 3611, 3612 ) );
$l = fst_r2_print( $o );
fst_r2_call( 'FST_Letters', 'remove_unmailed', array( $l->id ) );
fst_assert_same( 'shipped', $o->get_status(), 'removed while the box is on its way: the status is left alone' );
fst_r2_package_delivered( $o );
fst_assert_same( 'completed', $o->get_status(), '... and the box completes the order when it arrives' );

// A mailed letter cannot be removed; a flagged order then waits for a new letter.
$o = fst_r2_order( 362, 'shipped' );
$l = fst_r2_print( $o );
fst_r2_mailed( $l, '2026-12-19 10:00:00' );
fst_assert_error( fst_r2_call( 'FST_Letters', 'remove_unmailed', array( $l->id ) ), 'fst_letter_mailed', 'a mailed letter cannot be removed (Resend instead)' );
$o = fst_r2_order( 363 );
fst_r2_box( $o, array( 3631, 3632 ) );
$l = fst_r2_print( $o );
fst_r2_package_delivered( $o );
fst_r2_call( 'FST_Letters', 'remove_unmailed', array( $l->id ) );
fst_assert_same( 'shipped', $o->get_status(), 'an order whose sticker goes by letter: removing the letter does not complete it (the sticker is still to mail)' );
fst_assert_same( 1, preg_match( '/data-action="fst_letter_remove"/', $src_admin ), 'the order box has "Remove letter" on a letter that is not mailed' );
fst_assert_same( 1, preg_match( "/wp_ajax_fst_letter_remove/", $src_admin ), '... and its action is registered' );

fst_test_finish();
