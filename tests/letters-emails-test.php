<?php
/**
 * Plain-PHP test for the two letter e-mails (the owner's answer of 1 Dec 2026).
 *
 * A sticker letter sends the customer exactly two e-mails:
 *   (a) "we mailed it" at Mark mailed (or at the first scan when Mark mailed
 *       was never clicked);
 *   (b) "your local post office has it" the first time the letter has a
 *       final local scan — once per letter, never without such a scan.
 * Both name the products in the envelope where the e-mail opens, show them
 * in a small list (picture, name, quantity) built from the letter's own
 * lines, and come with a plain-text part. The "likely delivered" e-mail is
 * off by default. While the letter flow moves an order whose every shipment
 * is a letter to Shipped or Completed, WooCommerce's "Completed order"
 * e-mail is held back; on an order that also has a package it is not.
 *
 *   php tests/letters-emails-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed. Every name
 * and address is invented.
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
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
    global $fst_test_images;
    return isset( $fst_test_images[ (int) $id ] ) ? $fst_test_images[ (int) $id ] : false;
}
function wp_mail( $to, $subject, $body, $headers = '' ) {
    $GLOBALS['fst_mail'][] = array(
        'to'      => $to,
        'subject' => $subject,
        'body'    => $body,
        'headers' => (array) $headers,
        'text'    => class_exists( 'FST_Letters' ) && property_exists( 'FST_Letters', 'alt_body' ) ? FST_Letters::$alt_body : null,
    );
    return true;
}

require_once ABSPATH . 'includes/class-fst-email.php';
require_once ABSPATH . 'includes/carriers/class-fst-carrier-usps-letter.php';
require_once ABSPATH . 'includes/letters/class-fst-letters.php';
require_once ABSPATH . 'includes/class-fst-easypost.php';
require_once ABSPATH . 'includes/class-fst-tracker.php';

$wpdb            = new FST_Test_WPDB();
$fst_test_images = array( 501 => 'https://shop.example/wp-content/uploads/blue-tang-150x150.jpg' );
$GLOBALS['fst_mail'] = array();

class FST_Test_Product {
    private $image_id;
    public function __construct( $image_id ) {
        $this->image_id = $image_id;
    }
    public function get_image_id() {
        return $this->image_id;
    }
}
$fst_test_products = array(
    11 => new FST_Test_Product( 501 ), // Has a picture.
    12 => new FST_Test_Product( 0 ),   // No picture.
    13 => new FST_Test_Product( 999 ), // Its picture was deleted from the media library.
    // 14: the product itself was deleted.
);

/** Call a method that may not exist yet: the test then fails, it does not stop. */
function fst_em_call( $method, array $args = array(), $missing = '(missing)' ) {
    if ( ! method_exists( 'FST_Letters', $method ) ) {
        echo "  -- FST_Letters::{$method}() does not exist\n";
        return $missing;
    }
    $ref = new ReflectionMethod( 'FST_Letters', $method );
    $ref->setAccessible( true );
    return $ref->invokeArgs( null, $args );
}

function fst_em_has( $needle, $haystack, $label ) {
    fst_assert_same( true, is_string( $haystack ) && false !== strpos( $haystack, $needle ), $label );
}

function fst_em_lacks( $needle, $haystack, $label ) {
    fst_assert_same( true, is_string( $haystack ) && false === stripos( $haystack, $needle ), $label );
}

/**
 * An order: $lines = item id => array( name, quantity, product id, 'sticker' | 'other' ).
 */
function fst_em_order( $id, array $lines, $first_name = 'Rory', $status = 'shipped' ) {
    global $fst_test_orders;
    $order = new WC_Order( $id, array_keys( $lines ), array( FST_Letters::STICKER_META => '1' ), $status );
    foreach ( $lines as $item_id => $line ) {
        $order->item_names[ $item_id ]    = $line[0];
        $order->quantities[ $item_id ]    = $line[1];
        $order->item_products[ $item_id ] = array( $line[2], 0 );
        if ( 'sticker' === $line[3] ) {
            $order->item_meta[ $item_id ] = array( '_fh_sticker' => 'free' );
        }
    }
    $order->billing_first_name = $first_name;
    $order->billing_email      = 'customer' . $id . '@example.com';
    $fst_test_orders[ $id ]    = $order;
    return $order;
}

