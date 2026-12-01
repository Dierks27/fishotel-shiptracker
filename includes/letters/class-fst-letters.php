<?php
/**
 * USPS Letter tracking — core model and lifecycle.
 *
 * A "letter" is a plain stamped First-Class letter carrying a uniquely
 * serialized Intelligent Mail barcode (IMb). Postage is a normal stamp; the
 * IMb is only there so USPS sort machines produce IV-MTR scans we can poll.
 *
 * Each letter is a normal row in wp_fst_shipments (carrier = 'usps_letter',
 * tracking_number = the full IMb digit string) plus a row in wp_fst_letters
 * holding the letter-only details: serial, routing code, address-validation
 * result, mailed/scan timestamps, and admin flags.
 *
 * Package tracking never sees these rows: FST_Shipment::get_due_for_poll()
 * and the analytics queries exclude carrier 'usps_letter', and
 * FST_Tracker::process_status_change() hands letter status changes to
 * FST_Letters::handle_status_change() (letter emails).
 *
 * The order status (the owner's rule): a letter row covers its order's
 * sticker lines (line_item_ids), so it counts toward coverage like a box.
 * The FIRST print of its label applies the coverage rule add-tracking uses
 * (every line covered and Processing → Shipped, never Completed; else a
 * note) — record_print() / apply_print_status(). A letter counts as
 * delivered 24 hours after its final local scan (no USPS "delivered" scan
 * exists for a stamped letter), or 10 days after it was mailed when it never
 * gets one, and then the existing Auto-Complete rule runs from cron —
 * count_delivered() / FST_Tracker::maybe_complete_for_letter().
 *
 * The customer hears about a letter twice, no more: "we mailed it" at Mark
 * mailed and "your local post office has it" at the first final local scan
 * (send_mailed_email() / send_local_email()). Both name and show the
 * products in the envelope (letter_items()). While the letter flow itself
 * moves an order whose every shipment is a letter (Shipped at print,
 * Completed when the letter counts as delivered), WooCommerce's "Completed
 * order" e-mail is held back for that change only — quietly().
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Letters {

    /** Carrier slug stored in wp_fst_shipments.carrier. */
    const CARRIER = 'usps_letter';

    /** Order meta set by the theme on EA-only orders whose sticker goes by letter. */
    const STICKER_META = '_fishotel_sticker_mail_letter';

    /** wc_get_logger() source. */
    const LOG_SOURCE = 'shiptracker-letters';

    /** USPS IMb serial uniqueness window, in days. */
    const UNIQUENESS_DAYS = 45;

    /** Letter statuses that are still "in flight" (polled + flag-checked). */
    const ACTIVE_STATUSES = array( 'label_created', 'in_transit', 'out_for_delivery' );

    /** Letter e-mail shortcodes whose values are HTML this plugin builds (not escaped). */
    const HTML_SHORTCODES = array( '{tracking_progress}', '{tracking_timeline}', '{tracking_events}', '{order_summary}', '{track_button}', '{letter_items}' );

    /** Letter statuses that count as "delivery-ish" for the 14-day check. */
    const DELIVERYISH_STATUSES = array( 'out_for_delivery', 'likely_delivered' );

    /**
     * Hours after its final local scan (the sort at the customer's own post
     * office) a letter counts as delivered for Auto-Complete Orders, unless
     * the Letters setting "likely delivered after N hours" says otherwise
     * (complete_after_hours()). The owner: "Mark it complete one day after
     * its final local scan".
     */
    const COMPLETE_AFTER_HOURS = 24;

    /**
     * A mailed letter that never gets a scan at the customer's post office
     * (USPS scans off, or the letter was sorted by hand) counts as
     * delivered this many days after it was mailed, unless the Letters
     * setting says otherwise (no_scan_delivered_days()). The owner, 1 Dec
     * 2026: "let's go like 10 because I have had things go round in
     * circles for a while at USPS".
     */
    const NO_SCAN_DELIVERED_DAYS = 10;

    /** The owner may set the days above between these. */
    const NO_SCAN_DELIVERED_MIN = 3;
    const NO_SCAN_DELIVERED_MAX = 60;

    /**
     * The "your local post office has it" e-mail is only true for a short
     * while: a final local scan first seen this many hours late (scans
     * were off, the login was broken) sends nothing.
     */
    const LOCAL_EMAIL_MAX_AGE_HOURS = 72;

    /**
     * WooCommerce e-mails held back while the letter flow itself changes
     * the status of an order whose every shipment is a letter (filter
     * `fst_letter_quiet_emails`).
     */
    const QUIET_EMAILS = array( 'customer_completed_order' );

    /** What the owner reads when USPS could not check an address (the reason is in the log). */
    const ADDRESS_NOT_CHECKED = 'USPS could not check this address. You can still mail it: just make sure the address on the label looks right.';

    /** Order item meta the Sticker giveaway (FisHotel Misc) puts on its sticker lines: 'free' / 'extra'. */
    const STICKER_ITEM_META = '_fh_sticker';

    /** The Sticker giveaway's settings option (its sticker designs: `sticker_product_ids`). */
    const STICKER_SETTINGS_OPTION = 'fishotel_sticker_giveaway_settings';

    /* ------------------------------------------------------------------
     * Bootstrapping
     * ---------------------------------------------------------------- */

    public function __construct() {
        // Same cron hook as package polling, after packages + EasyPost backfill.
        add_action( 'fst_poll_shipments', array( __CLASS__, 'run_cron' ), 30 );

        // Tools > Erase Personal Data: blank the address kept on each letter.
        add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );

        // The plain-text part of a letter e-mail (set only while one is being sent).
        add_action( 'phpmailer_init', array( __CLASS__, 'set_alt_body' ), 20 );

        // Two e-mails, no more: WooCommerce's "Completed order" e-mail is
        // held back while the letter flow completes a letter-only order.
        add_filter( 'woocommerce_email_enabled_customer_completed_order', array( __CLASS__, 'hold_back_email' ), PHP_INT_MAX, 2 );
    }

    /**
     * Table name for letter details.
     */
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'fst_letters';
    }

    /**
     * Is this shipment row a letter?
     *
     * @param object $shipment
     * @return bool
     */
    public static function is_letter_shipment( $shipment ) {
        return $shipment && isset( $shipment->carrier ) && self::CARRIER === $shipment->carrier;
    }

    /* ------------------------------------------------------------------
     * Settings
     * ---------------------------------------------------------------- */

    /**
     * All letter settings with defaults.
     *
     * @return array
     */
    public static function get_settings() {
        $defaults = array(
            'mid'                    => '',
            'crid'                   => '',
            'stid'                   => '',
            'barcode_id'             => '00',
            'return_address'         => '',
            'label_size'             => '4x6',
            'label_custom_width'     => '6',
            'label_custom_height'    => '4',
            'printer_dpi'            => 203,
            'likely_delivered_hours' => 24,
            'delivered_no_scan_days' => self::NO_SCAN_DELIVERED_DAYS,
            'no_scan_days'           => 5,
            'stale_days'             => 14,
            // The customer's two e-mails: "we mailed it" and "your local
            // post office has it". The third, a day later, is off.
            'email_in_transit'       => 'yes',
            'email_out_for_delivery' => 'yes',
            'email_likely_delivered' => 'no',
            'email_admin_flags'      => 'yes',
            'reply_to'               => '',
            // An order with a package AND a sticker letter: hold back
            // WooCommerce's "Completed order" e-mail when ShipTracker
            // completes it. Off unless the owner ticks it.
            'quiet_completed_with_package' => 'no',
            'opcode_map'             => '',
        );

        $saved = get_option( 'fst_letter_settings', array() );
        if ( ! is_array( $saved ) ) {
            $saved = array();
        }

        return array_merge( $defaults, $saved );
    }

    /**
     * Single setting.
     */
    public static function setting( $key ) {
        $s = self::get_settings();
        return isset( $s[ $key ] ) ? $s[ $key ] : null;
    }

    /**
     * Check the barcode settings are complete enough to build an IMb.
     *
     * @return true|WP_Error
     */
    public static function validate_barcode_settings() {
        $s = self::get_settings();

        // Every missing setting at once, so the owner goes to the settings once.
        $missing = array();
        if ( ! preg_match( '/^\d{3}$/', (string) $s['stid'] ) ) {
            $missing['fst_letter_stid'] = 'Service Type ID (STID): type 310.';
        }
        if ( ! self::mid_length( $s['mid'] ) ) {
            $missing['fst_letter_mid'] = 'Mailer ID: 9 digits starting with 9, or 6 digits (from the Business Customer Gateway).';
        }
        if ( ! preg_match( '/^\d{2}$/', (string) $s['barcode_id'] ) || (int) substr( (string) $s['barcode_id'], 1, 1 ) > 4 ) {
            $missing['fst_letter_barcode_id'] = 'Barcode ID: type 00.';
        }
        if ( $missing ) {
            return new WP_Error(
                (string) key( $missing ),
                'Fill in under ShipTracker > Settings > Letters: ' . implode( ' ', $missing )
            );
        }
        return true;
    }

    /**
     * A letter label is for a US address only: the barcode is a domestic
     * one, the stamp a domestic Forever stamp (pure).
     *
     * @param array $address FST_Letter_Address::from_order() shape.
     * @return true|WP_Error
     */
    public static function check_destination( array $address ) {
        $country = isset( $address['country'] ) ? strtoupper( trim( (string) $address['country'] ) ) : '';
        if ( '' !== $country && 'US' !== $country ) {
            return new WP_Error( 'fst_letter_not_us', 'This order ships outside the US. USPS letter tracking works for US addresses only: mail this one with an international stamp, without a ShipTracker label.' );
        }
        return true;
    }

    /**
     * 6 or 9 for a valid MID, 0 otherwise. 9-digit MIDs start with 9.
     *
     * @param string $mid
     * @return int
     */
    public static function mid_length( $mid ) {
        $mid = (string) $mid;
        if ( preg_match( '/^9\d{8}$/', $mid ) ) {
            return 9;
        }
        if ( preg_match( '/^[0-8]\d{5}$/', $mid ) ) {
            return 6;
        }
        return 0;
    }

    /**
     * Serial-field width for the configured MID (6 for a 9-digit MID, 9 for a 6-digit MID).
     */
    public static function serial_length() {
        return 9 === self::mid_length( self::setting( 'mid' ) ) ? 6 : 9;
    }

    /* ------------------------------------------------------------------
     * Logging
     * ---------------------------------------------------------------- */

    /**
     * Log to WooCommerce > Status > Logs under source "shiptracker-letters".
     *
     * @param string $message
     * @param string $level   debug|info|notice|warning|error
     * @param array  $context
     */
    public static function log( $message, $level = 'info', $context = array() ) {
        if ( function_exists( 'wc_get_logger' ) ) {
            wc_get_logger()->log( $level, $message, array_merge( array( 'source' => self::LOG_SOURCE ), $context ) );
        }
    }

    /* ------------------------------------------------------------------
     * Serial allocation
     * ---------------------------------------------------------------- */

    /**
     * Atomically take the next serial number.
     *
     * Uses MySQL's LAST_INSERT_ID(expr) trick on the option row so two
     * simultaneous "Print label" clicks can never read the same value: the
     * UPDATE is a single atomic statement and LAST_INSERT_ID is
     * per-connection. Range is 1 .. 10^len - 1, wrapping back to 1.
     *
     * After a wrap, a serial could collide with a letter from the last 45
     * days (only if more than ~1M letters went out in 45 days with a 9-digit
     * MID); allocate_unique_serial() skips those.
     *
     * @param int $len Serial width (6 or 9).
     * @return int|WP_Error
     */
    public static function next_serial( $len ) {
        global $wpdb;

        $max = (int) pow( 10, (int) $len ) - 1; // 999999 or 999999999.

        // Make sure the row exists. Normally the DB upgrade made it already.
        self::seed_serial_counter();

        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options}
             SET option_value = LAST_INSERT_ID( ( CAST( option_value AS UNSIGNED ) %% %d ) + 1 )
             WHERE option_name = %s",
            $max,
            'fst_letter_serial'
        ) );

        if ( 1 !== (int) $updated ) {
            return new WP_Error( 'fst_letter_serial', 'Could not increment the letter serial counter.' );
        }

        $serial = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

        wp_cache_delete( 'fst_letter_serial', 'options' );

        if ( $serial < 1 || $serial > $max ) {
            return new WP_Error( 'fst_letter_serial', 'Serial counter returned an out-of-range value.' );
        }

        return $serial;
    }

    /**
     * Create the serial counter row (value 0, never autoloaded) if it is
     * not there yet. Safe to run any number of times, and at the same
     * moment from two requests.
     *
     * INSERT IGNORE on the unique option_name, not add_option(): WordPress's
     * add_option() is an upsert (INSERT … ON DUPLICATE KEY UPDATE) once its
     * cache says the option is missing, so two requests that both see it
     * missing could put the counter back to 0 after the first one used it,
     * and both would get serial 1. Runs from the activator and from the
     * DB 1.4.0 → 1.5.0 upgrade (FST_Activator::maybe_update()).
     */
    public static function seed_serial_counter() {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            'fst_letter_serial',
            '0',
            'no'
        ) );
        wp_cache_delete( 'fst_letter_serial', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }

    /**
     * Allocate a serial whose tracking code hasn't been used in the last 45 days.
     *
     * @param string $prefix Barcode ID + STID + MID.
     * @param int    $len    Serial width.
     * @return array|WP_Error [ serial string, tracking code ]
     */
    public static function allocate_unique_serial( $prefix, $len ) {
        global $wpdb;

        for ( $attempt = 0; $attempt < 10; $attempt++ ) {
            $serial = self::next_serial( $len );
            if ( is_wp_error( $serial ) ) {
                return $serial;
            }

            $serial_str = str_pad( (string) $serial, $len, '0', STR_PAD_LEFT );
            $tracking   = $prefix . $serial_str;

            $recent = (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . self::table() . ' WHERE tracking_code = %s AND created_at > %s',
                $tracking,
                gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - self::UNIQUENESS_DAYS * DAY_IN_SECONDS )
            ) );

            if ( 0 === $recent ) {
                self::log( sprintf( 'Serial assigned: %s (tracking code %s)', $serial_str, $tracking ) );
                return array( $serial_str, $tracking );
            }

            self::log( sprintf( 'Serial %s already used within %d days, skipping', $serial_str, self::UNIQUENESS_DAYS ), 'warning' );
        }

        return new WP_Error( 'fst_letter_serial', 'Could not find an unused serial number after 10 attempts.' );
    }

    /**
     * Current counter value (read-only display).
     *
     * @return int
     */
    public static function current_serial() {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            'fst_letter_serial'
        ) );
    }

    /**
     * Safe reset: set the counter to a new value, refusing any value that
     * would make the next serials repeat one issued in the last 45 days.
     *
     * @param int $value New counter value (the NEXT serial will be value + 1).
     * @return true|WP_Error
     */
    public static function reset_serial( $value ) {
        global $wpdb;

        $value = (int) $value;
        $len   = self::serial_length();
        $max   = (int) pow( 10, $len ) - 1;

        if ( $value < 0 || $value >= $max ) {
            return new WP_Error( 'fst_letter_serial_range', sprintf( 'Counter must be between 0 and %d.', $max - 1 ) );
        }

        // Block a reset that lands at or below any serial used in the window
        // (the next serials would walk straight back into them).
        $recent_max = (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT MAX( CAST( serial AS UNSIGNED ) ) FROM ' . self::table() . ' WHERE created_at > %s',
            gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - self::UNIQUENESS_DAYS * DAY_IN_SECONDS )
        ) );

        if ( $recent_max && $value < $recent_max ) {
            return new WP_Error(
                'fst_letter_serial_recent',
                sprintf( 'Serial %d was used in the last %d days. The counter can only be set to %d or higher right now.', $recent_max, self::UNIQUENESS_DAYS, $recent_max )
            );
        }

        self::seed_serial_counter();
        $wpdb->update( $wpdb->options, array( 'option_value' => (string) $value ), array( 'option_name' => 'fst_letter_serial' ) );
        wp_cache_delete( 'fst_letter_serial', 'options' );

        self::log( sprintf( 'Serial counter reset to %d by user %d', $value, get_current_user_id() ), 'notice' );
        return true;
    }

    /* ------------------------------------------------------------------
     * Letter rows
     * ---------------------------------------------------------------- */

    public static function get( $id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
    }

    /**
     * The current (non-voided) letter for a shipment.
     */
    public static function get_by_shipment( $shipment_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE shipment_id = %d AND state != 'voided' ORDER BY id DESC LIMIT 1",
            $shipment_id
        ) );
    }

    /**
     * All letters for an order, newest first (includes voided, for history).
     */
    public static function get_by_order( $order_id ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id DESC',
            $order_id
        ) );
    }

    public static function update( $id, $data ) {
        global $wpdb;
        $data['updated_at'] = current_time( 'mysql' );
        return false !== $wpdb->update( self::table(), $data, array( 'id' => $id ) );
    }

    private static function insert( $data ) {
        global $wpdb;
        $now  = current_time( 'mysql' );
        $data = array_merge( array( 'created_at' => $now, 'updated_at' => $now ), $data );
        if ( false === $wpdb->insert( self::table(), $data ) ) {
            return false;
        }
        return (int) $wpdb->insert_id;
    }

    /* ------------------------------------------------------------------
     * Creating letters
     * ---------------------------------------------------------------- */

    /**
     * Short lock per order so a double-clicked "Print label" can't create two letters.
     */
    private static function acquire_lock( $order_id ) {
        $key = 'fst_letter_lock_' . (int) $order_id;
        // INSERT IGNORE on the unique option_name is atomic: only one request
        // inserts the row. (WordPress's add_option() is an upsert, so two
        // requests could both "win" with it.)
        if ( self::insert_option_once( $key, (string) time() ) ) {
            return true;
        }
        // Stale lock (crashed request) → clear after 60 s.
        if ( (int) self::read_option_raw( $key ) < time() - 60 ) {
            delete_option( $key );
            return self::insert_option_once( $key, (string) time() );
        }
        return false;
    }

    /**
     * INSERT IGNORE one non-autoloaded option row.
     *
     * @return bool True when this call made the row.
     */
    private static function insert_option_once( $name, $value ) {
        global $wpdb;
        $made = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $name,
            $value,
            'no'
        ) );
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        return 1 === (int) $made;
    }

    /**
     * An option's value straight from the table (no cache).
     */
    private static function read_option_raw( $name ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
    }

    private static function release_lock( $order_id ) {
        delete_option( 'fst_letter_lock_' . (int) $order_id );
    }

    /**
     * Get the order's current active letter, or create one.
     *
     * "Print letter label" calls this: the first click assigns a serial,
     * builds the IMb and creates the usps_letter shipment; later clicks
     * reuse the same letter (reprints never consume a serial).
     *
     * @param WC_Order $order
     * @param array    $args { contents: 'sticker'|'letter'|... }
     * @return object|WP_Error Letter row.
     */
    public static function get_or_create_for_order( $order, $args = array() ) {
        $existing = self::get_active_unmailed_letter( $order->get_id() );
        if ( $existing ) {
            return $existing;
        }
        return self::create_letter( $order, $args );
    }

    /**
     * Newest letter on the order that hasn't been mailed yet (reprint target).
     */
    public static function get_active_unmailed_letter( $order_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            'SELECT l.* FROM ' . self::table() . ' l INNER JOIN ' . FST_Shipment::table() . " s ON s.id = l.shipment_id
             WHERE l.order_id = %d AND l.state = 'active' AND l.mailed_at IS NULL ORDER BY l.id DESC LIMIT 1",
            $order_id
        ) );
    }

    /**
     * Create a brand-new letter + shipment for an order (always assigns a new serial).
     *
     * @param WC_Order $order
     * @param array    $args {
     *     @type string $contents   What's inside ('sticker', 'letter', ...). Used in emails.
     *     @type int    $replaces   Letter id this one replaces (resend).
     * }
     * @return object|WP_Error Letter row.
     */
    public static function create_letter( $order, $args = array() ) {
        $order_id = $order->get_id();

        if ( ! self::acquire_lock( $order_id ) ) {
            return new WP_Error( 'fst_letter_locked', 'A letter label is already being created for this order. Try again in a moment.' );
        }

        try {
            $settings_ok = self::validate_barcode_settings();
            if ( is_wp_error( $settings_ok ) ) {
                return $settings_ok;
            }

            $contents = isset( $args['contents'] ) && '' !== $args['contents']
                ? sanitize_text_field( $args['contents'] )
                : self::default_contents( $order );

            // 1. Address → routing code. US addresses only.
            $address    = FST_Letter_Address::from_order( $order );
            $domestic   = self::check_destination( $address );
            if ( is_wp_error( $domestic ) ) {
                return $domestic;
            }
            $validation = FST_Letter_Address::validate( $address );
            self::log( sprintf(
                'Order %d address validation: %s (routing %s) %s',
                $order_id,
                $validation['status'],
                $validation['routing_code'],
                $validation['message']
            ), 'validated' === $validation['status'] ? 'info' : 'warning' );

            // 2. Serial + tracking code.
            $s        = self::get_settings();
            $len      = self::serial_length();
            $prefix   = $s['barcode_id'] . $s['stid'] . $s['mid'];
            $alloc    = self::allocate_unique_serial( $prefix, $len );
            if ( is_wp_error( $alloc ) ) {
                return $alloc;
            }
            list( $serial, $tracking_code ) = $alloc;

            // 3. Build + verify the barcode.
            $routing = $validation['routing_code'];
            try {
                FST_IMb::encode( $tracking_code, $routing );
            } catch ( InvalidArgumentException $e ) {
                self::log( 'IMb build failed: ' . $e->getMessage(), 'error' );
                return new WP_Error( 'fst_letter_imb', 'Could not build the barcode: ' . $e->getMessage() );
            }
            $imb = $tracking_code . $routing;
            self::log( sprintf( 'IMb built for order %d: %s', $order_id, FST_IMb::format_human( $tracking_code, $routing, self::mid_length( $s['mid'] ) ) ) );

            // 4. Shipment row (status Label Created, tracking ID = IMb).
            $shipment_id = FST_Shipment::create( self::letter_shipment_fields( $order, $imb ) );
            if ( ! $shipment_id ) {
                return new WP_Error( 'fst_letter_shipment', 'Could not create the ShipTracker shipment.' );
            }

            // 5. Letter row.
            $letter_id = self::insert( array(
                'shipment_id'     => $shipment_id,
                'order_id'        => $order_id,
                'imb'             => $imb,
                'tracking_code'   => $tracking_code,
                'routing_code'    => $routing,
                'serial'          => $serial,
                'contents'        => $contents,
                'recipient'       => wp_json_encode( $validation['address'] ),
                'address_status'  => $validation['status'],
                'address_message' => $validation['message'],
                'state'           => 'active',
                'replaces'        => isset( $args['replaces'] ) ? (int) $args['replaces'] : 0,
            ) );
            if ( ! $letter_id ) {
                FST_Shipment::delete( $shipment_id );
                return new WP_Error( 'fst_letter_insert', 'Could not save the letter record.' );
            }

            $note = sprintf( 'ShipTracker: USPS letter label created (%s). IMb %s.', $contents, $imb );
            if ( 'validated' !== $validation['status'] ) {
                $note .= ' ' . self::ADDRESS_NOT_CHECKED;
                $order->update_meta_data( '_fst_letter_address_warning', $validation['message'] );
            } else {
                $order->delete_meta_data( '_fst_letter_address_warning' );
            }
            $order->add_order_note( $note, false );
            $order->save();

            return self::get( $letter_id );
        } finally {
            self::release_lock( $order_id );
        }
    }

    /**
     * Void a letter's barcode and issue a new serial on the same shipment.
     *
     * @param int $letter_id
     * @return object|WP_Error New letter row.
     */
    public static function void_and_regenerate( $letter_id ) {
        $old = self::get( $letter_id );
        if ( ! $old || 'voided' === $old->state ) {
            return new WP_Error( 'fst_letter_missing', 'Letter not found or already voided.' );
        }
        if ( $old->mailed_at ) {
            return new WP_Error( 'fst_letter_mailed', 'This letter is already mailed, so its barcode cannot be replaced. Use Resend to send a new letter.' );
        }

        $order = wc_get_order( $old->order_id );
        if ( ! $order ) {
            return new WP_Error( 'fst_letter_order', 'Order not found.' );
        }

        $new = self::create_letter( $order, array( 'contents' => $old->contents, 'replaces' => $old->id ) );
        if ( is_wp_error( $new ) ) {
            return $new;
        }

        // Move the new barcode onto the ORIGINAL shipment row and drop the
        // temporary one create_letter() made, so the order keeps one shipment.
        $tmp_shipment_id = (int) $new->shipment_id;
        if ( $old->shipment_id ) {
            FST_Shipment::update( $old->shipment_id, array(
                'tracking_number' => $new->imb,
                'status'          => 'label_created',
                'status_detail'   => 'Letter label regenerated — not mailed yet',
                'ship_date'       => null,
                'last_checked'    => null,
                'last_event_at'   => null,
                'tracking_data'   => '',
                'check_count'     => 0,
            ) );
            global $wpdb;
            $wpdb->delete( FST_Shipment::events_table(), array( 'shipment_id' => $old->shipment_id ), array( '%d' ) );
            self::update( $new->id, array( 'shipment_id' => $old->shipment_id ) );
            // Straight out of the table: removing it the usual way would
            // treat it as a letter being removed and note the NEW barcode
            // as voided.
            $wpdb->delete( FST_Shipment::events_table(), array( 'shipment_id' => $tmp_shipment_id ), array( '%d' ) );
            $wpdb->delete( FST_Shipment::table(), array( 'id' => $tmp_shipment_id ), array( '%d' ) );
        }

        self::update( $old->id, array(
            'state'       => 'voided',
            'replaced_by' => $new->id,
            'flag'        => '',
        ) );

        self::log( sprintf( 'Letter %d voided (IMb %s) and regenerated as letter %d (IMb %s) by user %d', $old->id, $old->imb, $new->id, $new->imb, get_current_user_id() ), 'notice' );
        $order->add_order_note( sprintf( 'ShipTracker: letter barcode %s voided and regenerated as %s.', $old->imb, $new->imb ), false );
        self::note_void_after_shipped( $order, $old->imb );

        return self::get( $new->id );
    }

    /**
     * Remove a letter that is not mailed yet (its label was made by
     * mistake, or the sticker went another way): the barcode is voided,
     * the letter no longer covers or holds anything on the order, and an
     * order whose other shipments were delivered meanwhile completes.
     * The order status is otherwise left alone.
     *
     * @param int $letter_id
     * @return true|WP_Error
     */
    public static function remove_unmailed( $letter_id ) {
        $letter = self::get( $letter_id );
        if ( ! $letter || 'voided' === $letter->state ) {
            return new WP_Error( 'fst_letter_missing', 'Letter not found or already removed.' );
        }
        if ( $letter->mailed_at ) {
            return new WP_Error( 'fst_letter_mailed', 'This letter is already mailed, so it cannot be removed. If it got lost, use Resend.' );
        }

        $order = wc_get_order( $letter->order_id );
        // Removing the shipment row voids the letter (FST_Shipment::delete()).
        if ( ! FST_Shipment::delete( (int) $letter->shipment_id ) ) {
            return new WP_Error( 'fst_letter_remove', 'Could not remove the letter.' );
        }
        self::log( sprintf( 'Letter %d (order %d, IMb %s) removed before mailing by user %d', (int) $letter->id, (int) $letter->order_id, $letter->imb, get_current_user_id() ), 'notice' );

        if ( $order ) {
            $order->add_order_note( sprintf( 'ShipTracker: the letter label (barcode %s) was removed before it was mailed. Throw the printed label away.', $letter->imb ), false );
            $tracker = ( function_exists( 'FST' ) && FST() && isset( FST()->tracker ) && FST()->tracker ) ? FST()->tracker : new FST_Tracker();
            $tracker->maybe_complete_after_letter_removed( $order );
        }
        return true;
    }

    /**
     * Resend: a fresh letter shipment on the same order (new serial).
     * The old letter keeps being tracked but is no longer flagged.
     *
     * @param int $letter_id
     * @return object|WP_Error New letter row.
     */
    public static function resend( $letter_id ) {
        $old = self::get( $letter_id );
        if ( ! $old ) {
            return new WP_Error( 'fst_letter_missing', 'Letter not found.' );
        }
        $order = wc_get_order( $old->order_id );
        if ( ! $order ) {
            return new WP_Error( 'fst_letter_order', 'Order not found.' );
        }

        $new = self::create_letter( $order, array( 'contents' => $old->contents, 'replaces' => $old->id ) );
        if ( is_wp_error( $new ) ) {
            return $new;
        }

        self::update( $old->id, array(
            'state'          => 'resent',
            'replaced_by'    => $new->id,
            'flag'           => '',
            'flag_dismissed' => 1,
        ) );

        self::log( sprintf( 'Letter %d resent as letter %d for order %d', $old->id, $new->id, $old->order_id ), 'notice' );
        $order->add_order_note( sprintf( 'ShipTracker: %s resent. New letter barcode %s (previous %s).', $old->contents, $new->imb, $old->imb ), false );

        return $new;
    }

    /**
     * Mark a letter mailed: status → In transit and the "on its way" email.
     *
     * @param int    $letter_id
     * @param string $when      MySQL datetime (site time). Default now.
     * @return true|WP_Error
     */
    public static function mark_mailed( $letter_id, $when = '' ) {
        $letter = self::get( $letter_id );
        if ( ! $letter || 'voided' === $letter->state ) {
            return new WP_Error( 'fst_letter_missing', 'Letter not found.' );
        }
        if ( $letter->mailed_at ) {
            return new WP_Error( 'fst_letter_mailed', 'This letter is already marked mailed.' );
        }

        // One conditional UPDATE, so a double click (two requests at once)
        // cannot both mark it mailed and both e-mail the customer.
        global $wpdb;
        $when    = $when ? $when : current_time( 'mysql' );
        $claimed = $wpdb->update(
            self::table(),
            array( 'mailed_at' => $when, 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => (int) $letter->id, 'mailed_at' => null )
        );
        if ( 1 !== (int) $claimed ) {
            return new WP_Error( 'fst_letter_mailed', 'This letter is already marked mailed.' );
        }

        $shipment = FST_Shipment::get( $letter->shipment_id );
        if ( ! $shipment ) {
            return new WP_Error( 'fst_letter_shipment', 'Shipment not found.' );
        }

        $update = array( 'ship_date' => $when );
        $old    = $shipment->status;

        if ( 'label_created' === $old ) {
            $update['status']        = 'in_transit';
            // "Waiting for the first scan" only when scans are on: with them
            // off (the customer reads this line too) it is simply mailed.
            $update['status_detail'] = ( class_exists( 'FST_IVMTR' ) && FST_IVMTR::is_ready() ) ? 'Mailed — waiting for the first USPS scan' : 'Mailed';
        }
        FST_Shipment::update( $shipment->id, $update );

        self::log( sprintf( 'Letter %d marked mailed at %s', $letter->id, $when ) );

        if ( 'label_created' === $old ) {
            self::handle_status_change( FST_Shipment::get( $shipment->id ), $old, 'in_transit' );
        }

        return true;
    }

    /**
     * The wp_fst_shipments row of a new letter: Label Created, the barcode
     * as tracking number, and the order's sticker lines as its
     * line_item_ids, so the letter covers them like a box covers its
     * items. An order with no sticker line gets an empty list (covers
     * nothing), never NULL (which would read as "every item").
     *
     * @param WC_Order $order
     * @param string   $imb   Full barcode digits.
     * @return array
     */
    public static function letter_shipment_fields( $order, $imb ) {
        return array(
            'order_id'        => $order->get_id(),
            'tracking_number' => $imb,
            'carrier'         => self::CARRIER,
            'status'          => 'label_created',
            'status_detail'   => 'Letter label created — not mailed yet',
            'ship_date'       => null,
            'line_item_ids'   => wp_json_encode( self::sticker_line_item_ids( $order ) ),
        );
    }

    /**
     * The order's sticker lines: the Sticker giveaway's lines (item meta
     * `_fh_sticker` = 'free' or 'extra'), and any line of a sticker design
     * from the giveaway's pool bought as a product. Filter
     * `fst_letter_line_item_ids` ( $ids, $order ) may change the list.
     *
     * @param WC_Order $order
     * @return int[] Item ids, in order.
     */
    public static function sticker_line_item_ids( $order ) {
        $pool     = array();
        $settings = get_option( self::STICKER_SETTINGS_OPTION, array() );
        if ( is_array( $settings ) && ! empty( $settings['sticker_product_ids'] ) ) {
            $pool = array_values( array_filter( array_map( 'absint', (array) $settings['sticker_product_ids'] ) ) );
        }

        $ids = array();
        foreach ( (array) $order->get_items() as $item_id => $item ) {
            if ( ! is_object( $item ) ) {
                continue;
            }
            $kind = method_exists( $item, 'get_meta' ) ? (string) $item->get_meta( self::STICKER_ITEM_META, true ) : '';
            $is   = in_array( $kind, array( 'free', 'extra' ), true );
            if ( ! $is && $pool ) {
                $product   = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
                $variation = method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0;
                $is        = ( $product && in_array( $product, $pool, true ) ) || ( $variation && in_array( $variation, $pool, true ) );
            }
            if ( $is ) {
                $ids[] = (int) $item_id;
            }
        }

        $ids = apply_filters( 'fst_letter_line_item_ids', $ids, $order );
        return array_values( array_unique( array_map( 'absint', (array) $ids ) ) );
    }

    /**
     * Record that a label was printed (count + first-print time). The first
     * print of a letter applies the order-status rule (apply_print_status());
     * a reprint changes nothing.
     *
     * The first print is found with one conditional UPDATE (label_printed_at
     * IS NULL), so two print windows opened at once cannot both be "first".
     *
     * @param object $letter Letter row.
     * @return bool True when this was the first print.
     */
    public static function record_print( $letter ) {
        global $wpdb;
        $now   = current_time( 'mysql' );
        $first = $wpdb->update(
            self::table(),
            array( 'label_printed_at' => $now, 'updated_at' => $now ),
            array( 'id' => (int) $letter->id, 'label_printed_at' => null )
        );
        $first = 1 === (int) $first;

        $current = self::get( $letter->id );
        self::update( $letter->id, array( 'print_count' => (int) ( $current ? $current->print_count : $letter->print_count ) + 1 ) );

        if ( $first && ! self::replaces_printed_letter( $letter ) ) {
            $order = wc_get_order( $letter->order_id );
            if ( $order ) {
                self::apply_print_status( $order, $letter );
            }
        }
        return $first;
    }

    /**
     * A regenerated or resent letter whose earlier letter was already
     * printed: its own first print is, for the order, a reprint — the
     * status rule ran at the earlier print and changes nothing now.
     *
     * @param object $letter
     * @return bool
     */
    private static function replaces_printed_letter( $letter ) {
        if ( empty( $letter->replaces ) ) {
            return false;
        }
        $earlier = self::get( (int) $letter->replaces );
        return $earlier && ! empty( $earlier->label_printed_at );
    }

    /**
     * The order status at a letter's first print — the coverage rule
     * add-tracking uses for a box (FST_Order::is_order_fully_shipped()):
     *   - Processing and every line covered by a shipment (boxes + letters)
     *     → Shipped (never Completed), with a note;
     *   - Processing and a line not covered (medication the supplier ships
     *     itself, before its tracking number is added) → left alone, with a
     *     note that the order goes Shipped when the rest has a tracking
     *     number (FST_Order::add_tracking() does that);
     *   - any other status → left alone (as add-tracking does).
     *
     * @param WC_Order $order
     * @param object   $letter Letter row.
     * @return string shipped | partial | unchanged
     */
    public static function apply_print_status( $order, $letter ) {
        $what = self::contents_phrase( $letter );

        if ( 'processing' !== $order->get_status() ) {
            return 'unchanged';
        }

        if ( self::order_fully_covered( $order ) ) {
            self::quietly( $order, static function () use ( $order, $what ) {
                $order->set_status( 'shipped', sprintf( 'ShipTracker: the %s label was printed, and every item on the order now has a shipment.', $what ) );
                $order->save();
            } );
            self::log( sprintf( 'Order %d marked Shipped at the first print of letter %d.', $order->get_id(), (int) $letter->id ) );
            return 'shipped';
        }

        $order->add_order_note( sprintf( 'ShipTracker: the %s label was printed. The order will be marked Shipped when the rest of the order has a tracking number.', $what ), false );
        return 'partial';
    }

    /**
     * "sticker letter" / "letter" for notes.
     */
    private static function contents_phrase( $letter ) {
        $contents = $letter && isset( $letter->contents ) ? strtolower( trim( (string) $letter->contents ) ) : '';
        if ( 'stickers' === $contents ) {
            $contents = 'sticker'; // "the sticker letter", for one sticker or several.
        }
        return ( '' === $contents || 'letter' === $contents ) ? 'letter' : $contents . ' letter';
    }

    /**
     * Every line of the order covered by a shipment row (boxes and letters)
     * — the same rule as adding tracking (FST_Order::is_order_fully_shipped()).
     */
    public static function order_fully_covered( $order ) {
        $service = ( function_exists( 'FST' ) && FST() && isset( FST()->order ) && FST()->order ) ? FST()->order : new FST_Order();
        return (bool) $service->is_order_fully_shipped( $order );
    }

    /**
     * A note when a letter is voided or removed after its order went
     * Shipped (or Completed): the status is left alone.
     *
     * @param WC_Order $order
     * @param string   $imb
     */
    public static function note_void_after_shipped( $order, $imb ) {
        if ( ! $order || ! $order->has_status( array( 'shipped', 'completed' ) ) ) {
            return;
        }
        $order->add_order_note( sprintf( 'ShipTracker: letter barcode %s was voided after the order was marked %s. The order status was left as it is.', $imb, 'completed' === $order->get_status() ? 'Completed' : 'Shipped' ), false );
    }

    /**
     * What's in the envelope, for email copy.
     */
    public static function default_contents( $order ) {
        if ( ! $order ) {
            return 'letter';
        }
        $stickers = (int) $order->get_meta( self::STICKER_META );
        if ( $stickers < 1 ) {
            // Not flagged by the Sticker giveaway (a sticker-only order
            // bought in the shop): count the sticker lines themselves.
            $ids = self::sticker_line_item_ids( $order );
            foreach ( (array) $order->get_items() as $item_id => $item ) {
                if ( is_object( $item ) && in_array( (int) $item_id, $ids, true ) ) {
                    $stickers += max( 1, (int) $item->get_quantity() );
                }
            }
        }
        if ( $stickers > 1 ) {
            return 'stickers';
        }
        return 1 === $stickers ? 'sticker' : 'letter';
    }

    /* ------------------------------------------------------------------
     * Status changes + emails
     * ---------------------------------------------------------------- */

    /**
     * Side effects for a letter status change. Called by FST_Tracker for
     * usps_letter shipments instead of the package path, and by mark_mailed().
     *
     * A scan never changes the WooCommerce order status here: the status
     * moves at the first print (apply_print_status()) and, 24 hours after
     * the final local scan, through count_delivered() from cron. Letters
     * never say "Delivered".
     *
     * @param object $shipment
     * @param string $old_status
     * @param string $new_status
     */
    public static function handle_status_change( $shipment, $old_status, $new_status ) {
        $order = wc_get_order( $shipment->order_id );
        if ( ! $order ) {
            return;
        }

        $letter = self::get_by_shipment( $shipment->id );

        // First real scan without "Mark mailed" → auto-mark.
        if ( $letter && ! $letter->mailed_at && 'label_created' !== $new_status ) {
            $first = $letter->first_scan_at ? $letter->first_scan_at : current_time( 'mysql' );
            self::update( $letter->id, array( 'mailed_at' => $first ) );
            if ( empty( $shipment->ship_date ) ) {
                FST_Shipment::update( $shipment->id, array( 'ship_date' => $first ) );
            }
        }

        $order->add_order_note( sprintf(
            'Letter %s status changed: %s → %s',
            $shipment->tracking_number,
            FST_Carrier::get_status_label( $old_status, self::CARRIER ),
            FST_Carrier::get_status_label( $new_status, self::CARRIER )
        ), false );

        // The customer's two e-mails, each once per letter:
        //   (a) "we mailed it" when the letter becomes In transit (Mark
        //       mailed, or the first scan of a letter never marked mailed);
        //   (b) "your local post office has it" the first time the letter
        //       has a final local scan — whatever status change shows it.
        $sent_now = false;
        if ( $letter && 'in_transit' === $new_status ) {
            $sent_now = self::send_mailed_email( $shipment, $order, $letter );
        }
        if ( $letter && in_array( $new_status, self::DELIVERYISH_STATUSES, true ) ) {
            $sent_now = self::send_local_email( $shipment, $order, $letter ) || $sent_now;
        }

        // The optional third e-mail ("should be in your mailbox", off by
        // default): a day after (b), never in the same moment as it.
        if ( 'likely_delivered' === $new_status && ! $sent_now && 'yes' === self::setting( 'email_likely_delivered' ) ) {
            $sent_key = '_fst_letter_emailed_' . $shipment->id . '_' . $new_status;
            if ( ! $order->get_meta( $sent_key ) ) {
                $send = apply_filters( 'fst_send_customer_email', true, $shipment, $order, $new_status );
                if ( $send && self::send_customer_email( $shipment, $order, $new_status, $letter ) ) {
                    $order->update_meta_data( $sent_key, current_time( 'mysql' ) );
                    $order->save();
                }
            }
        }

        // USPS is forwarding the letter or sending it back: the order will
        // not complete by itself, so the owner is told at once (the
        // customer is not).
        if ( $letter && 'exception' === $new_status && 'active' === $letter->state && 'exception' !== $letter->flag ) {
            self::raise_flag( $letter, 'exception', 'USPS is forwarding this letter to a new address or returning it to you. The order will not complete by itself: ask the customer, then use Resend on the order.' );
        }

        do_action( 'fst_letter_status_changed', $shipment, $old_status, $new_status, $order, $letter );
    }

    /**
     * Take one of a letter's "this e-mail went" columns, once: a single
     * conditional UPDATE, so two cron runs at the same moment cannot both
     * send. True only for the call that took it.
     *
     * @param int    $letter_id
     * @param string $column    mailed_emailed_at | local_emailed_at
     * @return bool
     */
    private static function claim_email( $letter_id, $column ) {
        global $wpdb;
        if ( ! in_array( $column, array( 'mailed_emailed_at', 'local_emailed_at' ), true ) ) {
            return false;
        }
        $now = current_time( 'mysql' );
        return 1 === (int) $wpdb->update(
            self::table(),
            array( $column => $now, 'updated_at' => $now ),
            array( 'id' => (int) $letter_id, $column => null )
        );
    }

    /**
     * (a) "We've mailed your …": once per letter, when it is mailed.
     *
     * @return bool Sent now.
     */
    private static function send_mailed_email( $shipment, $order, $letter ) {
        if ( 'yes' !== self::setting( 'email_in_transit' ) || ! empty( $letter->mailed_emailed_at ) ) {
            return false;
        }
        if ( ! apply_filters( 'fst_send_customer_email', true, $shipment, $order, 'in_transit' ) ) {
            return false;
        }
        if ( ! self::claim_email( $letter->id, 'mailed_emailed_at' ) ) {
            return false;
        }
        return self::send_customer_email( $shipment, $order, 'in_transit', $letter );
    }

    /**
     * (b) "Your local post office has your …": once per letter, the first
     * time it has a final local scan (final_scan_at, kept by
     * record_scans()). Never without such a scan — a letter that is only
     * counted as delivered after 10 days sends nothing — and not for a
     * scan first seen days late.
     *
     * @return bool Sent now.
     */
    private static function send_local_email( $shipment, $order, $letter ) {
        if ( 'yes' !== self::setting( 'email_out_for_delivery' ) || ! empty( $letter->local_emailed_at ) ) {
            return false;
        }
        $scan = self::to_time( isset( $letter->final_scan_at ) ? $letter->final_scan_at : '' );
        if ( ! $scan ) {
            return false;
        }
        if ( ! apply_filters( 'fst_send_customer_email', true, $shipment, $order, 'out_for_delivery' ) ) {
            return false;
        }
        if ( ! self::claim_email( $letter->id, 'local_emailed_at' ) ) {
            return false;
        }
        if ( self::to_time( current_time( 'mysql' ) ) - $scan > self::LOCAL_EMAIL_MAX_AGE_HOURS * HOUR_IN_SECONDS ) {
            self::log( sprintf( 'Letter %d (order %d): its final local scan of %s was first seen more than %d hours late, so the "local post office" e-mail was not sent.', (int) $letter->id, (int) $letter->order_id, $letter->final_scan_at, self::LOCAL_EMAIL_MAX_AGE_HOURS ), 'notice' );
            return false;
        }
        return self::send_customer_email( $shipment, $order, 'out_for_delivery', $letter );
    }

    /**
     * Default letter email copy. Package wording ("package", "carrier",
     * "delivered") doesn't fit a stamped letter, so letters get their own.
     *
     * @return array status => [subject, body]
     */
    public static function default_templates() {
        return array(
            // (a) At Mark mailed. True with USPS scans on or off, and on an
            // order that also has a package (which sends its own e-mails):
            // at most one more e-mail follows ABOUT THIS ENVELOPE.
            'in_transit' => array(
                'subject' => "We've mailed your {letter_items_short}",
                'body'    => "Hi {customer_name},\n\nWe've mailed your {letter_item_names} from order #{order_number}.\n\n{letter_items}\n\nThe envelope is traveling by regular First-Class letter mail, which usually takes 2–5 business days.\n\nLetters aren't tracked step by step the way packages are, so you'll get at most one more update about this envelope. If the envelope hasn't arrived after two weeks, please let us know by replying to this email.",
            ),
            // (b) At the first final local scan. The last e-mail: it must
            // not say the order is "complete" (that happens quietly later).
            'out_for_delivery' => array(
                'subject' => 'Your local post office has your {letter_items_short}',
                'body'    => "Hi {customer_name},\n\nGood news: your local post office now has your {letter_item_names} from order #{order_number}. Look for the envelope in your mailbox within the next few days.\n\n{letter_items}\n\nRegular First-Class letters don't get a final \"delivered\" scan, so this is the last update we'll send about it.\n\nIf the envelope hasn't arrived within 3 days, please let us know by replying to this email.",
            ),
            // Optional third e-mail, off by default.
            'likely_delivered' => array(
                'subject' => 'Your {letter_items_short} should be in your mailbox',
                'body'    => "Hi {customer_name},\n\nThe envelope with your {letter_item_names} from order #{order_number} reached your local post office and hasn't been scanned since, so it should be in your mailbox now. (Letters don't get a delivery scan, so we can't confirm it for certain.)\n\n{letter_items}\n\nIf it hasn't turned up in a few days, please let us know by replying to this email.",
            ),
        );
    }

    /**
     * Saved (or default) template for a status.
     */
    public static function get_template( $status ) {
        $saved    = get_option( 'fst_letter_email_templates', array() );
        $defaults = self::default_templates();
        $tpl      = isset( $saved[ $status ] ) ? $saved[ $status ] : array();

        if ( empty( $tpl['subject'] ) || empty( $tpl['body'] ) ) {
            $tpl = isset( $defaults[ $status ] ) ? $defaults[ $status ] : null;
        }
        return $tpl;
    }

    /**
     * Build + send the letter email to the customer: HTML with a
     * plain-text part, and a Reply-To that reaches the shop.
     *
     * @return bool Sent.
     */
    public static function send_customer_email( $shipment, $order, $status, $letter = null ) {
        $to = $order->get_billing_email();
        if ( ! $to ) {
            return false;
        }

        $values   = self::build_replacements( $shipment, $order, $letter, $status );
        $items    = self::letter_items( $shipment, $order );
        $rendered = self::render_email( $status, $values, array( '{letter_items}' => self::render_items_text( $items ) ) );
        if ( ! $rendered ) {
            return false;
        }

        self::$alt_body = $rendered['text_body'];
        $sent           = wp_mail( $to, $rendered['subject'], $rendered['html_body'], self::email_headers() );
        self::$alt_body = '';

        // The order id only: the customer's e-mail address stays out of the log.
        self::log( sprintf( 'Letter email (%s) for order %d: %s', $status, $order->get_id(), $sent ? 'sent' : 'FAILED' ), $sent ? 'info' : 'error' );
        return (bool) $sent;
    }

    /** The plain-text part of the letter e-mail being sent right now ('' = none). */
    public static $alt_body = '';

    /**
     * phpmailer_init: give the letter e-mail being sent its plain-text
     * part. Does nothing for any other mail.
     *
     * @param object $phpmailer
     */
    public static function set_alt_body( $phpmailer ) {
        if ( '' !== self::$alt_body && is_object( $phpmailer ) ) {
            $phpmailer->AltBody = self::$alt_body;
        }
    }

    /**
     * Headers of a letter e-mail. Both e-mails ask the customer to reply
     * if the envelope does not come, so a reply must reach the shop.
     *
     * @return string[]
     */
    public static function email_headers() {
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        $reply   = self::reply_address();
        if ( '' !== $reply ) {
            $name      = trim( preg_replace( '/[\r\n<>",]+/', ' ', wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) ) );
            $headers[] = '' !== $name ? sprintf( 'Reply-To: %s <%s>', $name, $reply ) : 'Reply-To: ' . $reply;
        }
        return $headers;
    }

    /**
     * Where a reply to a letter e-mail goes: the Letters setting, else the
     * address the shop's Contact page writes to (FisHotel theme), else the
     * "From" address of WooCommerce's own e-mails, else the site admin's.
     * Filter `fst_letter_reply_to`.
     *
     * @return string An e-mail address, or ''.
     */
    public static function reply_address() {
        $candidates = array( (string) self::setting( 'reply_to' ) );
        if ( class_exists( 'FisHotel_Admin_Settings' ) && is_callable( array( 'FisHotel_Admin_Settings', 'get' ) ) ) {
            $candidates[] = (string) FisHotel_Admin_Settings::get( 'contacts_email' );
        }
        $candidates[] = (string) get_option( 'woocommerce_email_from_address', '' );
        $candidates[] = (string) get_option( 'admin_email', '' );

        $address = '';
        foreach ( $candidates as $candidate ) {
            $candidate = trim( $candidate );
            if ( '' !== $candidate && is_email( $candidate ) ) {
                $address = $candidate;
                break;
            }
        }
        $filtered = (string) apply_filters( 'fst_letter_reply_to', $address );
        return ( '' !== $filtered && is_email( $filtered ) ) ? $filtered : $address;
    }

    /**
     * Render a letter email.
     *
     * @param string $status
     * @param array  $replacements Shortcode => value (build_replacements()).
     * @param array  $text_values  Shortcode => plain text, for the HTML
     *                             shortcodes that have a plain-text form.
     * @return array|null { subject, html_body, text_body }
     */
    public static function render_email( $status, array $replacements, array $text_values = array() ) {
        $tpl = self::get_template( $status );
        if ( ! $tpl ) {
            return null;
        }

        // The subject and the plain-text part are plain text. In the HTML
        // body every value is escaped (a customer's name is typed by the
        // customer, a product name may hold & or ') except the ones this
        // plugin builds as HTML itself.
        $plain = static function ( $value ) {
            return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
        };
        $subject_values = array();
        $body_values    = array();
        $text_body_vals = array();
        foreach ( $replacements as $key => $value ) {
            $is_html                = in_array( $key, self::HTML_SHORTCODES, true );
            $subject_values[ $key ] = $plain( $value );
            $body_values[ $key ]    = $is_html ? (string) $value : esc_html( (string) $value );
            $text_body_vals[ $key ] = $is_html ? ( isset( $text_values[ $key ] ) ? (string) $text_values[ $key ] : '' ) : $plain( $value );
        }

        $subject = str_replace( array_keys( $subject_values ), array_values( $subject_values ), $tpl['subject'] );
        $body    = str_replace( array_keys( $body_values ), array_values( $body_values ), $tpl['body'] );

        // Plain text: the same words, the list as lines, no tags; blank
        // lines left by an empty shortcode are closed up.
        $text = str_replace( array_keys( $text_body_vals ), array_values( $text_body_vals ), $tpl['body'] );
        $text = html_entity_decode( wp_strip_all_tags( preg_replace( '#<br\s*/?>#i', "\n", str_replace( "\r", '', $text ) ) ), ENT_QUOTES, 'UTF-8' );
        $text = trim( preg_replace( "/\n{3,}/", "\n\n", preg_replace( "/[ \t]+\n/", "\n", $text ) ) );
        $shop = $plain( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) );
        if ( '' !== $shop ) {
            $text .= "\n\n" . $shop . "\n" . home_url();
        }

        // A list or bar this plugin builds is a block of its own: the line
        // breaks around it would only add empty lines above and below.
        $html = nl2br( $body );
        $html = preg_replace( '#(?:\s*<br\s*/?>\s*)+(<table role="presentation")#i', '$1', $html );
        $html = preg_replace( '#(</table>)(?:\s*<br\s*/?>\s*)+#i', '$1', $html );

        return array(
            'subject'   => $subject,
            'html_body' => FST_Email::wrap( $html, $status, true ),
            'text_body' => $text,
        );
    }

    /**
     * Shortcode map for letter emails.
     */
    public static function build_replacements( $shipment, $order, $letter = null, $status = '' ) {
        $status   = $status ? $status : $shipment->status;
        $contents = $letter ? $letter->contents : self::default_contents( $order );
        $items    = self::letter_items( $shipment, $order );
        $first    = trim( (string) $order->get_billing_first_name() );

        return array(
            // "Hi there," for a customer who gave no first name.
            '{customer_name}'      => '' !== $first ? $first : 'there',
            '{order_number}'       => $order->get_order_number(),
            '{letter_contents}'    => $contents,
            '{letter_item_names}'  => self::item_names_phrase( $items, $contents ),
            '{letter_items_short}' => self::item_short_phrase( $items, $contents ),
            '{letter_items}'       => self::render_items_html( $items ),
            '{tracking_number}'    => $shipment->tracking_number,
            '{carrier}'            => 'USPS',
            '{status}'             => FST_Carrier::get_status_label( $status, self::CARRIER ),
            '{status_detail}'      => $shipment->status_detail,
            '{ship_date}'          => $shipment->ship_date ? date_i18n( get_option( 'date_format' ), strtotime( $shipment->ship_date ) ) : '',
            '{tracking_progress}'  => self::render_progress_bar( $status ),
            '{tracking_timeline}'  => self::render_progress_bar( $status ),
            '{tracking_events}'    => FST_Email::render_events( $shipment->id ),
            '{order_summary}'      => '',
            '{track_button}'       => '',
            '{est_delivery}'       => '',
            '{tracking_url}'       => '',
            '{carrier_tracking_url}' => '',
        );
    }

    /* ------------------------------------------------------------------
     * What is in the envelope (the words and the list in the e-mails)
     * ---------------------------------------------------------------- */

    /**
     * The products in a letter's envelope: the order lines its shipment
     * row lists (the sticker lines it covers — never the other items of
     * the order), one entry per product name, quantities added up.
     *
     * @param object   $shipment The letter's shipment row.
     * @param WC_Order $order
     * @return array[] { name (plain text), qty (int), image (URL or '') }
     */
    public static function letter_items( $shipment, $order ) {
        $ids = array();
        if ( $shipment && ! empty( $shipment->line_item_ids ) ) {
            $decoded = json_decode( (string) $shipment->line_item_ids, true );
            $ids     = is_array( $decoded ) ? array_map( 'absint', $decoded ) : array();
        }
        if ( ! $ids || ! $order ) {
            return array();
        }

        $out = array();
        foreach ( (array) $order->get_items() as $item_id => $item ) {
            if ( ! is_object( $item ) || ! in_array( (int) $item_id, $ids, true ) ) {
                continue;
            }
            $name = trim( html_entity_decode( wp_strip_all_tags( (string) $item->get_name() ), ENT_QUOTES, 'UTF-8' ) );
            if ( '' === $name ) {
                continue;
            }
            $qty = max( 1, (int) $item->get_quantity() );
            if ( isset( $out[ $name ] ) ) {
                $out[ $name ]['qty'] += $qty;
                continue;
            }
            $out[ $name ] = array( 'name' => $name, 'qty' => $qty, 'image' => self::item_image_url( $item ) );
        }
        return array_values( $out );
    }

    /**
     * The product picture of an order line, '' when the product has none,
     * its picture was removed, or the product itself was deleted.
     */
    private static function item_image_url( $item ) {
        $product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
        if ( ! is_object( $product ) || ! method_exists( $product, 'get_image_id' ) ) {
            return '';
        }
        $image_id = (int) $product->get_image_id();
        if ( $image_id < 1 || ! function_exists( 'wp_get_attachment_image_url' ) ) {
            return '';
        }
        $url = wp_get_attachment_image_url( $image_id, 'thumbnail' );
        return is_string( $url ) ? $url : '';
    }

    /**
     * A name no longer than $max characters, cut at a word with "…".
     */
    private static function shorten_name( $name, $max ) {
        $name = trim( preg_replace( '/\s+/u', ' ', (string) $name ) );
        $len  = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
        if ( $len <= $max ) {
            return $name;
        }
        $cut   = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, $max - 1 ) : substr( $name, 0, $max - 1 );
        $space = function_exists( 'mb_strrpos' ) ? mb_strrpos( $cut, ' ' ) : strrpos( $cut, ' ' );
        if ( false !== $space && $space > ( $max / 2 ) ) {
            $cut = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $space ) : substr( $cut, 0, $space );
        }
        return rtrim( $cut, ' ,.;:-&' ) . '…';
    }

    /**
     * "stickers" for a sticker letter, "items" for anything else.
     */
    private static function items_noun( $contents ) {
        return in_array( strtolower( trim( (string) $contents ) ), array( 'sticker', 'stickers' ), true ) ? 'stickers' : 'items';
    }

    /**
     * What is in the envelope, as words that follow "your" (pure):
     *   one product, one of it      Blue Tang Sticker
     *   several of one product      3 stickers (3 × Blue Tang Sticker)
     *   different products          2 stickers (Blue Tang Sticker, Clownfish Sticker)
     *   more than three products    5 stickers (A, B, C and 2 more) — "more" counts
     *                               stickers, like the number in front
     *   no product lines            the letter's own word (sticker / stickers / letter)
     * A very long name is cut short.
     *
     * @param array[] $items    letter_items().
     * @param string  $contents The letter's contents word.
     * @return string Plain text.
     */
    public static function item_names_phrase( array $items, $contents ) {
        $contents = trim( (string) $contents );
        if ( ! $items ) {
            return '' !== $contents ? $contents : 'letter';
        }
        $total = 0;
        foreach ( $items as $item ) {
            $total += max( 1, (int) $item['qty'] );
        }
        if ( 1 === count( $items ) && 1 === $total ) {
            return self::shorten_name( $items[0]['name'], 70 );
        }

        $parts = array();
        $named = 0;
        foreach ( array_slice( $items, 0, 3 ) as $item ) {
            $qty     = max( 1, (int) $item['qty'] );
            $named  += $qty;
            $parts[] = ( $qty > 1 ? $qty . ' × ' : '' ) . self::shorten_name( $item['name'], 45 );
        }
        $list = implode( ', ', $parts );
        if ( count( $items ) > 3 ) {
            // The number in front counts pieces, so "more" does too.
            $list .= sprintf( ' and %d more', $total - $named );
        }
        return sprintf( '%d %s (%s)', $total, self::items_noun( $contents ), $list );
    }

    /**
     * The short form for a subject line (pure): the name of a single
     * product, else "3 stickers".
     *
     * @param array[] $items
     * @param string  $contents
     * @return string Plain text.
     */
    public static function item_short_phrase( array $items, $contents ) {
        $contents = trim( (string) $contents );
        if ( ! $items ) {
            return '' !== $contents ? $contents : 'letter';
        }
        $total = 0;
        foreach ( $items as $item ) {
            $total += max( 1, (int) $item['qty'] );
        }
        if ( 1 === count( $items ) && 1 === $total ) {
            return self::shorten_name( $items[0]['name'], 50 );
        }
        return sprintf( '%d %s', $total, self::items_noun( $contents ) );
    }

    /**
     * The list for the HTML e-mail, in the look of the plugin's other
     * e-mail widgets: picture (only when the product has one — no empty
     * or broken image boxes), name, quantity. One line of HTML: the body
     * goes through nl2br().
     *
     * @param array[] $items
     * @return string HTML, '' for no items.
     */
    public static function render_items_html( array $items ) {
        if ( ! $items ) {
            return '';
        }
        $html  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 16px 0; border: 1px solid #eee; border-radius: 6px; overflow: hidden;">';
        $html .= '<tr><td style="background: #f9f9f9; padding: 10px 16px; font-size: 13px; font-weight: 600; color: #444; border-bottom: 1px solid #eee;">In the envelope</td></tr>';
        $last  = count( $items ) - 1;
        // When some products have a picture, the names of the others line
        // up with them (an empty cell, never an image).
        $any_image = false;
        foreach ( $items as $item ) {
            $any_image = $any_image || ! empty( $item['image'] );
        }
        foreach ( array_values( $items ) as $i => $item ) {
            $name  = esc_html( $item['name'] );
            $html .= '<tr><td style="padding: 10px 16px;' . ( $i < $last ? ' border-bottom: 1px solid #f0f0f0;' : '' ) . '">';
            $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>';
            if ( ! empty( $item['image'] ) ) {
                $html .= '<td width="60" valign="middle" style="width: 60px; padding-right: 12px;"><img src="' . esc_url( $item['image'] ) . '" width="48" height="48" alt="' . esc_attr( $item['name'] ) . '" style="display: block; width: 48px; height: 48px; border: 0; border-radius: 4px; font-size: 10px; line-height: 12px; color: #666;"></td>';
            } elseif ( $any_image ) {
                $html .= '<td width="60" style="width: 60px; padding-right: 12px; font-size: 0; line-height: 0;">&nbsp;</td>';
            }
            $html .= '<td valign="middle" style="font-size: 14px; line-height: 1.4; color: #333;">' . $name . ' <span style="color: #777; white-space: nowrap;">&times; ' . (int) $item['qty'] . '</span></td>';
            $html .= '</tr></table></td></tr>';
        }
        return $html . '</table>';
    }

    /**
     * The same list for the plain-text part.
     *
     * @param array[] $items
     * @return string '' for no items.
     */
    public static function render_items_text( array $items ) {
        if ( ! $items ) {
            return '';
        }
        $lines = array( 'In the envelope:' );
        foreach ( $items as $item ) {
            $lines[] = '- ' . (int) $item['qty'] . ' × ' . $item['name'];
        }
        return implode( "\n", $lines );
    }

    /* ------------------------------------------------------------------
     * Two e-mails, no more
     * ---------------------------------------------------------------- */

    /** Order id whose status the letter flow is changing right now (0 = none). */
    private static $quiet_order_id = 0;

    /**
     * Every shipment of the order is a letter (no box, no supplier
     * package with a tracking number).
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function order_has_only_letters( $order ) {
        $rows = FST_Shipment::get_by_order( $order->get_id() );
        if ( empty( $rows ) ) {
            return false;
        }
        foreach ( $rows as $row ) {
            if ( ! self::is_letter_shipment( $row ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * The order has a letter (in use or replaced by a Resend) among its
     * shipments.
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function order_has_letter( $order ) {
        foreach ( (array) FST_Shipment::get_by_order( $order->get_id() ) as $row ) {
            if ( self::is_letter_shipment( $row ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an automatic status change of this order holds back
     * WooCommerce's "Completed order" e-mail:
     *   - every shipment is a letter: always (the customer has the
     *     letter's own two e-mails);
     *   - a package AND a letter: only when the owner ticked the Letters
     *     setting "quiet_completed_with_package" (off by default — then
     *     the order gets the e-mail exactly as a package order does);
     *   - no letter: never.
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function holds_back_for( $order ) {
        if ( self::order_has_only_letters( $order ) ) {
            return true;
        }
        return 'yes' === self::setting( 'quiet_completed_with_package' ) && self::order_has_letter( $order );
    }

    /**
     * Run a status change the LETTER FLOW makes (Shipped at print,
     * Completed when the letter counts as delivered). For an order whose
     * every shipment is a letter, WooCommerce's "Completed order" e-mail
     * (and any id added through `fst_letter_quiet_emails`) is held back
     * for exactly this change: the customer gets the letter's own two
     * e-mails and nothing else. An order that also has a package is not
     * touched — it gets what any package order gets — unless the owner
     * ticked "quiet_completed_with_package" (holds_back_for()); with that
     * ticked FST_Tracker also sends a package's own automatic completion
     * of an order that has a letter through here. Nothing is switched off
     * site-wide, and a status the owner changes by hand never comes
     * through here.
     *
     * WooCommerce sends its status e-mails inside the status change (the
     * default). A shop that queues them instead (filter
     * `woocommerce_defer_transactional_emails`) sends them later, when
     * this flag is down again: there the e-mail is not held back.
     *
     * @param WC_Order $order
     * @param callable $change
     * @return mixed What $change returns.
     */
    public static function quietly( $order, $change ) {
        if ( ! self::holds_back_for( $order ) ) {
            return call_user_func( $change );
        }

        $ids   = array_values( array_unique( array_filter( array_map( 'strval', (array) apply_filters( 'fst_letter_quiet_emails', self::QUIET_EMAILS, $order ) ) ) ) );
        $extra = array_diff( $ids, self::QUIET_EMAILS ); // The built-in one is hooked in the constructor.
        foreach ( $extra as $id ) {
            add_filter( 'woocommerce_email_enabled_' . $id, array( __CLASS__, 'hold_back_email' ), PHP_INT_MAX, 2 );
        }

        $before               = self::$quiet_order_id;
        self::$quiet_order_id = (int) $order->get_id();
        try {
            return call_user_func( $change );
        } finally {
            self::$quiet_order_id = $before;
            if ( function_exists( 'remove_filter' ) ) {
                foreach ( $extra as $id ) {
                    remove_filter( 'woocommerce_email_enabled_' . $id, array( __CLASS__, 'hold_back_email' ), PHP_INT_MAX );
                }
            }
        }
    }

    /**
     * Filter `woocommerce_email_enabled_{id}`: off for the order whose
     * status the letter flow is changing right now, untouched otherwise.
     *
     * @param bool  $enabled
     * @param mixed $object  The e-mail's order, when it has one.
     * @return bool
     */
    public static function hold_back_email( $enabled, $object = null ) {
        if ( self::$quiet_order_id && is_object( $object ) && method_exists( $object, 'get_id' ) && (int) $object->get_id() === self::$quiet_order_id ) {
            return false;
        }
        return $enabled;
    }

    /**
     * Letter progress steps (shared by email + My Account).
     */
    public static function progress_steps() {
        return array(
            'label_created'    => 'Label Created',
            'in_transit'       => 'Mailed',
            'out_for_delivery' => 'At Local Post Office',
            'likely_delivered' => 'Likely Delivered',
        );
    }

    /**
     * Step index for a letter status.
     */
    public static function progress_index( $status ) {
        $map = array(
            'label_created'    => 0,
            'in_transit'       => 1,
            'out_for_delivery' => 2,
            'likely_delivered' => 3,
        );
        return isset( $map[ $status ] ) ? $map[ $status ] : -1;
    }

    /**
     * Letter progress bar for email — same look as FST_Email::render_progress_bar().
     */
    public static function render_progress_bar( $status ) {
        $current = self::progress_index( $status );
        $accent  = FST_Carrier::get_status_color( $status );

        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin: 16px 0 24px;"><tr>';
        $i    = 0;
        foreach ( self::progress_steps() as $label ) {
            $done  = $i <= $current;
            $dot   = $done ? $accent : '#e0e0e0';
            $html .= '<td width="25%" align="center" style="padding: 0 4px;">';
            $html .= '<div style="width: 18px; height: 18px; border-radius: 50%; background: ' . $dot . '; border: 2px solid ' . $dot . '; margin: 0 auto 6px;"></div>';
            $html .= '<div style="font-size: 11px; color: ' . ( $done ? '#333' : '#bbb' ) . '; font-weight: ' . ( $done ? '600' : '400' ) . ';">' . esc_html( $label ) . '</div>';
            $html .= '</td>';
            $i++;
        }
        return $html . '</tr></table>';
    }

    /* ------------------------------------------------------------------
     * Cron: polling + flags
     * ---------------------------------------------------------------- */

    /**
     * Runs on the shared fst_poll_shipments action.
     */
    public static function run_cron() {
        self::poll_due_letters();
        self::check_flags();
        self::count_due_delivered();
    }

    /* ------------------------------------------------------------------
     * "Delivered" for a letter: N hours after its final local scan, or,
     * with no such scan, 10 days (a setting) after it was mailed
     * ---------------------------------------------------------------- */

    /**
     * Days after Mark mailed a letter with no final local scan counts as
     * delivered: the Letters setting, whole days, 3 to 60; 10 when it was
     * never saved or is not a number.
     *
     * @return int
     */
    public static function no_scan_delivered_days() {
        $saved = self::setting( 'delivered_no_scan_days' );
        if ( ! is_numeric( $saved ) || (int) $saved < 1 ) {
            return self::NO_SCAN_DELIVERED_DAYS;
        }
        return max( self::NO_SCAN_DELIVERED_MIN, min( self::NO_SCAN_DELIVERED_MAX, (int) $saved ) );
    }

    /**
     * Hours after the final local scan a letter counts as delivered: the
     * Letters setting "likely delivered after N hours" (24 by default), so
     * the "should be in your mailbox" e-mail and the order's completion
     * follow one number.
     *
     * @return int
     */
    public static function complete_after_hours() {
        $hours = (int) self::setting( 'likely_delivered_hours' );
        return $hours >= 1 ? $hours : self::COMPLETE_AFTER_HOURS;
    }

    /**
     * When a letter counts as delivered: its final local scan + N hours.
     *
     * @param string $final_scan_at Site-time MySQL datetime ('' / null = none).
     * @return string Site-time MySQL datetime, '' when there is no final scan.
     */
    public static function complete_at( $final_scan_at ) {
        $t = self::to_time( $final_scan_at );
        return $t ? gmdate( 'Y-m-d H:i:s', $t + self::complete_after_hours() * HOUR_IN_SECONDS ) : '';
    }

    /**
     * When a letter counts as delivered (pure), '' for never:
     *   - forwarded / returned (Exception), not mailed, or voided: never;
     *   - a final local scan (the sort at the customer's own post office;
     *     the status is then At local post office / Likely delivered):
     *     N hours after it (complete_at());
     *   - mailed but never scanned there (USPS scans off, or sorted by
     *     hand): 10 days after it was mailed (no_scan_delivered_days()) —
     *     only for the letter in use, not one that was resent because it
     *     got lost.
     *
     * @param string $status        The letter's shipment status.
     * @param string $final_scan_at Site-time MySQL datetime, '' for none.
     * @param string $mailed_at     Site-time MySQL datetime, '' for not mailed.
     * @param string $state         The letter's state (active / resent / voided).
     * @return string Site-time MySQL datetime or ''.
     */
    public static function delivered_at( $status, $final_scan_at, $mailed_at = '', $state = 'active' ) {
        $status = (string) $status;
        if ( 'voided' === $state || ! in_array( $status, array( 'in_transit', 'out_for_delivery', 'likely_delivered' ), true ) ) {
            return '';
        }
        if ( self::to_time( $final_scan_at ) ) {
            return in_array( $status, self::DELIVERYISH_STATUSES, true ) ? self::complete_at( $final_scan_at ) : '';
        }
        $mailed = self::to_time( $mailed_at );
        if ( $mailed && 'active' === $state ) {
            return gmdate( 'Y-m-d H:i:s', $mailed + self::no_scan_delivered_days() * DAY_IN_SECONDS );
        }
        return '';
    }

    /**
     * Whether a letter counts as delivered now (pure) — see delivered_at().
     *
     * @param string $status        The letter's shipment status.
     * @param string $final_scan_at Site-time MySQL datetime.
     * @param string $now           Site-time MySQL datetime.
     * @param string $mailed_at     Site-time MySQL datetime ('' = not mailed).
     * @param string $state         The letter's state.
     * @return bool
     */
    public static function counts_as_delivered( $status, $final_scan_at, $now, $mailed_at = '', $state = 'active' ) {
        $at = self::delivered_at( $status, $final_scan_at, $mailed_at, $state );
        return '' !== $at && self::to_time( $now ) >= self::to_time( $at );
    }

    /**
     * Whether a letter shipment row counts as delivered now (reads its letter).
     *
     * @param object $shipment usps_letter shipment row.
     * @param string $now      Site-time MySQL datetime; default now.
     * @return bool
     */
    public static function shipment_counts_as_delivered( $shipment, $now = '' ) {
        if ( ! self::is_letter_shipment( $shipment ) ) {
            return false;
        }
        $letter = self::get_by_shipment( (int) $shipment->id );
        if ( ! $letter ) {
            return false;
        }
        return self::counts_as_delivered(
            $shipment->status,
            isset( $letter->final_scan_at ) ? $letter->final_scan_at : '',
            $now ? $now : current_time( 'mysql' ),
            isset( $letter->mailed_at ) ? $letter->mailed_at : '',
            isset( $letter->state ) ? $letter->state : 'active'
        );
    }

    /**
     * How a letter stands for its order's delivery (reads its letter row):
     *   delivered  it counts as delivered now;
     *   pending    the letter in use (state active) that does not count
     *              yet — not mailed, in the mail, forwarded / returned;
     *   none       not a letter, no letter row, or a letter replaced by a
     *              Resend that never counted.
     *
     * @param object $shipment usps_letter shipment row.
     * @param string $now      Site-time MySQL datetime; default now.
     * @return string
     */
    public static function shipment_delivery_state( $shipment, $now = '' ) {
        if ( ! self::is_letter_shipment( $shipment ) ) {
            return 'none';
        }
        $letter = self::get_by_shipment( (int) $shipment->id );
        if ( ! $letter ) {
            return 'none';
        }
        $state = isset( $letter->state ) ? $letter->state : 'active';
        if ( self::counts_as_delivered(
            $shipment->status,
            isset( $letter->final_scan_at ) ? $letter->final_scan_at : '',
            $now ? $now : current_time( 'mysql' ),
            isset( $letter->mailed_at ) ? $letter->mailed_at : '',
            $state
        ) ) {
            return 'delivered';
        }
        // Counted once, delivered for good: a timing setting changed
        // since, or a scan that showed up late, must not take it back —
        // cron counts a letter once, so nothing would complete the order
        // afterwards. A forward / return scan (Exception) still does.
        if ( 'active' === $state && ! empty( $letter->delivered_counted_at )
            && in_array( $shipment->status, array( 'in_transit', 'out_for_delivery', 'likely_delivered' ), true ) ) {
            return 'delivered';
        }
        return 'active' === $state ? 'pending' : 'none';
    }

    /**
     * The sticker lines of an order that still wait for a letter to be
     * MADE: the order is flagged "sticker goes by letter" (FisHotel
     * Misc), has sticker lines, and no letter is on it yet. Such lines
     * are not delivered by a box that happens to list them (a supplier's
     * package added with every line ticked): the sticker is not in that
     * box. FST_Tracker::is_order_fully_delivered() reads this.
     *
     * Orders placed before the letters arrived on this site (option
     * `fst_letters_since`, set by the DB upgrade) keep the old rule:
     * their sticker may have been mailed by hand already.
     *
     * @param WC_Order $order
     * @return int[] Item ids; empty when nothing waits.
     */
    public static function lines_waiting_for_a_letter( $order ) {
        if ( ! $order || ! $order->get_meta( self::STICKER_META ) || self::order_has_letter( $order ) ) {
            return array();
        }
        $since   = (int) get_option( 'fst_letters_since', 0 );
        $created = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
        if ( $since > 0 && is_object( $created ) && method_exists( $created, 'getTimestamp' ) && $created->getTimestamp() < $since ) {
            return array();
        }
        return self::sticker_line_item_ids( $order );
    }

    /**
     * The letter box's line while no letter is made on an order that
     * waits for one (pure).
     *
     * @param int[]  $waiting      lines_waiting_for_a_letter().
     * @param string $order_status The order's status.
     * @return string
     */
    public static function no_letter_line( array $waiting, $order_status ) {
        if ( ! $waiting || in_array( $order_status, array( 'completed', 'refunded', 'cancelled', 'failed' ), true ) ) {
            return '';
        }
        return 'The order can only complete after this sticker letter is mailed.';
    }

    /**
     * What the rest of the order (everything that is not this order's
     * letters) still needs before the order can complete — for the letter
     * box:
     *   false      a line has no shipment yet (the medication's tracking
     *              number is not on the order);
     *   'package'  every line has a shipment, a package is not delivered yet;
     *   true       nothing: sticker-only, or the packages are delivered.
     *
     * @param WC_Order $order
     * @return bool|string
     */
    public static function rest_of_order( $order ) {
        if ( ! self::order_fully_covered( $order ) ) {
            return false;
        }
        foreach ( FST_Shipment::get_by_order( $order->get_id() ) as $row ) {
            if ( ! self::is_letter_shipment( $row ) && 'delivered' !== $row->status ) {
                return 'package';
            }
        }
        return true;
    }

    /**
     * The letter box's line for a letter that is not mailed yet (pure).
     *
     * @param bool   $printed      Its label was printed.
     * @param string $order_status The order's status.
     * @param bool   $covered      Every line of the order has a shipment.
     * @param string $contents     The letter's contents word.
     * @return string '' before the first print.
     */
    public static function unmailed_line( $printed, $order_status, $covered, $contents = 'sticker' ) {
        if ( ! $printed ) {
            return '';
        }
        if ( 'processing' === $order_status && ! $covered ) {
            $what = self::contents_phrase( (object) array( 'contents' => $contents ) );
            return ucfirst( $what ) . ' printed. The order will be marked Shipped when the rest of the order has a tracking number.';
        }
        if ( 'completed' === $order_status ) {
            return 'Click Mark mailed once it is in the mail: the customer is told then.';
        }
        return 'Click Mark mailed once it is in the mail: the customer is told then, and the order can only complete after that.';
    }

    /**
     * The letter box's line, e.g. "Final local scan 11-30-26 2:14 PM (post
     * office time) — completes 12-01-26 2:14 PM", or, with no scan there,
     * "No scan at the customer's post office yet — completes 12-10-26
     * 2:14 PM (10 days after it was mailed)".
     *
     * The scan time is the post office's own clock (IV-MTR gives local
     * times); the 24 hours are counted on it as it is.
     *
     * @param string      $final_scan_at Site-time MySQL datetime ('' = none).
     * @param string      $now           Site-time MySQL datetime.
     * @param bool        $auto_complete Auto-Complete Orders is on.
     * @param string      $mailed_at     Site-time MySQL datetime ('' = not mailed).
     * @param bool|string $rest          rest_of_order(): true = nothing else is
     *                                   outstanding; 'package' = a package is still on
     *                                   its way; false = a line has no shipment yet.
     * @param bool        $order_done    The order is Completed already (a Resend
     *                                   afterwards): the line says when the letter
     *                                   counts, nothing about the order.
     * @return string '' when the letter is neither scanned there nor mailed.
     */
    public static function completion_line( $final_scan_at, $now, $auto_complete, $mailed_at = '', $rest = true, $order_done = false ) {
        $fmt = static function ( $mysql ) {
            return gmdate( 'm-d-y g:i A', self::to_time( $mysql ) );
        };
        if ( self::to_time( $final_scan_at ) ) {
            $at   = self::complete_at( $final_scan_at );
            $line = 'Final local scan ' . $fmt( $final_scan_at ) . ' (post office time) — ';
            $tail = '';
        } elseif ( self::to_time( $mailed_at ) ) {
            $at   = self::delivered_at( 'in_transit', '', $mailed_at, 'active' );
            $line = 'No scan at the customer\'s post office yet — ';
            $tail = sprintf( ' (%d days after it was mailed)', self::no_scan_delivered_days() );
        } else {
            return '';
        }

        // What the order still waits for besides this letter.
        $waits = '';
        if ( $auto_complete && 'package' === $rest ) {
            $waits = '. The order completes when the package is delivered too.';
        } elseif ( $auto_complete && false === $rest ) {
            $waits = '. The order completes once the rest of the order has a tracking number and is delivered.';
        }

        if ( $order_done ) {
            return $line . ( self::to_time( $now ) >= self::to_time( $at ) ? 'counted' : 'counts' ) . ' as delivered ' . $fmt( $at ) . $tail;
        }
        if ( self::to_time( $now ) >= self::to_time( $at ) ) {
            return $line . 'counted as delivered ' . $fmt( $at ) . $tail . $waits;
        }
        if ( ! $auto_complete ) {
            return $line . 'counts as delivered ' . $fmt( $at ) . $tail . ' (Auto-Complete Orders is off)';
        }
        if ( '' !== $waits ) {
            return $line . 'counts as delivered ' . $fmt( $at ) . $tail . $waits;
        }
        return $line . 'completes ' . $fmt( $at ) . $tail;
    }

    /**
     * A site-time MySQL datetime as a number (read as UTC, so the hours
     * are plain wall-clock hours of the site's own clock).
     */
    private static function to_time( $mysql ) {
        $mysql = trim( (string) $mysql );
        if ( '' === $mysql || 0 === strpos( $mysql, '0000-00-00' ) ) {
            return 0;
        }
        $t = strtotime( $mysql . ' UTC' );
        return false === $t ? 0 : $t;
    }

    /**
     * Cron: every letter that has just come to count as delivered (N hours
     * after its final local scan, or 10 days after mailing with no such
     * scan) is counted once (delivered_counted_at), and its order gets the
     * Auto-Complete check.
     */
    public static function count_due_delivered() {
        global $wpdb;
        $letters   = self::table();
        $shipments = FST_Shipment::table();
        $now_t     = self::to_time( current_time( 'mysql' ) );
        $cutoff    = gmdate( 'Y-m-d H:i:s', $now_t - self::complete_after_hours() * HOUR_IN_SECONDS );
        $mailed_by = gmdate( 'Y-m-d H:i:s', $now_t - self::no_scan_delivered_days() * DAY_IN_SECONDS );

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT l.* FROM {$letters} l INNER JOIN {$shipments} s ON s.id = l.shipment_id
             WHERE l.state != 'voided' AND l.delivered_counted_at IS NULL
             AND (
                 ( l.final_scan_at IS NOT NULL AND l.final_scan_at <= %s
                   AND s.status IN ('out_for_delivery','likely_delivered') )
                 OR ( l.final_scan_at IS NULL AND l.state = 'active'
                   AND l.mailed_at IS NOT NULL AND l.mailed_at <= %s
                   AND s.status IN ('in_transit','out_for_delivery','likely_delivered') )
             )
             ORDER BY l.id ASC LIMIT 100",
            $cutoff,
            $mailed_by
        ) );
        foreach ( (array) $rows as $row ) {
            self::count_delivered( $row );
        }
    }

    /**
     * Why a letter counts as delivered, for order notes.
     *
     * @param object $letter
     * @return string
     */
    public static function delivered_reason( $letter ) {
        if ( $letter && self::to_time( isset( $letter->final_scan_at ) ? $letter->final_scan_at : '' ) ) {
            return sprintf( '%d hours after its final local scan', self::complete_after_hours() );
        }
        return sprintf( '%d days after it was mailed, with no scan at the customer\'s post office', self::no_scan_delivered_days() );
    }

    /**
     * One letter: if it counts as delivered now, keep the moment and run
     * the Auto-Complete check on its order.
     *
     * @param object $letter Letter row.
     * @return string not_yet | completed | partial | off | status | closed | no_order
     */
    public static function count_delivered( $letter ) {
        $shipment = $letter ? FST_Shipment::get( (int) $letter->shipment_id ) : null;
        if ( ! $shipment ) {
            return 'not_yet';
        }
        $final  = isset( $letter->final_scan_at ) ? $letter->final_scan_at : '';
        $mailed = isset( $letter->mailed_at ) ? $letter->mailed_at : '';
        $state  = isset( $letter->state ) ? $letter->state : 'active';
        if ( ! self::counts_as_delivered( $shipment->status, $final, current_time( 'mysql' ), $mailed, $state ) ) {
            return 'not_yet';
        }

        $why = self::delivered_reason( $letter );
        if ( empty( $letter->delivered_counted_at ) ) {
            self::update( $letter->id, array( 'delivered_counted_at' => self::delivered_at( $shipment->status, $final, $mailed, $state ) ) );
            self::log( sprintf( 'Letter %d (order %d) counts as delivered: %s.', (int) $letter->id, (int) $letter->order_id, $why ) );
        }

        $tracker = ( function_exists( 'FST' ) && FST() && isset( FST()->tracker ) && FST()->tracker ) ? FST()->tracker : new FST_Tracker();
        return $tracker->maybe_complete_for_letter( $shipment, $why );
    }

    /**
     * Letter shipments due for an IV-MTR poll.
     *
     * Cadence: unmailed labels every 6 h (to auto-detect mailing) for up to
     * 30 days; mailed letters every polling interval; after 30 days daily;
     * after 120 days (USPS keeps scans 120 days) never.
     *
     * @return array Shipment rows.
     */
    public static function get_due_for_poll( $limit = 50 ) {
        global $wpdb;

        $shipments = FST_Shipment::table();
        $letters   = self::table();
        $interval  = max( 15, (int) ( (int) get_option( 'fst_polling_interval', 3600 ) / 60 ) );
        $now       = current_time( 'mysql' );

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT s.* FROM {$shipments} s
             INNER JOIN {$letters} l ON l.shipment_id = s.id AND l.state != 'voided'
             WHERE s.carrier = %s
             AND s.status IN ('label_created','in_transit','out_for_delivery')
             AND (
                 ( s.status = 'label_created' AND l.created_at > DATE_SUB(%s, INTERVAL 30 DAY)
                   AND ( s.last_checked IS NULL OR s.last_checked < DATE_SUB(%s, INTERVAL 6 HOUR) ) )
                 OR ( s.status != 'label_created' AND DATEDIFF(%s, COALESCE(l.mailed_at, s.created_at)) <= 30
                   AND ( s.last_checked IS NULL OR s.last_checked < DATE_SUB(%s, INTERVAL %d MINUTE) ) )
                 OR ( s.status != 'label_created' AND DATEDIFF(%s, COALESCE(l.mailed_at, s.created_at)) > 30
                   AND DATEDIFF(%s, COALESCE(l.mailed_at, s.created_at)) <= 120
                   AND ( s.last_checked IS NULL OR s.last_checked < DATE_SUB(%s, INTERVAL 1 DAY) ) )
             )
             ORDER BY s.last_checked ASC
             LIMIT %d",
            self::CARRIER,
            $now, $now,
            $now, $now, $interval,
            $now, $now, $now,
            $limit
        ) );
    }

    /**
     * Poll due letters through the normal tracker (FST_Tracker::poll_shipment →
     * FST_Carrier_USPS_Letter::track → IV-MTR).
     */
    public static function poll_due_letters() {
        $carrier = new FST_Carrier_USPS_Letter();
        if ( ! $carrier->has_credentials() ) {
            return; // IV-MTR not set up yet — letters still work with manual "Mark mailed".
        }

        $due = self::get_due_for_poll();
        if ( empty( $due ) ) {
            return;
        }

        self::log( sprintf( 'IV-MTR poll cycle: %d letter(s) due', count( $due ) ), 'debug' );

        $tracker = FST()->tracker ? FST()->tracker : new FST_Tracker();
        foreach ( $due as $shipment ) {
            $result = $tracker->poll_shipment( $shipment );
            if ( ! is_wp_error( $result ) ) {
                continue;
            }
            $code = (string) $result->get_error_code();
            if ( 0 !== strpos( $code, 'fst_ivmtr_' ) ) {
                continue; // About this one letter only.
            }
            // A login / access problem is the same for every letter: stop
            // here (one password login per run at most), and when USPS
            // refused the login or the access, switch scans off until the
            // owner tests the connection again.
            if ( in_array( $code, array( 'fst_ivmtr_auth', 'fst_ivmtr_forbidden' ), true ) ) {
                FST_IVMTR::mark_broken( $result );
            }
            self::log( sprintf( 'IV-MTR poll cycle stopped after letter shipment %d: %s', (int) $shipment->id, $result->get_error_message() ), 'warning' );
            break;
        }
    }

    /**
     * Raise admin flags:
     *  - no_scan: mailed N days ago (default 5) and still zero scans.
     *  - stale:   N days (default 14) after mailing with no delivery-ish status.
     * (A third flag, exception, is raised by handle_status_change() the
     * moment USPS forwards or returns a letter.)
     * Flags are admin-only. Customers never hear about them.
     *
     * Only while IV-MTR is set up and verified (FST_IVMTR::is_ready()), and
     * only for letters IV-MTR has been asked about (last_checked set).
     */
    public static function check_flags() {
        global $wpdb;

        // "No scans" means something only when IV-MTR is working and has been
        // asked about the letter. Without it every mailed letter would be
        // flagged and offered for a needless resend.
        if ( ! class_exists( 'FST_IVMTR' ) || ! FST_IVMTR::is_ready() ) {
            return;
        }

        $s        = self::get_settings();
        $no_scan  = max( 1, (int) $s['no_scan_days'] );
        $stale    = max( 1, (int) $s['stale_days'] );
        $now      = current_time( 'mysql' );
        $letters  = self::table();
        $ship     = FST_Shipment::table();

        // 14-day stale (takes priority over no_scan).
        $stale_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT l.* FROM {$letters} l INNER JOIN {$ship} s ON s.id = l.shipment_id
             WHERE l.state = 'active' AND l.mailed_at IS NOT NULL
             AND s.last_checked IS NOT NULL
             AND l.mailed_at < DATE_SUB(%s, INTERVAL %d DAY)
             AND s.status NOT IN ('out_for_delivery','likely_delivered')
             AND l.flag NOT IN ('stale','exception')",
            $now,
            $stale
        ) );
        foreach ( $stale_rows as $row ) {
            self::raise_flag( $row, 'stale', sprintf( 'No scan at the customer\'s post office %d days after mailing.', $stale ) );
        }

        // 5-day no-scan.
        $no_scan_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT l.* FROM {$letters} l INNER JOIN {$ship} s ON s.id = l.shipment_id
             WHERE l.state = 'active' AND l.mailed_at IS NOT NULL
             AND s.last_checked IS NOT NULL
             AND l.mailed_at < DATE_SUB(%s, INTERVAL %d DAY)
             AND l.scan_count = 0
             AND l.flag = ''",
            $now,
            $no_scan
        ) );
        foreach ( $no_scan_rows as $row ) {
            self::raise_flag( $row, 'no_scan', sprintf( 'No USPS scans %d days after mailing. It may have been sorted by hand, which gets no scans.', $no_scan ) );
        }
    }

    /**
     * Set a flag, note it on the order, optionally email the admin.
     */
    private static function raise_flag( $letter, $flag, $message ) {
        self::update( $letter->id, array(
            'flag'           => $flag,
            'flagged_at'     => current_time( 'mysql' ),
            'flag_dismissed' => 0,
        ) );

        self::log( sprintf( 'Letter %d (order %d) flagged %s: %s', $letter->id, $letter->order_id, $flag, $message ), 'warning' );

        $order = wc_get_order( $letter->order_id );
        if ( $order ) {
            $order->add_order_note( 'ShipTracker letter flag: ' . $message, false );
        }

        if ( 'yes' === self::setting( 'email_admin_flags' ) && $order ) {
            $subject = sprintf( '[ShipTracker] Letter for order #%s needs a look', $order->get_order_number() );
            $body    = sprintf(
                "%s\n\nOrder: #%s (%s)\nIMb: %s\nMailed: %s\n\n%s",
                $message,
                $order->get_order_number(),
                $order->get_formatted_billing_full_name(),
                $letter->imb,
                $letter->mailed_at,
                $order->get_edit_order_url()
            );
            wp_mail( get_option( 'admin_email' ), $subject, $body );
        }
    }

    /**
     * Active, undismissed flags for the admin notice.
     *
     * @return array Letter rows.
     */
    public static function get_open_flags() {
        global $wpdb;
        return $wpdb->get_results(
            'SELECT l.* FROM ' . self::table() . ' l INNER JOIN ' . FST_Shipment::table() . " s ON s.id = l.shipment_id
             WHERE l.state = 'active' AND l.flag != '' AND l.flag_dismissed = 0 ORDER BY l.flagged_at ASC LIMIT 50"
        );
    }

    /* ------------------------------------------------------------------
     * Privacy
     * ---------------------------------------------------------------- */

    /**
     * Add the letters eraser to Tools > Erase Personal Data.
     *
     * @param array $erasers
     * @return array
     */
    public static function register_eraser( $erasers ) {
        $erasers = is_array( $erasers ) ? $erasers : array();
        $erasers['fishotel-shiptracker-letters'] = array(
            'eraser_friendly_name' => 'ShipTracker letter addresses',
            'callback'             => array( __CLASS__, 'privacy_erase' ),
        );
        return $erasers;
    }

    /**
     * Eraser callback: blank the address kept on the letters of every order
     * billed to this e-mail address. The barcode, dates and scan counts
     * stay (they say nothing about the person).
     *
     * @param string $email
     * @param int    $page
     * @return array WordPress eraser response.
     */
    public static function privacy_erase( $email, $page = 1 ) {
        $order_ids = array();
        if ( is_email( $email ) && function_exists( 'wc_get_orders' ) ) {
            $order_ids = wc_get_orders( array(
                'billing_email' => $email,
                'limit'         => -1,
                'return'        => 'ids',
                'status'        => 'any',
                'type'          => 'shop_order',
            ) );
        }
        $erased = self::erase_recipients( (array) $order_ids );

        return array(
            'items_removed'  => $erased > 0,
            'items_retained' => false,
            'messages'       => $erased > 0 ? array( sprintf( 'Removed the address from %d USPS letter record(s).', $erased ) ) : array(),
            'done'           => true,
        );
    }

    /**
     * Blank the recipient address of the letters of these orders.
     *
     * @param int[] $order_ids
     * @return int Letter rows changed.
     */
    public static function erase_recipients( array $order_ids ) {
        global $wpdb;
        $order_ids = array_values( array_unique( array_filter( array_map( 'absint', $order_ids ) ) ) );
        if ( empty( $order_ids ) ) {
            return 0;
        }
        $changed = $wpdb->query(
            'UPDATE ' . self::table() . " SET recipient = '', address_message = '' WHERE order_id IN (" . implode( ',', $order_ids ) . ") AND ( recipient != '' OR address_message != '' )"
        );
        if ( $changed ) {
            self::log( sprintf( 'Privacy eraser: address removed from %d letter record(s) (orders %s).', (int) $changed, implode( ', ', $order_ids ) ), 'notice' );
        }
        return (int) $changed;
    }

    /**
     * Record scan stats on the letter (called by the carrier after each poll).
     *
     * @param string $imb
     * @param array  $scans Normalized scans (oldest first).
     */
    public static function record_scans( $imb, array $scans ) {
        global $wpdb;
        $letter = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE imb = %s AND state != 'voided' ORDER BY id DESC LIMIT 1",
            $imb
        ) );
        if ( ! $letter ) {
            return;
        }

        $data = array( 'scan_count' => count( $scans ) );
        if ( ! empty( $scans ) ) {
            $data['first_scan_at'] = $scans[0]['event_time'];
            $data['last_scan_at']  = $scans[ count( $scans ) - 1 ]['event_time'];
            // The final local scan (the 24 hours to "delivered" start here):
            // the latest scan once the letter reached its local post
            // office; none after a forward / return scan.
            $final                 = FST_Carrier_USPS_Letter::final_scan_time( $scans );
            $data['final_scan_at'] = '' === $final ? null : $final;
            // A no_scan flag clears itself once scans appear.
            if ( 'no_scan' === $letter->flag ) {
                $data['flag'] = '';
            }
        }
        self::update( $letter->id, $data );
    }
}
