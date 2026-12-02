<?php
/**
 * Plain-PHP test: the USPS letter label (the owner's layout, 30 Nov 2026).
 *
 * One 4 × 6 thermal label (RX106HD, 203 dpi) per letter, stuck across a
 * 5 × 7 envelope:
 *   - the printed page is 4 × 6 portrait (how a 4-inch roll printer feeds
 *     it) with the layout turned 90° on it, so nothing is ticked when
 *     printing; the layout itself is landscape, 6 wide × 4 high;
 *   - top-left: the return address (the Letters setting, else the shop
 *     name and WooCommerce's store address), black, at least 9 pt;
 *   - middle: the delivery address in big bold capitals, USPS style (no
 *     punctuation, CITY ST ZIP+4), with the barcode directly above the
 *     name line, inside the OCR read area of the envelope and out of its
 *     bottom 5/8 in (barcode clear zone);
 *   - top-right: blank (a dashed stamp box), where the stamp goes.
 *
 *   php tests/letters-label-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * @package FisHotel_ShipTracker
 */

require __DIR__ . '/bootstrap.php';

if ( ! function_exists( 'get_bloginfo' ) ) {
    function get_bloginfo( $what = '' ) {
        return 'name' === $what ? 'Test Shop' : '';
    }
}

require_once ABSPATH . 'includes/letters/class-fst-imb.php';
require_once ABSPATH . 'includes/letters/class-fst-letter-address.php';
require_once ABSPATH . 'includes/letters/class-fst-letters.php';
require_once ABSPATH . 'includes/letters/class-fst-letters-admin.php';

function fst_lt_call( $class, $method, array $args = array(), $missing = null ) {
    if ( ! method_exists( $class, $method ) ) {
        echo "  -- {$class}::{$method}() does not exist\n";
        return $missing;
    }
    return call_user_func_array( array( $class, $method ), $args );
}

// ---------------------------------------------------------------------------
echo "1. The delivery address, USPS style\n";
// ---------------------------------------------------------------------------
$to = array(
    'name'     => "Robin O'Neil-Example Jr.",
    'company'  => '',
    'address1' => '742 Example Ave., Apt. #4',
    'address2' => '',
    'city'     => 'St. Sampleton',
    'state'    => 'mn',
    'zip'      => '55555-0123',
    'country'  => 'US',
);
fst_assert_same(
    array( 'ROBIN ONEIL-EXAMPLE JR', '742 EXAMPLE AVE APT #4', 'ST SAMPLETON MN 55555-0123' ),
    fst_lt_call( 'FST_Letter_Address', 'label_lines', array( $to ) ),
    'capitals, no punctuation, CITY ST ZIP+4 on the last line'
);
$long = array_merge( $to, array( 'address1' => '12345 North Sampleton Lakeshore Boulevard', 'address2' => 'Unit 1200', 'company' => 'Example Reef, LLC' ) );
fst_assert_same(
    array( 'ROBIN ONEIL-EXAMPLE JR', 'EXAMPLE REEF LLC', 'UNIT 1200', '12345 NORTH SAMPLETON LAKESHORE BOULEVARD', 'ST SAMPLETON MN 55555-0123' ),
    fst_lt_call( 'FST_Letter_Address', 'label_lines', array( $long ) ),
    'a unit that does not fit on the street line goes on the line just above it'
);
fst_assert_same(
    array( 'ROBIN EXAMPLE', '1 TEST ROAD UNIT 2', 'SAMPLETON MN 55555' ),
    fst_lt_call( 'FST_Letter_Address', 'label_lines', array( array( 'name' => 'Robin Example', 'address1' => '1 Test Road', 'address2' => 'Unit 2', 'city' => 'Sampleton', 'state' => 'MN', 'zip' => '55555', 'country' => 'US' ) ) ),
    'no ZIP+4 known: the 5-digit ZIP'
);