/** The letter of an order: its shipment row (covering the sticker lines) and its letter row. */
function fst_em_letter( $order, $status = 'label_created', array $extra = array(), $contents = 'sticker' ) {
    global $wpdb;
    $ship_id = FST_Shipment::create( array(
        'order_id'        => $order->get_id(),
        'tracking_number' => 'IMB' . $order->get_id() . '-' . ( count( isset( $wpdb->tables['wp_fst_shipments'] ) ? $wpdb->tables['wp_fst_shipments'] : array() ) + 1 ),
        'carrier'         => 'usps_letter',
        'status'          => $status,
        'line_item_ids'   => wp_json_encode( FST_Letters::sticker_line_item_ids( $order ) ),
    ) );
    $wpdb->insert( 'wp_fst_letters', array_merge( array(
        'shipment_id'          => $ship_id,
        'order_id'             => $order->get_id(),
        'imb'                  => 'IMB' . $order->get_id(),
        'tracking_code'        => '',
        'contents'             => $contents,
        'state'                => 'active',
        'flag'                 => '',
        'print_count'          => 1,
        'replaces'             => 0,
        'label_printed_at'     => '2026-12-01 09:00:00',
        'mailed_at'            => null,
        'first_scan_at'        => null,
        'final_scan_at'        => null,
        'delivered_counted_at' => null,
        'mailed_emailed_at'    => null,
        'local_emailed_at'     => null,
    ), $extra ) );
    return array( FST_Shipment::get( $ship_id ), FST_Letters::get( $wpdb->insert_id ) );
}

function fst_em_mail_to( $order ) {
    $out = array();
    foreach ( $GLOBALS['fst_mail'] as $m ) {
        if ( $m['to'] === $order->get_billing_email() ) {
            $out[] = $m;
        }
    }
    return $out;
}

$fst_test_now = '2026-12-01 10:00:00';
$fst_test_options['admin_email'] = 'owner@shop.example';
$one  = array( array( 'name' => 'Blue Tang Sticker', 'qty' => 1, 'image' => '' ) );
$many = array( array( 'name' => 'Blue Tang Sticker', 'qty' => 3, 'image' => '' ) );
$two  = array( array( 'name' => 'Blue Tang Sticker', 'qty' => 1, 'image' => '' ), array( 'name' => 'Clownfish Sticker', 'qty' => 1, 'image' => '' ) );

// ---------------------------------------------------------------------------
echo "1. The words: the products by name, right for one, several of one, several different\n";
// ---------------------------------------------------------------------------
fst_assert_same( 'Blue Tang Sticker', fst_em_call( 'item_names_phrase', array( $one, 'sticker' ) ), 'one sticker: its name ("your Blue Tang Sticker")' );
fst_assert_same( '3 stickers (3 × Blue Tang Sticker)', fst_em_call( 'item_names_phrase', array( $many, 'sticker' ) ), 'three of one design' );
fst_assert_same( '2 stickers (Blue Tang Sticker, Clownfish Sticker)', fst_em_call( 'item_names_phrase', array( $two, 'stickers' ) ), 'two different designs' );
$mixed = array( array( 'name' => 'Blue Tang Sticker', 'qty' => 2, 'image' => '' ), array( 'name' => 'Clownfish Sticker', 'qty' => 1, 'image' => '' ) );
fst_assert_same( '3 stickers (2 × Blue Tang Sticker, Clownfish Sticker)', fst_em_call( 'item_names_phrase', array( $mixed, 'sticker' ) ), 'two of one and one of another' );
$five = array();
foreach ( array( 'Blue Tang', 'Clownfish', 'Mandarin', 'Wrasse', 'Goby' ) as $n ) {
    $five[] = array( 'name' => $n . ' Sticker', 'qty' => 1, 'image' => '' );
}
fst_assert_same( '5 stickers (Blue Tang Sticker, Clownfish Sticker, Mandarin Sticker and 2 more)', fst_em_call( 'item_names_phrase', array( $five, 'sticker' ) ), 'five designs: three named, "and 2 more"' );
$long_name = 'The Very Long Invented Reef Shop Tenth Anniversary Limited Edition Holographic Blue Tang Sticker With Glitter';
$long      = fst_em_call( 'item_names_phrase', array( array( array( 'name' => $long_name, 'qty' => 1, 'image' => '' ) ), 'sticker' ) );
fst_assert_same( true, is_string( $long ) && function_exists( 'mb_strlen' ) && mb_strlen( $long ) <= 72 && '…' === mb_substr( $long, -1 ) && 0 === strpos( $long, 'The Very Long Invented Reef Shop' ), 'a very long name is cut short at a word, with "…"' );
fst_assert_same( false, is_string( $long ) && ' …' === substr( $long, -4 ), '... with no space before the "…"' );
fst_assert_same( '2 items (Reef Patch, Fin Patch)', fst_em_call( 'item_names_phrase', array( array( array( 'name' => 'Reef Patch', 'qty' => 1, 'image' => '' ), array( 'name' => 'Fin Patch', 'qty' => 1, 'image' => '' ) ), 'patch' ) ), 'a letter that is not stickers: "items"' );
fst_assert_same( 'sticker', fst_em_call( 'item_names_phrase', array( array(), 'sticker' ) ), 'a letter with no product lines: the letter\'s own word ("your sticker")' );
fst_assert_same( 'letter', fst_em_call( 'item_names_phrase', array( array(), '' ) ), '... or "letter"' );

