<?php
/**
 * USPS Letter admin UI: order meta box, AJAX actions, printable label,
 * flag notices, and the Settings > Letters tab.
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Letters_Admin {

    /** Name of the browser tab the order box opens labels in (the label page refreshes the order page from it). */
    const LABEL_WINDOW = 'fst-letter-label';

    public function __construct() {
        add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );

        add_action( 'wp_ajax_fst_letter_create', array( $this, 'ajax_create' ) );
        add_action( 'wp_ajax_fst_letter_mark_mailed', array( $this, 'ajax_mark_mailed' ) );
        add_action( 'wp_ajax_fst_letter_void', array( $this, 'ajax_void' ) );
        add_action( 'wp_ajax_fst_letter_resend', array( $this, 'ajax_resend' ) );
        add_action( 'wp_ajax_fst_letter_remove', array( $this, 'ajax_remove' ) );
        add_action( 'wp_ajax_fst_letter_dismiss_flag', array( $this, 'ajax_dismiss_flag' ) );
        add_action( 'wp_ajax_fst_test_ivmtr', array( $this, 'ajax_test_ivmtr' ) );

        add_action( 'admin_post_fst_letter_label', array( $this, 'render_label_page' ) );

        add_action( 'admin_notices', array( $this, 'flag_notices' ) );
    }

    /* ------------------------------------------------------------------
     * Meta box
     * ---------------------------------------------------------------- */

    public function add_meta_box( $screen_id, $post_or_order ) {
        $valid = array( 'shop_order' );
        if ( function_exists( 'wc_get_page_screen_id' ) ) {
            $valid[] = wc_get_page_screen_id( 'shop-order' );
        }
        if ( ! in_array( $screen_id, $valid, true ) ) {
            return;
        }

        $order = $this->resolve_order( $post_or_order );
        // Sticker orders get the box high in the sidebar; everyone else lower down.
        $priority = ( $order && $order->get_meta( FST_Letters::STICKER_META ) ) ? 'high' : 'low';

        add_meta_box(
            'fst-letter',
            __( 'USPS Letter Tracking', 'fishotel-shiptracker' ),
            array( $this, 'render_meta_box' ),
            $screen_id,
            'side',
            $priority
        );
    }

    private function resolve_order( $post_or_order ) {
        if ( $post_or_order instanceof WC_Order ) {
            return $post_or_order;
        }
        if ( $post_or_order instanceof WP_Post ) {
            return wc_get_order( $post_or_order->ID );
        }
        return null;
    }

    public function render_meta_box( $post_or_order ) {
        $order = $this->resolve_order( $post_or_order );
        if ( ! $order ) {
            return;
        }

        $order_id   = $order->get_id();
        $is_sticker = (bool) $order->get_meta( FST_Letters::STICKER_META );
        $letters    = FST_Letters::get_by_order( $order_id );
        $settings_ok = FST_Letters::validate_barcode_settings();
        $has_active = false;
        ?>
        <div id="fst-letter-metabox" data-order-id="<?php echo esc_attr( $order_id ); ?>">
            <?php if ( $is_sticker ) : ?>
                <p style="margin:0 0 8px;padding:6px 8px;background:#fff8e5;border-left:3px solid #dba617;">
                    <strong><?php esc_html_e( 'Sticker goes by letter', 'fishotel-shiptracker' ); ?></strong>
                </p>
            <?php endif; ?>

            <?php if ( is_wp_error( $settings_ok ) ) : ?>
                <p style="color:#b32d2e;margin:0 0 8px;">
                    <?php echo esc_html( $settings_ok->get_error_message() ); ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=fst-settings&tab=letters' ) ); ?>"><?php esc_html_e( 'Letter settings', 'fishotel-shiptracker' ); ?></a>
                </p>
            <?php endif; ?>

            <?php foreach ( $letters as $letter ) :
                if ( 'voided' === $letter->state ) {
                    continue;
                }
                $shipment = FST_Shipment::get( $letter->shipment_id );
                if ( ! $shipment ) {
                    continue;
                }
                $has_active = $has_active || 'active' === $letter->state;
                $label_url  = self::label_url( $letter->id );
                ?>
                <div class="fst-letter-item" style="border:1px solid #e0e0e0;border-radius:4px;padding:8px;margin-bottom:8px;">
                    <div>
                        <span class="fst-status-badge" style="background-color:<?php echo esc_attr( FST_Carrier::get_status_color( $shipment->status ) ); ?>">
                            <?php
                            // A letter that never got a scan at the customer's post office and
                            // was counted as delivered after the days: say so, not "In Transit".
                            echo esc_html( ( 'in_transit' === $shipment->status && 'active' === $letter->state && ! empty( $letter->delivered_counted_at ) )
                                ? __( 'Counted as delivered', 'fishotel-shiptracker' )
                                : FST_Carrier::get_status_label( $shipment->status, $shipment->carrier ) );
                            ?>
                        </span>
                        <span style="font-size:11px;color:#666;margin-left:4px;"><?php echo esc_html( ucfirst( $letter->contents ) ); ?></span>
                        <?php if ( 'resent' === $letter->state ) : ?>
                            <span style="font-size:11px;color:#999;">(<?php esc_html_e( 'replaced by a resend', 'fishotel-shiptracker' ); ?>)</span>
                        <?php endif; ?>
                    </div>
                    <div style="font-family:monospace;font-size:11px;word-break:break-all;margin:4px 0;" title="<?php esc_attr_e( 'IMb (tracking code + routing code)', 'fishotel-shiptracker' ); ?>">
                        <?php echo esc_html( FST_IMb::format_human( $letter->tracking_code, $letter->routing_code, '9' === substr( $letter->tracking_code, 5, 1 ) ? 9 : 6 ) ); ?>
                    </div>
                    <?php if ( $shipment->status_detail ) : ?>
                        <div style="font-size:12px;color:#555;"><?php echo esc_html( $shipment->status_detail ); ?></div>
                    <?php endif; ?>
                    <?php if ( 'validated' !== $letter->address_status ) : ?>
                        <div style="font-size:12px;color:#b32d2e;margin-top:4px;">
                            &#9888; <?php echo esc_html( FST_Letters::ADDRESS_NOT_CHECKED ); ?>
                        </div>
                    <?php endif; ?>
                    <?php if ( $letter->mailed_at ) : ?>
                        <div style="font-size:11px;color:#666;margin-top:4px;">
                            <?php printf( esc_html__( 'Mailed %s', 'fishotel-shiptracker' ), esc_html( date_i18n( get_option( 'date_format' ), strtotime( $letter->mailed_at ) ) ) ); ?>
                            &middot; <?php printf( esc_html( _n( '%d scan', '%d scans', (int) $letter->scan_count, 'fishotel-shiptracker' ) ), (int) $letter->scan_count ); ?>
                        </div>
                    <?php endif; ?>
                    <?php
                    // When the letter counts as delivered (and the order can complete).
                    $completion = 'active' === $letter->state && in_array( $shipment->status, array( 'in_transit', 'out_for_delivery', 'likely_delivered' ), true )
                        ? FST_Letters::completion_line( $letter->final_scan_at, current_time( 'mysql' ), '1' === (string) get_option( 'fst_auto_complete_orders', '1' ), $letter->mailed_at, FST_Letters::rest_of_order( $order ), 'completed' === $order->get_status() )
                        : '';
                    if ( '' !== $completion ) :
                        ?>
                        <div class="fst-letter-completes" style="font-size:12px;color:#1d2327;margin-top:4px;"><?php echo esc_html( $completion ); ?></div>
                    <?php endif; ?>
                    <?php
                    // Not mailed yet: what happens next, in plain words.
                    $next = ( 'active' === $letter->state && ! $letter->mailed_at )
                        ? FST_Letters::unmailed_line( (bool) $letter->print_count, $order->get_status(), FST_Letters::order_fully_covered( $order ), $letter->contents )
                        : '';
                    if ( '' !== $next ) :
                        ?>
                        <div class="fst-letter-next" style="font-size:12px;color:#1d2327;margin-top:4px;"><?php echo esc_html( $next ); ?></div>
                    <?php endif; ?>
                    <?php if ( $letter->mailed_at && ! (int) $letter->scan_count && 'active' === $letter->state && ! FST_IVMTR::is_ready() ) : ?>
                        <div style="font-size:11px;color:#666;margin-top:2px;"><?php esc_html_e( 'USPS scans are switched off (Settings > Letters), so no scans show here.', 'fishotel-shiptracker' ); ?></div>
                    <?php endif; ?>
                    <?php if ( $letter->flag && ! $letter->flag_dismissed ) : ?>
                        <div style="font-size:12px;color:#b32d2e;margin-top:4px;font-weight:600;">
                            <?php
                            if ( 'exception' === $letter->flag ) {
                                esc_html_e( 'USPS is forwarding this letter or returning it. Ask the customer, then use Resend.', 'fishotel-shiptracker' );
                            } elseif ( 'stale' === $letter->flag ) {
                                echo esc_html( sprintf( __( 'No scan at the customer\'s post office after %d+ days', 'fishotel-shiptracker' ), (int) FST_Letters::setting( 'stale_days' ) ) );
                            } else {
                                esc_html_e( 'No USPS scans yet', 'fishotel-shiptracker' );
                            }
                            ?>
                        </div>
                    <?php endif; ?>

                    <?php if ( 'active' === $letter->state ) : ?>
                        <div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:4px;">
                            <a href="<?php echo esc_url( $label_url ); ?>" target="<?php echo esc_attr( self::LABEL_WINDOW ); ?>" class="button button-small"><?php echo $letter->print_count ? esc_html__( 'Reprint label', 'fishotel-shiptracker' ) : esc_html__( 'Print label', 'fishotel-shiptracker' ); ?></a>
                            <?php if ( ! $letter->mailed_at ) : ?>
                                <button type="button" class="button button-small button-primary fst-letter-action" data-action="fst_letter_mark_mailed" data-letter="<?php echo esc_attr( $letter->id ); ?>"><?php esc_html_e( 'Mark mailed', 'fishotel-shiptracker' ); ?></button>
                                <button type="button" class="button button-small fst-letter-action" data-action="fst_letter_void" data-letter="<?php echo esc_attr( $letter->id ); ?>" data-confirm="<?php esc_attr_e( 'Void this barcode and assign a NEW serial? Throw away any labels already printed with the old barcode.', 'fishotel-shiptracker' ); ?>"><?php esc_html_e( 'Void & regenerate', 'fishotel-shiptracker' ); ?></button>
                                <button type="button" class="button-link button-link-delete fst-letter-action" style="font-size:12px;" data-action="fst_letter_remove" data-letter="<?php echo esc_attr( $letter->id ); ?>" data-confirm="<?php esc_attr_e( 'Remove this letter from the order? Only if the label was made by mistake: throw the printed label away. The customer is not told.', 'fishotel-shiptracker' ); ?>"><?php esc_html_e( 'Remove letter', 'fishotel-shiptracker' ); ?></button>
                            <?php else : ?>
                                <button type="button" class="button button-small fst-letter-action" data-action="fst_letter_resend" data-letter="<?php echo esc_attr( $letter->id ); ?>" data-confirm="<?php esc_attr_e( 'Create a fresh letter (new barcode) to resend?', 'fishotel-shiptracker' ); ?>"><?php esc_html_e( 'Resend', 'fishotel-shiptracker' ); ?></button>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <?php
            // No letter made yet on an order that waits for one.
            $waits_line = $has_active ? '' : FST_Letters::no_letter_line( FST_Letters::lines_waiting_for_a_letter( $order ), $order->get_status() );
            if ( '' !== $waits_line ) :
                ?>
                <p class="fst-letter-waits" style="margin:0 0 8px;font-size:12px;color:#1d2327;"><?php echo esc_html( $waits_line ); ?></p>
            <?php endif; ?>

            <?php if ( ! $has_active || ! FST_Letters::get_active_unmailed_letter( $order_id ) ) : ?>
                <p style="margin:0 0 6px;">
                    <label for="fst-letter-contents" style="font-size:12px;"><?php esc_html_e( 'What is inside, in one word (sticker, stickers):', 'fishotel-shiptracker' ); ?></label>
                    <input type="text" id="fst-letter-contents" class="widefat" value="<?php echo esc_attr( FST_Letters::default_contents( $order ) ); ?>">
                </p>
                <button type="button" class="button <?php echo $is_sticker && ! $has_active ? 'button-primary' : ''; ?> widefat" id="fst-letter-create" <?php disabled( is_wp_error( $settings_ok ) ); ?><?php if ( $has_active ) : ?> data-confirm="<?php esc_attr_e( 'Make a SECOND letter with a new barcode for this order? Only for a second envelope. To replace a lost letter, use Resend.', 'fishotel-shiptracker' ); ?>"<?php endif; ?>>
                    <?php echo $has_active ? esc_html__( 'Create another letter', 'fishotel-shiptracker' ) : esc_html__( 'Print letter label', 'fishotel-shiptracker' ); ?>
                </button>
            <?php endif; ?>
            <div id="fst-letter-message" style="margin-top:8px;display:none;"></div>
        </div>
        <script>
        (function ($) {
            $(function () {
                var $box = $('#fst-letter-metabox');
                if (!$box.length) return;
                var orderId = $box.data('order-id');
                var $msg = $('#fst-letter-message');
                // The label opens in a tab with this name. The label page
                // records the print (the first print may mark the order
                // Shipped) and THEN refreshes this page, so this page never
                // shows a status from before the print (an Update pressed on
                // a stale page would put the order back).
                var LABEL_WIN = '<?php echo esc_js( self::LABEL_WINDOW ); ?>';

                function fail(m) { $msg.text(m || 'Request failed.').css('color', '#b32d2e').show(); }

                function showLabel(win, url) {
                    if (!win || win.closed) { win = window.open(url, LABEL_WIN); } else { win.location = url; }
                    if (!win) {
                        $msg.empty().css('color', '').append(
                            document.createTextNode('Your browser blocked the label tab. '),
                            $('<a target="_blank">').attr('href', url).text('Open the label'),
                            document.createTextNode(', print it, then reload this page.')
                        ).show();
                        return;
                    }
                    $msg.text('The label opened in a new tab. This page refreshes by itself once the label has loaded.').css('color', '').show();
                    // If the tab is closed before the label loads, refresh anyway.
                    var waited = 0;
                    var timer = setInterval(function () {
                        waited += 500;
                        if (win.closed || waited > 60000) { clearInterval(timer); window.location.reload(); }
                    }, 500);
                }

                $('#fst-letter-create').on('click', function () {
                    var $btn = $(this);
                    var confirmMsg = $btn.data('confirm');
                    if (confirmMsg && !window.confirm(confirmMsg)) return;
                    // Open the label tab now (inside the click) so popup blockers allow it.
                    var win = window.open('', LABEL_WIN);
                    $btn.prop('disabled', true);
                    $msg.hide();
                    $.post(fst_admin.ajax_url, {
                        action: 'fst_letter_create',
                        nonce: fst_admin.nonce,
                        order_id: orderId,
                        contents: $('#fst-letter-contents').val()
                    }).done(function (r) {
                        if (r && r.success) {
                            showLabel(win, r.data.label_url);
                        } else {
                            if (win) win.close();
                            fail(r && r.data && r.data.message);
                            $btn.prop('disabled', false);
                        }
                    }).fail(function () {
                        if (win) win.close();
                        fail();
                        $btn.prop('disabled', false);
                    });
                });

                $box.on('click', '.fst-letter-action', function () {
                    var $btn = $(this);
                    var confirmMsg = $btn.data('confirm');
                    if (confirmMsg && !window.confirm(confirmMsg)) return;
                    var opensLabel = $btn.data('action') !== 'fst_letter_mark_mailed' && $btn.data('action') !== 'fst_letter_remove';
                    var win = opensLabel ? window.open('', LABEL_WIN) : null;
                    $btn.prop('disabled', true);
                    $.post(fst_admin.ajax_url, {
                        action: $btn.data('action'),
                        nonce: fst_admin.nonce,
                        letter_id: $btn.data('letter')
                    }).done(function (r) {
                        if (r && r.success) {
                            if (r.data && r.data.label_url) { showLabel(win, r.data.label_url); } else { if (win) win.close(); window.location.reload(); }
                        } else {
                            if (win) win.close();
                            fail(r && r.data && r.data.message);
                            $btn.prop('disabled', false);
                        }
                    }).fail(function () { if (win) win.close(); fail(); $btn.prop('disabled', false); });
                });
            });
        })(jQuery);
        </script>
        <?php
    }

    /* ------------------------------------------------------------------
     * AJAX
     * ---------------------------------------------------------------- */

    private function guard() {
        check_ajax_referer( 'fst_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
        }
    }

    private function letter_from_request() {
        $letter = FST_Letters::get( isset( $_POST['letter_id'] ) ? absint( $_POST['letter_id'] ) : 0 );
        if ( ! $letter ) {
            wp_send_json_error( array( 'message' => 'Letter not found.' ) );
        }
        return $letter;
    }

    public function ajax_create() {
        $this->guard();

        $order = wc_get_order( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found.' ) );
        }

        $contents = isset( $_POST['contents'] ) ? sanitize_text_field( wp_unslash( $_POST['contents'] ) ) : '';
        $letter   = FST_Letters::get_or_create_for_order( $order, array( 'contents' => $contents ) );

        if ( is_wp_error( $letter ) ) {
            FST_Letters::log( 'Create letter failed for order ' . $order->get_id() . ': ' . $letter->get_error_message(), 'error' );
            wp_send_json_error( array( 'message' => $letter->get_error_message() ) );
        }

        wp_send_json_success( array(
            'letter_id' => (int) $letter->id,
            'imb'       => $letter->imb,
            'label_url' => self::label_url( $letter->id ),
        ) );
    }

    public function ajax_mark_mailed() {
        $this->guard();
        $letter = $this->letter_from_request();
        $result = FST_Letters::mark_mailed( $letter->id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success();
    }

    public function ajax_void() {
        $this->guard();
        $letter = $this->letter_from_request();
        $new    = FST_Letters::void_and_regenerate( $letter->id );
        if ( is_wp_error( $new ) ) {
            wp_send_json_error( array( 'message' => $new->get_error_message() ) );
        }
        wp_send_json_success( array( 'label_url' => self::label_url( $new->id ) ) );
    }

    public function ajax_resend() {
        $this->guard();
        $letter = $this->letter_from_request();
        $new    = FST_Letters::resend( $letter->id );
        if ( is_wp_error( $new ) ) {
            wp_send_json_error( array( 'message' => $new->get_error_message() ) );
        }
        wp_send_json_success( array(
            'label_url' => self::label_url( $new->id ),
            'order_url' => ( $o = wc_get_order( $new->order_id ) ) ? $o->get_edit_order_url() : '',
        ) );
    }

    public function ajax_remove() {
        $this->guard();
        $letter = $this->letter_from_request();
        $result = FST_Letters::remove_unmailed( $letter->id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success();
    }

    public function ajax_dismiss_flag() {
        $this->guard();
        $letter = $this->letter_from_request();
        FST_Letters::update( $letter->id, array( 'flag_dismissed' => 1 ) );
        FST_Letters::log( sprintf( 'Flag %s on letter %d dismissed by user %d', $letter->flag, $letter->id, get_current_user_id() ) );
        wp_send_json_success();
    }

    public function ajax_test_ivmtr() {
        $this->guard();
        $result = FST_IVMTR::test_connection();
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success( array( 'message' => $result ) );
    }

    /* ------------------------------------------------------------------
     * Flag notices
     * ---------------------------------------------------------------- */

    public function flag_notices() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $ok_screens = array( 'dashboard', 'toplevel_page_fst-dashboard', 'shiptracker_page_fst-settings', 'edit-shop_order', 'woocommerce_page_wc-orders', 'shop_order' );
        if ( ! $screen || ! in_array( $screen->id, $ok_screens, true ) ) {
            return;
        }

        $broken = get_option( FST_IVMTR::BROKEN_OPTION, '' );
        if ( is_array( $broken ) && ! empty( $broken['message'] ) ) {
            ?>
            <div class="notice notice-error" id="fst-ivmtr-broken">
                <p><strong><?php esc_html_e( 'ShipTracker: the USPS scan login stopped working', 'fishotel-shiptracker' ); ?></strong></p>
                <p><?php printf(
                    esc_html__( 'On %1$s USPS refused the scan login (%2$s). The password is probably wrong or has expired. Letter scans are switched off so it is not tried again and again. Check the BCG password under ShipTracker > Settings > Letters, save it, then click "Test IV-MTR connection". Letters still work meanwhile: they count as delivered %3$d days after you mark them mailed.', 'fishotel-shiptracker' ),
                    esc_html( (string) $broken['at'] ),
                    esc_html( rtrim( (string) $broken['message'], '.' ) ),
                    (int) FST_Letters::no_scan_delivered_days()
                ); ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=fst-settings&tab=letters' ) ); ?>"><?php esc_html_e( 'Letter settings', 'fishotel-shiptracker' ); ?></a></p>
            </div>
            <?php
        }

        $flags = FST_Letters::get_open_flags();
        if ( empty( $flags ) ) {
            return;
        }
        ?>
        <div class="notice notice-warning" id="fst-letter-flags">
            <p><strong><?php esc_html_e( 'ShipTracker: letters that need a look', 'fishotel-shiptracker' ); ?></strong></p>
            <ul style="margin-left:1em;">
                <?php foreach ( $flags as $letter ) :
                    $order = wc_get_order( $letter->order_id );
                    if ( ! $order ) {
                        continue;
                    }
                    ?>
                    <li data-letter="<?php echo esc_attr( $letter->id ); ?>">
                        <a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a>
                        <?php echo esc_html( $order->get_formatted_billing_full_name() ); ?> &mdash;
                        <?php if ( 'exception' === $letter->flag ) : ?>
                            <?php printf( esc_html__( '%1$s mailed %2$s: USPS is forwarding it to a new address or returning it to you, so the order will not complete by itself. Ask the customer for the right address, then resend it.', 'fishotel-shiptracker' ), esc_html( ucfirst( $letter->contents ) ), esc_html( $letter->mailed_at ? date_i18n( get_option( 'date_format' ), strtotime( $letter->mailed_at ) ) : '' ) ); ?>
                            <button type="button" class="button button-small button-primary fst-flag-action" data-action="fst_letter_resend"><?php printf( esc_html__( 'Resend %s', 'fishotel-shiptracker' ), esc_html( $letter->contents ) ); ?></button>
                        <?php elseif ( 'stale' === $letter->flag ) : ?>
                            <?php printf( esc_html__( '%1$s mailed %2$s, no scan at the customer\'s post office after %3$d days. Ask the customer; if it has not come, resend it.', 'fishotel-shiptracker' ), esc_html( ucfirst( $letter->contents ) ), esc_html( date_i18n( get_option( 'date_format' ), strtotime( $letter->mailed_at ) ) ), (int) FST_Letters::setting( 'stale_days' ) ); ?>
                            <button type="button" class="button button-small button-primary fst-flag-action" data-action="fst_letter_resend"><?php printf( esc_html__( 'Resend %s', 'fishotel-shiptracker' ), esc_html( $letter->contents ) ); ?></button>
                        <?php else : ?>
                            <?php printf( esc_html__( 'mailed %1$s, no USPS scans after %2$d days (it may have been sorted by hand). Nothing to do yet: if the customer says it has not come, use Resend on the order.', 'fishotel-shiptracker' ), esc_html( date_i18n( get_option( 'date_format' ), strtotime( $letter->mailed_at ) ) ), (int) FST_Letters::setting( 'no_scan_days' ) ); ?>
                        <?php endif; ?>
                        <button type="button" class="button button-small fst-flag-action" data-action="fst_letter_dismiss_flag"><?php esc_html_e( 'Dismiss', 'fishotel-shiptracker' ); ?></button>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <script>
        jQuery(function ($) {
            $('#fst-letter-flags').on('click', '.fst-flag-action', function () {
                var $btn = $(this), $li = $btn.closest('li');
                if ($btn.data('action') === 'fst_letter_resend' && !window.confirm('<?php echo esc_js( __( 'Create a fresh letter with a new barcode and open its label?', 'fishotel-shiptracker' ) ); ?>')) return;
                var win = $btn.data('action') === 'fst_letter_resend' ? window.open('', '<?php echo esc_js( self::LABEL_WINDOW ); ?>') : null;
                $btn.prop('disabled', true);
                $.post(ajaxurl, {
                    action: $btn.data('action'),
                    nonce: '<?php echo esc_js( wp_create_nonce( 'fst_nonce' ) ); ?>',
                    letter_id: $li.data('letter')
                }).done(function (r) {
                    if (r && r.success) {
                        if (win && r.data && r.data.label_url) { win.location = r.data.label_url; }
                        $li.fadeOut();
                    } else {
                        if (win) win.close();
                        alert((r && r.data && r.data.message) || 'Request failed.');
                        $btn.prop('disabled', false);
                    }
                }).fail(function () { if (win) win.close(); $btn.prop('disabled', false); });
            });
        });
        </script>
        <?php
    }

    /* ------------------------------------------------------------------
     * Printable label
     * ---------------------------------------------------------------- */

    public static function label_url( $letter_id ) {
        // Raw URL (not wp_nonce_url, which HTML-encodes "&"): it's also handed
        // to window.location from AJAX. Escape with esc_url() when echoing.
        return add_query_arg(
            array(
                'action'   => 'fst_letter_label',
                'letter'   => (int) $letter_id,
                '_wpnonce' => wp_create_nonce( 'fst_letter_label_' . (int) $letter_id ),
            ),
            admin_url( 'admin-post.php' )
        );
    }

    /**
     * Label geometry per size setting. All values in inches.
     *
     * The default, '4x6', is one 4 × 6 thermal label (RX106HD, 203 dpi)
     * that goes ACROSS a 5 × 7 envelope: the label is laid out landscape
     * (6 wide × 4 high, as it sits on the envelope), but the printed page
     * is 4 × 6 portrait, the way a 4-inch roll printer feeds it, with the
     * layout turned 90° on it. So the print dialog needs nothing ticked:
     * the page already is the label stock, and "Fit to page" / landscape
     * would only make it wrong.
     *
     * @return array { page_w, page_h, box_w, box_h, rotate }
     */
    public static function label_geometry( $size, $s ) {
        switch ( $size ) {
            case '4x6_portrait':
                return array( 'page_w' => 4, 'page_h' => 6, 'box_w' => 4, 'box_h' => 6, 'rotate' => false );
            case 'env10':
                return array( 'page_w' => 9.5, 'page_h' => 4.125, 'box_w' => 9.5, 'box_h' => 4.125, 'rotate' => false );
            case 'custom':
                $w = max( 3, min( 12, (float) $s['label_custom_width'] ) );
                $h = max( 2, min( 12, (float) $s['label_custom_height'] ) );
                return array( 'page_w' => $w, 'page_h' => $h, 'box_w' => $w, 'box_h' => $h, 'rotate' => false );
            case '4x6':
            default:
                return array( 'page_w' => 4, 'page_h' => 6, 'box_w' => 6, 'box_h' => 4, 'rotate' => true );
        }
    }

    /**
     * Where the 4 × 6 label goes on a 5 × 7 envelope (inches from the
     * envelope's left and top edges, envelope landscape: 7 long × 5 high).
     * Its top and right edges sit 1/4 in in from the envelope's, so the
     * stamp box on the label is the envelope's top-right corner.
     */
    const ENVELOPE_5X7 = array( 'w' => 7.0, 'h' => 5.0, 'label_left' => 0.75, 'label_top' => 0.25 );

    /**
     * Return address lines: the Letters setting, or, when it is empty,
     * the shop's name and WooCommerce's store address.
     *
     * @param string $setting The return address typed under Settings > Letters.
     * @return string[]
     */
    public static function return_lines( $setting ) {
        $lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $setting ) ), 'strlen' ) );
        if ( $lines ) {
            return $lines;
        }

        $country = (string) get_option( 'woocommerce_default_country', '' );
        $state   = false !== strpos( $country, ':' ) ? substr( $country, strpos( $country, ':' ) + 1 ) : '';
        $lines   = array(
            (string) get_bloginfo( 'name' ),
            (string) get_option( 'woocommerce_store_address', '' ),
            (string) get_option( 'woocommerce_store_address_2', '' ),
            trim( preg_replace( '/\s+/', ' ', get_option( 'woocommerce_store_city', '' ) . ' ' . $state . ' ' . get_option( 'woocommerce_store_postcode', '' ) ) ),
        );
        return array_values( array_filter( array_map( 'trim', $lines ), 'strlen' ) );
    }

    /**
     * The label's layout (pure). Inches, in the label's own upright frame
     * (for '4x6' that is 6 wide × 4 high, as it sits on the envelope).
     *
     * USPS rules it keeps (DMM 202 / USPS-B-3200, letters):
     *   - the whole address block, barcode included, inside the OCR read
     *     area (5/8 in to 2-3/4 in above the envelope's bottom edge, 1/2 in
     *     in from its sides), with room for a label stuck 1/4 in off;
     *   - the barcode in the address block, directly above the name line,
     *     with its quiet zones (white, 0.125 in left / right, 0.028 in+
     *     above / below) — they are part of the barcode picture;
     *   - nothing in the bottom 5/8 in of the envelope (barcode clear zone);
     *   - the top-right corner left blank for the stamp.
     *
     * @param string $size      Label size setting.
     * @param array  $s         Letter settings (custom width / height, printer_dpi).
     * @param array  $to_lines  Delivery address lines.
     * @param int    $return_n  Return address lines.
     * @return array
     */
    public static function label_layout( $size, $s, array $to_lines, $return_n = 3 ) {
        $geo = self::label_geometry( $size, $s );
        $w   = (float) $geo['box_w'];
        $h   = (float) $geo['box_h'];
        $dpi = max( 100, (int) ( isset( $s['printer_dpi'] ) ? $s['printer_dpi'] : 203 ) );

        // Address type: 13 pt bold capitals (about 7.7 characters per inch,
        // inside USPS's 7–14), smaller for a very long line.
        $max_len = 0;
        foreach ( $to_lines as $line ) {
            $max_len = max( $max_len, strlen( (string) $line ) );
        }
        $font = 13;
        foreach ( array( 13, 12, 11, 10 ) as $pt ) {
            $font = $pt;
            if ( $max_len * $pt * 0.72 / 72 <= min( 5.0, $w - 0.8 ) ) {
                break;
            }
        }
        $line_h = $font * 1.15 / 72;

        // The barcode picture as FST_IMb::render_svg() draws it at this dpi.
        $bar       = FST_IMb::dims( array( 'dpi' => $dpi ) );
        $qh        = $bar['quiet_h_in'];
        $bar_w_in  = $bar['width_in'];
        $bar_h_in  = $bar['height_in'];
        $text_w    = $max_len * $font * 0.72 / 72;
        $block_w   = max( $bar_w_in - 2 * $qh, $text_w );
        $block_h   = $bar_h_in + 0.02 + count( $to_lines ) * $line_h;

        $layout = array(
            'geo'      => $geo,
            'font_pt'  => $font,
            'line_h'   => round( $line_h, 4 ),
            'quiet_h'  => round( $qh, 4 ),
            'return'   => array( 'left' => 0.25, 'top' => 0.2, 'width' => min( 3.0, $w * 0.5 ), 'font_pt' => 10 ),
            'ref'      => null,
            'stamp'    => null,
            'to'       => array(),
        );

        switch ( $size ) {
            case 'env10':
                // Printed straight on a #10: address block at the usual spot.
                $layout['to'] = array( 'left' => 3.5, 'bottom' => 0.75 );
                $layout['stamp_clear'] = array( 'left' => $w - 1.75, 'top' => 0, 'width' => 1.75, 'height' => 1.5 );
                break;
            case '4x6_portrait':
                $layout['to']    = array( 'left' => 0.3, 'bottom' => round( $h * 0.35, 3 ) );
                $layout['stamp'] = array( 'left' => $w - 1.15, 'top' => 0.15, 'width' => 1.0, 'height' => 1.1 );
                $layout['ref']   = array( 'left' => 0.25, 'top' => 0.2 + $return_n * 10 * 1.2 / 72 + 0.1, 'font_pt' => 8 );
                break;
            default: // '4x6' and 'custom': landscape across the envelope.
                $layout['stamp'] = array( 'left' => round( $w - 0.15 - 1.0, 3 ), 'top' => 0.15, 'width' => 1.0, 'height' => 1.1 );
                $layout['ref']   = array( 'left' => round( $layout['return']['left'] + $layout['return']['width'] + 0.15, 3 ), 'top' => 0.22, 'font_pt' => 8 );
                // Middle of the label, inside the OCR read area: on the
                // envelope the block must stay between 5/8 in and 2-3/4 in
                // above the bottom edge. With the label stuck 3/4 in up
                // (ENVELOPE_5X7) and 1/4 in to spare either way, that is
                // 0.35 to 1.75 in above the label's bottom; the block is
                // centred in that band.
                $left   = ( $w - $block_w ) / 2;
                $left   = max( 0.4, min( $left, $w - 0.3 - $block_w ) );
                $bottom = max( 0.35, min( 1.75 - $block_h, 1.05 - $block_h / 2 ) );
                $layout['to'] = array( 'left' => round( $left, 3 ), 'bottom' => round( $bottom, 3 ) );
        }
        $layout['to']['width']  = round( $block_w, 3 );
        $layout['to']['height'] = round( $block_h, 3 );
        $layout['to']['top_from_bottom'] = round( $layout['to']['bottom'] + $block_h, 3 );

        return $layout;
    }

    /**
     * The printable label page (pure: everything it shows comes in $m).
     *
     * @param array $m {
     *     layout (label_layout()), return_lines, to_lines, svg (FST_IMb::render_svg()),
     *     order_ref ('#1234' or ''), title, toolbar (HTML, already escaped; '' for none),
     *     auto_print (bool), reload_opener (bool: refresh the order page that opened it)
     * }
     * @return string HTML document.
     */
    public static function label_document( array $m ) {
        $l   = $m['layout'];
        $geo = $l['geo'];
        $in  = static function ( $v ) {
            return rtrim( rtrim( number_format( (float) $v, 4, '.', '' ), '0' ), '.' ) . 'in';
        };

        $css  = '@page { size: ' . $in( $geo['page_w'] ) . ' ' . $in( $geo['page_h'] ) . '; margin: 0; }' . "\n";
        $css .= 'html, body { margin: 0; padding: 0; background: #fff; }' . "\n";
        $css .= 'body { font-family: Arial, Helvetica, "Liberation Sans", sans-serif; color: #000; }' . "\n";
        $css .= '.page { width: ' . $in( $geo['page_w'] ) . '; height: ' . $in( $geo['page_h'] ) . '; position: relative; overflow: hidden; background: #fff; }' . "\n";
        $css .= '.box { width: ' . $in( $geo['box_w'] ) . '; height: ' . $in( $geo['box_h'] ) . '; position: absolute; top: 0; left: 0;'
            . ( $geo['rotate'] ? ' transform-origin: top left; transform: translateX(' . $in( $geo['page_w'] ) . ') rotate(90deg);' : '' ) . ' }' . "\n";
        // A long return line wraps onto the next line instead of being cut off.
        $css .= '.return { position: absolute; left: ' . $in( $l['return']['left'] ) . '; top: ' . $in( $l['return']['top'] ) . '; width: ' . $in( $l['return']['width'] ) . '; font-size: ' . (int) $l['return']['font_pt'] . 'pt; line-height: 1.2; color: #000; white-space: normal; overflow-wrap: break-word; }' . "\n";
        if ( $l['ref'] ) {
            $css .= '.ref { position: absolute; left: ' . $in( $l['ref']['left'] ) . '; top: ' . $in( $l['ref']['top'] ) . '; font-size: ' . (int) $l['ref']['font_pt'] . 'pt; color: #000; white-space: nowrap; }' . "\n";
        }
        if ( $l['stamp'] ) {
            $css .= '.stamp { position: absolute; left: ' . $in( $l['stamp']['left'] ) . '; top: ' . $in( $l['stamp']['top'] ) . '; width: ' . $in( $l['stamp']['width'] ) . '; height: ' . $in( $l['stamp']['height'] ) . '; box-sizing: border-box; border: 1px dashed #000; font-size: 7pt; color: #000; text-align: center; padding-top: 0.42in; }' . "\n";
        }
        $css .= '.to { position: absolute; left: ' . $in( $l['to']['left'] ) . '; bottom: ' . $in( $l['to']['bottom'] ) . '; }' . "\n";
        $css .= '.to svg { display: block; margin: 0 0 0.02in -' . $in( $l['quiet_h'] ) . '; } /* the bars line up with the address; the quiet zones are the white around them */' . "\n";
        $css .= '.to .lines { font-size: ' . (int) $l['font_pt'] . 'pt; line-height: 1.15; font-weight: bold; text-transform: uppercase; white-space: nowrap; color: #000; }' . "\n";
        $css .= '.toolbar { font: 13px -apple-system, "Segoe UI", sans-serif; padding: 12px; background: #f6f7f7; border-bottom: 1px solid #ddd; }' . "\n";
        $css .= '.toolbar .warn { color: #b32d2e; font-weight: 600; margin: 6px 0; }' . "\n";
        $css .= '@media print { .toolbar { display: none; } html, body { width: ' . $in( $geo['page_w'] ) . '; height: ' . $in( $geo['page_h'] ) . '; overflow: hidden; } }' . "\n";
        $css .= '@media screen { .page { margin: 16px; box-shadow: 0 0 0 1px #ccc; } }' . "\n";

        $esc = static function ( $t ) {
            return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' );
        };

        $html  = "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n<title>" . $esc( $m['title'] ) . "</title>\n<style>\n" . $css . "</style>\n</head>\n<body>\n";
        $html .= isset( $m['toolbar'] ) ? (string) $m['toolbar'] : '';
        $html .= "<div class=\"page\">\n<div class=\"box\">\n";
        $html .= '<div class="return">' . implode( '<br>', array_map( $esc, $m['return_lines'] ) ) . "</div>\n";
        if ( $l['ref'] && '' !== (string) $m['order_ref'] ) {
            $html .= '<div class="ref">' . $esc( $m['order_ref'] ) . "</div>\n";
        }
        if ( $l['stamp'] ) {
            $html .= '<div class="stamp">STAMP</div>' . "\n";
        }
        $html .= '<div class="to">' . $m['svg'] . '<div class="lines">' . implode( '<br>', array_map( $esc, $m['to_lines'] ) ) . "</div></div>\n";
        $html .= "</div>\n</div>\n";
        if ( ! empty( $m['reload_opener'] ) ) {
            // Opened from the order's letter box: the print is recorded (and
            // the order status set) by now, so refresh the order page.
            $html .= "<script>try { if (window.opener && !window.opener.closed && window.name === '" . self::LABEL_WINDOW . "') { window.opener.location.reload(); } } catch (e) {}</script>\n";
        }
        if ( ! empty( $m['auto_print'] ) ) {
            $html .= "<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>\n";
        }
        return $html . "</body>\n</html>\n";
    }

    public function render_label_page() {
        $letter_id = isset( $_GET['letter'] ) ? absint( $_GET['letter'] ) : 0;

        if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'fst_letter_label_' . $letter_id ) ) {
            wp_die( 'Not allowed.' );
        }

        $letter = FST_Letters::get( $letter_id );
        if ( ! $letter ) {
            wp_die( 'Letter not found.' );
        }
        if ( 'voided' === $letter->state ) {
            wp_die( 'This letter barcode was voided. Print the replacement from the order screen.' );
        }

        $order = wc_get_order( $letter->order_id );
        $s     = FST_Letters::get_settings();

        if ( isset( $_GET['size'] ) ) {
            $size = sanitize_key( wp_unslash( $_GET['size'] ) );
            if ( in_array( $size, array( '4x6', '4x6_portrait', 'env10', 'custom' ), true ) ) {
                $s['label_size'] = $size;
            }
        }

        // The first print applies the order-status rule; a reprint changes nothing.
        FST_Letters::record_print( $letter );
        FST_Letters::log( sprintf( 'Label printed for letter %d (IMb %s), size %s', $letter->id, $letter->imb, $s['label_size'] ) );

        $bars = FST_IMb::encode( $letter->tracking_code, $letter->routing_code );
        $svg  = FST_IMb::render_svg( $bars, array( 'dpi' => (int) $s['printer_dpi'] ) );

        $to = json_decode( (string) $letter->recipient, true );
        $to_lines     = FST_Letter_Address::label_lines( is_array( $to ) ? $to : array() );
        $return_lines = self::return_lines( $s['return_address'] );
        $layout       = self::label_layout( $s['label_size'], $s, $to_lines, count( $return_lines ) );

        ob_start();
        ?>