// ---------------------------------------------------------------------------
echo "\n2. The return address\n";
// ---------------------------------------------------------------------------
fst_assert_same( array( 'Test Shop', '100 Test Lane', 'Sampleton MN 55555' ), fst_lt_call( 'FST_Letters_Admin', 'return_lines', array( "Test Shop\n100 Test Lane\n\nSampleton MN 55555\n" ) ), 'the Letters setting, blank lines dropped' );
$fst_test_options['woocommerce_store_address']   = '100 Test Lane';
$fst_test_options['woocommerce_store_address_2'] = 'Suite B';
$fst_test_options['woocommerce_store_city']      = 'Sampleton';
$fst_test_options['woocommerce_store_postcode']  = '55555';
$fst_test_options['woocommerce_default_country'] = 'US:MN';
fst_assert_same( array( 'Test Shop', '100 Test Lane', 'Suite B', 'Sampleton MN 55555' ), fst_lt_call( 'FST_Letters_Admin', 'return_lines', array( '' ) ), 'empty setting: the shop name and WooCommerce store address' );

// ---------------------------------------------------------------------------
echo "\n3. 4 × 6 across a 5 × 7 envelope\n";
// ---------------------------------------------------------------------------
$settings = array( 'label_custom_width' => '6', 'label_custom_height' => '4', 'printer_dpi' => 203 );
$lines    = fst_lt_call( 'FST_Letter_Address', 'label_lines', array( $to ), array() );
$returns  = array( 'Test Shop', '100 Test Lane', 'Sampleton MN 55555' );
$layout   = fst_lt_call( 'FST_Letters_Admin', 'label_layout', array( '4x6', $settings, $lines, 3 ), array() );
$geo      = FST_Letters_Admin::label_geometry( '4x6', $settings );
fst_assert_same( array( 4, 6, 6, 4, true ), array( $geo['page_w'], $geo['page_h'], $geo['box_w'], $geo['box_h'], $geo['rotate'] ), 'page 4 × 6 portrait (roll feeds 4 in), layout 6 × 4 turned on it' );