fst_assert_same( 'Blue Tang Sticker', fst_em_call( 'item_short_phrase', array( $one, 'sticker' ) ), 'subject line, one sticker: its name' );
fst_assert_same( '3 stickers', fst_em_call( 'item_short_phrase', array( $many, 'sticker' ) ), 'subject line, three of one: "3 stickers"' );
fst_assert_same( '2 stickers', fst_em_call( 'item_short_phrase', array( $two, 'sticker' ) ), 'subject line, two designs: "2 stickers"' );
fst_assert_same( 'sticker', fst_em_call( 'item_short_phrase', array( array(), 'sticker' ) ), 'subject line, no product lines: "sticker"' );

// ---------------------------------------------------------------------------
echo "\n2. The list is built from the letter's own lines\n";
// ---------------------------------------------------------------------------
$o = fst_em_order( 500, array(
    5001 => array( 'Invented Medication 100 g', 1, 20, 'other' ),
    5002 => array( 'Blue Tang Sticker', 2, 11, 'sticker' ),
    5003 => array( 'Sam&#039;s Reef &amp; Fin Sticker', 1, 12, 'sticker' ),
    5004 => array( 'Faded Sticker', 1, 13, 'sticker' ),
    5005 => array( 'Retired Sticker', 1, 14, 'sticker' ),
    5006 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ),
) );
list( $ship, $letter ) = fst_em_letter( $o, 'in_transit' );
$items = fst_em_call( 'letter_items', array( $ship, $o ), array() );
$names = array();
foreach ( (array) $items as $it ) {
    $names[] = $it['name'] . ' x' . $it['qty'];
}
fst_assert_same( array( 'Blue Tang Sticker x3', "Sam's Reef & Fin Sticker x1", 'Faded Sticker x1', 'Retired Sticker x1' ), $names, 'the sticker lines only (never the medication), one row per design, quantities added up, names as plain text' );
fst_assert_same( 'https://shop.example/wp-content/uploads/blue-tang-150x150.jpg', isset( $items[0]['image'] ) ? $items[0]['image'] : null, 'a product with a picture: its thumbnail' );
fst_assert_same( array( '', '', '' ), array( isset( $items[1]['image'] ) ? $items[1]['image'] : null, isset( $items[2]['image'] ) ? $items[2]['image'] : null, isset( $items[3]['image'] ) ? $items[3]['image'] : null ), 'no picture, a deleted picture, a deleted product: no picture, no error' );

$html = fst_em_call( 'render_items_html', array( (array) $items ), '' );
fst_em_has( 'In the envelope', $html, 'the list has a heading' );
fst_assert_same( 1, substr_count( (string) $html, '<img ' ), 'one picture: only for the product that has one (no broken-image boxes)' );
fst_em_has( 'alt="Blue Tang Sticker"', $html, 'the picture has the product name as alt text (readable with images switched off)' );
fst_em_has( 'Sam&#039;s Reef &amp; Fin Sticker', $html, 'an apostrophe and an ampersand are escaped once' );
fst_em_lacks( '&amp;amp;', $html, '... never twice' );
fst_em_has( '&times; 3', $html, 'the quantity is shown' );
fst_assert_same( false, strpos( (string) $html, "\n" ), 'the list is one line of HTML (the body goes through nl2br)' );
fst_em_has( 'role="presentation"', $html, 'a layout table, like the plugin\'s other e-mail widgets' );
fst_em_lacks( 'Invented Medication', $html, 'the medication is not in the envelope list' );
fst_assert_same( '', fst_em_call( 'render_items_html', array( array() ) ), 'no product lines: no list' );

$text = fst_em_call( 'render_items_text', array( (array) $items ), '' );
fst_assert_same( "In the envelope:\n- 3 × Blue Tang Sticker\n- 1 × Sam's Reef & Fin Sticker\n- 1 × Faded Sticker\n- 1 × Retired Sticker", $text, 'the same list as plain text' );

// ---------------------------------------------------------------------------
echo "\n3. Defaults: two e-mails, the \"likely delivered\" one off\n";
// ---------------------------------------------------------------------------
unset( $fst_test_options['fst_letter_settings'] );
$s = FST_Letters::get_settings();
fst_assert_same( 'yes', $s['email_in_transit'], '"we mailed it" is on' );
fst_assert_same( 'yes', $s['email_out_for_delivery'], '"your local post office has it" is on' );
fst_assert_same( 'no', $s['email_likely_delivered'], '"should be in your mailbox" a day later is off (the setting is kept)' );

