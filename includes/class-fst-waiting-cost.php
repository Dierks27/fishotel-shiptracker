<?php
/**
 * A shipping cost that waits for its tracking number.
 *
 * Some boxes are packed and shipped by a supplier: the shop learns what the
 * shipping costs when it places the order there, and gets the tracking
 * number days later (or two, when part of the order follows on backorder).
 * The cost is kept on the ORDER until a box takes it: adding tracking with
 * `use_waiting_cost` (FST_Order::add_tracking()) or "use the waiting cost"
 * on a box with no cost yet (FST_Order::set_label_cost()) moves it onto the
 * box, where it is an ordinary label cost; the order then has nothing
 * waiting and a second box can get a cost of its own.
 *
 * Only an amount and where it was bought: no size, weight or materials (the
 * supplier packs the box). Stored as order meta through WooCommerce's order
 * API, like FST_Ship_Mode, so it works with and without HPOS. A cost that
 * only waits is in no report total; the Analytics page lists it apart.
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Waiting_Cost {

    /** Order meta: the amount ("12.50"), the source ('' = none), when and by whom. */
    const META_COST   = '_fst_waiting_cost';
    const META_SOURCE = '_fst_waiting_cost_source';
    const META_DATE   = '_fst_waiting_cost_date';
    const META_BY     = '_fst_waiting_cost_by';

    /**
     * Order meta on the order a cost waited on: the boxes that took one, so
     * removing such a box can bring its cost back to wait. A list of
     * { tracking_number, label_cost, label_source }.
     */
    const META_TAKEN = '_fst_waiting_cost_boxes';

    /** Orders listed by name on the Analytics page; the rest are counted. */
    const REPORT_LIST_MAX = 20;

    /**
     * Read the arguments of a change — pure apart from the saved label
     * sources (passed in, or read).
     *
     * @param array      $args    label_cost (required key: an amount of 0 or more in any spelling
     *                            a box's cost accepts; '' / null = remove), label_source (optional).
     * @param array|null $sources FST_Settings::get_label_sources() shape; null reads the saved list.
     * @return array|WP_Error label_cost ("12.50" or null = remove), label_source (string or null),
     *                        or `fst_invalid_label_cost`.
     */
    public static function normalize_args( array $args, $sources = null ) {
        if ( ! array_key_exists( 'label_cost', $args ) ) {
            return new WP_Error( 'fst_invalid_label_cost', 'Send label_cost: an amount of 0 or more, or empty to remove the waiting cost.' );
        }

        $cost = FST_Label_Cost::parse_money( $args['label_cost'] );
        if ( is_wp_error( $cost ) ) {
            return $cost;
        }

        return array(
            'label_cost'   => $cost,
            'label_source' => array_key_exists( 'label_source', $args ) ? FST_Label_Cost::parse_source( $args['label_source'], $sources ) : null,
        );
    }

    /**
     * Whether a flag such as use_waiting_cost says yes: true, 1, "1",
     * "true", "yes" or "on" (any case, spaces ignored).
     *
     * @param mixed $value
     * @return bool
     */
    public static function is_truthy( $value ) {
        if ( true === $value || 1 === $value ) {
            return true;
        }
        if ( ! is_string( $value ) ) {
            return false;
        }
        return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
    }

    /**
     * What waits on an order.
     *
     * @param WC_Order|int $order
     * @return array|null label_cost ("12.50"), label_source (string or null), date
     *                    ("2026-12-16 10:15:00" or null), by (user id) — or null when
     *                    nothing waits (a stored value that is not an amount counts as nothing).
     */
    public static function get( $order ) {
        if ( ! is_object( $order ) ) {
            $order = wc_get_order( absint( $order ) );
        }
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
            return null;
        }

        $raw = $order->get_meta( self::META_COST );
        if ( ! is_scalar( $raw ) || '' === trim( (string) $raw ) ) {
            return null;
        }
        $cost = FST_Label_Cost::parse_money( (string) $raw );
        if ( null === $cost || is_wp_error( $cost ) ) {
            return null;
        }

        $source = (string) $order->get_meta( self::META_SOURCE );
        $date   = (string) $order->get_meta( self::META_DATE );

        return array(
            'label_cost'   => $cost,
            'label_source' => '' !== $source ? $source : null,
            'date'         => '' !== $date ? $date : null,
            'by'           => absint( $order->get_meta( self::META_BY ) ),
        );
    }

    /**
     * Public contract: what the theme's Shipments box reads, and the
     * `waiting_cost` of GET /fst/v1/order/{id}/shipments and of the
     * service results. Same keys as get().
     *
     * @param WC_Order|int $order
     * @return array|null
     */
    public static function describe( $order ) {
        return self::get( $order );
    }

    /** How long a request waits for an order's lock, in seconds. */
    const LOCK_WAIT = 5;

    /**
     * The name of an order's lock: the table prefix and the order id,
     * within MySQL's 64 characters.
     *
     * @param int $order_id
     * @return string
     */
    public static function lock_name( $order_id ) {
        global $wpdb;
        $name = 'fst_waiting_cost_' . $wpdb->prefix . absint( $order_id );
        if ( strlen( $name ) > 64 ) {
            $name = 'fst_waiting_cost_' . substr( md5( $wpdb->prefix ), 0, 12 ) . '_' . absint( $order_id );
        }
        return $name;
    }

    /**
     * Take the lock of an order. Every operation that reads and then writes
     * a waiting cost holds it (set, change, remove; a box taking the cost;
     * a removed box bringing it back), so two requests on one order run one
     * after the other. Let it go with unlock(), in a finally block.
     *
     * @param int $order_id The order that holds (or would hold) the cost.
     * @return bool|WP_Error true = held; false = the database gives no named
     *                       locks (go on without one: the claim still keeps a
     *                       cost off two boxes); WP_Error fst_order_busy (409)
     *                       when another request held it for LOCK_WAIT seconds.
     */
    public static function lock( $order_id ) {
        $got = self::lock_statement( 'get', $order_id );
        if ( null === $got ) {
            self::log_no_locks();
            return false;
        }
        if ( 1 !== (int) $got ) {
            return new WP_Error( 'fst_order_busy', 'This order is being changed in another window. Try again in a moment.', array( 'status' => 409 ) );
        }
        return true;
    }

    /**
     * Let go of an order's lock taken with lock().
     *
     * @param int $order_id
     */
    public static function unlock( $order_id ) {
        self::lock_statement( 'let go', $order_id );
    }

    /**
     * Run $work holding the lock of an order, and let it go however $work
     * ends (an answer, an error, an exception).
     *
     * @param int      $order_id
     * @param callable $work
     * @return mixed What $work returned, or WP_Error fst_order_busy (then $work did not run).
     */
    public static function locked( $order_id, callable $work ) {
        $lock = self::lock( $order_id );
        if ( is_wp_error( $lock ) ) {
            return $lock;
        }
        try {
            return $work();
        } finally {
            if ( $lock ) {
                self::unlock( $order_id );
            }
        }
    }

    /**
     * The two statements of the lock: MySQL's named lock through $wpdb.
     * A statement is used here because the order stores' meta methods
     * cannot make one request wait for another. GET_LOCK waits up to
     * LOCK_WAIT seconds and answers 1 (held), 0 (not in time) or NULL (an
     * error); the database frees the lock by itself when the connection
     * ends, so a PHP request that stops half way never leaves it held.
     *
     * @param string $what     'get' or 'let go'.
     * @param int    $order_id
     * @return string|null The statement's answer.
     */
    private static function lock_statement( $what, $order_id ) {
        global $wpdb;
        if ( 'get' === $what ) {
            return $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::lock_name( $order_id ), self::LOCK_WAIT ) );
        }
        return $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name( $order_id ) ) );
    }

    /** One line in the WooCommerce log, once per request: the database gave no named lock. */
    private static function log_no_locks() {
        static $logged = false;
        if ( $logged || ! function_exists( 'wc_get_logger' ) ) {
            return;
        }
        $logged = true;
        wc_get_logger()->warning( 'The database gave no named lock for a waiting shipping cost, so the change went on without one.', array( 'source' => 'shiptracker' ) );
    }

    /**
     * An order read again from the database (its meta past WooCommerce's
     * caches), for a decision made under its lock.
     *
     * @param int $order_id
     * @return WC_Order|false
     */
    public static function fresh( $order_id ) {
        $order = wc_get_order( absint( $order_id ) );
        if ( $order ) {
            self::reload( $order );
        }
        return $order;
    }

    /**
     * Store a waiting cost on an order read fresh under its lock, through
     * the order object (WooCommerce's own save, with its copy between the
     * posts and the HPOS tables): a change of the cost that waits, or a
     * first save. An unchanged amount and source write nothing and keep
     * the day they were saved and who saved them.
     *
     * @param WC_Order    $order
     * @param string      $cost   Normalised amount.
     * @param string|null $source Normalised source.
     * @return array|null What was written (get() shape), or null when nothing changed.
     */
    public static function write( $order, $cost, $source ) {
        $before = self::get( $order );
        if ( $before && $before['label_cost'] === $cost && $before['label_source'] === $source ) {
            return null;
        }

        $now = array(
            'label_cost'   => $cost,
            'label_source' => $source,
            'date'         => current_time( 'mysql' ),
            'by'           => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
        );
        $order->update_meta_data( self::META_COST, $cost );
        $order->update_meta_data( self::META_SOURCE, null === $source ? '' : $source );
        $order->update_meta_data( self::META_DATE, $now['date'] );
        $order->update_meta_data( self::META_BY, $now['by'] );
        $order->save();
        return $now;
    }

    /** Whether the HPOS tables are the active order store. */
    private static function hpos() {
        return class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /**
     * Read the order's meta again from the store (with HPOS, past its cache).
     *
     * @param WC_Order $order
     */
    private static function reload( $order ) {
        if ( self::hpos() && method_exists( $order, 'get_data_store' ) ) {
            $order->get_data_store()->clear_cached_data( array( $order->get_id() ) );
        }
        if ( method_exists( $order, 'read_meta_data' ) ) {
            $order->read_meta_data( true );
        }
    }

    /**
     * Remove whatever waits on an order.
     *
     * @param WC_Order $order
     */
    public static function clear( $order ) {
        foreach ( array( self::META_COST, self::META_SOURCE, self::META_DATE, self::META_BY ) as $key ) {
            $order->delete_meta_data( $key );
        }
        $order->save();
    }

    /**
     * Claim the waiting cost of $order for one box: only one request can
     * have it, however close together two come (two tabs, a double click).
     * Callers hold the order's lock and pass the order read fresh (fresh());
     * the claim keeps a cost off two boxes on a database without named
     * locks too.
     *
     * The claim is the delete of the `_fst_waiting_cost` meta row by its id
     * in the active order store, and the request whose delete removed the
     * row has it (see delete_meta_row()). The other three keys are then
     * removed through the order object and saved, which also clears
     * WooCommerce's caches of the order. A request that loses gets null and
     * writes nothing.
     *
     * @param WC_Order $order
     * @return array|null get() result as it was claimed, or null (nothing waits / taken by another request).
     */
    public static function claim( $order ) {
        $waiting = self::get( $order );
        if ( ! $waiting || ! method_exists( $order, 'get_meta_data' ) ) {
            return null;
        }

        $won = false;
        foreach ( $order->get_meta_data() as $meta ) {
            if ( self::META_COST === $meta->key && ! empty( $meta->id ) && self::delete_meta_row( $order, $meta ) ) {
                $won = true;
            }
        }
        if ( ! $won ) {
            // Another request has it. Read the order's meta again from the
            // database: this request's copy (and WooCommerce's cache of it)
            // still shows the cost, and the answer must not say it waits.
            self::reload( $order );
            return null;
        }

        // The cost row is gone; deleting it again through the object is a
        // delete of nothing, and keeps a later save() of this object from
        // writing it back.
        self::clear( $order );

        return $waiting;
    }

    /**
     * Delete one order meta row by its id and say whether this request
     * removed it. This is the one place the order store is reached past
     * WC_Order::save_meta_data(), which does the same delete but drops its
     * answer, and the answer is the claim.
     *
     * HPOS: the order data store's delete_meta() — WooCommerce's own DELETE
     * by meta id on wc_orders_meta, true only when a row went; it also keeps
     * the posts copy in step when compatibility mode is on and clears the
     * order caches. Posts store: delete_metadata_by_mid(), which is exactly
     * what WooCommerce's posts order store calls for this delete; true only
     * when its DELETE removed the row.
     *
     * @param WC_Order $order
     * @param object   $meta  WC_Meta_Data (id, key, value).
     * @return bool
     */
    private static function delete_meta_row( $order, $meta ) {
        if ( self::hpos() ) {
            $store = $order->get_data_store();
            return (bool) $store->delete_meta( $order, (object) array( 'id' => (int) $meta->id, 'key' => $meta->key, 'value' => $meta->value ) );
        }

        return (bool) delete_metadata_by_mid( 'post', (int) $meta->id );
    }

    /**
     * Put a claimed cost back exactly as it was (amount, source, date and
     * who): the box it was meant for could not be written.
     *
     * @param WC_Order $order
     * @param array    $waiting claim() result.
     */
    public static function put_back( $order, array $waiting ) {
        $order->update_meta_data( self::META_COST, $waiting['label_cost'] );
        $order->update_meta_data( self::META_SOURCE, null === $waiting['label_source'] ? '' : $waiting['label_source'] );
        $order->update_meta_data( self::META_DATE, null === $waiting['date'] ? '' : $waiting['date'] );
        $order->update_meta_data( self::META_BY, (int) $waiting['by'] );
        $order->save();
    }

    /**
     * Note on the order a cost waited on that the box of $tracking_number
     * took it, so removing that box can bring it back.
     *
     * @param WC_Order $order
     * @param string   $tracking_number
     * @param array    $waiting What waited (claim() result).
     */
    public static function remember_box( $order, $tracking_number, array $waiting ) {
        $list   = self::forget_from( self::taken_list( $order ), $tracking_number );
        $list[] = array(
            'tracking_number' => (string) $tracking_number,
            'label_cost'      => $waiting['label_cost'],
            'label_source'    => $waiting['label_source'],
        );
        $order->update_meta_data( self::META_TAKEN, $list );
        $order->save();
    }

    /**
     * Whether the box of $tracking_number took a waiting cost of $order.
     *
     * @param WC_Order $order
     * @param string   $tracking_number
     * @return bool
     */
    public static function box_took_cost( $order, $tracking_number ) {
        return count( self::forget_from( self::taken_list( $order ), $tracking_number ) ) !== count( self::taken_list( $order ) );
    }

    /**
     * The orders whose META_TAKEN list may name the box of $tracking_number:
     * found by meta through wc_get_orders() (either order store), a LIKE on
     * the stored list. Each one is still to be checked with box_took_cost().
     *
     * @param string $tracking_number
     * @return int[]
     */
    public static function orders_remembering_box( $tracking_number ) {
        $tracking_number = (string) $tracking_number;
        if ( '' === $tracking_number ) {
            return array();
        }
        $order_ids = wc_get_orders( array(
            'meta_key'     => self::META_TAKEN,
            'meta_value'   => $tracking_number,
            'meta_compare' => 'LIKE',
            'limit'        => -1,
            'return'       => 'ids',
            'status'       => 'any',
        ) );
        return array_values( array_unique( array_map( 'absint', (array) $order_ids ) ) );
    }

    /**
     * Forget that the box of $tracking_number took a waiting cost of $order.
     *
     * @param WC_Order $order
     * @param string   $tracking_number
     */
    public static function forget_box( $order, $tracking_number ) {
        $list = self::forget_from( self::taken_list( $order ), $tracking_number );
        if ( empty( $list ) ) {
            $order->delete_meta_data( self::META_TAKEN );
        } else {
            $order->update_meta_data( self::META_TAKEN, $list );
        }
        $order->save();
    }

    /**
     * The META_TAKEN list of an order (entries that are not readable left out).
     *
     * @param WC_Order $order
     * @return array[]
     */
    private static function taken_list( $order ) {
        $list = $order->get_meta( self::META_TAKEN );
        if ( ! is_array( $list ) ) {
            return array();
        }
        return array_values( array_filter( $list, function ( $entry ) {
            return is_array( $entry ) && isset( $entry['tracking_number'] );
        } ) );
    }

    /**
     * A list without the entries of one tracking number (letter case ignored).
     *
     * @param array[] $list
     * @param string  $tracking_number
     * @return array[]
     */
    private static function forget_from( array $list, $tracking_number ) {
        $key = FST_Label_Cost::box_key( $tracking_number );
        return array_values( array_filter( $list, function ( $entry ) use ( $key ) {
            return FST_Label_Cost::box_key( $entry['tracking_number'] ) !== $key;
        } ) );
    }

    /**
     * "$12.50 (EverythingAquatic)" for an order note.
     *
     * @param array $waiting get() result.
     * @return string
     */
    public static function note_text( array $waiting ) {
        return '$' . $waiting['label_cost'] . ( null !== $waiting['label_source'] ? ' (' . $waiting['label_source'] . ')' : '' );
    }

    /**
     * A stored date ("2026-12-16 10:15:00") as the shop reads dates:
     * "12-16-26". Digits are moved as text.
     *
     * @param string|null $date
     * @return string '' when there is none.
     */
    public static function show_date( $date ) {
        $date = (string) $date;
        if ( ! preg_match( '/^(\d{2})(\d{2})-(\d{2})-(\d{2})/', $date, $m ) ) {
            return '';
        }
        return $m[3] . '-' . $m[4] . '-' . $m[2];
    }

    /**
     * Every order with a waiting cost, for the Analytics page. Found by meta
     * through wc_get_orders() (either order store), each one read again.
     *
     * @return array[] [ { order_id, number, url, label_cost, label_source, date } ]
     */
    public static function get_waiting_orders() {
        $order_ids = wc_get_orders( array(
            'meta_key'     => self::META_COST,
            'meta_compare' => 'EXISTS',
            'limit'        => -1,
            'return'       => 'ids',
            'status'       => 'any',
        ) );

        $entries = array();
        foreach ( (array) $order_ids as $order_id ) {
            $order   = wc_get_order( $order_id );
            $waiting = $order ? self::get( $order ) : null;
            if ( ! $waiting ) {
                continue;
            }
            $entries[] = array(
                'order_id'     => (int) $order->get_id(),
                'number'       => (string) $order->get_order_number(),
                'url'          => $order->get_edit_order_url(),
                'label_cost'   => $waiting['label_cost'],
                'label_source' => $waiting['label_source'],
                'date'         => $waiting['date'],
            );
        }

        return $entries;
    }

    /**
     * The Analytics block — pure: how many orders, the total, and the
     * oldest first (the first REPORT_LIST_MAX listed, the rest counted).
     *
     * @param array $entries get_waiting_orders() rows.
     * @return array orders, total ("17.85"), list (rows, oldest first), more (not listed).
     */
    public static function build_report( array $entries ) {
        usort( $entries, array( __CLASS__, 'compare_entries' ) );

        $cents = 0;
        foreach ( $entries as $entry ) {
            $cents += FST_Label_Cost::to_cents( $entry['label_cost'] );
        }

        return array(
            'orders' => count( $entries ),
            'total'  => FST_Label_Cost::from_cents( $cents ),
            'list'   => array_slice( $entries, 0, self::REPORT_LIST_MAX ),
            'more'   => max( 0, count( $entries ) - self::REPORT_LIST_MAX ),
        );
    }

    /**
     * usort callback: oldest first, then by order id.
     */
    private static function compare_entries( $a, $b ) {
        $by_date = strcmp( (string) $a['date'], (string) $b['date'] );
        return 0 !== $by_date ? $by_date : $a['order_id'] - $b['order_id'];
    }
}