$ok = is_array( $layout ) && isset( $layout['to'], $layout['return'], $layout['stamp'] );
fst_assert_same( true, $ok, 'a layout with return address, stamp box and address block' );
if ( $ok ) {
    $env = FST_Letters_Admin::ENVELOPE_5X7;
    // In envelope inches, measured from the envelope's bottom / left edge.
    $label_bottom = $env['h'] - $env['label_top'] - 4;
    $block_bottom = $label_bottom + $layout['to']['bottom'];
    $block_top    = $label_bottom + $layout['to']['top_from_bottom'];
    $block_left   = $env['label_left'] + $layout['to']['left'] - $layout['quiet_h'];
    $block_right  = $env['label_left'] + $layout['to']['left'] + $layout['to']['width'] + $layout['quiet_h'];
    fst_assert_same( true, $env['label_left'] + 6 <= $env['w'] && $env['label_top'] + 4 <= $env['h'], 'the label fits on the 5 × 7 envelope where the note says to stick it' );
    fst_assert_same( true, $block_bottom >= 0.625 + 0.25, 'address block bottom ≥ 5/8 in above the envelope bottom (barcode clear zone), with 1/4 in to spare: ' . round( $block_bottom, 3 ) );
    fst_assert_same( true, $block_top <= 2.75 - 0.25, 'address block top ≤ 2-3/4 in (top of the OCR read area), with 1/4 in to spare: ' . round( $block_top, 3 ) );
    fst_assert_same( true, $block_left >= 0.5 && $block_right <= $env['w'] - 0.5, 'address block 1/2 in or more from the envelope sides: ' . round( $block_left, 3 ) . ' – ' . round( $block_right, 3 ) );
    fst_assert_same( true, abs( ( $layout['to']['left'] + $layout['to']['width'] / 2 ) - 3 ) < 0.3, 'the address block sits in the middle of the label' );
    fst_assert_same( true, $layout['return']['left'] <= 0.3 && $layout['return']['top'] <= 0.3, 'return address in the top-left corner' );
    fst_assert_same( true, $layout['return']['font_pt'] >= 9, 'return address at least 9 pt' );
    fst_assert_same( true, $layout['font_pt'] >= 12, 'delivery address at least 12 pt (big)' );
    $stamp = $layout['stamp'];
    fst_assert_same( true, $stamp['left'] + $stamp['width'] >= 5.8 && $stamp['top'] <= 0.2 && $stamp['width'] >= 0.95 && $stamp['height'] >= 1.05, 'a stamp box (at least a Forever stamp, 0.87 × 0.98 in) in the top-right corner' );
    fst_assert_same( true, $layout['return']['left'] + $layout['return']['width'] < $stamp['left'] && $layout['ref']['left'] < $stamp['left'] - 0.9, 'return address and order number stay left of the stamp box' );
    fst_assert_same( true, ( 4 - $layout['to']['top_from_bottom'] ) > $stamp['top'] + $stamp['height'], 'the address block stays below the stamp box' );
    // The stamp box is the envelope's top-right corner.
    fst_assert_same( true, $env['w'] - ( $env['label_left'] + $stamp['left'] + $stamp['width'] ) <= 0.5 && $env['label_top'] + $stamp['top'] <= 0.5, 'on the envelope the stamp box is within 1/2 in of the top-right corner' );

    $doc = fst_lt_call( 'FST_Letters_Admin', 'label_document', array( array(
        'layout'       => $layout,
        'return_lines' => $returns,
        'to_lines'     => $lines,
        'svg'          => FST_IMb::render_svg( FST_IMb::encode( '00310900000000000001', '55555012345' ), array( 'dpi' => 203 ) ),
        'order_ref'    => 'Order #34999',
        'title'        => 'Letter label — order #34999',
        'toolbar'      => '',
        'auto_print'   => true,
    ) ), '' );
    fst_assert_same( 1, preg_match( '/@page \{ size: 4in 6in; margin: 0; \}/', $doc ), '@page is 4in × 6in, no margins' );
    fst_assert_same( 1, preg_match( '/\.box \{ width: 6in; height: 4in;[^}]*translateX\(4in\) rotate\(90deg\)/', $doc ), 'the 6 × 4 layout turned 90° onto the 4 × 6 page' );
    fst_assert_same( 1, preg_match( '/\.return \{[^}]*font-size: 10pt;[^}]*color: #000;/', $doc ), 'return address 10 pt black' );
    fst_assert_same( 0, preg_match( '/\.(return|ref|lines|stamp)[^}]*color: #(4|6|9|a|b|c)/i', $doc ), 'no grey on the label' );
    fst_assert_same( 1, preg_match( '/<div class="to"><svg[^>]*class="fst-imb".*<\/svg><div class="lines">ROBIN ONEIL-EXAMPLE JR<br>/s', $doc ), 'the barcode is directly above the name line, in the address block' );
    fst_assert_same( 1, preg_match( '/\.to \.lines \{[^}]*font-size: 1[2-4]pt;[^}]*font-weight: bold;[^}]*text-transform: uppercase;/', $doc ), 'delivery address big, bold, capitals' );
    fst_assert_same( 1, preg_match( '/<div class="stamp">STAMP<\/div>/', $doc ), 'the stamp box is drawn' );
    fst_assert_same( 1, preg_match( '/<div class="return">Test Shop<br>100 Test Lane<br>Sampleton MN 55555<\/div>/', $doc ), 'return address printed' );
    fst_assert_same( 1, preg_match( '/\.to \{ position: absolute; left: [0-9.]+in; bottom: ' . preg_quote( rtrim( rtrim( number_format( $layout['to']['bottom'], 4, '.', '' ), '0' ), '.' ), '/' ) . 'in; \}/', $doc ), 'address block placed as laid out (' . $layout['to']['bottom'] . ' in above the label bottom)' );
    fst_assert_same( true, $layout['to']['bottom'] >= 0.35, '... at least 0.35 in above the label bottom' );
    fst_assert_same( 1, preg_match( '/\.return \{[^}]*white-space: normal;/', $doc ), 'a long return-address line wraps instead of being cut off (30 Nov review)' );
    fst_assert_same( 0, preg_match( '/opener/', $doc ), 'a label opened by itself (Reprint link) refreshes no other page' );
    $from_box = FST_Letters_Admin::label_document( array( 'layout' => $layout, 'return_lines' => $returns, 'to_lines' => $lines, 'svg' => '', 'order_ref' => '', 'title' => 't', 'toolbar' => '', 'auto_print' => true, 'reload_opener' => true ) );
    fst_assert_same( 1, preg_match( "/window\.opener\.location\.reload\(\)/", $from_box ), 'opened from the order box: the label page refreshes the order page once the print is recorded (the order page never shows a status from before the print)' );
    fst_assert_same( true, strpos( $from_box, 'window.opener.location.reload' ) < strpos( $from_box, 'window.print()' ), '... before the print dialog opens' );
    $evil = FST_Letters_Admin::label_document( array_merge( array( 'layout' => $layout, 'svg' => '', 'order_ref' => '', 'title' => 't', 'toolbar' => '', 'auto_print' => false ), array( 'return_lines' => array( '<b>x</b>' ), 'to_lines' => array( '<script>' ) ) ) );
    fst_assert_same( false, strpos( $evil, '<script>' ) !== false || strpos( $evil, '<b>x' ) !== false, 'text on the label is escaped' );
}