$tpl = FST_Letters::default_templates();
$a   = $tpl['in_transit'];
$b   = $tpl['out_for_delivery'];
fst_em_has( '{letter_item_names}', substr( $a['body'], 0, 120 ), '(a) names the products where the e-mail opens' );
fst_em_has( '{letter_items}', $a['body'], '(a) shows the list' );
fst_em_has( 'mailed', $a['body'], '(a) says the shop has mailed it' );
fst_em_has( 'First-Class', $a['body'], '(a) says how it travels' );
fst_em_has( '2–5 business days', $a['body'], '(a) says how long' );
fst_em_has( 'at most', $a['body'], '(a) at most one more update: true with scans on or off' );
fst_em_lacks( 'only update', $a['body'], '(a) no longer says "the only update"' );
fst_em_has( '{letter_item_names}', substr( $b['body'], 0, 120 ), '(b) names the products where the e-mail opens' );
fst_em_has( '{letter_items}', $b['body'], '(b) shows the list' );
fst_em_has( 'local post office', $b['body'], '(b) says the local post office has it' );
fst_em_has( 'within the next few days', $b['body'], '(b) in the mailbox within the next few days' );
fst_em_has( 'last update', $b['body'], '(b) says this is the last update' );
fst_em_has( '3 days', $b['body'], '(b) asks to get in touch after 3 days' );
fst_em_has( 'reply', strtolower( $b['body'] ), '(b) says how: reply to this e-mail' );
foreach ( array( 'complete', 'refund', 'resend', 'replace', 'free', 'guarantee', 'delivered!', 'tracking_progress' ) as $word ) {
    fst_em_lacks( $word, $b['subject'] . $b['body'], "(b) does not say \"{$word}\"" );
}
fst_assert_same( true, substr_count( $a['subject'] . $a['body'], '!' ) <= 1 && substr_count( $b['subject'] . $b['body'], '!' ) <= 1, 'no pile of exclamation marks (one per e-mail at most)' );

