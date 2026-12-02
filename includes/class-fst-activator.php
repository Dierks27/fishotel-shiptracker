<?php
/**
 * Plugin activation and DB migration.
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Activator {

    /**
     * Which shape of wp_fst_letters this code needs (option
     * `fst_letters_schema`). '2' = with mailed_emailed_at and
     * local_emailed_at. Several builds were called "1.10.0 / DB 1.5.0"
     * while letters were being finished, and the first ones made the table
     * without those two columns; a site that ever ran one of them would
     * otherwise never get them (its DB version is 1.5.0 already) and the
     * customer's two letter e-mails would silently never go.
     */
    const LETTERS_SCHEMA = '2';

    /**
     * Run on plugin activation.
     *
     * Activation costs nothing and calls nobody: it makes the tables,
     * the defaults and the schedule. It runs when the owner presses
     * Activate, after Deactivate, after a restore from a backup; an update
     * never runs it (FST_Updater).
     *
     * The one-time EasyPost run (FST_Backfill_Request) is asked for only on
     * a site whose stored database version is from before EasyPost support
     * (below 1.1.0). A first install and a site at 1.1.0 or later never
     * get it. Up to 1.10.0 every activation asked for it, and EasyPost
     * charges for each package it registers.
     */
    public static function activate() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            deactivate_plugins( FST_PLUGIN_BASENAME );
            wp_die( 'FisHotel ShipTracker requires WooCommerce. Please install and activate WooCommerce first.' );
        }

        self::load_backfill_request();

        // false = never installed here (or the options are gone).
        $stored_version = get_option( 'fst_db_version', false );

        self::create_tables();
        self::seed_letter_serial();
        add_option( 'fst_letters_since', time() );
        update_option( 'fst_letters_schema', self::LETTERS_SCHEMA );
        self::set_default_options();
        self::schedule_events();

        // What 1.10.0 and earlier left behind is never acted on.
        FST_Backfill_Request::retire_old_flag( true );

        if ( FST_Backfill_Request::is_pre_easypost_version( $stored_version ) ) {
            FST_Backfill_Request::make( 'old-site-upgrade' );
        }

        update_option( 'fst_db_version', FST_DB_VERSION );
        update_option( 'fst_activated', true );

        // Flush rewrite rules for tracking page.
        flush_rewrite_rules();
    }

    /**
     * Check if DB needs updating (runs on every page load via init).
     */
    public static function maybe_update() {
        $stored_version  = get_option( 'fst_db_version', false );
        $current_version = is_string( $stored_version ) && '' !== $stored_version ? $stored_version : '0';

        if ( version_compare( $current_version, FST_DB_VERSION, '<' ) ) {
            self::load_backfill_request();
            self::create_tables();

            // The flag of 1.10.0 and earlier is never acted on. This is also
            // the first page load after an update from one of them, where the
            // OLD activation code may just have written it (and its own,
            // lower, database version, which is why this branch runs).
            FST_Backfill_Request::retire_old_flag( true );

            // A site from before EasyPost support (a stored version below
            // 1.1.0): ask for the one-time run that registers the USPS
            // packages on their way with EasyPost. No stored version is a
            // first install: nothing to register, nothing asked.
            if ( FST_Backfill_Request::is_pre_easypost_version( $stored_version ) ) {
                FST_Backfill_Request::make( 'old-site-upgrade' );
            }

            // DB 1.5.0 — USPS letters. create_tables() above added
            // wp_fst_letters; seed the IMb serial counter as a non-autoloaded
            // option (FST_Letters::next_serial() increments it atomically and
            // must never read it from the alloptions cache).
            //
            // This is the path a live site takes: an already-active plugin
            // whose files are replaced ("Replace current with uploaded" or
            // an update) never runs activate(), so everything DB 1.5.0 needs
            // is made here, on the first page load of the new code. It only
            // adds (dbDelta, INSERT IGNORE) and is safe to run twice. It
            // calls no carrier and no EasyPost: the one-time EasyPost
            // run above is only for sites coming from before DB 1.1.0.
            if ( version_compare( $current_version, '1.5.0', '<' ) ) {
                self::seed_letter_serial();
            }

            update_option( 'fst_db_version', FST_DB_VERSION );
            update_option( 'fst_letters_schema', self::LETTERS_SCHEMA );
        } elseif ( self::LETTERS_SCHEMA !== (string) get_option( 'fst_letters_schema', '' ) ) {
            // DB 1.5.0 already, from an earlier 1.10.0 build: run the table
            // definitions once more (dbDelta only adds what is missing —
            // here the two e-mail columns of wp_fst_letters). An
            // autoloaded option, so this costs no query on later loads.
            self::create_tables();
            self::seed_letter_serial();
            update_option( 'fst_letters_schema', self::LETTERS_SCHEMA );
        }

        // When letters arrived on this site (kept once, never moved): an
        // order placed before keeps the completion rule it was placed
        // under (FST_Letters::lines_waiting_for_a_letter()).
        if ( false === get_option( 'fst_letters_since', false ) ) {
            add_option( 'fst_letters_since', time() );
        }

        // Fix: if polling_interval was set to a value below the HTML5 min (300),
        // the settings form silently refuses to submit. Auto-fix existing installs.
        $polling = get_option( 'fst_polling_interval', 3600 );
        if ( $polling < 300 ) {
            update_option( 'fst_polling_interval', 3600 );
        }
    }

    /**
     * FST_Backfill_Request, for the two entry points that can run before
     * the plugin has loaded its files (activation) or in a test.
     */
    private static function load_backfill_request() {
        if ( ! class_exists( 'FST_Backfill_Request' ) ) {
            require_once FST_PLUGIN_DIR . 'includes/class-fst-backfill-request.php';
        }
    }

    /**
     * The USPS letter serial counter row, made once with INSERT IGNORE
     * (FST_Letters::seed_serial_counter()). activate() runs before the
     * plugin's other files are loaded, so the class is loaded here.
     */
    private static function seed_letter_serial() {
        if ( ! class_exists( 'FST_Letters' ) ) {
            require_once FST_PLUGIN_DIR . 'includes/letters/class-fst-letters.php';
        }
        FST_Letters::seed_serial_counter();
    }

    /**
     * Create custom database tables.
     *
     * dbDelta only ever adds: upgrading from DB version 1.2.0 (no cost
     * columns) or 1.3.0 (no supplies tables) keeps every existing row.
     *
     * DB version 1.4.0 adds three tables, described in FST_Supplies:
     * wp_fst_supply_purchases (the purchase log), wp_fst_supply_usage (the
     * materials of a box, keyed by tracking number — or by order for a local
     * pickup) and wp_fst_supply_counts (recount corrections).
     *
     * DB version 1.5.0 adds wp_fst_letters (USPS letters: one row per
     * Intelligent Mail barcode issued, described in FST_Letters).
     */
    private static function create_tables() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $shipments_table = $wpdb->prefix . 'fst_shipments';
        $events_table    = $wpdb->prefix . 'fst_tracking_events';
        $purchases_table = $wpdb->prefix . 'fst_supply_purchases';
        $usage_table     = $wpdb->prefix . 'fst_supply_usage';
        $counts_table    = $wpdb->prefix . 'fst_supply_counts';
        $letters_table   = $wpdb->prefix . 'fst_letters';

        $sql = "CREATE TABLE {$shipments_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL,
            tracking_number varchar(100) NOT NULL DEFAULT '',
            carrier varchar(20) NOT NULL DEFAULT 'ups',
            status varchar(30) NOT NULL DEFAULT 'unknown',
            status_detail text,
            ship_date datetime DEFAULT NULL,
            est_delivery datetime DEFAULT NULL,
            delivered_date datetime DEFAULT NULL,
            last_checked datetime DEFAULT NULL,
            last_event_at datetime DEFAULT NULL,
            tracking_data longtext,
            line_item_ids longtext,
            easypost_tracker_id varchar(64) NOT NULL DEFAULT '',
            tracker_provider varchar(20) NOT NULL DEFAULT '',
            check_count int(11) NOT NULL DEFAULT 0,
            label_cost decimal(10,2) DEFAULT NULL,
            box_weight decimal(6,2) DEFAULT NULL,
            box_dims varchar(40) DEFAULT NULL,
            label_source varchar(40) DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY order_id (order_id),
            KEY tracking_number (tracking_number),
            KEY status (status),
            KEY carrier (carrier),
            KEY last_checked (last_checked),
            KEY easypost_tracker_id (easypost_tracker_id),
            KEY tracker_provider (tracker_provider)
        ) {$charset_collate};

        CREATE TABLE {$events_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            shipment_id bigint(20) unsigned NOT NULL,
            status varchar(30) NOT NULL DEFAULT '',
            description text,
            location varchar(255) DEFAULT '',
            event_time datetime DEFAULT NULL,
            raw_data text,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY shipment_id (shipment_id),
            KEY status (status),
            KEY event_time (event_time)
        ) {$charset_collate};

        CREATE TABLE {$purchases_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            supply_id bigint(20) unsigned NOT NULL,
            purchase_date date NOT NULL,
            qty decimal(12,2) NOT NULL DEFAULT 0.00,
            total_paid decimal(10,2) NOT NULL DEFAULT 0.00,
            note varchar(190) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY supply_id (supply_id),
            KEY purchase_date (purchase_date)
        ) {$charset_collate};

        CREATE TABLE {$usage_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            tracking_number varchar(100) NOT NULL DEFAULT '',
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            kind varchar(10) NOT NULL DEFAULT 'supply',
            supply_id bigint(20) unsigned NOT NULL DEFAULT 0,
            supply_name varchar(60) NOT NULL DEFAULT '',
            role varchar(20) NOT NULL DEFAULT '',
            unit varchar(20) NOT NULL DEFAULT '',
            qty decimal(12,2) NOT NULL DEFAULT 0.00,
            unit_cost decimal(12,4) NOT NULL DEFAULT 0.0000,
            line_cost decimal(10,2) NOT NULL DEFAULT 0.00,
            recorded_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY tracking_number (tracking_number),
            KEY order_id (order_id),
            KEY supply_id (supply_id)
        ) {$charset_collate};

        CREATE TABLE {$counts_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            supply_id bigint(20) unsigned NOT NULL,
            counted decimal(12,2) NOT NULL DEFAULT 0.00,
            delta decimal(12,2) NOT NULL DEFAULT 0.00,
            counted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY supply_id (supply_id)
        ) {$charset_collate};

        CREATE TABLE {$letters_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            shipment_id bigint(20) unsigned NOT NULL DEFAULT 0,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            imb varchar(31) NOT NULL DEFAULT '',
            tracking_code varchar(20) NOT NULL DEFAULT '',
            routing_code varchar(11) NOT NULL DEFAULT '',
            serial varchar(9) NOT NULL DEFAULT '',
            contents varchar(50) NOT NULL DEFAULT 'letter',
            recipient longtext,
            address_status varchar(20) NOT NULL DEFAULT '',
            address_message text,
            label_printed_at datetime DEFAULT NULL,
            print_count int(11) NOT NULL DEFAULT 0,
            mailed_at datetime DEFAULT NULL,
            first_scan_at datetime DEFAULT NULL,
            last_scan_at datetime DEFAULT NULL,
            scan_count int(11) NOT NULL DEFAULT 0,
            final_scan_at datetime DEFAULT NULL,
            delivered_counted_at datetime DEFAULT NULL,
            mailed_emailed_at datetime DEFAULT NULL,
            local_emailed_at datetime DEFAULT NULL,
            flag varchar(20) NOT NULL DEFAULT '',
            flagged_at datetime DEFAULT NULL,
            flag_dismissed tinyint(1) NOT NULL DEFAULT 0,
            state varchar(20) NOT NULL DEFAULT 'active',
            replaces bigint(20) unsigned NOT NULL DEFAULT 0,
            replaced_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY shipment_id (shipment_id),
            KEY order_id (order_id),
            KEY imb (imb),
            KEY tracking_code (tracking_code),
            KEY state_flag (state,flag)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Set default plugin options.
     */
    private static function set_default_options() {
        $defaults = array(
            'fst_default_carrier'    => 'ups',
            'fst_auto_detect_carrier' => 1,
            'fst_auto_complete_orders' => 1,
            'fst_data_retention_days' => 1095, // 3 years
            'fst_debug_logging'      => 'no',
            'fst_polling_interval'   => 3600,  // seconds (1 hour) — must be >= 300 to pass HTML5 validation

            // UPS credentials.
            'fst_ups_client_id'      => '',
            'fst_ups_client_secret'  => '',
            'fst_ups_sandbox'        => 'no',

            // USPS credentials.
            'fst_usps_client_id'     => '',
            'fst_usps_client_secret' => '',

            // EasyPost aggregator (USPS routing).
            'fst_easypost_production_key' => '',
            'fst_easypost_test_key'       => '',
            'fst_easypost_webhook_secret' => '',
            'fst_easypost_test_mode'      => 'no',   // 'yes' | 'no'
            'fst_easypost_usps_routing'   => 'auto', // 'auto' | 'always' | 'never'

            // Status actions — what happens on each status change.
            // Format: array of actions per status.
            'fst_status_actions' => array(
                'label_created'        => array( 'email_customer' => false, 'email_admin' => false, 'order_status' => '' ),
                'pre_transit'          => array( 'email_customer' => false, 'email_admin' => false, 'order_status' => '' ),
                'in_transit'           => array( 'email_customer' => true,  'email_admin' => false, 'order_status' => '' ),
                'out_for_delivery'     => array( 'email_customer' => true,  'email_admin' => false, 'order_status' => '' ),
                'delivered'            => array( 'email_customer' => true,  'email_admin' => true,  'order_status' => 'completed' ),
                'exception'            => array( 'email_customer' => true,  'email_admin' => true,  'order_status' => '' ),
                'available_for_pickup' => array( 'email_customer' => true,  'email_admin' => false, 'order_status' => '' ),
                'return_to_sender'     => array( 'email_customer' => true,  'email_admin' => true,  'order_status' => '' ),
                'failure'              => array( 'email_customer' => true,  'email_admin' => true,  'order_status' => '' ),
            ),

            // Email templates — subject and body per status (with shortcode placeholders).
            'fst_email_templates' => array(
                'in_transit' => array(
                    'subject' => 'Your order #{order_number} has shipped!',
                    'body'    => "Hi {customer_name},\n\nGreat news! Your order #{order_number} is on its way via {carrier}.\n\nTracking Number: {tracking_number}\n\n{tracking_timeline}\n\nTrack your package: {tracking_url}\n\nThank you for your order!",
                ),
                'out_for_delivery' => array(
                    'subject' => 'Your order #{order_number} is out for delivery!',
                    'body'    => "Hi {customer_name},\n\nYour order #{order_number} is out for delivery today!\n\nTracking Number: {tracking_number}\n\n{tracking_timeline}\n\nTrack your package: {tracking_url}",
                ),
                'delivered' => array(
                    'subject' => 'Your order #{order_number} has been delivered!',
                    'body'    => "Hi {customer_name},\n\nYour order #{order_number} has been delivered!\n\n{tracking_timeline}\n\nWe hope you enjoy your purchase. Thank you for shopping with FisHotel!",
                ),
                'exception' => array(
                    'subject' => 'Delivery update for order #{order_number}',
                    'body'    => "Hi {customer_name},\n\nThere's an update on your order #{order_number}.\n\nStatus: {status_detail}\n\nTracking Number: {tracking_number}\nTrack your package: {tracking_url}\n\nIf you have questions, please contact us.",
                ),
                'available_for_pickup' => array(
                    'subject' => 'Your order #{order_number} is ready for pickup!',
                    'body'    => "Hi {customer_name},\n\nYour order #{order_number} is available for pickup.\n\n{status_detail}\n\nTracking Number: {tracking_number}",
                ),
                'return_to_sender' => array(
                    'subject' => 'Update on your order #{order_number}',
                    'body'    => "Hi {customer_name},\n\nYour order #{order_number} is being returned to us.\n\nStatus: {status_detail}\n\nWe'll be in touch about next steps.",
                ),
                'failure' => array(
                    'subject' => 'Delivery issue with order #{order_number}',
                    'body'    => "Hi {customer_name},\n\nUnfortunately, delivery of your order #{order_number} could not be completed.\n\nStatus: {status_detail}\n\nPlease contact us so we can resolve this.",
                ),
            ),

            // Tracking page settings.
            'fst_tracking_page_id'   => 0,
            'fst_tracking_bg_color'  => '#ffffff',
            'fst_tracking_accent_color' => '#2e75b6',
            'fst_tracking_text_color'   => '#333333',
            'fst_tracking_custom_css'   => '',
        );

        foreach ( $defaults as $key => $value ) {
            if ( false === get_option( $key ) ) {
                update_option( $key, $value );
            }
        }
    }

    /**
     * Schedule Action Scheduler recurring events.
     */
    private static function schedule_events() {
        if ( function_exists( 'as_has_scheduled_action' ) ) {
            if ( ! as_has_scheduled_action( 'fst_poll_shipments' ) ) {
                as_schedule_recurring_action( time(), 30 * MINUTE_IN_SECONDS, 'fst_poll_shipments', array(), 'fishotel-shiptracker' );
            }
        }
    }
}
