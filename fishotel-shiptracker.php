<?php
/**
 * Plugin Name: FisHotel ShipTracker
 * Plugin URI: https://fishotel.com
 * Description: Self-hosted shipment tracking for WooCommerce. Tracks UPS & USPS packages, sends automated email notifications, and provides a branded tracking page for customers.
 * Version: 1.10.2
 * Author: FisHotel
 * Author URI: https://fishotel.com
 * Text Domain: fishotel-shiptracker
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 9.6
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

// Plugin constants
define( 'FST_VERSION', '1.10.2' );
define( 'FST_DB_VERSION', '1.5.0' );
define( 'FST_PLUGIN_FILE', __FILE__ );
define( 'FST_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FST_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'FST_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Main plugin class — singleton.
 */
final class FisHotel_ShipTracker {

    /** @var FisHotel_ShipTracker|null */
    private static $instance = null;

    /** @var FST_Settings|null */
    public $settings = null;

    /** @var FST_Tracker|null */
    public $tracker = null;

    /** @var FST_Order|null */
    public $order = null;

    /** @var FST_MyAccount|null */
    public $myaccount = null;

    /** @var FST_Checkout|null */
    public $checkout = null;

    /** @var FST_Pickup|null */
    public $pickup = null;

    /** @var FST_Letters|null */
    public $letters = null;

    /** @var FST_Letters_Admin|null */
    public $letters_admin = null;

    /**
     * Get the single instance.
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor — hooks everything up.
     */
    private function __construct() {
        // Check for WooCommerce before doing anything.
        add_action( 'plugins_loaded', array( $this, 'init' ), 20 );

        // Load activator/deactivator EARLY — they must be available before
        // plugins_loaded fires (which has already happened during activation).
        require_once FST_PLUGIN_DIR . 'includes/class-fst-backfill-request.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-activator.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-deactivator.php';

        // Activation / deactivation hooks.
        register_activation_hook( __FILE__, array( 'FST_Activator', 'activate' ) );
        register_deactivation_hook( __FILE__, array( 'FST_Deactivator', 'deactivate' ) );
    }

    /**
     * Initialize the plugin — only if WooCommerce is active.
     */
    public function init() {
        // First thing on every page load, before the tracker and its cron
        // callbacks exist (init_hooks() below): the option with which
        // 1.10.0 and earlier started the paid EasyPost run is removed. The
        // update to this version is run by the old code, whose activation
        // hook may just have written it (see FST_Backfill_Request).
        FST_Backfill_Request::retire_old_flag();

        // The updater, on every page load while the plugin is active, ALSO
        // when WooCommerce is not: it gives GitHub's download the plugin's
        // folder name and keeps the plugin's active state through an update
        // (FST_Updater). Without it WordPress would install
        // "fishotel-shiptracker-main" beside the plugin. It needs nothing
        // from WooCommerce.
        require_once FST_PLUGIN_DIR . 'includes/class-fst-updater.php';
        new FST_Updater( array(
            'slug'        => FST_PLUGIN_BASENAME,
            'repo'        => 'Dierks27/fishotel-shiptracker',
            'version'     => FST_VERSION,
            'plugin_file' => FST_PLUGIN_FILE,
        ) );

        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action( 'admin_notices', array( $this, 'wc_missing_notice' ) );
            return;
        }

        $this->includes();
        $this->init_hooks();