// ---------------------------------------------------------------------------
echo "\n4. The e-mails as sent: one sticker, three of one, two different designs\n";
// ---------------------------------------------------------------------------
$cases = array(
    'one'  => array( 510, array( 5101 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ), 'We\'ve mailed your Blue Tang Sticker', 'your Blue Tang Sticker', 'Your local post office has your Blue Tang Sticker' ),
    'many' => array( 520, array( 5201 => array( 'Blue Tang Sticker', 3, 11, 'sticker' ) ), 'We\'ve mailed your 3 stickers', 'your 3 stickers (3 × Blue Tang Sticker)', 'Your local post office has your 3 stickers' ),
    'two'  => array( 530, array( 5301 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ), 5302 => array( 'Sam\'s Reef & Fin Sticker', 1, 12, 'sticker' ), 5303 => array( 'Invented Medication 100 g', 1, 20, 'other' ) ), 'We\'ve mailed your 2 stickers', 'your 2 stickers (Blue Tang Sticker, Sam&#039;s Reef &amp; Fin Sticker)', 'Your local post office has your 2 stickers' ),
);
foreach ( $cases as $key => $c ) {
    $o = fst_em_order( $c[0], $c[1], 'two' === $key ? '' : 'Rory', 'shipped' );
    list( $ship, $letter ) = fst_em_letter( $o, 'label_created' );

    // (a) Mark mailed.
    $GLOBALS['fst_mail'] = array();
    FST_Letters::mark_mailed( $letter->id );
    $mail = fst_em_mail_to( $o );
    fst_assert_same( 1, count( $mail ), "{$key}: Mark mailed sends one e-mail" );
    $m = $mail ? $mail[0] : array( 'subject' => '', 'body' => '', 'headers' => array(), 'text' => '' );
    fst_assert_same( $c[2], $m['subject'], "{$key}: (a) subject" );
    fst_em_has( 'two' === $key ? 'Hi there,' : 'Hi Rory,', $m['body'], "{$key}: (a) greets by first name" . ( 'two' === $key ? ' ("Hi there," with no first name)' : '' ) );
    fst_em_lacks( 'Hi ,', $m['body'], "{$key}: (a) never \"Hi ,\"" );
    fst_em_has( 'We\'ve mailed ' . $c[3], $m['body'], "{$key}: (a) names the products in its first sentence" );
    fst_em_has( 'In the envelope', $m['body'], "{$key}: (a) shows the list" );
    fst_em_lacks( 'Invented Medication', $m['body'], "{$key}: (a) the medication is not in it" );
    fst_assert_same( 0, preg_match( '/\{[a-z_]+\}/', $m['subject'] . $m['body'] ), "{$key}: (a) no shortcode left unfilled" );
    fst_assert_same( true, is_string( $m['text'] ) && '' !== $m['text'] && $m['text'] === strip_tags( $m['text'] ) && false === strpos( $m['text'], '&#' ) && false === strpos( $m['text'], '&amp;' ), "{$key}: (a) has a plain-text part with no HTML in it" );
    fst_em_has( 'two' === $key ? "2 stickers (Blue Tang Sticker, Sam's Reef & Fin Sticker)" : ( 'many' === $key ? '3 stickers (3 × Blue Tang Sticker)' : 'your Blue Tang Sticker' ), (string) $m['text'], "{$key}: (a) plain text names the products" );
    fst_em_has( 'In the envelope:', (string) $m['text'], "{$key}: (a) plain text lists them" );
    fst_assert_same( 1, count( preg_grep( '/^Reply-To: .*<?[^@\s]+@[^@\s]+>?$/', $m['headers'] ) ), "{$key}: (a) has a Reply-To header" );

    // (b) The final local scan (found by the cron poll).
    $GLOBALS['fst_mail'] = array();
    $wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => '2026-12-01 08:00:00' ), array( 'id' => $letter->id ) );
    FST_Shipment::update( $ship->id, array( 'status' => 'out_for_delivery' ) );
    FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'out_for_delivery' );
    $mail = fst_em_mail_to( $o );
    fst_assert_same( 1, count( $mail ), "{$key}: the final local scan sends one e-mail" );
    $m = $mail ? $mail[0] : array( 'subject' => '', 'body' => '', 'headers' => array(), 'text' => '' );
    fst_assert_same( $c[4], $m['subject'], "{$key}: (b) subject" );
    fst_em_has( 'your local post office now has ' . $c[3], $m['body'], "{$key}: (b) names the products in its first sentence" );
    fst_em_has( 'In the envelope', $m['body'], "{$key}: (b) shows the list" );
    fst_em_has( 'last update', $m['body'], "{$key}: (b) says it is the last update" );
    fst_em_lacks( 'Hi ,', $m['body'], "{$key}: (b) never \"Hi ,\"" );
    fst_assert_same( 0, preg_match( '/\{[a-z_]+\}/', $m['subject'] . $m['body'] ), "{$key}: (b) no shortcode left unfilled" );
    fst_assert_same( true, is_string( $m['text'] ) && '' !== $m['text'] && $m['text'] === strip_tags( $m['text'] ) && false !== strpos( $m['text'], 'local post office' ), "{$key}: (b) has a plain-text part" );
    fst_em_has( 'width:100%', $m['body'], "{$key}: (b) the e-mail narrows to a phone screen" );
}

// The package e-mails keep their fixed-width wrapper, byte for byte.
fst_assert_same( 0, preg_match( '/max-width/', FST_Email::wrap( 'x', 'in_transit' ) ), 'a package e-mail\'s wrapper is unchanged' );

// {letter_contents} still works in a template the owner wrote.
$fst_test_options['fst_letter_email_templates'] = array( 'in_transit' => array( 'subject' => 'Your {letter_contents} is coming', 'body' => 'Hello {customer_name}, your {letter_contents} for order #{order_number} is coming. {letter_items}' ) );
$o = fst_em_order( 540, array( 5401 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'label_created' );
$GLOBALS['fst_mail'] = array();
FST_Letters::mark_mailed( $letter->id );
$mail = fst_em_mail_to( $o );
fst_assert_same( 'Your sticker is coming', $mail ? $mail[0]['subject'] : '', 'an owner\'s own template: {letter_contents} still works' );
fst_em_has( 'your sticker for order #540 is coming. <table', $mail ? $mail[0]['body'] : '', '... and {letter_items} can be used in it' );
unset( $fst_test_options['fst_letter_email_templates'] );

// ---------------------------------------------------------------------------
echo "\n5. (b) goes once per letter, and never without a final local scan\n";
// ---------------------------------------------------------------------------
$o = fst_em_order( 550, array( 5501 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'in_transit', array( 'mailed_at' => '2026-11-28 10:00:00', 'mailed_emailed_at' => '2026-11-28 10:00:00' ) );
$GLOBALS['fst_mail'] = array();
// A scan at the origin plant and at the regional plant: still In transit.
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'in_transit' );
fst_assert_same( 0, count( fst_em_mail_to( $o ) ), 'no final local scan yet: no e-mail (and no second "we mailed it")' );
// The final local scan.
$wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => '2026-12-01 08:00:00' ), array( 'id' => $letter->id ) );
FST_Shipment::update( $ship->id, array( 'status' => 'out_for_delivery' ) );
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'out_for_delivery' );
fst_assert_same( 1, count( fst_em_mail_to( $o ) ), 'the first final local scan: one e-mail' );
// 24 hours of silence: Likely delivered.
FST_Shipment::update( $ship->id, array( 'status' => 'likely_delivered' ) );
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'out_for_delivery', 'likely_delivered' );
fst_assert_same( 1, count( fst_em_mail_to( $o ) ), 'a day later (Likely delivered): no further e-mail' );
// A later scan at the same post office.
$wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => '2026-12-02 09:00:00' ), array( 'id' => $letter->id ) );
FST_Shipment::update( $ship->id, array( 'status' => 'out_for_delivery' ) );
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'likely_delivered', 'out_for_delivery' );
fst_assert_same( 1, count( fst_em_mail_to( $o ) ), 'a later scan of the same letter: never a second one' );
fst_assert_same( true, ! empty( $wpdb->row( 'wp_fst_letters', $letter->id )['local_emailed_at'] ), 'the letter keeps when it went (local_emailed_at)' );

