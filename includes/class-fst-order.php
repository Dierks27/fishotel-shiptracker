<?php
/**
 * WooCommerce order integration — meta box, order hooks.
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Order {

    public function __construct() {
        // Add meta box to order edit screen (right sidebar, high priority).
        add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );

        // Save tracking data when order is saved.
        add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_tracking_data' ), 50 );

        // AJAX handler for adding tracking.
        add_action( 'wp_ajax_fst_add_tracking', array( $this, 'ajax_add_tracking' ) );
        add_action( 'wp_ajax_fst_remove_tracking', array( $this, 'ajax_remove_tracking' ) );
        add_action( 'wp_ajax_fst_recheck_tracking', array( $this, 'ajax_recheck_tracking' ) );
        add_action( 'wp_ajax_fst_set_label_cost', array( $this, 'ajax_set_label_cost' ) );
        add_action( 'wp_ajax_fst_set_ship_mode', array( $this, 'ajax_set_ship_mode' ) );
        add_action( 'wp_ajax_fst_set_waiting_cost', array( $this, 'ajax_set_waiting_cost' ) );

        // Add shipments column to WooCommerce orders list.
        add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_orders_column' ) );
        add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_orders_column' ) );
        add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_orders_column' ), 10, 2 );
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_orders_column_hpos' ), 10, 2 );
        add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_orders_column_hpos' ), 10, 2 );
    }

    /**
     * Add the Shipment Tracking meta box — right sidebar, high position.
     * Works with both legacy CPT orders and HPOS (Custom Order Tables).
     */
    public function add_meta_box() {
        // Register on legacy order screen.
        add_meta_box(
            'fst-shipment-tracking',
            __( 'Shipment Tracking', 'fishotel-shiptracker' ),
            array( $this, 'render_meta_box' ),
            'shop_order',
            'side',
            'high'
        );

        // Register on HPOS order screen (if HPOS is active).
        $hpos_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : '';
        if ( $hpos_screen && 'shop_order' !== $hpos_screen ) {
            add_meta_box(
                'fst-shipment-tracking',
                __( 'Shipment Tracking', 'fishotel-shiptracker' ),
                array( $this, 'render_meta_box' ),
                $hpos_screen,
                'side',
                'high'
            );
        }
    }

    /**
     * Render the shipment tracking meta box.
     *
     * @param WP_Post|WC_Order $post_or_order
     */
    public function render_meta_box( $post_or_order ) {
        $order_id  = $post_or_order instanceof WC_Order ? $post_or_order->get_id() : $post_or_order->ID;
        $shipments = $this->get_effective_shipments( $order_id );
        $order     = wc_get_order( $order_id );

        wp_nonce_field( 'fst_tracking_nonce', 'fst_tracking_nonce_field' );
        ?>
        <div id="fst-tracking-metabox" data-order-id="<?php echo esc_attr( $order_id ); ?>">

            <?php if ( ! empty( $shipments ) ) : ?>
                <div class="fst-shipments-list">
                    <?php foreach ( $shipments as $shipment ) : ?>
                        <div class="fst-shipment-item" data-id="<?php echo esc_attr( $shipment->id ); ?>">
                            <div class="fst-shipment-header">
                                <span class="fst-status-badge" style="background-color: <?php echo esc_attr( FST_Carrier::get_status_color( $shipment->status ) ); ?>">
                                    <?php echo esc_html( FST_Carrier::get_status_label( $shipment->status ) ); ?>
                                </span>
                                <span class="fst-carrier-label"><?php echo esc_html( strtoupper( $shipment->carrier ) ); ?></span>
                                <?php if ( isset( $shipment->tracker_provider ) && 'easypost' === $shipment->tracker_provider ) : ?>
                                    <span class="fst-ep-badge" title="Tracked via EasyPost" style="display:inline-block;margin-left:4px;padding:1px 6px;border-radius:3px;background:#eef2ff;color:#3730a3;font-size:10px;font-weight:600;letter-spacing:0.3px;">via EP</span>
                                <?php endif; ?>
                            </div>
                            <div class="fst-tracking-number">
                                <a href="<?php echo esc_url( $this->get_carrier_url( $shipment ) ); ?>" target="_blank">
                                    <?php echo esc_html( $shipment->tracking_number ); ?>
                                </a>
                            </div>
                            <?php if ( $shipment->status_detail ) : ?>
                                <div class="fst-status-detail"><?php echo esc_html( $shipment->status_detail ); ?></div>
                            <?php endif; ?>
                            <?php if ( $shipment->est_delivery ) : ?>
                                <div class="fst-est-delivery">
                                    <small>Est. delivery: <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $shipment->est_delivery ) ) ); ?></small>
                                </div>
                            <?php endif; ?>
                            <?php
                            // Late indicator.
                            if ( $shipment->est_delivery && ! in_array( $shipment->status, array( 'delivered', 'failure', 'return_to_sender' ), true ) ) {
                                if ( strtotime( $shipment->est_delivery ) < strtotime( current_time( 'Y-m-d' ) ) ) {
                                    echo '<div class="fst-late-badge">LATE</div>';
                                }
                            }
                            ?>
                            <?php if ( FST_Shipment::LETTER_CARRIER !== $shipment->carrier ) : // A stamped letter is not a box: no label cost or materials. ?>
                            <?php
                            // What this box cost to ship. Read by tracking number:
                            // the cost belongs to the box, not to this row.
                            $box       = FST_Shipment::get_box_cost( $shipment->tracking_number );
                            $materials = FST_Supplies::get_box_materials( $shipment->tracking_number );
                            ?>
                            <div class="fst-label-cost" style="margin-top: 4px; font-size: 12px;">
                                <?php echo wp_kses_post( $this->describe_box_cost( $box ) ); ?>
                                <a href="#" class="fst-cost-edit-toggle" style="margin-left: 4px;">
                                    <?php echo ( $box && $box['cost_shipment_id'] ) || $materials ? 'Edit' : 'Add label cost'; ?>
                                </a>
                            </div>
                            <div class="fst-box-materials" style="margin-top: 2px; font-size: 12px;">
                                <?php echo wp_kses_post( $this->describe_materials( $materials ) ); ?>
                            </div>
                            <div class="fst-cost-form" style="display: none; margin-top: 6px; padding: 8px; background: #f9f9f9; border: 1px solid #e0e0e0; border-radius: 4px;">
                                <?php $this->render_cost_inputs( $box ? $box : array() ); ?>
                                <?php
                                // Not recorded yet: offer what this box usually takes.
                                $this->render_materials_inputs( $materials, $materials ? null : $this->suggest_box_materials( $shipment, $box ) );
                                ?>
                                <button type="button" class="button button-small fst-cost-save-btn" data-id="<?php echo esc_attr( $shipment->id ); ?>">
                                    Save box costs
                                </button>
                                <span class="fst-cost-message" style="margin-left: 6px; font-size: 12px;"></span>
                            </div>
                            <?php endif; ?>
                            <div class="fst-shipment-actions">
                                <a href="#" class="fst-recheck-btn" data-id="<?php echo esc_attr( $shipment->id ); ?>" title="Re-check status">
                                    &#x21bb; Re-check
                                </a>
                                <a href="#" class="fst-remove-btn" data-id="<?php echo esc_attr( $shipment->id ); ?>" title="Remove tracking">
                                    &times; Remove
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <hr style="margin: 10px 0;">
            <?php endif; ?>

            <?php if ( empty( $shipments ) && $order ) : ?>
                <?php $this->render_ship_mode( $order ); ?>
            <?php endif; ?>

            <?php
            // A shipping cost known before the tracking number (a supplier's
            // box). Not for an order with no box of its own.
            $has_own_box = $order && 'label' === FST_Ship_Mode::get( $order )['mode'];
            $waiting     = $has_own_box ? FST_Waiting_Cost::get( $order ) : null;
            if ( $has_own_box ) {
                $this->render_waiting_cost( $order, $waiting );
            }
            ?>

            <!-- Add new tracking form -->
            <div class="fst-add-tracking-form">
                <?php
                $line_items = $order ? $order->get_items() : array();
                // Fulfillment items don't 1:1 with source order items, and
                // ajax_add_tracking handles the fan-out via meta lookup. Skip
                // the per-item picker on fulfillments so it doesn't mis-scope
                // shipments. Detect via meta (theme sets _fishotel_is_fulfillment
                // = '1' on creation and it stays put) rather than status, which
                // can be flipped past Fulfillment manually or by other
                // automation and would silently lose the fan-out.
                $is_fulfillment = $order && '1' === (string) $order->get_meta( '_fishotel_is_fulfillment' );

                if ( ! $is_fulfillment && ! empty( $line_items ) ) :
                    // Items already covered by an existing shipment shouldn't
                    // be selectable again — they're crossed out and disabled.
                    $covered_item_ids = array();
                    foreach ( $shipments as $sh ) {
                        if ( empty( $sh->line_item_ids ) ) {
                            continue;
                        }
                        $ids = json_decode( $sh->line_item_ids, true );
                        if ( is_array( $ids ) ) {
                            $covered_item_ids = array_merge( $covered_item_ids, array_map( 'absint', $ids ) );
                        }
                    }
                    $covered_item_ids = array_unique( $covered_item_ids );
                    ?>
                    <div class="fst-line-items-scope" style="margin-bottom: 8px; padding: 8px; background: #f9f9f9; border: 1px solid #e0e0e0; border-radius: 4px;">
                        <p style="margin: 0 0 6px; font-weight: 600; font-size: 12px;">Items in this shipment:</p>
                        <label style="display:block; margin-bottom:4px; font-size:12px;">
                            <input type="checkbox" id="fst-select-all-items" checked>
                            <em>Select all unshipped items</em>
                        </label>
                        <?php foreach ( $line_items as $item_id => $item ) :
                            $is_covered = in_array( (int) $item_id, $covered_item_ids, true );
                            $row_style  = 'display:block; margin:2px 0 2px 16px; font-size:12px;';
                            if ( $is_covered ) {
                                $row_style .= 'color:#999; text-decoration:line-through;';
                            }
                            ?>
                            <label style="<?php echo esc_attr( $row_style ); ?>">
                                <?php if ( $is_covered ) : ?>
                                    <input type="checkbox" disabled>
                                <?php else : ?>
                                    <input type="checkbox" name="line_item_ids[]"
                                           value="<?php echo esc_attr( $item_id ); ?>"
                                           class="fst-item-checkbox" checked>
                                <?php endif; ?>
                                <?php echo esc_html( $item->get_name() ); ?>
                                <?php if ( $item->get_quantity() > 1 ) : ?>
                                    <span style="color:#999;"> &times; <?php echo esc_html( $item->get_quantity() ); ?></span>
                                <?php endif; ?>
                                <?php if ( $is_covered ) : ?>
                                    <span style="font-size:10px; color:#1e7e34; text-decoration:none; margin-left:4px;">[shipped]</span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <p>
                    <input type="text" id="fst-tracking-number" name="fst_tracking_number"
                           placeholder="Enter tracking number" class="widefat"
                           style="margin-bottom: 8px;">
                </p>
                <p>
                    <select id="fst-carrier" name="fst_carrier" class="widefat" style="margin-bottom: 8px;">
                        <option value="auto">Auto-detect carrier</option>
                        <option value="ups">UPS</option>
                        <option value="usps">USPS</option>
                    </select>
                </p>
                <div id="fst-add-cost-fields" style="margin-bottom: 8px;">
                    <p style="margin: 0 0 6px; font-weight: 600; font-size: 12px;">What this box cost to ship (optional):</p>
                    <?php $this->render_cost_inputs( array(), true ); ?>
                    <?php if ( $waiting ) : ?>
                        <p style="margin: 0 0 6px; font-size: 12px;">
                            <label>
                                <input type="checkbox" id="fst-use-waiting-cost" name="fst_use_waiting_cost" value="1">
                                Use the waiting cost <?php echo wp_kses_post( wc_price( $waiting['label_cost'] ) ); ?>
                            </label>
                        </p>
                    <?php endif; ?>
                </div>
                <button type="button" id="fst-add-tracking-btn" class="button button-primary widefat">
                    Add Tracking Info
                </button>
                <div id="fst-tracking-message" style="margin-top: 8px; display: none;"></div>
            </div>
        </div>
        <?php
    }

    /**
     * One line describing a box's recorded cost for the meta box, e.g.
     * "Label: $18.40 · 10x10x10 · 11 lb · Partner A".
     *
     * @param array|null $box FST_Shipment::get_box_cost() result.
     * @return string HTML (escaped; the price markup comes from wc_price()).
     */
    private function describe_box_cost( $box ) {
        if ( ! $box || ! $box['cost_shipment_id'] ) {
            return '<span style="color: #999;">Label cost not recorded.</span>';
        }

        $parts = array();
        if ( null !== $box['label_cost'] ) {
            $parts[] = 'Label: ' . wc_price( $box['label_cost'] );
        }
        if ( null !== $box['box_dims'] ) {
            $parts[] = esc_html( FST_Label_Cost::size_label( $box['box_dims'], FST_Settings::get_standard_boxes() ) );
        }
        if ( null !== $box['box_weight'] ) {
            $parts[] = esc_html( FST_Label_Cost::trim_decimal( $box['box_weight'] ) . ' lb' );
        }
        if ( null !== $box['label_source'] ) {
            $parts[] = esc_html( $box['label_source'] );
        }

        $line = implode( ' &middot; ', $parts );
        if ( $box['shared_box'] ) {
            $line .= sprintf( ' <span style="color: #999;">(one box, %d orders)</span>', count( $box['order_ids'] ) );
        }

        return $line;
    }

    /**
     * One line describing a box's recorded materials for the meta box, e.g.
     * "Materials: $3.46 · 1 × Small box · 6 × Fish bag · foam $1.80 · paper $0.40".
     *
     * @param array|null $materials FST_Supplies::get_box_materials() result.
     * @return string HTML (escaped; the price markup comes from wc_price()).
     */
    private function describe_materials( $materials ) {
        if ( ! $materials ) {
            return '<span style="color: #999;">Materials not recorded.</span>';
        }

        $parts = array( 'Materials: ' . wc_price( $materials['total'] ) );
        foreach ( $materials['lines'] as $line ) {
            $parts[] = esc_html( FST_Label_Cost::trim_decimal( $line['qty'] ) . ' × ' . $line['name'] );
        }
        if ( (float) $materials['foam_cost'] > 0 ) {
            $parts[] = 'foam ' . wc_price( $materials['foam_cost'] );
        }
        if ( (float) $materials['paper_cost'] > 0 ) {
            $parts[] = 'paper ' . wc_price( $materials['paper_cost'] );
        }

        return implode( ' &middot; ', $parts );
    }

    /**
     * What a box that has no materials recorded would usually take: the
     * defaults of its standard box (or of a custom size) for the fish of
     * this shipment and the order's weather action.
     *
     * @param object     $shipment Shipment row.
     * @param array|null $box      FST_Shipment::get_box_cost() result.
     * @return array FST_Supplies materials record.
     */
    private function suggest_box_materials( $shipment, $box ) {
        $order    = wc_get_order( $shipment->order_id );
        $item_ids = ! empty( $shipment->line_item_ids ) ? json_decode( $shipment->line_item_ids, true ) : null;

        return FST_Supplies::default_materials(
            FST_Supplies::standard_box_for_dims( $box ? $box['box_dims'] : null ),
            FST_Supplies::get_supplies_raw(),
            FST_Supplies::get_prices(),
            FST_Supplies::fish_count( $order, is_array( $item_ids ) ? $item_ids : null ),
            FST_Supplies::order_pack_action( $order )
        );
    }

    /**
     * Render the materials inputs: a quantity per saved supply and the two
     * flat amounts, foam and paper. admin.js reads them by class from the
     * enclosing element and posts them as `materials`.
     *
     * @param array|null $materials What is recorded (FST_Supplies record).
     * @param array|null $suggested Shown instead while nothing is recorded.
     */
    private function render_materials_inputs( $materials, $suggested = null ) {
        $shown    = $materials ? $materials : $suggested;
        $supplies = FST_Supplies::get_supplies_raw();

        // Foam and paper are the two flat amounts below, so their supplies
        // get no quantity box here (it would invite counting them twice).
        $rows = array();
        foreach ( $supplies as $supply ) {
            if ( 'foam' === $supply['role'] || 'paper' === $supply['role'] ) {
                continue;
            }
            $rows[ $supply['id'] ] = array( 'label' => $supply['name'] . ' (' . $supply['unit'] . ')', 'qty' => '' );
        }
        // A recorded line stays editable after its supply left the list.
        foreach ( $shown ? $shown['lines'] : array() as $line ) {
            if ( ! isset( $rows[ $line['supply_id'] ] ) ) {
                $rows[ $line['supply_id'] ] = array( 'label' => $line['name'] . ' (' . $line['unit'] . ')', 'qty' => '' );
            }
            $rows[ $line['supply_id'] ]['qty'] = FST_Label_Cost::trim_decimal( $line['qty'] );
        }

        ?>
        <div class="fst-mat-fields" style="margin: 0 0 6px;">
            <p style="margin: 0 0 4px; font-weight: 600; font-size: 12px;">What went into it:</p>
            <?php if ( ! $materials && $suggested ) : ?>
                <p style="margin: 0 0 4px; font-size: 11px; color: #666;">Nothing recorded yet &mdash; this is the usual. Saving records it.</p>
            <?php endif; ?>
            <?php foreach ( $rows as $supply_id => $row ) : ?>
                <label style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin: 0 0 4px; font-size: 12px;">
                    <span><?php echo esc_html( $row['label'] ); ?></span>
                    <input type="number" class="fst-mat-qty" data-supply-id="<?php echo esc_attr( $supply_id ); ?>" min="0" step="0.01" placeholder="0" value="<?php echo esc_attr( $row['qty'] ); ?>" style="width: 70px;">
                </label>
            <?php endforeach; ?>
            <label style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin: 0 0 4px; font-size: 12px;">
                <span>Foam cost</span>
                <input type="text" class="fst-mat-foam" inputmode="decimal" placeholder="0.00" value="<?php echo esc_attr( $shown ? $shown['foam_cost'] : '' ); ?>" style="width: 70px;">
            </label>
            <label style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin: 0 0 4px; font-size: 12px;">
                <span>Paper cost</span>
                <input type="text" class="fst-mat-paper" inputmode="decimal" placeholder="0.00" value="<?php echo esc_attr( $shown ? $shown['paper_cost'] : '' ); ?>" style="width: 70px;">
            </label>
        </div>
        <?php
    }

    /**
     * Render "How it went out" for an order with no shipment: with a label
     * (the form below), as a local pickup, or in another order's box.
     *
     * @param WC_Order $order
     */
    private function render_ship_mode( $order ) {
        $state = FST_Ship_Mode::describe( $order );

        // A pickup needs no heat pack: the suggestion is bags only.
        $suggested = $state['materials'] ? null : FST_Supplies::default_materials(
            null,
            FST_Supplies::get_supplies_raw(),
            FST_Supplies::get_prices(),
            FST_Supplies::fish_count( $order ),
            ''
        );

        ?>
        <div class="fst-ship-mode" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>" style="margin-bottom: 10px; padding: 8px; background: #f9f9f9; border: 1px solid #e0e0e0; border-radius: 4px;">
            <p style="margin: 0 0 6px; font-weight: 600; font-size: 12px;">How it went out:</p>
            <select class="fst-ship-mode-select widefat" style="margin-bottom: 6px;">
                <option value="label" <?php selected( $state['mode'], 'label' ); ?>>With a label &mdash; add the tracking below</option>
                <option value="local" <?php selected( $state['mode'], 'local' ); ?>>Local pickup &mdash; no label</option>
                <option value="with_order" <?php selected( $state['mode'], 'with_order' ); ?>>Went in another order's box</option>
            </select>
            <p class="fst-ship-with-row" style="margin: 0 0 6px;<?php echo 'with_order' === $state['mode'] ? '' : ' display: none;'; ?>">
                <input type="number" class="fst-ship-with-order widefat" min="1" step="1" placeholder="Order number of the box it went in" value="<?php echo esc_attr( $state['with_order_id'] ? $state['with_order_id'] : '' ); ?>">
            </p>
            <div class="fst-ship-local-row" style="<?php echo 'local' === $state['mode'] ? '' : 'display: none;'; ?>">
                <?php $this->render_materials_inputs( $state['materials'], $suggested ); ?>
            </div>
            <button type="button" class="button button-small fst-ship-mode-save">Save</button>
            <span class="fst-ship-mode-message" style="margin-left: 6px; font-size: 12px;">
                <?php if ( 'local' === $state['mode'] ) : ?>
                    Local pickup<?php echo $state['materials_total'] ? ' &middot; materials ' . wp_kses_post( wc_price( $state['materials_total'] ) ) : ''; ?>
                <?php elseif ( 'with_order' === $state['mode'] ) : ?>
                    In the box of order #<?php echo esc_html( $state['with_order_number'] ); ?>
                <?php endif; ?>
            </span>
        </div>
        <?php
    }

    /**
     * Render "Shipping cost known before the tracking number": what waits
     * (FST_Waiting_Cost), and an amount + source to save, change or remove
     * it. The inputs have no form names, so the order form never posts them;
     * admin.js sends them to fst_set_waiting_cost.
     *
     * @param WC_Order   $order
     * @param array|null $waiting FST_Waiting_Cost::get() result.
     */
    private function render_waiting_cost( $order, $waiting ) {
        $sources  = FST_Settings::get_label_sources();
        $order_id = (int) $order->get_id();
        $source   = $waiting && null !== $waiting['label_source'] ? $waiting['label_source'] : '';
        ?>
        <div class="fst-waiting-cost" data-order-id="<?php echo esc_attr( $order_id ); ?>" style="margin-bottom: 10px; padding: 8px; background: #f9f9f9; border: 1px solid #e0e0e0; border-radius: 4px;">
            <p style="margin: 0 0 6px; font-weight: 600; font-size: 12px;">Shipping cost known before the tracking number</p>
            <?php if ( $waiting ) : ?>
                <p class="fst-waiting-cost-now" style="margin: 0 0 6px; font-size: 12px;">
                    Waiting for a tracking number: <?php echo wp_kses_post( wc_price( $waiting['label_cost'] ) ); ?>
                    <?php echo '' !== $source ? ' &middot; ' . esc_html( $source ) : ''; ?>
                    <?php echo $waiting['date'] ? ' &middot; saved ' . esc_html( FST_Waiting_Cost::show_date( $waiting['date'] ) ) : ''; ?>
                </p>
            <?php endif; ?>
            <p style="margin: 0 0 6px;">
                <label for="fst-waiting-cost-amount-<?php echo esc_attr( $order_id ); ?>" style="display: block; font-size: 12px;">Shipping cost ($)</label>
                <input type="text" id="fst-waiting-cost-amount-<?php echo esc_attr( $order_id ); ?>" class="fst-waiting-cost-amount widefat" inputmode="decimal"
                       placeholder="e.g. 12.50" value="<?php echo esc_attr( $waiting ? $waiting['label_cost'] : '' ); ?>">
            </p>
            <p style="margin: 0 0 6px;">
                <label for="fst-waiting-cost-source-<?php echo esc_attr( $order_id ); ?>" style="display: block; font-size: 12px;">Bought through</label>
                <?php if ( ! empty( $sources ) ) : ?>
                    <select id="fst-waiting-cost-source-<?php echo esc_attr( $order_id ); ?>" class="fst-waiting-cost-source widefat">
                        <option value="">&mdash;</option>
                        <?php foreach ( $sources as $saved_source ) : ?>
                            <option value="<?php echo esc_attr( $saved_source ); ?>" <?php selected( $saved_source, $source ); ?>><?php echo esc_html( $saved_source ); ?></option>
                        <?php endforeach; ?>
                        <?php if ( '' !== $source && ! in_array( $source, $sources, true ) ) : ?>
                            <option value="<?php echo esc_attr( $source ); ?>" selected><?php echo esc_html( $source ); ?></option>
                        <?php endif; ?>
                    </select>
                <?php else : ?>
                    <input type="text" id="fst-waiting-cost-source-<?php echo esc_attr( $order_id ); ?>" class="fst-waiting-cost-source widefat" maxlength="40" value="<?php echo esc_attr( $source ); ?>">
                <?php endif; ?>
            </p>
            <button type="button" class="button button-small fst-waiting-cost-save">Save</button>
            <?php if ( $waiting ) : ?>
                <button type="button" class="button button-small fst-waiting-cost-remove">Remove</button>
            <?php endif; ?>
            <span class="fst-waiting-cost-message" style="margin-left: 6px; font-size: 12px;" aria-live="polite"></span>
            <p style="margin: 6px 0 0; font-size: 11px; color: #666;">The cost waits here until you add the tracking number.</p>
        </div>
        <?php
    }

    /**
     * Render the four optional cost inputs: label cost, box (a dropdown of
     * the standard boxes plus Custom when any are saved), weight and label
     * source (a dropdown when sources are saved, free text otherwise).
     *
     * admin.js reads them by class from the enclosing element, so the same
     * markup serves the add form and each existing shipment's edit form.
     *
     * @param array $values Current label_cost / box_weight / box_dims / label_source.
     * @param bool  $named  Give the inputs form names, for the non-AJAX
     *                      fallback save of the add form (save_tracking_data()).
     */
    private function render_cost_inputs( array $values, $named = false ) {
        $boxes   = FST_Settings::get_standard_boxes();
        $sources = FST_Settings::get_label_sources();

        $cost   = isset( $values['label_cost'] ) ? (string) $values['label_cost'] : '';
        $weight = isset( $values['box_weight'] ) ? FST_Label_Cost::trim_decimal( $values['box_weight'] ) : '';
        $dims   = isset( $values['box_dims'] ) ? (string) $values['box_dims'] : '';
        $source = isset( $values['label_source'] ) ? (string) $values['label_source'] : '';

        $is_standard = false;
        foreach ( $boxes as $standard_box ) {
            if ( $standard_box['dims'] === $dims ) {
                $is_standard = true;
                break;
            }
        }
        $is_custom = '' !== $dims && ! $is_standard;

        ?>
        <div class="fst-cost-fields">
            <p style="margin: 0 0 6px;">
                <input type="text" class="fst-cost-amount widefat" inputmode="decimal"
                       <?php echo $named ? 'name="fst_label_cost"' : ''; ?>
                       placeholder="Label cost, e.g. 18.40" value="<?php echo esc_attr( $cost ); ?>">
            </p>
            <?php if ( ! empty( $boxes ) ) : ?>
                <p style="margin: 0 0 6px;">
                    <select class="fst-cost-box widefat" <?php echo $named ? 'name="fst_box_size"' : ''; ?>>
                        <option value="">&mdash; Box size &mdash;</option>
                        <?php
                        // Two saved boxes of the same size: only the first is preselected.
                        $preselected = false;
                        foreach ( $boxes as $standard_box ) :
                            $is_current  = ! $preselected && $standard_box['dims'] === $dims;
                            $preselected = $preselected || $is_current;
                            ?>
                            <option value="<?php echo esc_attr( $standard_box['dims'] ); ?>" <?php selected( $is_current ); ?>>
                                <?php echo esc_html( $standard_box['name'] . ' (' . $standard_box['dims'] . ')' ); ?>
                            </option>
                        <?php endforeach; ?>
                        <option value="custom" <?php selected( $is_custom ); ?>>Custom size&hellip;</option>
                    </select>
                </p>
            <?php endif; ?>
            <p class="fst-cost-dims-row" style="margin: 0 0 6px;<?php echo ( ! empty( $boxes ) && ! $is_custom ) ? ' display: none;' : ''; ?>">
                <input type="text" class="fst-cost-dims widefat"
                       <?php echo $named ? 'name="fst_box_dims"' : ''; ?>
                       placeholder="Box size in inches, e.g. 10x10x10" value="<?php echo esc_attr( $is_custom || empty( $boxes ) ? $dims : '' ); ?>">
            </p>
            <p style="margin: 0 0 6px;">
                <input type="text" class="fst-cost-weight widefat" inputmode="decimal"
                       <?php echo $named ? 'name="fst_box_weight"' : ''; ?>
                       placeholder="Weight in lb" value="<?php echo esc_attr( $weight ); ?>">
            </p>
            <p style="margin: 0 0 6px;">
                <?php if ( ! empty( $sources ) ) : ?>
                    <select class="fst-cost-source widefat" <?php echo $named ? 'name="fst_label_source"' : ''; ?>>
                        <option value="">&mdash; Label bought through &mdash;</option>
                        <?php foreach ( $sources as $saved_source ) : ?>
                            <option value="<?php echo esc_attr( $saved_source ); ?>" <?php selected( $saved_source, $source ); ?>>
                                <?php echo esc_html( $saved_source ); ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ( '' !== $source && ! in_array( $source, $sources, true ) ) : ?>
                            <?php // Free text recorded earlier that is not on the list — keep it selectable. ?>
                            <option value="<?php echo esc_attr( $source ); ?>" selected><?php echo esc_html( $source ); ?></option>
                        <?php endif; ?>
                    </select>
                <?php else : ?>
                    <input type="text" class="fst-cost-source widefat" maxlength="40"
                           <?php echo $named ? 'name="fst_label_source"' : ''; ?>
                           placeholder="Label bought through" value="<?php echo esc_attr( $source ); ?>">
                <?php endif; ?>
            </p>
        </div>
        <?php
    }

    /**
     * Get the carrier tracking URL for a shipment.
     */
    private function get_carrier_url( $shipment ) {
        $carrier = $this->get_carrier_instance( $shipment->carrier );
        return $carrier ? $carrier->get_tracking_url( $shipment->tracking_number ) : '#';
    }

    /**
     * Get a carrier instance.
     *
     * @param string $slug
     * @return FST_Carrier|null
     */
    private function get_carrier_instance( $slug ) {
        switch ( $slug ) {
            case 'ups':
                return new FST_Carrier_UPS();
            case 'usps':
                return new FST_Carrier_USPS();
            case 'usps_letter':
                return new FST_Carrier_USPS_Letter();
            default:
                return null;
        }
    }

    /**
     * Whether a shipment for the given carrier should be routed through EasyPost.
     *
     * @param string $carrier Carrier slug.
     * @return bool
     */
    private function should_route_via_easypost( $carrier ) {
        if ( 'usps' !== $carrier ) {
            return false;
        }
        if ( 'never' === get_option( 'fst_easypost_usps_routing', 'auto' ) ) {
            return false;
        }
        return FST_EasyPost::has_credentials();
    }

    /**
     * AJAX: Add tracking to an order.
     *
     * Thin wrapper around add_tracking(). The POST field names (order_id,
     * tracking_number, carrier, line_item_ids[]) and the payload shape
     * (string error message / success data with `message`) are the contract
     * the plugin's own meta box AND the theme's "Shipments" box rely on —
     * keep them stable. Sanitisation happens in normalize_add_tracking_args().
     *
     * Optional since 1.9.17: label_cost, box_weight, box_dims, label_source —
     * what the box cost to ship. Leaving them out (or empty) records nothing.
     *
     * Optional since 1.9.18: materials — an array or a JSON string, see
     * add_tracking(). Left out, a standard box records its usual materials.
     */
    public function ajax_add_tracking() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied.' );
        }

        $args = array();
        foreach ( array( 'order_id', 'tracking_number', 'carrier', 'line_item_ids' ) as $field ) {
            if ( isset( $_POST[ $field ] ) ) {
                $args[ $field ] = $_POST[ $field ]; // phpcs:ignore WordPress.Security -- sanitised by normalize_add_tracking_args().
            }
        }
        foreach ( FST_Label_Cost::FIELDS as $field ) {
            if ( isset( $_POST[ $field ] ) ) {
                $args[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security -- sanitised by normalize_add_tracking_args().
            }
        }
        if ( isset( $_POST['materials'] ) ) {
            $args['materials'] = wp_unslash( $_POST['materials'] ); // phpcs:ignore WordPress.Security -- validated by FST_Supplies::normalize_materials().
        }
        if ( isset( $_POST['use_waiting_cost'] ) && is_scalar( $_POST['use_waiting_cost'] ) ) {
            $args['use_waiting_cost'] = sanitize_text_field( wp_unslash( $_POST['use_waiting_cost'] ) );
        }

        $result = $this->add_tracking( $args );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( $result );
    }

    /**
     * Normalise and validate the arguments for add_tracking().
     *
     * Pure: no database or WooCommerce access, so it is unit-tested without
     * WordPress (tests/add-tracking-args-test.php). Applies exactly the
     * sanitisation the AJAX handler has always applied, plus the optional
     * `ship_date` the REST endpoint accepts.
     *
     * @param array $args {
     *     @type int|string   $order_id        Order ID (the order number shown in admin).
     *     @type string       $tracking_number Carrier tracking number.
     *     @type string       $carrier         'auto' (default / empty), 'ups' or 'usps'.
     *     @type int[]|string $line_item_ids   WC_Order_Item IDs in this box — array, or a
     *                                         comma-separated string for form-encoded callers.
     *     @type string       $ship_date       Optional Y-m-d. Null means "now" at create time.
     *     @type string|float $label_cost      Optional. What the label cost: 0 or more, "$" and
     *                                         thousands separators tolerated, rounded to cents.
     *     @type string|float $box_weight      Optional. Pounds, above 0.
     *     @type string       $box_dims        Optional. "10x10x10" in inches (also "10 x 10 x 10",
     *                                         "10*10*10", "10X10X10 in") or a standard box name.
     *     @type string       $label_source    Optional. Where the label was bought (40 characters).
     * }
     * @return array|WP_Error Normalised args — the four cost keys are always
     *                        present, null when absent or empty — or WP_Error
     *                        with code `fst_missing_args`, `fst_invalid_carrier`
     *                        (carrier usps_letter), `fst_invalid_ship_date`,
     *                        `fst_invalid_label_cost`, `fst_invalid_box_weight`
     *                        or `fst_invalid_box_dims`.
     */
    public static function normalize_add_tracking_args( array $args ) {
        $order_id        = isset( $args['order_id'] ) && is_scalar( $args['order_id'] ) ? absint( $args['order_id'] ) : 0;
        $tracking_number = isset( $args['tracking_number'] ) && is_scalar( $args['tracking_number'] )
            ? sanitize_text_field( (string) $args['tracking_number'] )
            : '';
        $carrier         = isset( $args['carrier'] ) && is_scalar( $args['carrier'] )
            ? sanitize_text_field( (string) $args['carrier'] )
            : 'auto';

        $raw_items = isset( $args['line_item_ids'] ) ? $args['line_item_ids'] : array();
        if ( is_string( $raw_items ) ) {
            // "12,15" convenience for form-encoded / CLI callers. The admin
            // meta boxes always send a real line_item_ids[] array.
            $raw_items = '' === trim( $raw_items ) ? array() : explode( ',', $raw_items );
        }
        $line_item_ids = array();
        foreach ( (array) $raw_items as $raw_id ) {
            $line_item_ids[] = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;
        }
        $line_item_ids = array_values( array_unique( array_filter( $line_item_ids ) ) );

        // empty() on purpose (not '' ===): the pre-1.9.16 AJAX guard used it,
        // so a literal "0" has always been rejected here. Keep it that way.
        if ( ! $order_id || empty( $tracking_number ) ) {
            return new WP_Error( 'fst_missing_args', 'Order ID and tracking number are required.' );
        }

        // A USPS letter is made in the "USPS Letter Tracking" box (it needs a
        // serial, a barcode and a letter record), never by adding tracking.
        if ( 'usps_letter' === strtolower( trim( $carrier ) ) ) { // FST_Shipment::LETTER_CARRIER; literal keeps this function free of the database class.
            return new WP_Error( 'fst_invalid_carrier', 'A USPS letter cannot be added as tracking. Use "Print letter label" in the USPS Letter Tracking box on the order.' );
        }

        // Auto-detect carrier if needed (an empty carrier counts as auto).
        if ( 'auto' === $carrier || '' === $carrier ) {
            $carrier = FST_Carrier::detect_carrier( $tracking_number );
        }

        $ship_date = null;
        if ( isset( $args['ship_date'] ) && is_scalar( $args['ship_date'] ) && '' !== trim( (string) $args['ship_date'] ) ) {
            $raw_date = trim( (string) $args['ship_date'] );
            if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw_date, $m )
                 || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
                return new WP_Error( 'fst_invalid_ship_date', 'ship_date must be a valid date in Y-m-d format.' );
            }
            $ship_date = $raw_date . ' 00:00:00';
        }

        // What the box cost to ship — all optional (see FST_Label_Cost).
        $cost_fields = FST_Label_Cost::normalize_fields( $args );
        if ( is_wp_error( $cost_fields ) ) {
            return $cost_fields;
        }

        return array(
            'order_id'        => $order_id,
            'tracking_number' => $tracking_number,
            'carrier'         => $carrier,
            'line_item_ids'   => $line_item_ids,
            'ship_date'       => $ship_date,
            'label_cost'      => $cost_fields['label_cost'],
            'box_weight'      => $cost_fields['box_weight'],
            'box_dims'        => $cost_fields['box_dims'],
            'label_source'    => $cost_fields['label_source'],
        );
    }

    /**
     * Add a tracking number to an order — the service behind the admin meta
     * box (ajax_add_tracking) and POST /fst/v1/shipment.
     *
     * Does everything the admin path does: fulfillment fan-out to source
     * orders, per-source line_item_ids coverage, same-order duplicate check,
     * carrier auto-detect, EasyPost routing / first carrier poll, order notes
     * and the Processing → Shipped transition.
     *
     * The optional cost fields (label_cost, box_weight, box_dims,
     * label_source) describe the BOX. However many rows the fan-out writes
     * for the tracking number, they are stored once — see
     * FST_Shipment::set_box_cost() — so no report can count a box twice.
     *
     * The optional `materials` — { lines: [ { supply_id | supply, qty } ],
     * foam_cost, paper_cost }, as an array or a JSON string — are what went
     * into the box besides the label (FST_Supplies::normalize_materials()),
     * stored once per tracking number too. When the key is ABSENT and
     * `box_dims` is a standard box, that box's usual materials are recorded:
     * one of its own supply, its foam and paper cost, a fish bag per fish,
     * a heat pack or its ice packs when the order's weather action asks for
     * them. When it is present it is taken as sent (null = record nothing).
     *
     * Since 1.10.2 the optional `use_waiting_cost` (true / "1"): take the
     * shipping cost waiting on the order the call names (FST_Waiting_Cost)
     * for this box — its amount, and its source unless the call sends one —
     * and remove it from the order, with a note. Sent together with a
     * label_cost of its own: refused (fst_two_costs) before anything is
     * written. Nothing waiting, or the tracking number's box already has a
     * label cost: the tracking is added and nothing moves. Without the
     * argument a waiting cost is never touched.
     *
     * After a successful add the action `fst_tracking_added` runs once with
     * ( $rows, $result, $args ): $rows = [ { order_id, shipment_id,
     * tracking_number, line_item_ids (int[], or null = every line of its
     * order) } ] for every row this call made.
     *
     * @param array $args See normalize_add_tracking_args(); plus `materials`, `use_waiting_cost`.
     * @return array|WP_Error {
     *     @type string $message           Human-readable summary (what the meta box shows).
     *     @type int    $shipment_id       First created shipment id.
     *     @type int[]  $shipment_ids      Every created shipment id (one per target order).
     *     @type int[]  $skipped_order_ids Source orders skipped because none of the selected items belong to them.
     *     @type int[]  $failed_order_ids  Target orders whose row insert failed.
     *     @type string $carrier           Resolved carrier slug.
     *     @type array  $shipments         Per-shipment summary after the first poll / EasyPost registration.
     *     @type array  $order_statuses    order_id => WooCommerce status after the transition.
     *     @type bool   $waiting_cost_used Whether the waiting cost went on this box.
     *     @type array|null $waiting_cost  What waits on the named order now (FST_Waiting_Cost::describe()).
     * }
     * Error codes: fst_two_costs, fst_missing_args, fst_invalid_ship_date, fst_invalid_label_cost,
     * fst_invalid_box_weight, fst_invalid_box_dims, fst_invalid_materials,
     * fst_unknown_supply, fst_no_items, fst_nothing_added (bad input),
     * fst_order_not_found, fst_duplicate_tracking, fst_create_failed,
     * fst_order_busy (use_waiting_cost while another request held the
     * order's lock: nothing written).
     * Messages are the ones the admin meta box shows.
     */
    public function add_tracking( array $args ) {
        $normalized = self::normalize_add_tracking_args( $args );
        if ( is_wp_error( $normalized ) ) {
            return $normalized;
        }

        $letter_barcode = self::refuse_letter_barcode( $normalized['tracking_number'] );
        if ( is_wp_error( $letter_barcode ) ) {
            return $letter_barcode;
        }

        // A cost typed for this box and the waiting one: which is meant is
        // not clear, so nothing is written.
        $use_waiting = isset( $args['use_waiting_cost'] ) && FST_Waiting_Cost::is_truthy( $args['use_waiting_cost'] );
        if ( $use_waiting && null !== $normalized['label_cost'] ) {
            return new WP_Error( 'fst_two_costs', 'Type a cost or use the waiting one, not both.' );
        }

        $order_id        = $normalized['order_id'];
        $tracking_number = $normalized['tracking_number'];
        $carrier         = $normalized['carrier'];
        $line_item_ids   = $normalized['line_item_ids'];
        $ship_date       = $normalized['ship_date'] ? $normalized['ship_date'] : current_time( 'mysql' );

        // Materials sent with the tracking number are checked before anything
        // is saved, like the cost fields. false = the key was not sent.
        $materials = false;
        if ( array_key_exists( 'materials', $args ) ) {
            $materials = FST_Supplies::normalize_materials(
                $args['materials'],
                FST_Supplies::get_supplies_raw(),
                FST_Supplies::get_prices(),
                FST_Supplies::get_box_materials( $tracking_number )
            );
            if ( is_wp_error( $materials ) ) {
                return $materials;
            }
        }

        // Regular (non-fulfillment) orders must POST an explicit line_item_ids[]
        // subset from the meta-box checkboxes. Without that guard, mixed orders
        // (e.g. fish + EA pellets) would silently auto-flip to Shipped when
        // tracking is added for one box, and the customer would get a
        // "your order has shipped" email while the other items are still here.
        // Fulfillment orders still fall through to the per-source default
        // below (their items don't 1:1 with source items, so the meta-box
        // doesn't render the picker).
        $submitting_order = wc_get_order( $order_id );
        // Detect fulfillment via meta, not status — the order may have been
        // flipped past Fulfillment (Shipped, Processing, Completed) and we
        // still need to fan tracking out to source orders.
        $is_fulfillment   = $submitting_order && '1' === (string) $submitting_order->get_meta( '_fishotel_is_fulfillment' );
        if ( ! $is_fulfillment && empty( $line_item_ids ) ) {
            return new WP_Error( 'fst_no_items', 'Please select at least one item in this shipment.' );
        }

        // Fan out to source orders when this is a fulfillment order.
        // resolve_target_order_ids() is empty only when the order doesn't exist.
        $target_order_ids = $this->resolve_target_order_ids( $order_id );
        if ( empty( $target_order_ids ) ) {
            return new WP_Error( 'fst_order_not_found', 'Could not resolve target order(s).' );
        }

        // Asked for the waiting cost: the order the call names is locked
        // before anything is written (busy = nothing written) and let go once
        // the cost is on the box, before the materials and the carrier poll.
        $lock = $use_waiting ? FST_Waiting_Cost::lock( $order_id ) : false;
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            $shipment_ids = array();
            $created_rows = array();
            $failures     = array();
            $skipped      = array();
            $fish_count   = 0;

            foreach ( $target_order_ids as $target_id ) {
                // Skip if this exact tracking# is already on this order (allows duplicates
                // across DIFFERENT source orders for combined-box shipments).
                if ( FST_Shipment::get_by_order_and_tracking( $target_id, $tracking_number ) ) {
                    continue;
                }

                // Resolve line_item_ids for this source order:
                //   - If the request explicitly POSTed a subset, intersect with this
                //     source's items so each row only stores its own line items.
                //   - Otherwise (only reachable on the fulfillment fan-out path now —
                //     regular orders are rejected up front by the guard above),
                //     default to every item on the source order so the strict
                //     coverage check in is_order_fully_shipped() still passes.
                $items_for_this_order = array();
                $source_order         = wc_get_order( $target_id );
                if ( $source_order ) {
                    $source_item_ids = array_keys( $source_order->get_items() );
                    if ( ! empty( $line_item_ids ) ) {
                        $items_for_this_order = array_values( array_intersect( $line_item_ids, $source_item_ids ) );
                    } else {
                        $items_for_this_order = $source_item_ids;
                    }
                }

                // WHY (shiptracker-1): when an explicit item subset was posted and
                // NONE of it belongs to this source order, nothing of this order is
                // in the box. Creating a row anyway stored line_item_ids = NULL,
                // which every reader (is_order_fully_delivered, the theme meta box
                // and consolidated email) treats as "covers ALL items" — so the
                // untouched sibling was emailed "shipped", auto-completed on
                // delivery and blocked from adding its own tracking later. Skip it.
                // With no subset posted at all (legacy / whole-box fan-out) the
                // covers-all default above still applies.
                //
                // WHY (kill-switch exemption): with FST_FULFILLMENT_FANOUT_OFF /
                // fst_fulfillment_fanout_enabled='0' the only target is the
                // submitting fulfillment order itself, while the theme meta box
                // still posts its SOURCE orders' item ids (order item ids are
                // globally unique, so they never match F's own items). The guard
                // above would then skip F too, leaving no row and an AJAX error.
                // The documented fallback is "tracking lands on the fulfillment
                // order_id directly" — keep that legacy covers-all (NULL) row.
                $is_self_target = $is_fulfillment && (int) $target_id === (int) $order_id;
                if ( ! empty( $line_item_ids ) && empty( $items_for_this_order ) && ! $is_self_target ) {
                    $skipped[] = $target_id;
                    if ( $is_fulfillment && $submitting_order ) {
                        $submitting_order->add_order_note(
                            sprintf(
                                'ShipTracker: tracking %s not added to source order #%d — none of the selected items belong to it.',
                                $tracking_number,
                                $target_id
                            ),
                            false
                        );
                    }
                    continue;
                }

                $shipment_id = FST_Shipment::create( array(
                    'order_id'        => $target_id,
                    'tracking_number' => $tracking_number,
                    'carrier'         => $carrier,
                    'status'          => 'unknown',
                    'ship_date'       => $ship_date,
                    'line_item_ids'   => ! empty( $items_for_this_order ) ? wp_json_encode( $items_for_this_order ) : null,
                ) );

                if ( ! $shipment_id ) {
                    $failures[] = $target_id;
                    continue;
                }

                $shipment_ids[] = $shipment_id;
                $created_rows[] = self::added_row( $target_id, $shipment_id, $tracking_number, $items_for_this_order );

                // The fish in this box: the quantities of the items it holds.
                $fish_count += FST_Supplies::fish_count( $source_order, ! empty( $items_for_this_order ) ? $items_for_this_order : null );

                // A label of its own ends "local pickup" / "went in another order's box".
                $this->end_ship_mode( $source_order );

                // Add order note + transition source order. Only flip to "Shipped" once
                // every line item on that order is covered by a shipment — partial
                // fulfillments stay in Processing and just get a note.
                $source_order = wc_get_order( $target_id );
                if ( $source_order ) {
                    $source_order->add_order_note(
                        sprintf( 'Shipment tracking added: %s via %s', $tracking_number, strtoupper( $carrier ) ),
                        false
                    );

                    if ( 'processing' === $source_order->get_status() ) {
                        if ( $this->is_order_fully_shipped( $source_order ) ) {
                            $source_order->set_status( 'shipped', 'ShipTracker: all items now have tracking.' );
                            $source_order->save();
                        } else {
                            $source_order->add_order_note(
                                sprintf(
                                    'Partial shipment added: %s (%s) — some items still pending',
                                    $tracking_number,
                                    strtoupper( $carrier )
                                ),
                                false
                            );
                        }
                    }
                }
            }

            if ( empty( $shipment_ids ) ) {
                if ( ! empty( $failures ) ) {
                    return new WP_Error( 'fst_create_failed', 'Failed to save tracking data.' );
                }
                if ( ! empty( $skipped ) ) {
                    return new WP_Error( 'fst_nothing_added', 'None of the selected items belong to the target order(s). No tracking was added.' );
                }
                return new WP_Error( 'fst_duplicate_tracking', 'This tracking number is already on this order.' );
            }

            // One box, one cost: whatever was sent about the box is stored once
            // for the tracking number — on the first row this call created,
            // unless a row from an earlier call already holds it. Fields left
            // out change nothing.
            $cost_fields = array();
            foreach ( FST_Label_Cost::FIELDS as $field ) {
                if ( null !== $normalized[ $field ] ) {
                    $cost_fields[ $field ] = $normalized[ $field ];
                }
            }

            // The cost that waited on the named order, when asked for: read
            // fresh under the order's lock, claimed, then written to the box.
            $waiting_holder = $use_waiting ? FST_Waiting_Cost::fresh( $order_id ) : false;
            $box_had_cost   = $use_waiting && self::box_has_label_cost( $tracking_number );
            $waiting        = $waiting_holder && ! $box_had_cost ? FST_Waiting_Cost::claim( $waiting_holder ) : null;
            $waiting        = $this->write_box_cost( $tracking_number, $cost_fields, $shipment_ids[0], $waiting_holder, $waiting );
        } finally {
            if ( true === $lock ) {
                FST_Waiting_Cost::unlock( $order_id );
            }
        }

        // Materials: what was sent, or — nothing sent and a standard box
        // chosen — what that box usually takes. A box that already has
        // materials (an earlier call for the same tracking number) keeps them.
        if ( is_array( $materials ) ) {
            FST_Supplies::set_box_materials( $tracking_number, $materials );
        } elseif ( false === $materials && null !== $normalized['box_dims'] ) {
            $this->record_default_materials(
                $tracking_number,
                isset( $args['box_dims'] ) ? $args['box_dims'] : '',
                $normalized['box_dims'],
                $fish_count,
                $submitting_order
            );
        }

        // Register / poll each newly created shipment.
        foreach ( $shipment_ids as $sid ) {
            $this->poll_or_register_shipment( $sid, $carrier, $tracking_number );
        }

        // Post-poll snapshot so API callers can confirm the save without a
        // second request: each row's status and each target order's status.
        $shipments      = array();
        $order_statuses = array();
        foreach ( $shipment_ids as $sid ) {
            $row = FST_Shipment::get( $sid );
            if ( ! $row ) {
                continue;
            }
            $shipments[] = $this->summarize_shipment( $row );

            $target_order = wc_get_order( $row->order_id );
            if ( $target_order ) {
                $order_statuses[ (int) $row->order_id ] = $target_order->get_status();
            }
        }

        $message = count( $shipment_ids ) > 1
            ? sprintf( 'Tracking added to %d source orders.', count( $shipment_ids ) )
            : 'Tracking added successfully!';
        if ( $use_waiting ) {
            $message .= ' ' . self::waiting_cost_sentence( $waiting, $box_had_cost, FST_Waiting_Cost::get( $order_id ) );
        }

        $result = array(
            'message'           => $message,
            'shipment_id'       => $shipment_ids[0],
            'shipment_ids'      => $shipment_ids,
            'skipped_order_ids' => $skipped,
            'failed_order_ids'  => $failures,
            'carrier'           => $carrier,
            'shipments'         => $shipments,
            'order_statuses'    => $order_statuses,
            'waiting_cost_used' => (bool) $waiting,
            'waiting_cost'      => FST_Waiting_Cost::describe( $order_id ),
        );

        do_action( 'fst_tracking_added', $created_rows, $result, $args );

        return $result;
    }

    /**
     * One entry of the `fst_tracking_added` list.
     *
     * @param int    $order_id
     * @param int    $shipment_id
     * @param string $tracking_number
     * @param array  $line_item_ids The row's lines; empty = every line of its order (stored NULL).
     * @return array order_id, shipment_id, tracking_number, line_item_ids (int[] or null).
     */
    private static function added_row( $order_id, $shipment_id, $tracking_number, array $line_item_ids ) {
        return array(
            'order_id'        => (int) $order_id,
            'shipment_id'     => (int) $shipment_id,
            'tracking_number' => (string) $tracking_number,
            'line_item_ids'   => ! empty( $line_item_ids ) ? array_values( array_map( 'intval', $line_item_ids ) ) : null,
        );
    }

    /**
     * Whether the box of $tracking_number already has a label cost.
     *
     * @param string $tracking_number
     * @return bool
     */
    private static function box_has_label_cost( $tracking_number ) {
        $box = FST_Shipment::get_box_cost( $tracking_number );
        return $box && null !== $box['label_cost'];
    }

    /**
     * Write a box's cost fields, with the claimed waiting cost when there is
     * one. When the box cannot be written, a claimed cost is put back on its
     * order exactly as it was.
     *
     * @param string         $tracking_number
     * @param array          $cost_fields  Field => value sent for the box.
     * @param int            $preferred_id Row to hold the fields.
     * @param WC_Order|false $holder       The order the cost was claimed from.
     * @param array|null     $waiting      FST_Waiting_Cost::claim() result.
     * @return array|null $waiting when it is on the box now, else null.
     */
    private function write_box_cost( $tracking_number, array $cost_fields, $preferred_id, $holder, $waiting ) {
        if ( $waiting ) {
            $cost_fields = self::with_waiting_cost( $cost_fields, $waiting );
        }
        $saved = empty( $cost_fields ) || FST_Shipment::set_box_cost( $tracking_number, $cost_fields, $preferred_id );
        if ( ! $waiting ) {
            return null;
        }
        if ( ! $saved ) {
            FST_Waiting_Cost::put_back( $holder, $waiting );
            return null;
        }
        $this->move_waiting_cost( $holder, $waiting, $tracking_number );
        return $waiting;
    }

    /**
     * The sentence an add that asked for the waiting cost ends with.
     *
     * @param array|null $used         The cost that went on the box, or null.
     * @param bool       $box_had_cost The box already had a label cost.
     * @param array|null $waits_now    What waits on the order now.
     * @return string
     */
    private static function waiting_cost_sentence( $used, $box_had_cost, $waits_now ) {
        if ( $used ) {
            return sprintf( 'The waiting shipping cost $%s is now on this box.', $used['label_cost'] );
        }
        if ( $box_had_cost ) {
            return 'This box already has a cost, so the waiting shipping cost still waits.';
        }
        if ( $waits_now ) {
            return 'The waiting shipping cost could not be put on this box: it still waits.';
        }
        return 'No shipping cost was waiting any more: this box has no cost yet.';
    }

    /**
     * Cost fields for a box with the waiting amount, and its source unless
     * the fields already name one.
     *
     * @param array $cost_fields Field => value.
     * @param array $waiting     FST_Waiting_Cost::get() result.
     * @return array
     */
    private static function with_waiting_cost( array $cost_fields, array $waiting ) {
        $cost_fields['label_cost'] = $waiting['label_cost'];
        if ( ! array_key_exists( 'label_source', $cost_fields ) && null !== $waiting['label_source'] ) {
            $cost_fields['label_source'] = $waiting['label_source'];
        }
        return $cost_fields;
    }

    /**
     * The waiting cost is on a box now (claimed from the order before the
     * box was written): a private note naming the tracking number.
     *
     * @param WC_Order $order   The order it waited on.
     * @param array    $waiting What waited.
     * @param string   $tracking_number
     */
    private function move_waiting_cost( $order, array $waiting, $tracking_number ) {
        FST_Waiting_Cost::remember_box( $order, $tracking_number, $waiting );
        $order->add_order_note(
            sprintf( 'ShipTracker: the waiting shipping cost %s moved to tracking number %s.', FST_Waiting_Cost::note_text( $waiting ), $tracking_number ),
            false
        );
    }

    /**
     * The order whose waiting cost a box of $order may take: $order itself
     * when a cost waits on it, else the combined (fulfillment) order it
     * went out with (`_fishotel_fulfilled_by_order`) when one waits there.
     *
     * @param WC_Order|false $order
     * @return WC_Order|null
     */
    private function waiting_cost_holder( $order ) {
        if ( ! $order ) {
            return null;
        }
        if ( FST_Waiting_Cost::get( $order ) ) {
            return $order;
        }
        $wrapper_id = absint( $order->get_meta( '_fishotel_fulfilled_by_order' ) );
        if ( $wrapper_id && $wrapper_id !== (int) $order->get_id() ) {
            $wrapper = wc_get_order( $wrapper_id );
            if ( $wrapper && FST_Waiting_Cost::get( $wrapper ) ) {
                return $wrapper;
            }
        }
        return null;
    }

    /**
     * A shipment or order id handed to a service: a whole number, or 0 for
     * anything else (an array, an object, true / false, null) — read
     * without a cast that PHP would warn about.
     *
     * @param mixed $value
     * @return int
     */
    private static function id_param( $value ) {
        if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
            return absint( $value );
        }
        if ( is_string( $value ) && ctype_digit( trim( $value ) ) ) {
            return absint( trim( $value ) );
        }
        return 0;
    }

    /**
     * The order named by `waiting_from_order_id`: the shipment's own order
     * or the combined (fulfillment) order it went out with.
     *
     * @param WC_Order|false $order The shipment's order.
     * @param mixed          $from  The id that was sent.
     * @return WC_Order|WP_Error fst_invalid_waiting_order
     */
    private function named_waiting_holder( $order, $from ) {
        $from_id = is_scalar( $from ) && ! is_bool( $from ) && ctype_digit( trim( (string) $from ) ) ? (int) trim( (string) $from ) : 0;
        $allowed = array();
        if ( $order ) {
            $allowed[] = (int) $order->get_id();
            $wrapper   = absint( $order->get_meta( '_fishotel_fulfilled_by_order' ) );
            if ( $wrapper ) {
                $allowed[] = $wrapper;
            }
        }
        $holder = $from_id && in_array( $from_id, $allowed, true ) ? wc_get_order( $from_id ) : false;
        if ( ! $holder ) {
            return new WP_Error( 'fst_invalid_waiting_order', 'That shipping cost does not belong to this box\'s order or its combined order.' );
        }
        return $holder;
    }

    /**
     * Remove one shipment row — the service behind the fst_remove_tracking
     * AJAX action. When it was the LAST row of a box that took a waiting
     * cost (FST_Waiting_Cost::remember_box()), the box's label cost as it
     * is now waits on that order again, with a private note and
     * `fst_waiting_cost_saved` — unless another cost already waits there:
     * then it goes with the box and the note says so. The order that
     * remembers the box is found before the row goes, and the row is
     * removed and the cost brought back under that order's lock.
     *
     * @param int $shipment_id
     * @return array|WP_Error message, shipment_id, tracking_number, waiting_cost_back (bool),
     *                        waiting_cost_order_id (int, 0 = none), waiting_cost (describe() of that
     *                        order, or null); or fst_order_busy (another request held the lock of the
     *                        order the box's cost came from: nothing removed).
     */
    public function remove_tracking( $shipment_id ) {
        $shipment_id = self::id_param( $shipment_id );
        $row         = FST_Shipment::get( $shipment_id );
        $box         = $row && ! FST_Shipment::is_letter( $row ) ? FST_Shipment::get_box_cost( $row->tracking_number ) : null;
        $holder      = $box ? $this->removed_box_holder( $row, $box ) : null;
        if ( ! $holder ) {
            FST_Shipment::delete( $shipment_id );
            return self::removed_result( $shipment_id, $row );
        }

        $holder_id = (int) $holder->get_id();
        return FST_Waiting_Cost::locked( $holder_id, function () use ( $shipment_id, $row, $holder_id ) {
            $box     = FST_Shipment::get_box_cost( $row->tracking_number );
            $deleted = FST_Shipment::delete( $shipment_id );
            $result  = self::removed_result( $shipment_id, $row );
            if ( $deleted && $box && ! FST_Shipment::get_all_by_tracking( $row->tracking_number ) ) {
                $result = $this->waiting_cost_from_removed_box( $row, $box, $result, $holder_id );
            }
            return $result;
        } );
    }

    /**
     * remove_tracking()'s answer when no waiting cost came back.
     *
     * @param int         $shipment_id
     * @param object|null $row The removed row.
     * @return array
     */
    private static function removed_result( $shipment_id, $row ) {
        return array(
            'message'               => 'Tracking removed.',
            'shipment_id'           => $shipment_id,
            'tracking_number'       => $row ? (string) $row->tracking_number : '',
            'waiting_cost_back'     => false,
            'waiting_cost_order_id' => 0,
            'waiting_cost'          => null,
        );
    }

    /**
     * The last row of a box is gone: bring back the waiting cost it took.
     * Runs under the lock of the order it waited on, read fresh.
     *
     * @param object $row       The removed row.
     * @param array  $box       get_box_cost() of the box just before it went.
     * @param array  $result    remove_tracking() result so far.
     * @param int    $holder_id The order that remembers the box.
     * @return array
     */
    private function waiting_cost_from_removed_box( $row, array $box, array $result, $holder_id ) {
        $holder = FST_Waiting_Cost::fresh( $holder_id );
        if ( ! $holder || ! FST_Waiting_Cost::box_took_cost( $holder, $row->tracking_number ) ) {
            return $result;
        }

        FST_Waiting_Cost::forget_box( $holder, $row->tracking_number );
        if ( null === $box['label_cost'] ) {
            return $result; // Cleared by hand since: nothing to bring back.
        }

        $text = FST_Waiting_Cost::note_text( array( 'label_cost' => $box['label_cost'], 'label_source' => $box['label_source'] ) );
        if ( FST_Waiting_Cost::get( $holder ) ) {
            $holder->add_order_note( sprintf( 'ShipTracker: the box %s was removed. Its shipping cost %s went with it: another shipping cost is already waiting on this order.', $row->tracking_number, $text ), false );
            $result['message'] .= sprintf( ' Its shipping cost %s went with it: another shipping cost is already waiting on this order.', $text );
            return $result;
        }

        // Nothing waits (read under the lock), so this is a first save.
        $now = FST_Waiting_Cost::write( $holder, $box['label_cost'], $box['label_source'] );
        $holder->add_order_note( sprintf( 'ShipTracker: the box %s was removed. Its shipping cost %s waits for a tracking number again.', $row->tracking_number, $text ), false );
        do_action( 'fst_waiting_cost_saved', $holder_id, $now, null );

        $result['message']              .= sprintf( ' Its shipping cost %s waits for a tracking number again.', $text );
        $result['waiting_cost_back']     = true;
        $result['waiting_cost_order_id'] = $holder_id;
        $result['waiting_cost']          = $now;
        return $result;
    }

    /**
     * The order that remembers the removed box took its waiting cost. Looked
     * for on the order of the removed row and the orders the box had rows
     * on just before it went, each with its combined order — then, as the
     * order whose row went earlier is in none of those (its row was removed
     * first and the cost moved to another order's row), on every order whose
     * list names the tracking number.
     *
     * @param object $row The removed row.
     * @param array  $box get_box_cost() of the box before it went.
     * @return WC_Order|null
     */
    private function removed_box_holder( $row, array $box ) {
        $ids = array( (int) $row->order_id );
        foreach ( isset( $box['order_ids'] ) ? (array) $box['order_ids'] : array() as $order_id ) {
            $ids[] = (int) $order_id;
        }
        $checked = array();
        foreach ( array( 'near', 'search' ) as $round ) {
            if ( 'search' === $round ) {
                $ids = FST_Waiting_Cost::orders_remembering_box( $row->tracking_number );
            }
            foreach ( $ids as $order_id ) {
                $order = $order_id ? wc_get_order( $order_id ) : false;
                if ( ! $order ) {
                    continue;
                }
                $candidates = array( $order );
                if ( 'near' === $round ) {
                    $wrapper_id = absint( $order->get_meta( '_fishotel_fulfilled_by_order' ) );
                    if ( $wrapper_id && $wrapper_id !== (int) $order->get_id() ) {
                        $candidates[] = wc_get_order( $wrapper_id );
                    }
                }
                foreach ( $candidates as $candidate ) {
                    if ( ! $candidate || isset( $checked[ (int) $candidate->get_id() ] ) ) {
                        continue;
                    }
                    $checked[ (int) $candidate->get_id() ] = true;
                    if ( FST_Waiting_Cost::box_took_cost( $candidate, $row->tracking_number ) ) {
                        return $candidate;
                    }
                }
            }
        }
        return null;
    }

    /**
     * API-friendly view of one wp_fst_shipments row: the row's own columns
     * minus the raw tracking_data blob, with `line_item_ids` decoded to an
     * int array (NULL stays NULL = covers every item of order_id), plus the
     * status label and carrier tracking URL. The DB row shape is untouched.
     *
     * label_cost, box_weight, box_dims and label_source are the BOX's values
     * (looked up by tracking number — the row itself may hold NULL when a
     * sibling row carries them); `shared_box` is true when other orders have
     * a row for the same tracking number. `materials` (FST_Supplies record,
     * null when none are recorded), `materials_total` and `total_cost`
     * (label + materials, null while the label cost is not recorded) are the
     * box's as well.
     *
     * @param object $row Shipment row (stdClass from FST_Shipment).
     * @return array
     */
    public function summarize_shipment( $row ) {
        $line_item_ids = null;
        if ( ! empty( $row->line_item_ids ) ) {
            $decoded = json_decode( $row->line_item_ids, true );
            if ( is_array( $decoded ) ) {
                $line_item_ids = array_values( array_map( 'absint', $decoded ) );
            }
        }

        $box = FST_Shipment::get_box_cost( $row->tracking_number );
        $box = $box ? FST_Shipment::with_materials( $box ) : null;

        return array(
            'id'               => (int) $row->id,
            'order_id'         => (int) $row->order_id,
            'tracking_number'  => $row->tracking_number,
            'carrier'          => $row->carrier,
            'tracking_url'     => $this->get_carrier_url( $row ),
            'status'           => $row->status,
            'status_label'     => FST_Carrier::get_status_label( $row->status, $row->carrier ),
            'status_detail'    => isset( $row->status_detail ) ? $row->status_detail : '',
            'tracker_provider' => isset( $row->tracker_provider ) ? $row->tracker_provider : '',
            'line_item_ids'    => $line_item_ids,
            'label_cost'       => $box ? $box['label_cost'] : null,
            'box_weight'       => $box ? $box['box_weight'] : null,
            'box_dims'         => $box ? $box['box_dims'] : null,
            'label_source'     => $box ? $box['label_source'] : null,
            'shared_box'       => $box ? $box['shared_box'] : false,
            'materials'        => $box ? $box['materials'] : null,
            'materials_total'  => $box ? $box['materials_total'] : null,
            'total_cost'       => $box ? $box['total_cost'] : null,
            'ship_date'        => isset( $row->ship_date ) ? $row->ship_date : null,
            'est_delivery'     => isset( $row->est_delivery ) ? $row->est_delivery : null,
            'delivered_date'   => isset( $row->delivered_date ) ? $row->delivered_date : null,
            'last_checked'     => isset( $row->last_checked ) ? $row->last_checked : null,
            'created_at'       => isset( $row->created_at ) ? $row->created_at : null,
            'updated_at'       => isset( $row->updated_at ) ? $row->updated_at : null,
        );
    }

    /**
     * Describe an order's effective shipments and line-item coverage — what
     * GET /fst/v1/order/{id}/shipments returns so a caller (the label skill)
     * can pick the line_item_ids to POST and then confirm the save.
     *
     * Reuses get_effective_shipments(): a fulfillment order with no direct
     * rows fans IN from its source orders, deduped by tracking number.
     *
     * For a fulfillment order the payload also carries `source_orders[]`:
     * each source's own line items and coverage. Order item ids are globally
     * unique, so the fulfillment's own `line_items[]` can never be POSTed
     * (add_tracking() intersects the posted ids with each SOURCE's items and
     * skips sources with no match). Without the source items a REST caller
     * could only omit line_item_ids, which stores a covers-all row on every
     * source and flips a source to Shipped while part of it is still in QT —
     * the theme meta box avoids that by posting the source item ids, and
     * this is what lets an API caller do the same.
     *
     * @param int $order_id
     * @return array|WP_Error {
     *     @type array      $order         id, number, status, is_fulfillment, source_order_ids
     *                                     (where POST /shipment fans out to; empty for regular orders).
     *     @type array      $line_items    [ { id, name, quantity, covered } ] — `covered` = some shipment
     *                                     lists the item explicitly. Fulfillment items never match
     *                                     (coverage lives on the source orders).
     *     @type bool|null  $fully_shipped Every line item covered (regular orders); null for fulfillments.
     *     @type array      $shipments     summarize_shipment() rows — boxes only, never a USPS letter.
     *     @type array      $letters       summarize_letter() rows: this order's own USPS letters
     *                                     (stickers by mail). Not boxes: no cost, no line items.
     *     @type array      $source_orders Fulfillments only, one per source_order_ids entry:
     *                                     { id, number, status, line_items[], fully_shipped, shipments[], letters[] }
     *                                     computed from that source's OWN rows. Empty for regular orders.
     *     @type array      $ship_mode     FST_Ship_Mode::describe(): mode (label | local | with_order),
     *                                     with_order_id, with_order_number, date, materials, materials_total.
     *     @type string     $weather_action The weather action seen for the order (heat_pack, cooling,
     *                                     none, …; '' when there is none) — FST_Supplies::order_pack_action().
     *     @type int|float  $fish_count    Fish the next box is taken to hold: the quantities of the
     *                                     items not in a box yet (all of them when none or all are).
     *     @type array      $default_materials { boxes: [ { name, dims, materials } ], custom: materials } —
     *                                     what each standard box (and a custom one) would start with
     *                                     for this order, so a form can prefill.
     *     @type array|null $waiting_cost  Since 1.10.2: the shipping cost waiting on this order for a
     *                                     tracking number (FST_Waiting_Cost::describe()), or null.
     * }
     */
    public function describe_order_shipments( $order_id ) {
        $order_id = absint( $order_id );
        $order    = $order_id ? wc_get_order( $order_id ) : false;
        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'fst_order_not_found', 'Order not found.' );
        }

        $is_fulfillment = '1' === (string) $order->get_meta( '_fishotel_is_fulfillment' );
        $shipments      = $this->get_effective_shipments( $order_id );

        $source_order_ids = array();
        $source_orders    = array();
        if ( $is_fulfillment ) {
            $source_order_ids = array_values( array_diff( $this->resolve_target_order_ids( $order_id ), array( $order_id ) ) );

            foreach ( $source_order_ids as $source_id ) {
                $source = wc_get_order( $source_id );
                if ( ! $source instanceof WC_Order ) {
                    continue;
                }
                // Direct rows only: the write side (add_tracking,
                // is_order_fully_shipped) looks at rows owned by the source.
                // Letters are listed apart: they are not boxes.
                $source_all      = (array) FST_Shipment::get_by_order( $source_id );
                $source_rows     = FST_Shipment::without_letters( $source_all );
                $source_orders[] = array(
                    'id'            => $source->get_id(),
                    'number'        => (string) $source->get_order_number(),
                    'status'        => $source->get_status(),
                    // Coverage counts letters too (a letter covers its sticker lines).
                    'line_items'    => $this->describe_line_items( $source, $source_all ),
                    'fully_shipped' => $this->is_order_fully_shipped( $source ),
                    'shipments'     => array_map( array( $this, 'summarize_shipment' ), $source_rows ),
                    'letters'       => array_map( array( $this, 'summarize_letter' ), FST_Shipment::only_letters( $source_all ) ),
                );
            }
        }

        // A letter covers its order's sticker lines, so they are not offered for a box.
        $line_items = $this->describe_line_items( $order, array_merge( (array) $shipments, $this->get_order_letters( $order_id ) ) );

        // The next box: for a fulfillment the fish are on the source orders.
        $box_items = $line_items;
        if ( $is_fulfillment && ! empty( $source_orders ) ) {
            $box_items = array();
            foreach ( $source_orders as $source_order ) {
                $box_items = array_merge( $box_items, $source_order['line_items'] );
            }
        }
        $weather_action = FST_Supplies::order_pack_action( $order );
        $fish_count     = $this->open_fish_count( $order, $box_items );

        return array(
            'order'             => array(
                'id'               => $order->get_id(),
                'number'           => (string) $order->get_order_number(),
                'status'           => $order->get_status(),
                'is_fulfillment'   => $is_fulfillment,
                'source_order_ids' => $source_order_ids,
            ),
            'line_items'        => $line_items,
            'fully_shipped'     => $is_fulfillment ? null : $this->is_order_fully_shipped( $order ),
            'shipments'         => array_map( array( $this, 'summarize_shipment' ), (array) $shipments ),
            'letters'           => array_map( array( $this, 'summarize_letter' ), $this->get_order_letters( $order_id ) ),
            'source_orders'     => $source_orders,
            'ship_mode'         => FST_Ship_Mode::describe( $order ),
            'weather_action'    => $weather_action,
            'fish_count'        => $fish_count,
            'default_materials' => FST_Supplies::get_default_materials( $fish_count, $weather_action ),
            'waiting_cost'      => FST_Waiting_Cost::describe( $order ),
        );
    }

    /**
     * How many fish the next box of an order is taken to hold: the
     * quantities of the items that are not in a box yet — all of them when
     * none or every one is. Runs through the same `fst_box_fish_count`
     * filter as FST_Supplies::fish_count().
     *
     * @param WC_Order $order
     * @param array    $line_items describe_line_items() rows.
     * @return int|float
     */
    private function open_fish_count( $order, array $line_items ) {
        $open = 0;
        $all  = 0;
        foreach ( $line_items as $line_item ) {
            $all += $line_item['quantity'];
            if ( ! $line_item['covered'] ) {
                $open += $line_item['quantity'];
            }
        }

        $count = apply_filters( 'fst_box_fish_count', $open > 0 ? $open : $all, $order, null );

        return is_numeric( $count ) ? max( 0, $count + 0 ) : 0;
    }

    /**
     * Record the usual materials of a standard box on a box that has none
     * yet. A custom size records nothing: there is no "usual".
     *
     * @param string   $tracking_number
     * @param mixed    $raw_box    `box_dims` as sent — the name of a standard box picks that box
     *                             even when another saved box has the same size.
     * @param string   $dims       The normalised size.
     * @param int      $fish_count Fish in the box.
     * @param WC_Order $order      The order the tracking was added to (its weather action is used).
     */
    private function record_default_materials( $tracking_number, $raw_box, $dims, $fish_count, $order ) {
        if ( null !== FST_Supplies::get_box_materials( $tracking_number ) ) {
            return;
        }

        $boxes = FST_Settings::get_standard_boxes();
        $box   = is_scalar( $raw_box ) ? FST_Supplies::standard_box_by_name( (string) $raw_box, $boxes ) : null;
        if ( ! $box ) {
            $box = FST_Supplies::standard_box_for_dims( $dims, $boxes );
        }
        if ( ! $box ) {
            return;
        }

        FST_Supplies::set_box_materials( $tracking_number, FST_Supplies::default_materials(
            $box,
            FST_Supplies::get_supplies_raw(),
            FST_Supplies::get_prices(),
            $fish_count,
            FST_Supplies::order_pack_action( $order )
        ) );
    }

    /**
     * An order that gets a label of its own is no longer a local pickup and
     * no longer "in another order's box": the mark is removed, with any
     * materials a local pickup carried, and a private note says so.
     *
     * @param WC_Order|false $order
     */
    private function end_ship_mode( $order ) {
        if ( ! $order ) {
            return;
        }

        $state = FST_Ship_Mode::get( $order );
        if ( 'label' === $state['mode'] ) {
            return;
        }

        FST_Ship_Mode::clear( $order );
        FST_Supplies::clear_order_materials( $order->get_id() );

        $order->add_order_note(
            'local' === $state['mode']
                ? 'ShipTracker: tracking was added, so this order is no longer marked as a local pickup.'
                : sprintf( 'ShipTracker: tracking was added, so this order is no longer marked as gone in the box of order #%d.', $state['with_order_id'] ),
            false
        );
    }

    /**
     * Line items of $order with `covered` = some row in $shipments lists the
     * item explicitly in its line_item_ids (a NULL list never covers here,
     * same rule as is_order_fully_shipped() and the meta-box picker).
     *
     * @param WC_Order   $order
     * @param array|null $shipments Shipment rows (stdClass) to compute coverage from.
     * @return array [ { id, name, quantity, covered } ]
     */
    private function describe_line_items( $order, $shipments ) {
        $covered_item_ids = array();
        foreach ( (array) $shipments as $row ) {
            if ( empty( $row->line_item_ids ) ) {
                continue;
            }
            $ids = json_decode( $row->line_item_ids, true );
            if ( is_array( $ids ) ) {
                $covered_item_ids = array_merge( $covered_item_ids, array_map( 'absint', $ids ) );
            }
        }
        $covered_item_ids = array_unique( $covered_item_ids );

        $line_items = array();
        foreach ( $order->get_items() as $item_id => $item ) {
            $line_items[] = array(
                'id'       => (int) $item_id,
                'name'     => $item->get_name(),
                'quantity' => (int) $item->get_quantity(),
                'covered'  => in_array( (int) $item_id, $covered_item_ids, true ),
            );
        }

        return $line_items;
    }

    /**
     * Resolve the target order IDs that should receive shipment rows when
     * tracking is added against $order_id.
     *
     * For a fulfillment order (a combined-box meta order owned by the Phase 2.5
     * fulfillment workflow), fan out to the source order IDs stored in
     * `_fishotel_fulfillment_sources`. For everything else, return the original
     * order id unchanged.
     *
     * @param int $order_id
     * @return int[] Ordered list of target order IDs (deduped, may be 1+ entries).
     */
    private function resolve_target_order_ids( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return array();
        }

        // Kill switches — fall back to legacy single-shipment behavior.
        $kill_constant = defined( 'FST_FULFILLMENT_FANOUT_OFF' ) && FST_FULFILLMENT_FANOUT_OFF;
        $kill_option   = '0' === (string) get_option( 'fst_fulfillment_fanout_enabled', '1' );
        if ( $kill_constant || $kill_option ) {
            return array( (int) $order_id );
        }

        // Meta-based detection: the order may have moved past Fulfillment
        // status (manually reverted, auto-advanced, etc.) but it's still a
        // combined-box meta order and tracking must still fan out.
        if ( '1' === (string) $order->get_meta( '_fishotel_is_fulfillment' ) ) {
            $raw_sources = $order->get_meta( '_fishotel_fulfillment_sources' );

            // The FisHotel theme stores this meta as a comma-separated string
            // (e.g. "34168,34159"), not an array. Normalize string → array
            // first, then handle the array case uniformly. Defensive against
            // a future format change to a real array.
            if ( is_string( $raw_sources ) && '' !== trim( $raw_sources ) ) {
                $raw_sources = array_map( 'trim', explode( ',', $raw_sources ) );
            }

            if ( is_array( $raw_sources ) && ! empty( $raw_sources ) ) {
                return array_values( array_unique( array_filter( array_map( 'absint', $raw_sources ) ) ) );
            }
        }

        return array( (int) $order_id );
    }

    /**
     * Whether every line item on $order is explicitly covered by at least one
     * shipment's `line_item_ids` list.
     *
     * The pre-1.9.6 implementation treated a shipment with empty/NULL
     * line_item_ids as "covers everything", which misfired on partial
     * fulfillments: adding tracking for one box (e.g. EA pellets) would flip
     * the entire mixed order Processing → Shipped and trigger a misleading
     * "your order has shipped" email even though the fish were still in QT.
     * Now: only shipments with an explicit line_item_ids list contribute to
     * coverage, and every order item id must appear in at least one such
     * list. Empty order or no shipments → false.
     *
     * USPS letter rows count like boxes: a letter lists its order's sticker
     * lines (FST_Letters::letter_shipment_fields()). Public so the letter's
     * first print applies this same rule (FST_Letters::apply_print_status()).
     *
     * @param WC_Order $order
     * @return bool
     */
    public function is_order_fully_shipped( $order ) {
        $order_item_ids = array_keys( $order->get_items() );
        if ( empty( $order_item_ids ) ) {
            return false;
        }

        $shipments = FST_Shipment::get_by_order( $order->get_id() );
        if ( empty( $shipments ) ) {
            return false;
        }

        $covered_ids = array();
        foreach ( $shipments as $s ) {
            if ( empty( $s->line_item_ids ) ) {
                continue;
            }
            $ids = json_decode( $s->line_item_ids, true );
            if ( is_array( $ids ) ) {
                $covered_ids = array_merge( $covered_ids, array_map( 'absint', $ids ) );
            }
        }

        $covered_ids = array_unique( $covered_ids );
        $uncovered   = array_diff( $order_item_ids, $covered_ids );

        return empty( $uncovered );
    }

    /**
     * Get the shipments to display for an order.
     *
     * For a fulfillment order with no direct shipments, fans IN from the
     * source orders linked to this fulfillment and dedupes by tracking
     * number — the v1.9 fan-out creates one shipment row per source sharing
     * the same number, but the fulfillment row itself stays empty, so a
     * plain `get_by_order()` returns nothing. This is the inverse view of
     * the write-side fan-out: shipments belong to source orders, but the
     * fulfillment's UI surfaces (orders-list column, meta box) need to see
     * them.
     *
     * Sources are discovered via an inverse `wc_get_orders` query against
     * `_fishotel_fulfilled_by_order` (set on each SOURCE — per the theme,
     * the single source of truth for the link). The `_fishotel_fulfillment_sources`
     * cache on the fulfillment itself can be empty or stale on real data.
     *
     * Intentionally NOT gated on order status: theme v1.18.2 auto-advances
     * fulfillments to wc-shipped / wc-completed once their sources ship, and
     * the column has to keep showing the badges through that whole lifecycle.
     * Non-fulfillment orders pass through harmlessly — nothing points up at
     * them, so the inverse query returns empty.
     *
     * Display-only — write paths still use `FST_Shipment::get_by_order()`
     * directly so they only act on rows actually owned by that order.
     *
     * Kill switch: `define( 'FST_FULFILLMENT_DISPLAY_AGGREGATION_OFF', true )`
     * disables the fan-in and falls back to direct lookup.
     *
     * Public so the REST layer (describe_order_shipments) can reuse it.
     *
     * USPS letters (carrier usps_letter) are never returned: they are not
     * boxes. See get_order_letters().
     *
     * @param int $order_id
     * @return array Shipment rows (stdClass) to display.
     */
    public function get_effective_shipments( $order_id ) {
        // USPS letters are not boxes: a sticker letter on a fulfillment
        // order must not hide the combined box, and no box path should see
        // one. Letters are read with get_order_letters().
        $shipments = FST_Shipment::without_letters( FST_Shipment::get_by_order( $order_id ) );

        // Direct shipments win — short-circuit. Also short-circuits the kill
        // switch case implicitly: with the constant set, this stays at "direct
        // lookup only" since we never reach the fan-in below.
        if ( ! empty( $shipments ) ) {
            return $shipments;
        }

        if ( defined( 'FST_FULFILLMENT_DISPLAY_AGGREGATION_OFF' ) && FST_FULFILLMENT_DISPLAY_AGGREGATION_OFF ) {
            return array();
        }

        if ( ! wc_get_order( $order_id ) ) {
            return array();
        }

        // Find every source order that points back at this fulfillment.
        // _fishotel_fulfilled_by_order lives on the SOURCE — the theme's
        // documented single source of truth for the link. status=any covers
        // the whole fulfillment lifecycle (wc-fulfillment → wc-shipped →
        // wc-completed) as well as anything custom.
        $source_ids = wc_get_orders( array(
            'meta_key'   => '_fishotel_fulfilled_by_order',
            'meta_value' => $order_id,
            'limit'      => -1,
            'return'     => 'ids',
            'status'     => 'any',
        ) );

        if ( empty( $source_ids ) ) {
            return array();
        }

        $seen   = array();
        $unique = array();
        foreach ( $source_ids as $sid ) {
            foreach ( FST_Shipment::without_letters( FST_Shipment::get_by_order( $sid ) ) as $sh ) {
                // Dedupe by tracking number — fan-out creates one row per source
                // sharing the same number; show one badge per physical shipment.
                if ( in_array( $sh->tracking_number, $seen, true ) ) {
                    continue;
                }
                $seen[]   = $sh->tracking_number;
                $unique[] = $sh;
            }
        }

        return $unique;
    }

    /**
     * The USPS letters of one order (its own rows only), newest first.
     *
     * @param int $order_id
     * @return array Shipment rows (stdClass) with carrier usps_letter.
     */
    public function get_order_letters( $order_id ) {
        return FST_Shipment::only_letters( FST_Shipment::get_by_order( $order_id ) );
    }

    /**
     * A letter for the REST answer: no box fields (a letter has no label
     * cost, materials or order lines).
     *
     * @param object $row usps_letter shipment row.
     * @return array {
     *     id, order_id, tracking_number (the barcode digits), carrier, status,
     *     status_label, status_detail, ship_date, last_checked, created_at,
     *     and from the letter record (null when there is none): letter_id,
     *     contents ('sticker', 'letter', …), state (active / resent), mailed_at.
     * }
     */
    public function summarize_letter( $row ) {
        $letter = class_exists( 'FST_Letters' ) ? FST_Letters::get_by_shipment( (int) $row->id ) : null;

        return array(
            'id'              => (int) $row->id,
            'order_id'        => (int) $row->order_id,
            'tracking_number' => $row->tracking_number,
            'carrier'         => $row->carrier,
            'status'          => $row->status,
            'status_label'    => FST_Carrier::get_status_label( $row->status, $row->carrier ),
            'status_detail'   => isset( $row->status_detail ) ? $row->status_detail : '',
            'ship_date'       => isset( $row->ship_date ) ? $row->ship_date : null,
            'last_checked'    => isset( $row->last_checked ) ? $row->last_checked : null,
            'created_at'      => isset( $row->created_at ) ? $row->created_at : null,
            'letter_id'       => $letter ? (int) $letter->id : null,
            'contents'        => $letter ? $letter->contents : null,
            'state'           => $letter ? $letter->state : null,
            'mailed_at'       => $letter ? $letter->mailed_at : null,
        );
    }

    /**
     * Register a freshly created shipment with EasyPost (when applicable),
     * otherwise poll the carrier API directly. Encapsulates the
     * EasyPost-or-direct branch so it can be reused per shipment in the
     * fan-out loop.
     *
     * @param int    $shipment_id
     * @param string $carrier
     * @param string $tracking_number
     */
    private function poll_or_register_shipment( $shipment_id, $carrier, $tracking_number ) {
        $routed_via_easypost = false;

        if ( $this->should_route_via_easypost( $carrier ) ) {
            $ep_tracker = FST_EasyPost::create_tracker( $tracking_number, $carrier );
            if ( ! is_wp_error( $ep_tracker ) ) {
                FST_Shipment::update( $shipment_id, array(
                    'easypost_tracker_id' => isset( $ep_tracker['id'] ) ? $ep_tracker['id'] : '',
                    'tracker_provider'    => 'easypost',
                ) );
                FST_EasyPost::apply_tracker_to_shipment( FST_Shipment::get( $shipment_id ), $ep_tracker );
                $routed_via_easypost = true;
            }
        }

        if ( ! $routed_via_easypost ) {
            $carrier_instance = $this->get_carrier_instance( $carrier );
            if ( $carrier_instance && $carrier_instance->has_credentials() ) {
                $tracker = new FST_Tracker();
                $tracker->poll_shipment( FST_Shipment::get( $shipment_id ) );
            }
        }
    }

    /**
     * Record or change what a box cost to ship — the service behind the
     * fst_set_label_cost AJAX action and POST /fst/v1/shipment/{id}/cost.
     *
     * Acts on the BOX of the shipment (its tracking number), so it does not
     * matter which of a shared box's rows is named.
     *
     * @param int   $shipment_id Any shipment row of the box.
     * @param array $args        Any of label_cost, box_weight, box_dims, label_source.
     *                           A key that is present with an empty value clears that
     *                           field; a key that is absent leaves it as it is.
     *                           Since 1.9.18 also `materials` (see add_tracking()): absent
     *                           leaves the box's materials alone, null / '' removes them,
     *                           and inside it `lines`, `foam_cost` and `paper_cost` are each
     *                           left as recorded when absent. Nothing is defaulted here.
     *                           Since 1.10.2 also `use_waiting_cost` (true / "1"): the box takes
     *                           the shipping cost waiting on the shipment's order — or, when
     *                           none waits there, on the combined order it went out with — and
     *                           the order no longer has it. Not with `label_cost` (fst_two_costs).
     * @return array|WP_Error {
     *     @type string      $message
     *     @type int         $shipment_id
     *     @type string      $tracking_number
     *     @type string|null $label_cost      "18.40"; null = not recorded.
     *     @type string|null $box_weight      Pounds, "11.00".
     *     @type string|null $box_dims        "10x10x10".
     *     @type string|null $label_source
     *     @type bool        $shared_box      Other orders share this box.
     *     @type int[]       $order_ids       Every order with a row for the box.
     *     @type array|null  $materials       FST_Supplies record; null = none recorded.
     *     @type string|null $materials_total "4.21"
     *     @type string|null $total_cost      Label + materials; null while the label cost is not recorded.
     *     @type bool        $waiting_cost_used Whether the waiting cost went on this box.
     *     @type array|null  $waiting_cost    What waits now (FST_Waiting_Cost::describe()) on the order
     *                                        the cost came from, else on the shipment's order (or its
     *                                        combined order); null when nothing waits.
     * }
     * Error codes: fst_shipment_not_found, fst_letter_not_box, fst_two_costs, fst_box_has_cost,
     * fst_no_waiting_cost, fst_no_cost_fields,
     * fst_invalid_label_cost, fst_invalid_box_weight, fst_invalid_box_dims,
     * fst_invalid_materials, fst_unknown_supply, fst_cost_save_failed,
     * fst_order_busy (use_waiting_cost while another request held the lock of
     * the order the cost waits on: nothing written).
     */
    public function set_label_cost( $shipment_id, array $args ) {
        $shipment_id = self::id_param( $shipment_id );
        $shipment    = $shipment_id ? FST_Shipment::get( $shipment_id ) : null;
        if ( ! $shipment ) {
            return new WP_Error( 'fst_shipment_not_found', 'Shipment not found.' );
        }
        if ( FST_Shipment::is_letter( $shipment ) ) {
            return new WP_Error( 'fst_letter_not_box', 'This is a USPS letter, not a box: it has no label cost or packing materials.' );
        }

        $use_waiting = isset( $args['use_waiting_cost'] ) && FST_Waiting_Cost::is_truthy( $args['use_waiting_cost'] );
        if ( $use_waiting && array_key_exists( 'label_cost', $args ) ) {
            return new WP_Error( 'fst_two_costs', 'Type a cost or use the waiting one, not both.' );
        }

        $fields = FST_Label_Cost::normalize_fields( $args, true );
        if ( is_wp_error( $fields ) ) {
            return $fields;
        }

        $shipment_order = wc_get_order( $shipment->order_id );
        $holder         = null;
        $waiting        = null;
        if ( $use_waiting ) {
            if ( self::box_has_label_cost( $shipment->tracking_number ) ) {
                return new WP_Error( 'fst_box_has_cost', 'This box already has a label cost. Change it there, or remove it first.' );
            }
            // The order whose cost the screen showed, when it says (a
            // combined order's card): that one, and no other.
            // Not sent, null or '' = not named; anything but a plain value
            // (an array, an object, true / false) is never an order id.
            $from = array_key_exists( 'waiting_from_order_id', $args ) ? $args['waiting_from_order_id'] : null;
            if ( is_string( $from ) && '' === trim( $from ) ) {
                $from = null;
            }
            if ( null !== $from && ( ! is_scalar( $from ) || is_bool( $from ) ) ) {
                return new WP_Error( 'fst_invalid_waiting_order', 'That shipping cost does not belong to this box\'s order or its combined order.' );
            }
            if ( null !== $from ) {
                $holder = $this->named_waiting_holder( $shipment_order, $from );
                if ( is_wp_error( $holder ) ) {
                    return $holder;
                }
                if ( ! FST_Waiting_Cost::get( $holder ) ) {
                    $holder = null;
                }
            } else {
                $holder = $this->waiting_cost_holder( $shipment_order );
            }
            if ( ! $holder ) {
                return new WP_Error( 'fst_no_waiting_cost', 'No shipping cost is waiting on this order.' );
            }
        }

        $has_materials = array_key_exists( 'materials', $args );
        if ( empty( $fields ) && ! $has_materials && ! $use_waiting ) {
            return new WP_Error( 'fst_no_cost_fields', 'Nothing to save: send label_cost, box_weight, box_dims, label_source or materials.' );
        }

        // Checked before anything is written, so a bad line changes nothing.
        $materials = null;
        if ( $has_materials ) {
            $materials = FST_Supplies::normalize_materials(
                $args['materials'],
                FST_Supplies::get_supplies_raw(),
                FST_Supplies::get_prices(),
                FST_Supplies::get_box_materials( $shipment->tracking_number )
            );
            if ( is_wp_error( $materials ) ) {
                return $materials;
            }
        }

        // The waiting cost: read fresh, claimed and written to the box under
        // the lock of the order it waits on (only that order is locked).
        // A request that comes second (another tab) finds nothing and
        // writes nothing.
        if ( $use_waiting ) {
            $holder_id = (int) $holder->get_id();
            $waiting   = FST_Waiting_Cost::locked( $holder_id, function () use ( $holder_id, $shipment, $fields ) {
                if ( self::box_has_label_cost( $shipment->tracking_number ) ) {
                    return new WP_Error( 'fst_box_has_cost', 'This box already has a label cost. Change it there, or remove it first.' );
                }
                $fresh   = FST_Waiting_Cost::fresh( $holder_id );
                $claimed = $fresh ? FST_Waiting_Cost::claim( $fresh ) : null;
                if ( ! $claimed ) {
                    return new WP_Error( 'fst_no_waiting_cost', 'No shipping cost is waiting on this order.' );
                }
                if ( ! FST_Shipment::set_box_cost( $shipment->tracking_number, self::with_waiting_cost( $fields, $claimed ), (int) $shipment->id ) ) {
                    FST_Waiting_Cost::put_back( $fresh, $claimed );
                    return new WP_Error( 'fst_cost_save_failed', 'Failed to save the label cost.' );
                }
                $this->move_waiting_cost( $fresh, $claimed, $shipment->tracking_number );
                return $claimed;
            } );
            if ( is_wp_error( $waiting ) ) {
                return $waiting;
            }
        } elseif ( ! empty( $fields ) && ! FST_Shipment::set_box_cost( $shipment->tracking_number, $fields, (int) $shipment->id ) ) {
            return new WP_Error( 'fst_cost_save_failed', 'Failed to save the label cost.' );
        }

        if ( $has_materials ) {
            if ( null === $materials ) {
                FST_Supplies::clear_box_materials( $shipment->tracking_number );
            } else {
                FST_Supplies::set_box_materials( $shipment->tracking_number, $materials );
            }
        }

        $waits_on = $holder ? $holder : $this->waiting_cost_holder( $shipment_order );

        $box = FST_Shipment::with_materials( FST_Shipment::get_box_cost( $shipment->tracking_number ) );

        return array(
            'message'         => 'Label cost saved.',
            'shipment_id'     => (int) $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'label_cost'      => $box['label_cost'],
            'box_weight'      => $box['box_weight'],
            'box_dims'        => $box['box_dims'],
            'label_source'    => $box['label_source'],
            'shared_box'      => $box['shared_box'],
            'order_ids'       => $box['order_ids'],
            'materials'         => $box['materials'],
            'materials_total'   => $box['materials_total'],
            'total_cost'        => $box['total_cost'],
            'waiting_cost_used' => (bool) $waiting,
            'waiting_cost'      => $waits_on ? FST_Waiting_Cost::describe( (int) $waits_on->get_id() ) : null,
        );
    }

    /**
     * Record how an order with no label of its own went out — the service
     * behind the fst_set_ship_mode AJAX action and
     * POST /fst/v1/order/{id}/ship-mode.
     *
     * `local`: a local pickup — a real label cost of zero; it may carry
     * materials. `with_order`: the order went in another order's box, whose
     * box or boxes then count this order's shipping paid against their
     * cost. `label`: clear it — back to "no shipment yet".
     *
     * Only order meta changes (and, for a local pickup, its materials): no
     * shipment row, no customer e-mail, no status change, no polling.
     *
     * @param int   $order_id
     * @param array $args {
     *     @type string $mode          label | local | with_order.
     *     @type int    $with_order_id The order whose box it went in (with_order).
     *     @type string $date          Optional Y-m-d — the day it went out. Left out: now for a new
     *                                 mark; a mark that stays what it was keeps its day.
     *     @type mixed  $materials     Optional, local only — see add_tracking(). Absent leaves
     *                                 what is recorded; null / '' removes it.
     * }
     * @return array|WP_Error message, order_id and the FST_Ship_Mode::describe() keys: mode,
     *                        with_order_id, with_order_number, date, materials, materials_total.
     * Error codes: fst_order_not_found, fst_invalid_ship_mode,
     * fst_order_has_shipments, fst_cost_waiting (local / with_order while a
     * shipping cost waits, FST_Waiting_Cost), fst_invalid_materials, fst_unknown_supply.
     */
    public function set_ship_mode( $order_id, array $args ) {
        $order_id = absint( $order_id );
        $order    = $order_id ? wc_get_order( $order_id ) : false;
        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'fst_order_not_found', 'Order not found.' );
        }

        $normalized = FST_Ship_Mode::normalize_args( $args );
        if ( is_wp_error( $normalized ) ) {
            return $normalized;
        }

        if ( 'label' !== $normalized['mode'] ) {
            $host       = 'with_order' === $normalized['mode'] ? wc_get_order( $normalized['with_order_id'] ) : false;
            $host_state = $host instanceof WC_Order ? FST_Ship_Mode::get( $host ) : array( 'mode' => '' );

            $allowed = FST_Ship_Mode::check( $normalized, array(
                'order_id'      => $order_id,
                // A stamped USPS letter (e.g. the sticker) is not "a label of
                // its own": get_effective_shipments() leaves letters out.
                'has_shipments' => ! empty( $this->get_effective_shipments( $order_id ) ),
                'host_exists'   => $host instanceof WC_Order,
                'host_mode'     => $host_state['mode'],
                'has_riders'    => ! empty( FST_Ship_Mode::get_riders_of( $order_id ) ),
            ) );
            if ( is_wp_error( $allowed ) ) {
                return $allowed;
            }

            // A cost waiting for this order's tracking number needs a box.
            if ( FST_Waiting_Cost::get( $order ) ) {
                return new WP_Error( 'fst_cost_waiting', 'A shipping cost is waiting for a tracking number on this order. Remove it first.' );
            }
        }

        // A local pickup's materials, checked before anything is written.
        $has_materials = 'local' === $normalized['mode'] && array_key_exists( 'materials', $args );
        $materials     = null;
        if ( $has_materials ) {
            $materials = FST_Supplies::normalize_materials(
                $args['materials'],
                FST_Supplies::get_supplies_raw(),
                FST_Supplies::get_prices(),
                FST_Supplies::get_order_materials( $order_id )
            );
            if ( is_wp_error( $materials ) ) {
                return $materials;
            }
        }

        $before = FST_Ship_Mode::get( $order );
        FST_Ship_Mode::write( $order, $normalized );

        if ( 'local' !== $normalized['mode'] || ( $has_materials && null === $materials ) ) {
            FST_Supplies::clear_order_materials( $order_id );
        } elseif ( $has_materials ) {
            FST_Supplies::set_order_materials( $order_id, $materials );
        }

        switch ( $normalized['mode'] ) {
            case 'local':
                $message = 'Marked as a local pickup.';
                break;
            case 'with_order':
                $message = sprintf( 'Marked as gone in the box of order #%d.', $normalized['with_order_id'] );
                break;
            default:
                $message = 'Cleared: no shipment yet.';
                break;
        }
        if ( $before['mode'] !== $normalized['mode'] || $before['with_order_id'] !== ( $normalized['with_order_id'] ? $normalized['with_order_id'] : null ) ) {
            $order->add_order_note( 'ShipTracker: ' . $message, false );
        }

        return array_merge(
            array(
                'message'  => $message,
                'order_id' => $order_id,
            ),
            FST_Ship_Mode::describe( $order )
        );
    }

    /**
     * AJAX: record how an order with no label of its own went out.
     *
     * POST: nonce (fst_nonce), order_id, mode (label | local | with_order),
     * with_order_id (for with_order), optional date (Y-m-d) and, for a local
     * pickup, optional materials (array or JSON string). Same payload
     * convention as ajax_add_tracking(): string error message / success data
     * with `message`.
     */
    public function ajax_set_ship_mode() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied.' );
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        if ( ! $order_id ) {
            wp_send_json_error( 'Order ID required.' );
        }

        $args = array();
        foreach ( array( 'mode', 'with_order_id', 'date' ) as $field ) {
            if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
                $args[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
            }
        }
        if ( isset( $_POST['materials'] ) ) {
            $args['materials'] = wp_unslash( $_POST['materials'] ); // phpcs:ignore WordPress.Security -- validated by FST_Supplies::normalize_materials().
        }

        $result = $this->set_ship_mode( $order_id, $args );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( $result );
    }

    /**
     * Save, change or remove the shipping cost that waits on an order for
     * its tracking number (FST_Waiting_Cost) — the service behind the
     * fst_set_waiting_cost AJAX action and POST /fst/v1/order/{id}/waiting-cost.
     *
     * Order meta only, with a private note on a new, changed or removed
     * cost: no shipment row, no carrier, no e-mail, no status change. An
     * order that already has boxes may get one (the rest that follows on
     * backorder). After a successful save or removal the action
     * `fst_waiting_cost_saved` runs with ( $order_id, $now, $before ) —
     * describe() arrays or null. It runs on every successful save (an
     * unchanged one too), never when nothing waited and nothing was set.
     *
     * @param int   $order_id
     * @param array $args label_cost (required: an amount; '' / null removes it), label_source (optional).
     * @return array|WP_Error message, order_id, waiting_cost (describe() or null).
     * Error codes: fst_order_not_found (404), fst_invalid_label_cost (400),
     * fst_order_has_ship_mode (409: a local pickup / went in another order's box),
     * fst_order_busy (409: another request held the order's lock; nothing written).
     */
    public function set_waiting_cost( $order_id, array $args ) {
        $order_id = self::id_param( $order_id );
        $order    = $order_id ? wc_get_order( $order_id ) : false;
        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'fst_order_not_found', 'Order not found.' );
        }

        $normalized = FST_Waiting_Cost::normalize_args( $args );
        if ( is_wp_error( $normalized ) ) {
            return $normalized;
        }

        return FST_Waiting_Cost::locked( $order_id, function () use ( $order_id, $normalized ) {
            return $this->save_waiting_cost( $order_id, $normalized );
        } );
    }

    /**
     * set_waiting_cost() under the order's lock: the order is read fresh,
     * so a cost that waits is changed (never a second row) and the answer,
     * the note and fst_waiting_cost_saved say what was written.
     *
     * @param int   $order_id
     * @param array $normalized FST_Waiting_Cost::normalize_args() result.
     * @return array|WP_Error As set_waiting_cost().
     */
    private function save_waiting_cost( $order_id, array $normalized ) {
        $order = FST_Waiting_Cost::fresh( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'fst_order_not_found', 'Order not found.' );
        }
        $before = FST_Waiting_Cost::get( $order );

        if ( null === $normalized['label_cost'] ) {
            // The claim deletes the cost row by its id, as a box taking it does.
            $removed = $before ? FST_Waiting_Cost::claim( $order ) : null;
            if ( ! $removed ) {
                return array(
                    'message'      => 'No shipping cost was waiting.',
                    'order_id'     => $order_id,
                    'waiting_cost' => null,
                );
            }
            $order->add_order_note( sprintf( 'ShipTracker: the shipping cost %s waiting for a tracking number was removed.', FST_Waiting_Cost::note_text( $removed ) ), false );
            do_action( 'fst_waiting_cost_saved', $order_id, null, $removed );

            return array(
                'message'      => 'Waiting shipping cost removed.',
                'order_id'     => $order_id,
                'waiting_cost' => null,
            );
        }

        $mode = FST_Ship_Mode::get( $order );
        if ( 'local' === $mode['mode'] ) {
            return new WP_Error( 'fst_order_has_ship_mode', 'This order is marked as a local pickup, so it has no box of its own to put a shipping cost on. Change "How it went out" first.' );
        }
        if ( 'with_order' === $mode['mode'] ) {
            return new WP_Error( 'fst_order_has_ship_mode', sprintf( 'This order is marked as gone in the box of order #%d, so it has no box of its own to put a shipping cost on. Change "How it went out" first.', $mode['with_order_id'] ) );
        }

        $now = FST_Waiting_Cost::write( $order, $normalized['label_cost'], $normalized['label_source'] );
        if ( $now ) {
            $order->add_order_note(
                $before
                    ? sprintf( 'ShipTracker: the shipping cost waiting for a tracking number changed from %s to %s.', FST_Waiting_Cost::note_text( $before ), FST_Waiting_Cost::note_text( $now ) )
                    : sprintf( 'ShipTracker: shipping cost %s saved. It waits for a tracking number.', FST_Waiting_Cost::note_text( $now ) ),
                false
            );
        } else {
            $now = $before; // Unchanged: it keeps its day and who.
        }
        do_action( 'fst_waiting_cost_saved', $order_id, $now, $before );

        return array(
            'message'      => 'Shipping cost saved. It waits for a tracking number.',
            'order_id'     => $order_id,
            'waiting_cost' => $now,
        );
    }

    /**
     * AJAX: save, change or remove the shipping cost waiting on an order.
     *
     * POST: nonce (fst_nonce), order_id, label_cost (an amount; empty
     * removes it), optional label_source. Same payload convention as
     * ajax_set_ship_mode(): string error message / success data with
     * `message`, `order_id`, `waiting_cost`.
     */
    public function ajax_set_waiting_cost() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied.' );
        }

        // id_param(), not absint(): absint() reads an array, or "1abc", as 1.
        $order_id = isset( $_POST['order_id'] ) ? self::id_param( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security -- a whole number or 0.
        if ( ! $order_id ) {
            wp_send_json_error( 'Order ID required.' );
        }

        $args = array();
        foreach ( array( 'label_cost', 'label_source' ) as $field ) {
            if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
                $args[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security -- read by FST_Waiting_Cost::normalize_args().
            }
        }

        $result = $this->set_waiting_cost( $order_id, $args );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( $result );
    }

    /**
     * AJAX: record or change what a box cost to ship.
     *
     * POST: nonce (fst_nonce), shipment_id, and any of label_cost,
     * box_weight, box_dims, label_source — an empty value clears that field,
     * a field that is not posted is left alone — and/or materials (array or
     * JSON string; not posted = left alone). Same payload convention as
     * ajax_add_tracking(): string error message / success data with `message`.
     */
    public function ajax_set_label_cost() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied.' );
        }

        // id_param(), not absint(): absint() reads an array, or "1abc", as 1.
        $shipment_id = isset( $_POST['shipment_id'] ) ? self::id_param( wp_unslash( $_POST['shipment_id'] ) ) : 0; // phpcs:ignore WordPress.Security -- a whole number or 0.
        if ( ! $shipment_id ) {
            wp_send_json_error( 'Shipment ID required.' );
        }

        $args = array();
        foreach ( FST_Label_Cost::FIELDS as $field ) {
            if ( isset( $_POST[ $field ] ) ) {
                $args[ $field ] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security -- sanitised by FST_Label_Cost::normalize_fields().
            }
        }
        if ( isset( $_POST['materials'] ) ) {
            $args['materials'] = wp_unslash( $_POST['materials'] ); // phpcs:ignore WordPress.Security -- validated by FST_Supplies::normalize_materials().
        }
        if ( isset( $_POST['use_waiting_cost'] ) && is_scalar( $_POST['use_waiting_cost'] ) ) {
            $args['use_waiting_cost'] = sanitize_text_field( wp_unslash( $_POST['use_waiting_cost'] ) );
        }
        if ( isset( $_POST['waiting_from_order_id'] ) ) {
            // Anything but a plain value is handed on as one (an empty
            // array), so set_label_cost() refuses it as REST does.
            $args['waiting_from_order_id'] = is_scalar( $_POST['waiting_from_order_id'] ) ? sanitize_text_field( wp_unslash( $_POST['waiting_from_order_id'] ) ) : array();
        }

        $result = $this->set_label_cost( $shipment_id, $args );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( $result );
    }

    /**
     * AJAX: Remove tracking from an order. Success data: remove_tracking()'s
     * result (message, waiting_cost_back, ...).
     */
    public function ajax_remove_tracking() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied.' );
        }

        // id_param(), not absint(): absint() reads an array, or "1abc", as 1.
        $shipment_id = isset( $_POST['shipment_id'] ) ? self::id_param( wp_unslash( $_POST['shipment_id'] ) ) : 0; // phpcs:ignore WordPress.Security -- a whole number or 0.
        if ( ! $shipment_id ) {
            wp_send_json_error( 'Shipment ID required.' );
        }

        $result = $this->remove_tracking( $shipment_id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
        wp_send_json_success( $result );
    }

    /**
     * AJAX: Re-check tracking status.
     */
    public function ajax_recheck_tracking() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied.' );
        }

        $shipment_id = isset( $_POST['shipment_id'] ) ? absint( $_POST['shipment_id'] ) : 0;
        $shipment    = FST_Shipment::get( $shipment_id );

        if ( ! $shipment ) {
            wp_send_json_error( 'Shipment not found.' );
        }

        // A letter is checked through IV-MTR, not the package carriers.
        if ( FST_Shipment::is_letter( $shipment ) && ! ( class_exists( 'FST_IVMTR' ) && FST_IVMTR::is_ready() ) ) {
            wp_send_json_error( 'Letter scans are off until IV-MTR passes "Test IV-MTR connection" (ShipTracker > Settings > Letters). Use "Mark mailed" in the USPS Letter Tracking box meanwhile.' );
        }

        $tracker = new FST_Tracker();
        $result  = $tracker->poll_shipment( $shipment );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        // Re-fetch updated shipment.
        $updated = FST_Shipment::get( $shipment_id );

        wp_send_json_success( array(
            'status'        => $updated->status,
            'status_label'  => FST_Carrier::get_status_label( $updated->status ),
            'status_detail' => $updated->status_detail,
            'status_color'  => FST_Carrier::get_status_color( $updated->status ),
        ) );
    }

    /**
     * Refuse a USPS letter's barcode pasted in as tracking. It matches no
     * carrier pattern (the whole barcode would become a UPS row) or looks
     * like a USPS package number (its 20-digit tracking code, which on a
     * site with EasyPost keys would start a paid EasyPost tracker). Spaces
     * and dashes, as printed under the bars, are ignored.
     *
     * @param string $tracking_number
     * @return true|WP_Error fst_letter_barcode
     */
    public static function refuse_letter_barcode( $tracking_number ) {
        global $wpdb;
        $digits = preg_replace( '/\D/', '', (string) $tracking_number );
        if ( ! in_array( strlen( $digits ), array( 20, 25, 29, 31 ), true ) ) {
            return true;
        }
        $is_letter = (bool) FST_Shipment::get_all_by_tracking( $digits, FST_Shipment::LETTER_CARRIER );
        if ( ! $is_letter && 20 === strlen( $digits ) && class_exists( 'FST_Letters' ) ) {
            $is_letter = (bool) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FST_Letters::table() . ' WHERE tracking_code = %s LIMIT 1', $digits ) );
        }
        if ( $is_letter ) {
            return new WP_Error( 'fst_letter_barcode', 'That number is a USPS letter barcode from this shop. Letters are handled in the USPS Letter Tracking box on the order, not added as tracking.' );
        }
        return true;
    }

    /**
     * Save tracking data when order is saved (fallback for non-AJAX).
     */
    public function save_tracking_data( $order_id ) {
        if ( ! isset( $_POST['fst_tracking_nonce_field'] ) || ! wp_verify_nonce( $_POST['fst_tracking_nonce_field'], 'fst_tracking_nonce' ) ) {
            return;
        }

        // This is handled via AJAX primarily. This is a fallback.
        $tracking_number = isset( $_POST['fst_tracking_number'] ) ? sanitize_text_field( $_POST['fst_tracking_number'] ) : '';

        if ( empty( $tracking_number ) ) {
            return;
        }

        if ( is_wp_error( self::refuse_letter_barcode( $tracking_number ) ) ) {
            return;
        }

        $carrier = isset( $_POST['fst_carrier'] ) ? sanitize_text_field( $_POST['fst_carrier'] ) : 'auto';
        if ( 'auto' === $carrier ) {
            $carrier = FST_Carrier::detect_carrier( $tracking_number );
        }

        $target_order_ids = $this->resolve_target_order_ids( $order_id );
        $created_ids      = array();
        $created_rows     = array();

        // The add form's optional cost fields, stored once for the box. This
        // path cannot show an error, so values that do not validate are
        // dropped — the cost can be added on the shipment afterwards.
        $box_size = isset( $_POST['fst_box_size'] ) ? sanitize_text_field( wp_unslash( $_POST['fst_box_size'] ) ) : 'custom';
        $raw_cost = array(
            'label_cost'   => isset( $_POST['fst_label_cost'] ) ? sanitize_text_field( wp_unslash( $_POST['fst_label_cost'] ) ) : '',
            'box_weight'   => isset( $_POST['fst_box_weight'] ) ? sanitize_text_field( wp_unslash( $_POST['fst_box_weight'] ) ) : '',
            'box_dims'     => 'custom' === $box_size
                ? ( isset( $_POST['fst_box_dims'] ) ? sanitize_text_field( wp_unslash( $_POST['fst_box_dims'] ) ) : '' )
                : $box_size,
            'label_source' => isset( $_POST['fst_label_source'] ) ? sanitize_text_field( wp_unslash( $_POST['fst_label_source'] ) ) : '',
        );

        $cost_fields = array();
        foreach ( $raw_cost as $field => $value ) {
            $parsed = FST_Label_Cost::normalize_fields( array( $field => $value ), true );
            if ( ! is_wp_error( $parsed ) && null !== $parsed[ $field ] ) {
                $cost_fields[ $field ] = $parsed[ $field ];
            }
        }

        // The form's "Use the waiting cost" tick box. A cost typed as well
        // wins here (this path cannot ask), and the cost keeps waiting.
        // Asked for, the order is locked before anything is written; when
        // another request holds it nothing is added (this path cannot
        // answer: one line goes to the log).
        $use_waiting  = isset( $_POST['fst_use_waiting_cost'] ) && FST_Waiting_Cost::is_truthy( sanitize_text_field( wp_unslash( $_POST['fst_use_waiting_cost'] ) ) );
        $take_waiting = $use_waiting && ! isset( $cost_fields['label_cost'] );
        $lock         = $take_waiting ? FST_Waiting_Cost::lock( $order_id ) : false;
        if ( is_wp_error( $lock ) ) {
            if ( function_exists( 'wc_get_logger' ) ) {
                wc_get_logger()->warning( sprintf( 'Order %d: tracking number %s was not added from the order form. %s', (int) $order_id, $tracking_number, $lock->get_error_message() ), array( 'source' => 'shiptracker' ) );
            }
            return;
        }
        $waiting = null;
        try {
            foreach ( $target_order_ids as $target_id ) {
                // Avoid duplicates on the same order — duplicates ACROSS source
                // orders are allowed (combined-box scenario).
                if ( FST_Shipment::get_by_order_and_tracking( $target_id, $tracking_number ) ) {
                    continue;
                }

                // Default the shipment to covering every item on the target order
                // (same reasoning as ajax_add_tracking: v1.9.6's strict coverage
                // check would otherwise leave Processing orders stuck forever
                // because the non-AJAX form has no line_item_ids[] field).
                $source_order  = wc_get_order( $target_id );
                $all_item_ids  = $source_order ? array_keys( $source_order->get_items() ) : array();

                $created_id = FST_Shipment::create( array(
                    'order_id'        => $target_id,
                    'tracking_number' => $tracking_number,
                    'carrier'         => $carrier,
                    'line_item_ids'   => ! empty( $all_item_ids ) ? wp_json_encode( $all_item_ids ) : null,
                ) );
                if ( $created_id ) {
                    $created_ids[]  = $created_id;
                    $created_rows[] = self::added_row( $target_id, $created_id, $tracking_number, $all_item_ids );

                    // A label of its own ends "local pickup" / "went in another
                    // order's box" here too, as in add_tracking().
                    $this->end_ship_mode( $source_order );
                }

                if ( $source_order && 'processing' === $source_order->get_status()
                     && $this->is_order_fully_shipped( $source_order ) ) {
                    $source_order->set_status( 'shipped', 'ShipTracker: all items now have tracking.' );
                    $source_order->save();
                }
            }

            if ( ! empty( $created_ids ) ) {
                $waiting_holder = $take_waiting ? FST_Waiting_Cost::fresh( $order_id ) : false;
                $waiting        = $waiting_holder && ! self::box_has_label_cost( $tracking_number ) ? FST_Waiting_Cost::claim( $waiting_holder ) : null;
                $waiting        = $this->write_box_cost( $tracking_number, $cost_fields, $created_ids[0], $waiting_holder, $waiting );
            }
        } finally {
            if ( true === $lock ) {
                FST_Waiting_Cost::unlock( $order_id );
            }
        }

        if ( ! empty( $created_ids ) ) {
            // A standard box records its usual materials, as the AJAX path does.
            if ( isset( $cost_fields['box_dims'] ) ) {
                $fish_count = 0;
                foreach ( $created_ids as $created_id ) {
                    $created = FST_Shipment::get( $created_id );
                    if ( $created ) {
                        $fish_count += FST_Supplies::fish_count( wc_get_order( $created->order_id ) );
                    }
                }
                $this->record_default_materials( $tracking_number, '', $cost_fields['box_dims'], $fish_count, wc_get_order( $order_id ) );
            }

            do_action(
                'fst_tracking_added',
                $created_rows,
                array(
                    'message'           => 'Tracking added with the order form.',
                    'shipment_ids'      => $created_ids,
                    'waiting_cost_used' => (bool) $waiting,
                    'waiting_cost'      => FST_Waiting_Cost::describe( $order_id ),
                ),
                array(
                    'order_id'         => (int) $order_id,
                    'tracking_number'  => $tracking_number,
                    'carrier'          => $carrier,
                    'use_waiting_cost' => $use_waiting,
                    'source'           => 'order_form',
                )
            );
        }
    }

    /**
     * Add tracking column to WooCommerce orders list.
     */
    public function add_orders_column( $columns ) {
        $new_columns = array();
        foreach ( $columns as $key => $label ) {
            $new_columns[ $key ] = $label;
            // Add after order status column.
            if ( 'order_status' === $key ) {
                $new_columns['fst_tracking']  = __( 'Tracking', 'fishotel-shiptracker' );
                $new_columns['fst_ship_date'] = __( 'Delivery Date', 'fishotel-shiptracker' );
            }
        }
        return $new_columns;
    }

    /**
     * Render tracking column for legacy orders (CPT).
     */
    public function render_orders_column( $column, $post_id ) {
        if ( 'fst_tracking' === $column ) {
            $this->output_tracking_column( $post_id );
        } elseif ( 'fst_ship_date' === $column ) {
            $this->output_ship_date_column( $post_id );
        }
    }

    /**
     * Render tracking column for HPOS orders.
     */
    public function render_orders_column_hpos( $column, $order ) {
        $order_id = $order instanceof WC_Order ? $order->get_id() : $order;
        if ( 'fst_tracking' === $column ) {
            $this->output_tracking_column( $order_id );
        } elseif ( 'fst_ship_date' === $column ) {
            $this->output_ship_date_column( $order_id );
        }
    }

    /**
     * Output tracking status for orders list column.
     */
    private function output_tracking_column( $order_id ) {
        // The boxes, then this order's own USPS letters (a badge each).
        $shipments = array_merge( $this->get_effective_shipments( $order_id ), $this->get_order_letters( $order_id ) );

        if ( empty( $shipments ) ) {
            echo '<span class="fst-no-tracking">&mdash;</span>';
            return;
        }

        foreach ( $shipments as $shipment ) {
            $color = FST_Carrier::get_status_color( $shipment->status );
            $label = FST_Carrier::get_status_label( $shipment->status, $shipment->carrier );
            echo '<span class="fst-status-badge-small" style="background-color:' . esc_attr( $color ) . ';color:#fff;padding:2px 8px;border-radius:3px;font-size:11px;display:inline-block;margin:1px 0;">';
            echo esc_html( $label );
            echo '</span> ';
        }
    }

    /**
     * Output the customer-requested delivery date for the orders list column.
     *
     * Always shows the date the customer selected at checkout, regardless of
     * whether tracking has been added — the column's job is forward planning
     * ("what needs to go out tomorrow?"), not a history of when each box left.
     * The actual ship date(s) for an order are visible inside that order's
     * Shipment Tracking meta box on the edit page.
     */
    private function output_ship_date_column( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            echo '<span style="color:#999;">&mdash;</span>';
            return;
        }

        // Don't show a date for refunded orders.
        if ( 'refunded' === $order->get_status() ) {
            echo '<span style="color:#999;">&mdash;</span>';
            return;
        }

        $requested_date = $this->get_requested_ship_date( $order_id );

        if ( $requested_date ) {
            echo '<span style="display:block;font-size:12px;white-space:nowrap;color:#b26b00;">';
            echo esc_html( $requested_date );
            echo '</span>';
        } else {
            echo '<span style="color:#999;">&mdash;</span>';
        }
    }

    /**
     * Get the requested shipping date from order meta (set by checkout plugin).
     *
     * @param int $order_id
     * @return string|false Formatted date string or false.
     */
    private function get_requested_ship_date( $order_id ) {
        /**
         * Filter the meta keys checked for a requested shipping date.
         *
         * @param array $meta_keys Meta keys to check (first match wins).
         */
        $meta_keys = apply_filters( 'fst_requested_ship_date_meta_keys', array(
            '_fishotel_shipping_date',
            'fishotel_shipping_date',
        ) );

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return false;
        }

        foreach ( $meta_keys as $key ) {
            $value = $order->get_meta( $key );
            if ( ! empty( $value ) ) {
                // Try to parse as a date. The value may already be formatted
                // (e.g. "Monday, April 20, 2026") or a raw date string.
                $timestamp = strtotime( $value );
                if ( $timestamp ) {
                    return date_i18n( get_option( 'date_format' ), $timestamp );
                }
                // Return as-is if it can't be parsed.
                return $value;
            }
        }

        return false;
    }
}