<div class="toolbar">
    <button onclick="window.print()">Print</button>
    &nbsp;Print at <strong>100% / Actual size</strong>, margins none. The page is already the 4 × 6 label: tick nothing else.
    <?php if ( '4x6' === $s['label_size'] ) : ?>
        <div>It shows sideways here on purpose: that is how the printer feeds the 4-inch roll. Turn the printed label so the STAMP box is at the top right, then stick it across a 5 × 7 envelope, 1/4 inch in from the top and right edges, and put the stamp in the dashed box.</div>
    <?php endif; ?>
    <div>Check the first label: the barcode should measure 2 7/8 inches wide. If it is shorter, set Scale to 100% / Actual size in the print dialog.</div>
    <div>Barcode <?php echo esc_html( FST_IMb::format_human( $letter->tracking_code, $letter->routing_code, '9' === substr( $letter->tracking_code, 5, 1 ) ? 9 : 6 ) ); ?></div>
    <?php if ( 'validated' !== $letter->address_status ) : ?>
        <div class="warn">&#9888; <?php echo esc_html( FST_Letters::ADDRESS_NOT_CHECKED ); ?></div>
    <?php endif; ?>
</div>
        <?php
        $toolbar = ob_get_clean();

        // Everything in the document is escaped by label_document() except
        // the toolbar (escaped above) and the barcode SVG (numbers only).
        echo self::label_document( array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            'layout'       => $layout,
            'return_lines' => $return_lines,
            'to_lines'     => $to_lines,
            'svg'          => $svg,
            'order_ref'    => $order ? 'Order #' . $order->get_order_number() : '',
            'title'        => sprintf( 'Letter label — order #%s', $order ? $order->get_order_number() : $letter->order_id ),
            'toolbar'      => $toolbar,
            'auto_print'   => true,
            'reload_opener' => true,
        ) );
        exit;
    }

    /* ------------------------------------------------------------------
     * Settings tab (rendered inside FST_Settings' form)
     * ---------------------------------------------------------------- */

    public static function render_settings_tab() {
        $s         = FST_Letters::get_settings();
        $templates = get_option( 'fst_letter_email_templates', array() );
        $defaults  = FST_Letters::default_templates();
        $self_test = self::encoder_self_test();
        ?>
        <div class="notice notice-info inline" style="margin:12px 0;padding:10px 14px;">
            <p style="margin-top:0;"><strong><?php esc_html_e( 'Before the first letter (one-time USPS setup)', 'fishotel-shiptracker' ); ?></strong></p>
            <ol style="margin-bottom:0;">
                <li><?php esc_html_e( 'Business Customer Gateway (gateway.usps.com): confirm your Mailer ID (MID) and CRID and enter them below. You probably have these already from the April 2026 USPS access-control setup.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Type 310 as the Service Type ID (STID) below. (310 is USPS\'s code for a stamped First-Class letter that gets scans.)', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Optional, for scans: in the Business Customer Gateway add the "Informed Visibility" service for that Mailer ID, then enter the login in "USPS scans (IV-MTR)" at the bottom of this page.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Postage is a normal Forever stamp. The barcode only tracks the letter. It does not pay postage.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Mail 2 or 3 test letters to yourself first. Only tell customers their sticker is tracked once your test letters show scans here.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Never mail a label printed on a copy of this site (a test or staging copy): its barcode number may also be used here.', 'fishotel-shiptracker' ); ?></li>
            </ol>
        </div>

        <div class="notice notice-warning inline" id="fst-letter-machinable" style="margin:12px 0;padding:10px 14px;">
            <p style="margin-top:0;"><strong><?php esc_html_e( 'Only letters the USPS machines can sort get scans', 'fishotel-shiptracker' ); ?></strong></p>
            <p><?php esc_html_e( 'USPS sorting machines read the barcode. A letter that cannot go through the machines is sorted by hand: it gets no scans, so ShipTracker never hears about it, and it needs extra postage (the "nonmachinable" surcharge).', 'fishotel-shiptracker' ); ?></p>
            <ul style="list-style:disc;margin-left:1.5em;margin-bottom:0;">
                <li><?php esc_html_e( 'A 5 × 7 inch envelope is a machinable letter: USPS letters run from 3.5 × 5 up to 6-1/8 × 11-1/2 inches, and 7 long ÷ 5 high = 1.4, inside the 1.3 to 2.5 shape the machines take. A square envelope is not.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Keep it flat and bendable, the same thickness all over and well under 1/4 inch thick: one or two flat stickers and the label are fine. A Forever stamp pays for up to 1 ounce.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'No cardboard stiffener, no thick or lumpy pack of stickers, no clasp, button or string.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'The address must read along the long side of the envelope: stick the 4×6 label across it, the long way.', 'fishotel-shiptracker' ); ?></li>
                <li><?php esc_html_e( 'Letters never get a "delivered" scan. "Likely delivered" is ShipTracker\'s estimate from the last sorting scan.', 'fishotel-shiptracker' ); ?></li>
            </ul>
        </div>

        <h3><?php esc_html_e( 'Barcode (IMb)', 'fishotel-shiptracker' ); ?></h3>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="fst_letter_mid"><?php esc_html_e( 'Mailer ID (MID)', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="text" id="fst_letter_mid" name="fst_letter[mid]" value="<?php echo esc_attr( $s['mid'] ); ?>" class="regular-text" inputmode="numeric">
                    <p class="description"><?php esc_html_e( '9 digits (starts with 9) or 6 digits. A 9-digit MID leaves 6 digits for the serial; a 6-digit MID leaves 9.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_crid"><?php esc_html_e( 'CRID', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="text" id="fst_letter_crid" name="fst_letter[crid]" value="<?php echo esc_attr( $s['crid'] ); ?>" class="regular-text">
                    <p class="description"><?php esc_html_e( 'For reference / IV-MTR setup. Not encoded in the barcode.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_stid"><?php esc_html_e( 'Service Type ID (STID)', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="text" id="fst_letter_stid" name="fst_letter[stid]" value="<?php echo esc_attr( $s['stid'] ); ?>" class="small-text" maxlength="3">
                    <p class="description"><?php esc_html_e( 'Type 310. It is USPS\'s code for a stamped First-Class letter with scans (USPS service type table of January 2024).', 'fishotel-shiptracker' ); ?></p>
                    <?php if ( '' !== (string) $s['stid'] && '310' !== (string) $s['stid'] ) : ?>
                        <p class="description" style="color:#b32d2e;font-weight:600;"><?php echo esc_html( sprintf( __( 'This is %s, not 310. Letters with another code may get no scans. Change it to 310 unless USPS told you otherwise.', 'fishotel-shiptracker' ), $s['stid'] ) ); ?></p>
                    <?php endif; ?></td>
            </tr>
        </table>

        <h4 style="margin-bottom:0;"><?php esc_html_e( 'Leave these as they are', 'fishotel-shiptracker' ); ?></h4>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="fst_letter_barcode_id"><?php esc_html_e( 'Barcode ID', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="text" id="fst_letter_barcode_id" name="fst_letter[barcode_id]" value="<?php echo esc_attr( $s['barcode_id'] ); ?>" class="small-text" maxlength="2">
                    <p class="description"><?php esc_html_e( 'Always 00.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Serial counter', 'fishotel-shiptracker' ); ?></th>
                <td>
                    <code><?php echo esc_html( FST_Letters::current_serial() ); ?></code>
                    <span class="description"><?php printf( esc_html__( 'The number of the last letter barcode made. It goes up by one for each letter, and a number is never used twice within %d days.', 'fishotel-shiptracker' ), (int) FST_Letters::UNIQUENESS_DAYS ); ?></span>
                    <p style="margin-top:8px;">
                        <label><input type="checkbox" name="fst_letter_reset_confirm" value="1"> <?php esc_html_e( 'Reset counter to', 'fishotel-shiptracker' ); ?></label>
                        <input type="number" name="fst_letter_reset_value" min="0" class="small-text" style="width:120px;">
                    </p>
                    <p class="description"><?php esc_html_e( 'Only needed if you change Mailer IDs. A reset that would reuse a number from the last 45 days is refused.', 'fishotel-shiptracker' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Barcode check', 'fishotel-shiptracker' ); ?></th>
                <td>
                    <?php if ( $self_test ) : ?>
                        <span style="color:#1e7e34;font-weight:600;">&#10003; <?php esc_html_e( 'Barcodes match USPS\'s own examples', 'fishotel-shiptracker' ); ?></span>
                    <?php else : ?>
                        <span style="color:#b32d2e;font-weight:600;">&#10007; <?php esc_html_e( 'Barcodes do NOT match USPS\'s examples — do not mail letters.', 'fishotel-shiptracker' ); ?></span>
                    <?php endif; ?>
                </td>
            </tr>
        </table>

        <h3><?php esc_html_e( 'Label', 'fishotel-shiptracker' ); ?></h3>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="fst_letter_return_address"><?php esc_html_e( 'Return address', 'fishotel-shiptracker' ); ?></label></th>
                <td><textarea id="fst_letter_return_address" name="fst_letter[return_address]" rows="4" class="regular-text"><?php echo esc_textarea( $s['return_address'] ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'Printed in the label\'s top-left corner. Leave it empty to use the shop name and the store address from WooCommerce > Settings > General. About 40 characters per line fit; a longer line goes onto the next line.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_label_size"><?php esc_html_e( 'Label size', 'fishotel-shiptracker' ); ?></label></th>
                <td>
                    <select id="fst_letter_label_size" name="fst_letter[label_size]">
                        <?php foreach ( array(
                            '4x6'          => '4×6 label on a 5×7 envelope',
                            '4x6_portrait' => '4×6 label, portrait',
                            'env10'        => '#10 envelope (printed on it)',
                            'custom'       => 'Custom size',
                        ) as $k => $lbl ) : ?>
                            <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['label_size'], $k ); ?>><?php echo esc_html( $lbl ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span id="fst-letter-custom-size" <?php echo 'custom' === $s['label_size'] ? '' : 'style="display:none;"'; ?>>
                    &nbsp;<?php esc_html_e( 'Custom:', 'fishotel-shiptracker' ); ?>
                    <input type="number" step="0.125" min="3" max="12" name="fst_letter[label_custom_width]" value="<?php echo esc_attr( $s['label_custom_width'] ); ?>" class="small-text"> ×
                    <input type="number" step="0.125" min="2" max="12" name="fst_letter[label_custom_height]" value="<?php echo esc_attr( $s['label_custom_height'] ); ?>" class="small-text"> in
                    </span>
                    <script>jQuery(function ($) { $('#fst_letter_label_size').on('change', function () { $('#fst-letter-custom-size').toggle($(this).val() === 'custom'); }); });</script>
                    <p class="description" id="fst-letter-placement"><?php esc_html_e( 'With the 4×6 label: stick it across a 5×7 envelope, the long way, 1/4 inch in from the envelope\'s top and right edges, and put the stamp in the dashed box at the label\'s top-right corner (the envelope\'s top-right corner). Print at 100% / Actual size: the barcode then measures 2 7/8 inches.', 'fishotel-shiptracker' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_printer_dpi"><?php esc_html_e( 'Printer resolution', 'fishotel-shiptracker' ); ?></label></th>
                <td>
                    <select id="fst_letter_printer_dpi" name="fst_letter[printer_dpi]">
                        <?php foreach ( array( 203, 300, 600 ) as $dpi ) : ?>
                            <option value="<?php echo esc_attr( $dpi ); ?>" <?php selected( (int) $s['printer_dpi'], $dpi ); ?>><?php echo esc_html( $dpi ); ?> dpi</option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description"><?php esc_html_e( 'Bars are snapped to whole printer dots so widths stay inside the USPS spec. Use the printer\'s native resolution.', 'fishotel-shiptracker' ); ?></p>
                </td>
            </tr>
        </table>

        <h3><?php esc_html_e( 'Tracking timing', 'fishotel-shiptracker' ); ?></h3>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="fst_letter_ld"><?php esc_html_e( 'Count a letter as delivered', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="number" id="fst_letter_ld" min="1" name="fst_letter[likely_delivered_hours]" value="<?php echo esc_attr( $s['likely_delivered_hours'] ); ?>" class="small-text"> <?php esc_html_e( 'hours after its last scan at the customer\'s post office', 'fishotel-shiptracker' ); ?>
                    <p class="description"><?php esc_html_e( 'Then, with Auto-Complete Orders on, the order can complete. A later scan there starts the hours again.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_dns"><?php esc_html_e( 'With no scan there, count it as delivered', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="number" id="fst_letter_dns" min="<?php echo esc_attr( FST_Letters::NO_SCAN_DELIVERED_MIN ); ?>" max="<?php echo esc_attr( FST_Letters::NO_SCAN_DELIVERED_MAX ); ?>" step="1" name="fst_letter[delivered_no_scan_days]" value="<?php echo esc_attr( FST_Letters::no_scan_delivered_days() ); ?>" class="small-text"> <?php esc_html_e( 'days after you click Mark mailed', 'fishotel-shiptracker' ); ?>
                    <p class="description"><?php printf( esc_html__( 'For a letter that never gets a scan at the customer\'s post office (USPS scans off, or sorted by hand). Whole days, %1$d to %2$d. The customer gets no e-mail at that point.', 'fishotel-shiptracker' ), (int) FST_Letters::NO_SCAN_DELIVERED_MIN, (int) FST_Letters::NO_SCAN_DELIVERED_MAX ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_ns"><?php esc_html_e( 'Flag "no scans" after', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="number" id="fst_letter_ns" min="1" name="fst_letter[no_scan_days]" value="<?php echo esc_attr( $s['no_scan_days'] ); ?>" class="small-text"> <?php esc_html_e( 'days after mailing (a note for you, only while USPS scans are on)', 'fishotel-shiptracker' ); ?></td>
            </tr>
            <tr>
                <th scope="row"><label for="fst_letter_stale"><?php esc_html_e( 'Offer "Resend" after', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="number" id="fst_letter_stale" min="1" name="fst_letter[stale_days]" value="<?php echo esc_attr( $s['stale_days'] ); ?>" class="small-text"> <?php esc_html_e( 'days after mailing with no scan at the customer\'s post office (a note for you, only while USPS scans are on)', 'fishotel-shiptracker' ); ?>
                    <p class="description"><?php esc_html_e( 'By then the letter may already count as delivered and the order may be Completed. Resend still works on a Completed order and leaves it Completed.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
        </table>

        <h3><?php esc_html_e( 'Letter emails', 'fishotel-shiptracker' ); ?></h3>
        <div class="description" id="fst-letter-email-help" style="max-width:900px;">
            <p><?php esc_html_e( 'The customer gets two e-mails about a letter, no more: "we mailed it" when you click Mark mailed, and "your local post office has it" the first time USPS scans the letter at the customer\'s own post office. A letter that never gets that scan sends only the first one. Both name the products in the envelope and show them in a small list.', 'fishotel-shiptracker' ); ?></p>
            <p><?php esc_html_e( 'On an order with only a sticker letter, WooCommerce\'s "Completed order" e-mail is not sent when the letter completes the order (your own status changes by hand still send it). An order that also has a package gets the package\'s usual e-mails and the usual "Completed order" e-mail, plus these two (see the tick box "An order with a package and a sticker letter" below if that is one e-mail too many).', 'fishotel-shiptracker' ); ?></p>
            <p><?php printf( esc_html__( 'The order status: the first print of a letter label marks the order Shipped when every item on it has a shipment (otherwise it becomes Shipped when the rest gets its tracking number). A letter counts as delivered %1$d hours after its last scan at the customer\'s post office, or %2$d days after you mark it mailed if it never gets one; with Auto-Complete Orders on, the order is then completed once everything else on it is delivered too.', 'fishotel-shiptracker' ), (int) FST_Letters::complete_after_hours(), (int) FST_Letters::no_scan_delivered_days() ); ?></p>
            <p><strong><?php esc_html_e( 'Words you can use in the subject and the text:', 'fishotel-shiptracker' ); ?></strong></p>
            <ul style="list-style:disc;margin-left:1.5em;">
                <li><code>{letter_item_names}</code> &mdash; <?php esc_html_e( 'the products by name, written to follow "your": "Blue Tang Sticker", "3 stickers (3 × Blue Tang Sticker)", "2 stickers (Blue Tang Sticker, Clownfish Sticker)".', 'fishotel-shiptracker' ); ?></li>
                <li><code>{letter_items_short}</code> &mdash; <?php esc_html_e( 'the short form for a subject line: "Blue Tang Sticker" or "3 stickers".', 'fishotel-shiptracker' ); ?></li>
                <li><code>{letter_items}</code> &mdash; <?php esc_html_e( 'the list of what is in the envelope: picture, name and quantity. Put it on a line of its own.', 'fishotel-shiptracker' ); ?></li>
                <li><code>{letter_contents}</code> &mdash; <?php esc_html_e( 'the one word from the order box ("sticker").', 'fishotel-shiptracker' ); ?></li>
                <li><code>{customer_name}</code> <?php esc_html_e( '(first name, or "there")', 'fishotel-shiptracker' ); ?>, <code>{order_number}</code>, <code>{ship_date}</code>, <code>{tracking_events}</code>, <code>{tracking_progress}</code></li>
            </ul>
            <p><?php esc_html_e( 'Leave a subject or text empty to use the wording shown in grey.', 'fishotel-shiptracker' ); ?></p>
        </div>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="fst_letter_reply_to"><?php esc_html_e( 'Replies go to', 'fishotel-shiptracker' ); ?></label></th>
                <td><input type="email" id="fst_letter_reply_to" class="regular-text" name="fst_letter[reply_to]" value="<?php echo esc_attr( $s['reply_to'] ); ?>" placeholder="<?php echo esc_attr( FST_Letters::reply_address() ); ?>">
                    <p class="description"><?php printf( esc_html__( 'Both e-mails ask the customer to reply if the envelope does not arrive. Replies go to this address. Right now: %s. Type another address here if you do not read that one.', 'fishotel-shiptracker' ), '<strong>' . esc_html( FST_Letters::reply_address() ) . '</strong>' ); ?></p></td>
            </tr>
            <?php
            $email_rows = array(
                'in_transit'       => array( __( '1. Mailed ("we\'ve mailed your …")', 'fishotel-shiptracker' ), __( 'Goes when you click Mark mailed (or at the first USPS scan if you never clicked it).', 'fishotel-shiptracker' ) ),
                'out_for_delivery' => array( __( '2. At the local post office (the last e-mail)', 'fishotel-shiptracker' ), __( 'Goes once per letter, the first time USPS scans it at the customer\'s own post office. Needs USPS scans.', 'fishotel-shiptracker' ) ),
                'likely_delivered' => array( __( 'Extra: "should be in your mailbox"', 'fishotel-shiptracker' ), __( 'Off unless you tick it. It would be a third e-mail, a day after the last one. If you switch it on, change the wording of e-mail 2 so it no longer says it is the last update.', 'fishotel-shiptracker' ) ),
            );
            foreach ( $email_rows as $key => $row ) :
                $tpl = isset( $templates[ $key ] ) ? $templates[ $key ] : array();
                ?>
                <tr>
                    <th scope="row"><?php echo esc_html( $row[0] ); ?></th>
                    <td>
                        <label><input type="checkbox" name="fst_letter[email_<?php echo esc_attr( $key ); ?>]" value="yes" <?php checked( $s[ 'email_' . $key ], 'yes' ); ?>> <?php esc_html_e( 'Email the customer', 'fishotel-shiptracker' ); ?></label>
                        <span class="description">&nbsp;<?php echo esc_html( $row[1] ); ?></span>
                        <p><input type="text" class="large-text" name="fst_letter_email_templates[<?php echo esc_attr( $key ); ?>][subject]" value="<?php echo esc_attr( $tpl['subject'] ?? '' ); ?>" placeholder="<?php echo esc_attr( $defaults[ $key ]['subject'] ); ?>"></p>
                        <textarea class="large-text" rows="12" name="fst_letter_email_templates[<?php echo esc_attr( $key ); ?>][body]" placeholder="<?php echo esc_attr( $defaults[ $key ]['body'] ); ?>"><?php echo esc_textarea( $tpl['body'] ?? '' ); ?></textarea>
                        <p><button type="button" class="button-link fst-letter-use-default"><?php esc_html_e( 'Start from this wording (copies the grey subject and text into the boxes so you can change a word)', 'fishotel-shiptracker' ); ?></button></p>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <th scope="row"><?php esc_html_e( 'An order with a package and a sticker letter', 'fishotel-shiptracker' ); ?></th>
                <td><label><input type="checkbox" id="fst_letter_quiet_completed" name="fst_letter[quiet_completed_with_package]" value="yes" <?php checked( $s['quiet_completed_with_package'], 'yes' ); ?>> <?php esc_html_e( 'Do not send WooCommerce\'s "Completed order" e-mail when ShipTracker completes such an order', 'fishotel-shiptracker' ); ?></label>
                    <p class="description"><?php esc_html_e( 'Not ticked: the order gets that e-mail once, when the last of the two has arrived, exactly as an order with only a package does. Ticked: the customer gets only the package\'s own e-mails and the letter\'s two. Orders with no letter are never touched, and an order you set to Completed by hand always sends it.', 'fishotel-shiptracker' ); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Admin flag emails', 'fishotel-shiptracker' ); ?></th>
                <td><label><input type="checkbox" name="fst_letter[email_admin_flags]" value="yes" <?php checked( $s['email_admin_flags'], 'yes' ); ?>> <?php esc_html_e( 'Email the site admin when a letter is flagged (no scans / needs resend / forwarded or returned)', 'fishotel-shiptracker' ); ?></label></td>
            </tr>
        </table>

        <script>
        jQuery(function ($) {
            // Copy the grey default wording into empty boxes, to edit from.
            $('.fst-letter-use-default').on('click', function () {
                $(this).closest('td').find('input[type="text"], textarea').each(function () {
                    if ('' === $(this).val()) { $(this).val($(this).attr('placeholder')); }
                });
            });
        });
        </script>

        <?php FST_IVMTR::render_settings_section( $s ); ?>
        <?php
    }

    public static function save_settings() {
        $in  = isset( $_POST['fst_letter'] ) && is_array( $_POST['fst_letter'] ) ? wp_unslash( $_POST['fst_letter'] ) : array();
        $old = FST_Letters::get_settings();

        $digits = static function ( $v, $max ) {
            return substr( preg_replace( '/\D/', '', (string) $v ), 0, $max );
        };

        $size = sanitize_key( $in['label_size'] ?? '4x6' );
        $dpi  = (int) ( $in['printer_dpi'] ?? 203 );

        $new = array(
            'mid'                    => $digits( $in['mid'] ?? '', 9 ),
            'crid'                   => $digits( $in['crid'] ?? '', 15 ),
            'stid'                   => $digits( $in['stid'] ?? '', 3 ),
            'barcode_id'             => $digits( $in['barcode_id'] ?? '00', 2 ),
            'return_address'         => sanitize_textarea_field( $in['return_address'] ?? '' ),
            'label_size'             => in_array( $size, array( '4x6', '4x6_portrait', 'env10', 'custom' ), true ) ? $size : '4x6',
            'label_custom_width'     => (string) max( 3, min( 12, (float) ( $in['label_custom_width'] ?? 6 ) ) ),
            'label_custom_height'    => (string) max( 2, min( 12, (float) ( $in['label_custom_height'] ?? 4 ) ) ),
            'printer_dpi'            => in_array( $dpi, array( 203, 300, 600 ), true ) ? $dpi : 203,
            'likely_delivered_hours' => max( 1, (int) ( $in['likely_delivered_hours'] ?? 24 ) ),
            'delivered_no_scan_days' => self::clean_no_scan_delivered_days( $in['delivered_no_scan_days'] ?? '' ),
            'no_scan_days'           => max( 1, (int) ( $in['no_scan_days'] ?? 5 ) ),
            'stale_days'             => max( 1, (int) ( $in['stale_days'] ?? 14 ) ),
            'email_in_transit'       => ! empty( $in['email_in_transit'] ) ? 'yes' : 'no',
            'email_out_for_delivery' => ! empty( $in['email_out_for_delivery'] ) ? 'yes' : 'no',
            'email_likely_delivered' => ! empty( $in['email_likely_delivered'] ) ? 'yes' : 'no',
            'email_admin_flags'      => ! empty( $in['email_admin_flags'] ) ? 'yes' : 'no',
            'reply_to'               => self::clean_reply_to( $in['reply_to'] ?? '' ),
            'quiet_completed_with_package' => ! empty( $in['quiet_completed_with_package'] ) ? 'yes' : 'no',
            'opcode_map'             => sanitize_textarea_field( $in['opcode_map'] ?? '' ),
        );
        if ( '' === $new['barcode_id'] ) {
            $new['barcode_id'] = '00';
        }

        $new = array_merge( $new, FST_IVMTR::sanitize_settings( $in, $old ) );

        update_option( 'fst_letter_settings', array_merge( $old, $new ) );

        $tpl_in = isset( $_POST['fst_letter_email_templates'] ) && is_array( $_POST['fst_letter_email_templates'] ) ? wp_unslash( $_POST['fst_letter_email_templates'] ) : array();
        $tpls   = array();
        foreach ( array( 'in_transit', 'out_for_delivery', 'likely_delivered' ) as $k ) {
            $tpls[ $k ] = array(
                'subject' => sanitize_text_field( $tpl_in[ $k ]['subject'] ?? '' ),
                'body'    => wp_kses_post( $tpl_in[ $k ]['body'] ?? '' ),
            );
        }
        update_option( 'fst_letter_email_templates', $tpls );

        if ( ! empty( $_POST['fst_letter_reset_confirm'] ) && isset( $_POST['fst_letter_reset_value'] ) && '' !== $_POST['fst_letter_reset_value'] ) {
            $r = FST_Letters::reset_serial( absint( $_POST['fst_letter_reset_value'] ) );
            if ( is_wp_error( $r ) ) {
                set_transient( 'fst_letter_settings_error', $r->get_error_message(), 60 );
            }
        }

        // A "Replies go to" that is no e-mail address is not kept: say so.
        if ( '' !== trim( (string) ( $in['reply_to'] ?? '' ) ) && '' === $new['reply_to'] ) {
            set_transient( 'fst_letter_settings_error', '"Replies go to" was not saved: that is not an e-mail address.', 60 );
        }

        if ( $old['mid'] !== $new['mid'] && '' !== $old['mid'] ) {
            FST_Letters::log( sprintf( 'MID changed from %s to %s', $old['mid'], $new['mid'] ), 'notice' );
        }
    }

    /**
     * The "count it as delivered N days after Mark mailed" box as saved:
     * whole days between the two bounds; anything that is not a number
     * (or below 1) falls back to the default (pure).
     *
     * @param mixed $typed
     * @return int
     */
    public static function clean_no_scan_delivered_days( $typed ) {
        if ( ! is_numeric( $typed ) || (int) $typed < 1 ) {
            return FST_Letters::NO_SCAN_DELIVERED_DAYS;
        }
        return max( FST_Letters::NO_SCAN_DELIVERED_MIN, min( FST_Letters::NO_SCAN_DELIVERED_MAX, (int) $typed ) );
    }

    /**
     * The "Replies go to" box as saved: an e-mail address, or '' (use the
     * shop's usual address).
     *
     * @param mixed $typed
     * @return string
     */
    public static function clean_reply_to( $typed ) {
        $typed = trim( (string) $typed );
        return ( '' !== $typed && is_email( $typed ) ) ? sanitize_email( $typed ) : '';
    }

    /**
     * True when the encoder reproduces all USPS-B-3200 test vectors.
     */
    public static function encoder_self_test() {
        $vectors = array(
            array( '01234567094987654321', '',            'ATTFATTDTTADTAATTDTDTATTDAFDDFADFDFTFFFFFTATFAAAATDFFTDAADFTFDTDT' ),
            array( '01234567094987654321', '01234',       'DTTAFADDTTFTDTFTFDTDDADADAFADFATDDFTAAAFDTTADFAAATDFDTDFADDDTDFFT' ),
            array( '01234567094987654321', '012345678',   'ADFTTAFDTTTTFATTADTAAATFTFTATDAAAFDDADATATDTDTTDFDTDATADADTDFFTFA' ),
            array( '01234567094987654321', '01234567891', 'AADTFFDFTDADTAADAATFDTDDAAADDTDTTDAFADADDDTFFFDDTTTADFAAADFTDAADA' ),
        );
        foreach ( $vectors as $v ) {
            if ( FST_IMb::encode( $v[0], $v[1] ) !== $v[2] ) {
                return false;
            }
        }
        return true;
    }
}