// Straight to Likely delivered (the first poll saw a final scan a day old).
$o = fst_em_order( 560, array( 5601 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'likely_delivered', array( 'mailed_at' => '2026-11-27 10:00:00', 'mailed_emailed_at' => '2026-11-27 10:00:00', 'final_scan_at' => '2026-11-30 08:00:00' ) );
$GLOBALS['fst_mail'] = array();
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'likely_delivered' );
fst_assert_same( 1, count( fst_em_mail_to( $o ) ), 'In transit straight to Likely delivered, final scan 26 hours old: the e-mail still goes, once' );
fst_em_has( 'local post office', fst_em_mail_to( $o ) ? fst_em_mail_to( $o )[0]['subject'] : '', '... and it is the "local post office" e-mail' );

// A final scan found very late (scans were off for two weeks): saying "it should be there in the next few days" would be untrue.
$o = fst_em_order( 570, array( 5701 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'likely_delivered', array( 'mailed_at' => '2026-11-10 10:00:00', 'mailed_emailed_at' => '2026-11-10 10:00:00', 'final_scan_at' => '2026-11-14 08:00:00' ) );
$GLOBALS['fst_mail'] = array();
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'likely_delivered' );
fst_assert_same( 0, count( fst_em_mail_to( $o ) ), 'a final local scan found more than 3 days late: no e-mail' );
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'likely_delivered', 'out_for_delivery' );
fst_assert_same( 0, count( fst_em_mail_to( $o ) ), '... and not later either' );