// A very long line: smaller type, still inside the envelope sides.
$long_lines = fst_lt_call( 'FST_Letter_Address', 'label_lines', array( array_merge( $long, array( 'address1' => '12345 North Sampleton Lakeshore Boulevard Northwest', 'address2' => '' ) ) ), array() );
$ll = fst_lt_call( 'FST_Letters_Admin', 'label_layout', array( '4x6', $settings, $long_lines, 3 ), array() );
if ( is_array( $ll ) && isset( $ll['to'] ) ) {
    fst_assert_same( true, $ll['font_pt'] < 13 && $ll['font_pt'] >= 10, 'a 51-character line gets smaller type (' . $ll['font_pt'] . ' pt), never under 10 pt' );
    fst_assert_same( true, FST_Letters_Admin::ENVELOPE_5X7['label_left'] + $ll['to']['left'] - $ll['quiet_h'] >= 0.5 && FST_Letters_Admin::ENVELOPE_5X7['label_left'] + $ll['to']['left'] + $ll['to']['width'] <= 6.5, '... and the block stays 1/2 in from the envelope sides' );
    fst_assert_same( true, 1.0 + $ll['to']['top_from_bottom'] <= 2.5, '... five lines still inside the OCR read area' );
} else {
    fst_assert_same( true, false, 'layout for a long address' );
}

// ---------------------------------------------------------------------------
echo "\n4. The barcode at 203 dpi\n";
// ---------------------------------------------------------------------------
$d = method_exists( 'FST_IMb', 'dims' ) ? FST_IMb::dims( array( 'dpi' => 203 ) ) : null;
if ( $d ) {
    $pitch = $d['pitch_dots'] / 203;
    fst_assert_same( true, 1 / $pitch >= 20 && 1 / $pitch <= 24, 'pitch ' . round( 1 / $pitch, 2 ) . ' bars per inch (USPS 20–24)' );
    fst_assert_same( true, $d['w_dots'] / 203 >= 0.015 && $d['w_dots'] / 203 <= 0.025, 'bar width ' . round( $d['w_dots'] / 203, 4 ) . ' in (0.015–0.025)' );
    fst_assert_same( true, $d['full_dots'] / 203 >= 0.125 && $d['full_dots'] / 203 <= 0.165, 'full bar ' . round( $d['full_dots'] / 203, 4 ) . ' in (0.125–0.165)' );
    fst_assert_same( true, $d['trk_dots'] / 203 >= 0.039 && $d['trk_dots'] / 203 <= 0.057, 'tracker ' . round( $d['trk_dots'] / 203, 4 ) . ' in (0.039–0.057)' );
    fst_assert_same( true, $d['qh_dots'] / 203 >= 0.125 && $d['qv_dots'] / 203 >= 0.028, 'quiet zones ' . round( $d['qh_dots'] / 203, 4 ) . ' / ' . round( $d['qv_dots'] / 203, 4 ) . ' in (≥ 0.125 / 0.028)' );
    fst_assert_same( true, $d['width_in'] - 2 * $d['quiet_h_in'] >= 2.667 && $d['width_in'] - 2 * $d['quiet_h_in'] <= 3.225, 'barcode length ' . round( $d['width_in'] - 2 * $d['quiet_h_in'], 3 ) . ' in (2.667–3.225)' );
} else {
    fst_assert_same( true, false, 'FST_IMb::dims() gives the barcode sizes' );
}

fst_test_finish();