        // Run DB migrations if needed.
        FST_Activator::maybe_update();
    }

    /**
     * Include required files.
     */
    private function includes() {
        // Core.
        require_once FST_PLUGIN_DIR . 'includes/class-fst-backfill-request.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-activator.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-deactivator.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-shipment.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-label-cost.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-supplies.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-ship-mode.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-waiting-cost.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-tracker.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-order.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-settings.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-rest-api.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-migrator.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-email.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-myaccount.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-checkout.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-pickup.php';
        require_once FST_PLUGIN_DIR . 'includes/class-fst-updater.php';

        // Carriers.
        require_once FST_PLUGIN_DIR . 'includes/carriers/class-fst-carrier.php';
        require_once FST_PLUGIN_DIR . 'includes/carriers/class-fst-carrier-ups.php';
        require_once FST_PLUGIN_DIR . 'includes/carriers/class-fst-carrier-usps.php';
        require_once FST_PLUGIN_DIR . 'includes/carriers/class-fst-carrier-usps-letter.php';

        // USPS letters (Intelligent Mail barcode + IV-MTR).
        require_once FST_PLUGIN_DIR . 'includes/letters/class-fst-imb.php';
        require_once FST_PLUGIN_DIR . 'includes/letters/class-fst-letters.php';
        require_once FST_PLUGIN_DIR . 'includes/letters/class-fst-letter-address.php';
        require_once FST_PLUGIN_DIR . 'includes/letters/class-fst-ivmtr.php';
        require_once FST_PLUGIN_DIR . 'includes/letters/class-fst-letters-admin.php';

        // Aggregators.
        require_once FST_PLUGIN_DIR . 'includes/class-fst-easypost.php';
    }

    /**
     * Hook into WordPress / WooCommerce.
     */
    private function init_hooks() {
        // Initialize components.
        $this->settings = new FST_Settings();
        $this->tracker  = new FST_Tracker();
        $this->order     = new FST_Order();
        $this->myaccount = new FST_MyAccount();
        $this->checkout  = new FST_Checkout();
        $this->pickup    = new FST_Pickup();
        $this->letters   = new FST_Letters();
        $this->letters_admin = new FST_Letters_Admin();

        // REST API — FST_REST_API::register_routes() is called directly, no constructor hook.
        $rest_api = new FST_REST_API();
        add_action( 'rest_api_init', array( $rest_api, 'register_routes' ) );

        // Admin menu.
        add_action( 'admin_menu', array( $this, 'admin_menu' ) );

        // Enqueue admin assets.
        add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );

        // Admin dashboard widget.
        add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );

        // Supplies at or under their reorder level, for other plugins:
        // apply_filters( 'fst_low_supplies', array() ).
        add_filter( 'fst_low_supplies', array( 'FST_Supplies', 'filter_low_supplies' ) );

        // Register custom "Shipped" order status.
        add_action( 'init', array( $this, 'register_shipped_order_status' ) );
        add_filter( 'wc_order_statuses', array( $this, 'add_shipped_to_order_statuses' ) );
        add_filter( 'woocommerce_reports_order_statuses', array( $this, 'add_shipped_to_reports' ) );
        // Allow "Shipped" orders to transition like standard paid statuses.
        add_filter( 'woocommerce_order_is_paid_statuses', array( $this, 'add_shipped_to_paid_statuses' ) );

        // Declare HPOS compatibility.
        add_action( 'before_woocommerce_init', function() {
            if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
            }
        });

        // Migration AJAX handlers.
        add_action( 'wp_ajax_fst_migration_scan', array( $this, 'ajax_migration_scan' ) );
        add_action( 'wp_ajax_fst_migration_import', array( $this, 'ajax_migration_import' ) );

        // Test email AJAX handler.
        add_action( 'wp_ajax_fst_send_test_email', array( $this, 'ajax_send_test_email' ) );

        // Test carrier connection AJAX handlers.
        add_action( 'wp_ajax_fst_test_carrier', array( $this, 'ajax_test_carrier' ) );

        // Test EasyPost connection AJAX handler.
        add_action( 'wp_ajax_fst_test_easypost', array( $this, 'ajax_test_easypost' ) );

        // Settings > Carriers: ask for / cancel the one-time EasyPost registration.
        add_action( 'wp_ajax_fst_easypost_backfill', array( $this, 'ajax_easypost_backfill' ) );

        // The GitHub updater is created in init(), before the WooCommerce check.

        // Settings link on plugins page.
        add_filter( 'plugin_action_links_' . FST_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
    }

    /**
     * Register admin menu pages.
     */
    public function admin_menu() {
        // Top-level menu.
        add_menu_page(
            __( 'ShipTracker', 'fishotel-shiptracker' ),
            __( 'ShipTracker', 'fishotel-shiptracker' ),
            'manage_woocommerce',
            'fst-dashboard',
            array( $this, 'render_dashboard_page' ),
            'dashicons-airplane',
            56 // After WooCommerce.
        );

        // Shipments sub-page (default).
        add_submenu_page(
            'fst-dashboard',
            __( 'Shipments', 'fishotel-shiptracker' ),
            __( 'Shipments', 'fishotel-shiptracker' ),
            'manage_woocommerce',
            'fst-dashboard',
            array( $this, 'render_dashboard_page' )
        );

        // Analytics.
        add_submenu_page(
            'fst-dashboard',
            __( 'Analytics', 'fishotel-shiptracker' ),
            __( 'Analytics', 'fishotel-shiptracker' ),
            'manage_woocommerce',
            'fst-analytics',
            array( $this, 'render_analytics_page' )
        );

        // Settings.
        add_submenu_page(
            'fst-dashboard',
            __( 'Settings', 'fishotel-shiptracker' ),
            __( 'Settings', 'fishotel-shiptracker' ),
            'manage_woocommerce',
            'fst-settings',
            array( $this->settings, 'render_page' )
        );
    }

    /**
     * Render the shipments dashboard.
     */
    public function render_dashboard_page() {
        include FST_PLUGIN_DIR . 'admin/views/shipments-list.php';
    }

    /**
     * Render the analytics page.
     */
    public function render_analytics_page() {
        include FST_PLUGIN_DIR . 'admin/views/analytics-dashboard.php';
    }

    /**
     * Enqueue admin CSS and JS.
     */
    public function admin_assets( $hook ) {
        $screen = get_current_screen();

        // Load on our admin pages and WooCommerce order edit screens.
        $our_pages = array( 'toplevel_page_fst-dashboard', 'shiptracker_page_fst-analytics', 'shiptracker_page_fst-settings', 'shiptracker_page_fst-migration' );
        $is_order_screen = $screen && in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true );

        if ( in_array( $hook, $our_pages, true ) || $is_order_screen ) {
            wp_enqueue_style( 'fst-admin', FST_PLUGIN_URL . 'admin/css/admin.css', array(), FST_VERSION );
            wp_enqueue_script( 'fst-admin', FST_PLUGIN_URL . 'admin/js/admin.js', array( 'jquery' ), FST_VERSION, true );
            wp_localize_script( 'fst-admin', 'fst_admin', array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'rest_url' => rest_url( 'fst/v1/' ),
                'nonce'    => wp_create_nonce( 'fst_nonce' ),
                'rest_nonce' => wp_create_nonce( 'wp_rest' ),
            ) );
        }
    }

    /**
     * Add Settings link on plugins page.
     */
    public function plugin_action_links( $links ) {
        $settings_link = '<a href="' . admin_url( 'admin.php?page=fst-settings' ) . '">' . __( 'Settings', 'fishotel-shiptracker' ) . '</a>';
        array_unshift( $links, $settings_link );
        return $links;
    }

    /**
     * Register the custom "Shipped" WooCommerce order status.
     */
    public function register_shipped_order_status() {
        register_post_status( 'wc-shipped', array(
            'label'                     => _x( 'Shipped', 'Order status', 'fishotel-shiptracker' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop( 'Shipped <span class="count">(%s)</span>', 'Shipped <span class="count">(%s)</span>', 'fishotel-shiptracker' ),
        ) );
    }

    /**
     * Add "Shipped" to the WooCommerce order statuses dropdown.
     */
    public function add_shipped_to_order_statuses( $order_statuses ) {
        $new_statuses = array();
        foreach ( $order_statuses as $key => $label ) {
            $new_statuses[ $key ] = $label;
            // Insert "Shipped" right after "Processing".
            if ( 'wc-processing' === $key ) {
                $new_statuses['wc-shipped'] = _x( 'Shipped', 'Order status', 'fishotel-shiptracker' );
            }
        }
        return $new_statuses;
    }

    /**
     * Include "Shipped" in WooCommerce reports as a valid order status.
     */
    public function add_shipped_to_reports( $statuses ) {
        $statuses[] = 'shipped';
        return $statuses;
    }

    /**
     * Treat "Shipped" as a paid status so payment info is retained.
     */
    public function add_shipped_to_paid_statuses( $statuses ) {
        $statuses[] = 'shipped';
        return $statuses;
    }

    /**
     * Admin notice if WooCommerce is not active.
     */
    public function wc_missing_notice() {
        echo '<div class="notice notice-error"><p><strong>FisHotel ShipTracker</strong> requires WooCommerce to be installed and active.</p></div>';
    }

    /**
     * Render the migration page.
     */
    public function render_migration_page() {
        include FST_PLUGIN_DIR . 'admin/views/migration.php';
    }

    /**
     * Register the admin dashboard widget.
     */
    public function add_dashboard_widget() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        wp_add_dashboard_widget(
            'fst_shipment_overview',
            __( 'ShipTracker - Active Shipments', 'fishotel-shiptracker' ),
            array( $this, 'render_dashboard_widget' )
        );
    }

    /**
     * Render the admin dashboard widget content.
     */
    public function render_dashboard_widget() {
        $counts = FST_Shipment::count_by_status();
        $late   = FST_Shipment::get_late_shipments();

        $statuses = array(
            'in_transit'       => array( 'label' => 'In Transit',       'color' => '#0073aa' ),
            'out_for_delivery' => array( 'label' => 'Out for Delivery', 'color' => '#17a2b8' ),
            'exception'        => array( 'label' => 'Exception',        'color' => '#dc3545' ),
            'return_to_sender' => array( 'label' => 'Return to Sender', 'color' => '#dc3545' ),
            'delivered'        => array( 'label' => 'Delivered',         'color' => '#1e7e34' ),
            'pre_transit'      => array( 'label' => 'Pre-Transit',      'color' => '#6c757d' ),
        );

        $active_count = 0;
        foreach ( array( 'in_transit', 'out_for_delivery', 'pre_transit' ) as $s ) {
            $active_count += isset( $counts[ $s ] ) ? $counts[ $s ] : 0;
        }
        $exception_count = isset( $counts['exception'] ) ? $counts['exception'] : 0;
        $late_count      = count( $late );
        $base_url        = admin_url( 'admin.php?page=fst-dashboard' );

        // Supplies to reorder (counted supplies at or under their level).
        $low_supplies = FST_Supplies::get_low_supplies();
        if ( ! empty( $low_supplies ) ) {
            FST_Settings::render_reorder_notice( $low_supplies );
            ?>
            <p style="margin: -6px 0 14px; font-size: 12px;">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=fst-settings&tab=boxes#fst-supplies-log' ) ); ?>"><?php esc_html_e( 'Log a purchase or recount', 'fishotel-shiptracker' ); ?></a>
            </p>
            <?php
        }

        // Needs attention section.
        if ( $exception_count > 0 || $late_count > 0 ) : ?>
            <div style="background: #fff8f8; border: 1px solid #f5c6cb; border-left: 4px solid #dc3545; padding: 10px 14px; margin-bottom: 14px; border-radius: 3px;">
                <strong style="color: #dc3545;"><?php esc_html_e( 'Needs Attention', 'fishotel-shiptracker' ); ?></strong>
                <div style="margin-top: 6px; font-size: 13px;">
                    <?php if ( $exception_count > 0 ) : ?>
                        <div style="margin-bottom: 4px;">
                            <a href="<?php echo esc_url( $base_url . '&status=exception' ); ?>" style="color: #dc3545; font-weight: 600;">
                                <?php printf( esc_html__( '%d shipment exception(s)', 'fishotel-shiptracker' ), $exception_count ); ?>
                            </a>
                        </div>
                    <?php endif; ?>
                    <?php if ( $late_count > 0 ) : ?>
                        <div>
                            <span style="color: #dc3545; font-weight: 600;">
                                <?php printf( esc_html__( '%d late shipment(s)', 'fishotel-shiptracker' ), $late_count ); ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 14px;">
            <?php foreach ( $statuses as $skey => $sinfo ) :
                $scount = isset( $counts[ $skey ] ) ? $counts[ $skey ] : 0;
                if ( 0 === $scount && in_array( $skey, array( 'return_to_sender', 'pre_transit' ), true ) ) continue;
            ?>
                <a href="<?php echo esc_url( $base_url . '&status=' . $skey ); ?>" style="text-decoration: none;">
                    <div style="text-align: center; padding: 10px 6px; background: #f9f9f9; border-radius: 4px; border: 1px solid #eee;">
                        <div style="font-size: 22px; font-weight: 700; color: <?php echo esc_attr( $sinfo['color'] ); ?>; line-height: 1.2;"><?php echo esc_html( $scount ); ?></div>
                        <div style="font-size: 11px; color: #666; margin-top: 2px;"><?php echo esc_html( $sinfo['label'] ); ?></div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>

        <?php
        // Show the last few delivered shipments.
        $recent = FST_Shipment::query( array(
            'status'   => 'delivered',
            'per_page' => 5,
            'page'     => 1,
            'orderby'  => 'updated_at',
            'order'    => 'DESC',
        ) );

        if ( ! empty( $recent['items'] ) ) : ?>
            <h4 style="margin: 14px 0 8px; font-size: 12px; text-transform: uppercase; color: #666; letter-spacing: 0.5px;">
                <?php esc_html_e( 'Recently Delivered', 'fishotel-shiptracker' ); ?>
            </h4>
            <table style="width: 100%; font-size: 12px; border-collapse: collapse;">
                <?php foreach ( $recent['items'] as $ship ) :
                    $order = wc_get_order( $ship->order_id );
                ?>
                <tr style="border-bottom: 1px solid #f0f0f0;">
                    <td style="padding: 6px 4px;">
                        <?php if ( $order ) : ?>
                            <a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a>
                        <?php else : ?>
                            #<?php echo esc_html( $ship->order_id ); ?>
                        <?php endif; ?>
                    </td>
                    <td style="padding: 6px 4px; color: #666;">
                        <?php echo esc_html( FST_Carrier::get_carrier_label( $ship->carrier ) ); ?>
                    </td>
                    <td style="padding: 6px 4px; color: #999; text-align: right;">
                        <?php echo $ship->delivered_date ? esc_html( date_i18n( 'M j', strtotime( $ship->delivered_date ) ) ) : '&mdash;'; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>

        <p style="margin: 14px 0 0; text-align: center;">
            <a href="<?php echo esc_url( $base_url ); ?>" class="button button-small"><?php esc_html_e( 'View All Shipments', 'fishotel-shiptracker' ); ?></a>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=fst-analytics' ) ); ?>" class="button button-small"><?php esc_html_e( 'Analytics', 'fishotel-shiptracker' ); ?></a>
        </p>
        <?php
    }

    /**
     * AJAX: Scan for AST/TrackShip data (dry run).
     */
    public function ajax_migration_scan() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
        }

        $results = FST_Migrator::scan();
        wp_send_json_success( $results );
    }

    /**
     * AJAX: Send a test email to the admin.
     */
    public function ajax_send_test_email() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
        }

        $to     = get_option( 'admin_email' );
        $status = 'in_transit';

        $tracking_number = '1Z999AA10123456784';
        $carrier_url     = 'https://www.ups.com/track?tracknum=' . $tracking_number;
        $accent          = FST_Carrier::get_status_color( $status );

        $sample_events = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;border:1px solid #eee;border-radius:6px;overflow:hidden;">'
            . '<tr><td style="background:#f9f9f9;padding:10px 16px;font-size:13px;font-weight:600;color:#444;border-bottom:1px solid #eee;">Recent Tracking Updates</td></tr>'
            . '<tr><td style="padding:10px 16px;border-bottom:1px solid #f0f0f0;"><div style="font-size:13px;color:#333;font-weight:500;">Departed facility</div><div style="font-size:11px;color:#999;margin-top:2px;">Louisville, KY &middot; ' . date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) . '</div></td></tr>'
            . '<tr><td style="padding:10px 16px;"><div style="font-size:13px;color:#333;font-weight:500;">Arrived at facility</div><div style="font-size:11px;color:#999;margin-top:2px;">Memphis, TN &middot; ' . date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( '-4 hours' ) ) . '</div></td></tr>'
            . '</table>';

        $progress = FST_Email::render_progress_bar( $status );

        $replacements = array(
            '{customer_name}'        => 'John',
            '{order_number}'         => '12345',
            '{tracking_number}'      => $tracking_number,
            '{carrier}'              => 'UPS',
            '{tracking_url}'         => home_url( '/shipment-tracking/?tracking=' . urlencode( $tracking_number ) ),
            '{carrier_tracking_url}' => $carrier_url,
            '{status}'               => FST_Carrier::get_status_label( $status ),
            '{status_detail}'        => 'Package is moving through the UPS network',
            '{est_delivery}'         => date_i18n( get_option( 'date_format' ), strtotime( '+2 days' ) ),
            '{ship_date}'            => date_i18n( get_option( 'date_format' ), strtotime( '-1 day' ) ),
            '{tracking_progress}'    => $progress,
            '{tracking_timeline}'    => $progress,
            '{tracking_events}'      => $sample_events,
            '{order_summary}'        => '',
            '{track_button}'         => FST_Email::render_track_button( $carrier_url, 'Track Your Package', $accent ),
        );

        $rendered = FST_Tracker::render_status_email( $status, $replacements );

        if ( ! $rendered ) {
            wp_send_json_error( array( 'message' => 'No email template configured for status: ' . $status ) );
        }

        $subject = '[TEST] ' . $rendered['subject'];
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        $sent    = wp_mail( $to, $subject, $rendered['html_body'], $headers );

        if ( $sent ) {
            wp_send_json_success( array( 'message' => 'Test email sent to ' . $to ) );
        } else {
            wp_send_json_error( array( 'message' => 'wp_mail() failed. Check your email configuration.' ) );
        }
    }

    /**
     * AJAX: Test a carrier API connection.
     */
    public function ajax_test_carrier() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
        }

        $carrier = sanitize_text_field( $_POST['carrier'] ?? '' );

        if ( 'ups' === $carrier ) {
            delete_transient( 'fst_ups_access_token' );

            $carrier_obj = new FST_Carrier_UPS();
            if ( ! $carrier_obj->has_credentials() ) {
                wp_send_json_error( array( 'message' => 'UPS credentials not configured. Please save settings first.' ) );
            }

            $result = $carrier_obj->get_access_token();
            if ( is_wp_error( $result ) ) {
                wp_send_json_error( array( 'message' => $result->get_error_message() ) );
            }
            wp_send_json_success( array( 'message' => 'UPS connection successful! OAuth token obtained.' ) );

        } elseif ( 'usps' === $carrier ) {
            delete_transient( 'fst_usps_access_token' );

            $carrier_obj = new FST_Carrier_USPS();
            if ( ! $carrier_obj->has_credentials() ) {
                wp_send_json_error( array( 'message' => 'USPS credentials not configured. Please save settings first.' ) );
            }

            $result = $carrier_obj->get_access_token();
            if ( is_wp_error( $result ) ) {
                wp_send_json_error( array( 'message' => $result->get_error_message() ) );
            }
            wp_send_json_success( array( 'message' => 'USPS connection successful! OAuth token obtained.' ) );

        } else {
            wp_send_json_error( array( 'message' => 'Unknown carrier: "' . $carrier . '"' ) );
        }
    }

    /**
     * AJAX: Test the EasyPost API connection.
     */
    public function ajax_test_easypost() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
        }

        if ( ! FST_EasyPost::has_credentials() ) {
            $mode = FST_EasyPost::is_test_mode() ? 'Test' : 'Production';
            wp_send_json_error( array( 'message' => $mode . ' API key not configured. Please save settings first.' ) );
        }

        $result = FST_EasyPost::test_connection();
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        $mode = FST_EasyPost::is_test_mode() ? 'test' : 'production';
        wp_send_json_success( array( 'message' => 'EasyPost connection successful! (' . $mode . ' mode)' ) );
    }

    /**
     * AJAX: the button under Settings > Carriers > EasyPost that asks for
     * (or cancels) the one-time registration of the USPS packages on their
     * way. It only stores or removes the request; the next tracking run
     * does the registering (FST_Tracker::maybe_run_easypost_backfill()).
     */
    public function ajax_easypost_backfill() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
        }

        $do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

        if ( 'cancel' === $do ) {
            FST_Backfill_Request::cancel();
            wp_send_json_success( array(
                'message' => __( 'Cancelled. Nothing will be registered.', 'fishotel-shiptracker' ),
                'html'    => FST_Settings::backfill_box_html(),
            ) );
        }

        if ( 'request' !== $do ) {
            wp_send_json_error( array( 'message' => __( 'Nothing was changed.', 'fishotel-shiptracker' ) ) );
        }

        if ( ! FST_EasyPost::has_credentials() ) {
            wp_send_json_error( array( 'message' => __( 'Save an EasyPost API key first.', 'fishotel-shiptracker' ) ) );
        }

        if ( 0 === FST_Backfill_Request::count_shipments() ) {
            wp_send_json_error( array(
                'message' => __( 'There is no USPS package to register.', 'fishotel-shiptracker' ),
                'html'    => FST_Settings::backfill_box_html(),
            ) );
        }

        FST_Backfill_Request::make( 'settings' );
        wp_send_json_success( array(
            'message' => __( 'Done. ShipTracker registers them at its next tracking check, within about 30 minutes. You can cancel it here until then.', 'fishotel-shiptracker' ),
            'html'    => FST_Settings::backfill_box_html(),
        ) );
    }

    /**
     * AJAX: Run the actual import.
     */
    public function ajax_migration_import() {
        check_ajax_referer( 'fst_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
        }

        $results = FST_Migrator::import( true );
        wp_send_json_success( $results );
    }
}

/**
 * Returns the main plugin instance.
 *
 * @return FisHotel_ShipTracker
 */
function FST() {
    return FisHotel_ShipTracker::instance();
}

// Boot!
FST();