// No scans at all: counted as delivered after 10 days, the customer hears nothing about a post office.
$fst_test_options['fst_auto_complete_orders'] = '1';
$o = fst_em_order( 580, array( 5801 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'in_transit', array( 'mailed_at' => '2026-11-20 10:00:00', 'mailed_emailed_at' => '2026-11-20 10:00:00' ) );
$GLOBALS['fst_mail'] = array();
fst_assert_same( 'completed', FST_Letters::count_delivered( FST_Letters::get( $letter->id ) ), 'never scanned, mailed 11 days ago: the order completes' );
fst_assert_same( 0, count( fst_em_mail_to( $o ) ), '... and no e-mail tells the customer their post office has it' );

// Forwarded / returned: nothing.
$o = fst_em_order( 590, array( 5901 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'exception', array( 'mailed_at' => '2026-11-28 10:00:00', 'mailed_emailed_at' => '2026-11-28 10:00:00' ) );
$GLOBALS['fst_mail'] = array();
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'exception' );
fst_assert_same( 0, count( fst_em_mail_to( $o ) ), 'a forwarded / returned letter: no customer e-mail' );

// (a) once: a second Mark mailed is refused, and a scan after it does not repeat it.
$o = fst_em_order( 600, array( 6001 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'label_created' );
$GLOBALS['fst_mail'] = array();
fst_assert_same( true, FST_Letters::mark_mailed( $letter->id ), 'Mark mailed' );
fst_assert_error( FST_Letters::mark_mailed( $letter->id ), 'fst_letter_mailed', 'a second Mark mailed (a double click) is refused' );
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'label_created', 'in_transit' );
fst_assert_same( 1, count( fst_em_mail_to( $o ) ), '"we mailed it" went once' );

// Never marked mailed: the first scan sends (a); a first scan that is already the final local one sends (b) only.
$o = fst_em_order( 610, array( 6101 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'in_transit', array( 'first_scan_at' => '2026-12-01 07:00:00' ) );
$GLOBALS['fst_mail'] = array();
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'label_created', 'in_transit' );
$mail = fst_em_mail_to( $o );
fst_assert_same( array( 'We\'ve mailed your Blue Tang Sticker' ), array_column( $mail, 'subject' ), 'never marked mailed: the first scan sends "we mailed it"' );
$o = fst_em_order( 620, array( 6201 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'out_for_delivery', array( 'first_scan_at' => '2026-12-01 07:00:00', 'final_scan_at' => '2026-12-01 07:00:00' ) );
$GLOBALS['fst_mail'] = array();
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'label_created', 'out_for_delivery' );
fst_assert_same( array( 'Your local post office has your Blue Tang Sticker' ), array_column( fst_em_mail_to( $o ), 'subject' ), 'never marked mailed and the first scan is the final local one: one e-mail, the "local post office" one' );

// Switched off by the owner: nothing.
$fst_test_options['fst_letter_settings'] = array( 'email_in_transit' => 'no', 'email_out_for_delivery' => 'no' );
$o = fst_em_order( 630, array( 6301 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'label_created' );
$GLOBALS['fst_mail'] = array();
FST_Letters::mark_mailed( $letter->id );
$wpdb->update( 'wp_fst_letters', array( 'final_scan_at' => '2026-12-01 08:00:00' ), array( 'id' => $letter->id ) );
FST_Shipment::update( $ship->id, array( 'status' => 'out_for_delivery' ) );
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'out_for_delivery' );
fst_assert_same( 0, count( fst_em_mail_to( $o ) ), 'both letter e-mails switched off: none goes' );
unset( $fst_test_options['fst_letter_settings'] );

// The owner switched "likely delivered" on as well: it follows a day later, never in the same moment as (b).
$fst_test_options['fst_letter_settings'] = array( 'email_likely_delivered' => 'yes' );
$o = fst_em_order( 640, array( 6401 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'likely_delivered', array( 'mailed_at' => '2026-11-27 10:00:00', 'mailed_emailed_at' => '2026-11-27 10:00:00', 'final_scan_at' => '2026-11-30 08:00:00' ) );
$GLOBALS['fst_mail'] = array();
FST_Letters::handle_status_change( FST_Shipment::get( $ship->id ), 'in_transit', 'likely_delivered' );
fst_assert_same( 1, count( fst_em_mail_to( $o ) ), '"likely delivered" switched on, straight to Likely delivered: still one e-mail in that moment' );
unset( $fst_test_options['fst_letter_settings'] );

// ---------------------------------------------------------------------------
echo "\n6. Where a reply goes\n";
// ---------------------------------------------------------------------------
$fst_test_options['admin_email']                    = 'owner@shop.example';
$fst_test_options['woocommerce_email_from_address'] = 'orders@shop.example';
fst_assert_same( 'orders@shop.example', fst_em_call( 'reply_address' ), 'by default replies go to WooCommerce\'s "From" address' );
unset( $fst_test_options['woocommerce_email_from_address'] );
fst_assert_same( 'owner@shop.example', fst_em_call( 'reply_address' ), '... or, with none, to the site admin\'s address' );
$fst_test_options['fst_letter_settings'] = array( 'reply_to' => 'help@shop.example' );
fst_assert_same( 'help@shop.example', fst_em_call( 'reply_address' ), 'the Letters setting wins' );
$fst_test_options['fst_letter_settings'] = array( 'reply_to' => 'not an address' );
fst_assert_same( 'owner@shop.example', fst_em_call( 'reply_address' ), 'a setting that is no e-mail address is ignored' );
unset( $fst_test_options['fst_letter_settings'] );

// ---------------------------------------------------------------------------
echo "\n7. Two e-mails, no more: what the letter flow's own status changes hold back\n";
// ---------------------------------------------------------------------------
$seen = array();
WC_Order::$on_save = function ( $order ) use ( &$seen ) {
    $seen[ $order->get_id() ][] = array(
        'status' => $order->get_status(),
        'send'   => method_exists( 'FST_Letters', 'hold_back_email' ) ? FST_Letters::hold_back_email( true, $order ) : true,
    );
};
$last = function ( $order_id ) use ( &$seen ) {
    return isset( $seen[ $order_id ] ) ? end( $seen[ $order_id ] ) : null;
};

// Sticker-only: Shipped at the first print.
$o = fst_em_order( 700, array( 7001 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ), 'Rory', 'processing' );
list( $ship, $letter ) = fst_em_letter( $o, 'label_created', array( 'label_printed_at' => null, 'print_count' => 0 ) );
FST_Letters::record_print( $letter );
fst_assert_same( array( 'status' => 'shipped', 'send' => false ), $last( 700 ), 'sticker-only, Shipped at print: WooCommerce\'s status e-mail is held back for that change' );
fst_assert_same( true, fst_em_call( 'hold_back_email', array( true, $o ) ), '... and only for that change: afterwards nothing is held back' );

// Sticker-only: Completed when the letter counts as delivered.
$wpdb->update( 'wp_fst_letters', array( 'mailed_at' => '2026-11-28 10:00:00', 'final_scan_at' => '2026-11-30 08:00:00' ), array( 'id' => $letter->id ) );
FST_Shipment::update( $ship->id, array( 'status' => 'likely_delivered' ) );
fst_assert_same( 'completed', FST_Letters::count_delivered( FST_Letters::get( $letter->id ) ), 'sticker-only: completed by the letter' );
fst_assert_same( array( 'status' => 'completed', 'send' => false ), $last( 700 ), '... and WooCommerce\'s "Completed order" e-mail is held back for that change' );

// The owner completes a sticker-only order by hand: nothing is held back.
$o = fst_em_order( 710, array( 7101 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ), 'Rory', 'shipped' );
fst_em_letter( $o, 'in_transit', array( 'mailed_at' => '2026-11-30 10:00:00' ) );
$o->update_status( 'completed', 'by hand' );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 710 ), 'the owner sets Completed by hand: the usual e-mail goes' );

// Medication + sticker: the package was delivered first, the letter completes the order.
$o = fst_em_order( 720, array( 7201 => array( 'Invented Medication 100 g', 1, 20, 'other' ), 7202 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ), 'Rory', 'shipped' );
FST_Shipment::create( array( 'order_id' => 720, 'tracking_number' => '1ZTESTMED0000000720', 'carrier' => 'ups', 'status' => 'delivered', 'line_item_ids' => wp_json_encode( array( 7201 ) ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'likely_delivered', array( 'mailed_at' => '2026-11-28 10:00:00', 'final_scan_at' => '2026-11-30 08:00:00' ) );
fst_assert_same( 'completed', FST_Letters::count_delivered( FST_Letters::get( $letter->id ) ), 'medication + sticker: the letter finishes last and completes the order' );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 720 ), '... the "Completed order" e-mail goes as for any package order (it is held back only when every shipment is a letter)' );

// Medication + sticker: the letter prints last and marks the order Shipped.
$o = fst_em_order( 730, array( 7301 => array( 'Invented Medication 100 g', 1, 20, 'other' ), 7302 => array( 'Blue Tang Sticker', 1, 11, 'sticker' ) ), 'Rory', 'processing' );
FST_Shipment::create( array( 'order_id' => 730, 'tracking_number' => '1ZTESTMED0000000730', 'carrier' => 'ups', 'status' => 'in_transit', 'line_item_ids' => wp_json_encode( array( 7301 ) ) ) );
list( $ship, $letter ) = fst_em_letter( $o, 'label_created', array( 'label_printed_at' => null, 'print_count' => 0 ) );
FST_Letters::record_print( $letter );
fst_assert_same( array( 'status' => 'shipped', 'send' => true ), $last( 730 ), 'medication + sticker, Shipped at print: nothing is held back (the order has a package)' );

// A package completing an order never holds anything back.
$fst_test_options['fst_status_actions'] = array( 'delivered' => array( 'order_status' => 'completed' ) );
$o = fst_em_order( 740, array( 7401 => array( 'Invented Medication 100 g', 1, 20, 'other' ) ), 'Rory', 'shipped' );
$box = FST_Shipment::create( array( 'order_id' => 740, 'tracking_number' => '1ZTESTMED0000000740', 'carrier' => 'ups', 'status' => 'delivered', 'line_item_ids' => wp_json_encode( array( 7401 ) ) ) );
( new FST_Tracker() )->process_status_change_external( FST_Shipment::get( $box ), 'out_for_delivery', 'delivered' );
fst_assert_same( array( 'status' => 'completed', 'send' => true ), $last( 740 ), 'a plain package order completing: nothing held back' );
unset( $fst_test_options['fst_status_actions'] );
WC_Order::$on_save = null;

// The filter is tied to WooCommerce's "Completed order" e-mail only, and other plugins can add ids.
$src = file_get_contents( ABSPATH . 'includes/letters/class-fst-letters.php' );
fst_assert_same( 1, preg_match( "/woocommerce_email_enabled_customer_completed_order/", $src ), 'the hold-back is a filter on WooCommerce\'s "Completed order" e-mail being enabled' );
fst_assert_same( 1, preg_match( "/fst_letter_quiet_emails/", $src ), '... with a filter to name other WooCommerce e-mails' );
fst_assert_same( 0, preg_match( "/update_option\(\s*'woocommerce_customer_completed_order_settings'/", $src ), '... and never by switching an e-mail off site-wide' );

fst_test_finish();
