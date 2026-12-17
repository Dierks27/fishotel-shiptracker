<?php
/**
 * Shared set-up for the plain-PHP tests (tests/label-cost-*.php,
 * tests/supplies-*.php, tests/ship-mode-test.php).
 *
 * No WordPress, WooCommerce or MySQL: the WordPress functions the plugin
 * classes touch are stubbed, `$wpdb` is an in-memory fake that understands
 * the few query shapes FST_Shipment and FST_Supplies use, and WC_Order is a
 * minimal double.
 *
 * @package FisHotel_ShipTracker
 */

if ( 'cli' !== PHP_SAPI ) {
    echo "Run this from the command line.\n";
    exit( 1 );
}

// Satisfy the `defined( 'ABSPATH' ) || exit;` guards in the plugin files.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}

// ---------------------------------------------------------------------------
// WordPress stubs.
// ---------------------------------------------------------------------------

/** @var array Options returned by get_option() during a test. */
$fst_test_options = array();

/** @var string What current_time( 'mysql' ) returns; tests move it forward. */
$fst_test_now = '2026-11-02 09:00:00';

/** @var array order id => WC_Order double returned by wc_get_order(). */
$fst_test_orders = array();

/** @var array filter name => callable( $value, ...$args ) run by apply_filters(). */
$fst_test_filters = array();

/** @var array product id => object with get_image_id(); a product id not listed is a deleted product. */
$fst_test_products = array();

/** @var int What get_current_user_id() returns. */
$fst_test_user_id = 7;

function absint( $maybeint ) {
    return abs( (int) $maybeint );
}

function sanitize_text_field( $str ) {
    $str = (string) $str;
    $str = strip_tags( $str );
    $str = preg_replace( '/[\r\n\t ]+/', ' ', $str );
    return trim( $str );
}

function get_option( $option, $default = false ) {
    global $fst_test_options;
    return array_key_exists( $option, $fst_test_options ) ? $fst_test_options[ $option ] : $default;
}

function __( $text, $domain = 'default' ) {
    return $text;
}

function is_wp_error( $thing ) {
    return $thing instanceof WP_Error;
}

function add_action() {
    return true;
}

function add_filter() {
    return true;
}

/** @var array Every do_action() call: array( hook, array of arguments ). */
$fst_test_actions = array();

/** @var array hook => callable run by do_action() with its arguments, so a test can look at that moment. */
$fst_test_action_callbacks = array();

if ( ! function_exists( 'do_action' ) ) {
    function do_action( $hook, ...$args ) {
        global $fst_test_actions, $fst_test_action_callbacks;
        $fst_test_actions[] = array( $hook, $args );
        if ( isset( $fst_test_action_callbacks[ $hook ] ) ) {
            fst_test_call_hook( $fst_test_action_callbacks[ $hook ], $args );
        }
    }
}

/**
 * The do_action() calls of one hook, oldest first: a list of argument lists.
 */
function fst_test_actions_of( $hook ) {
    global $fst_test_actions;
    $calls = array();
    foreach ( $fst_test_actions as $call ) {
        if ( $call[0] === $hook ) {
            $calls[] = $call[1];
        }
    }
    return $calls;
}

function wp_parse_args( $args, $defaults = array() ) {
    return array_merge( $defaults, (array) $args );
}

function wp_json_encode( $data ) {
    return json_encode( $data );
}

function current_time( $type ) {
    global $fst_test_now;
    return 'mysql' === $type ? $fst_test_now : substr( $fst_test_now, 0, 10 );
}

/**
 * @var bool When true, every wc_get_order() call hands out its own copy of
 * the order (FST_Test_Order_Copy) over the one stored order in
 * $fst_test_orders, as two requests each read the order from the database.
 */
$fst_test_order_copies = false;

/**
 * @var array|null With copies: the orders one simulated request has read
 * (WooCommerce's order cache of that request — the same copy again, until
 * the request reads its meta again), or null outside a request: a fresh
 * copy on every call.
 */
$fst_test_request_cache = null;

function wc_get_order( $order_id ) {
    global $fst_test_orders, $fst_test_order_copies, $fst_test_request_cache;
    if ( ! is_scalar( $order_id ) || ! isset( $fst_test_orders[ (int) $order_id ] ) ) {
        return false;
    }
    if ( ! $fst_test_order_copies ) {
        return $fst_test_orders[ (int) $order_id ];
    }
    if ( null === $fst_test_request_cache ) {
        return new FST_Test_Order_Copy( $fst_test_orders[ (int) $order_id ] );
    }
    if ( ! isset( $fst_test_request_cache[ (int) $order_id ] ) ) {
        $fst_test_request_cache[ (int) $order_id ] = new FST_Test_Order_Copy( $fst_test_orders[ (int) $order_id ] );
    }
    return $fst_test_request_cache[ (int) $order_id ];
}

/**
 * Run $call as one request of its own: its own order cache, which a
 * request run inside it (another tab) does not share.
 *
 * @return mixed What $call returned.
 */
function fst_test_as_request( callable $call ) {
    global $fst_test_request_cache, $fst_test_session, $fst_test_last_session;
    $outer                  = $fst_test_request_cache;
    $outer_session          = $fst_test_session;
    $fst_test_request_cache = array();
    $fst_test_session       = 'request' . ( ++$fst_test_last_session );
    try {
        return $call();
    } finally {
        $fst_test_request_cache = $outer;
        $fst_test_session       = $outer_session;
    }
}

/**
 * The shapes the plugin uses, as ids: orders whose meta_key equals
 * meta_value, (meta_compare EXISTS) orders that have meta_key at all, or
 * (meta_compare LIKE) orders whose stored meta_key value contains
 * meta_value, letter case ignored, as MySQL's LIKE on the serialized value.
 */
function wc_get_orders( $args ) {
    global $fst_test_orders;
    $ids     = array();
    $compare = isset( $args['meta_compare'] ) ? $args['meta_compare'] : '=';
    foreach ( $fst_test_orders as $order_id => $order ) {
        if ( 'LIKE' === $compare ) {
            $stored = $order->has_meta( $args['meta_key'] ) ? $order->get_meta( $args['meta_key'] ) : null;
            $match  = null !== $stored && false !== stripos( is_scalar( $stored ) ? (string) $stored : serialize( $stored ), (string) $args['meta_value'] );
        } else {
            $match = 'EXISTS' === $compare ? $order->has_meta( $args['meta_key'] ) : (string) $order->get_meta( $args['meta_key'] ) === (string) $args['meta_value'];
        }
        if ( $match ) {
            $ids[] = $order_id;
        }
    }
    return $ids;
}

function apply_filters( $hook, $value, ...$args ) {
    global $fst_test_filters;
    return isset( $fst_test_filters[ $hook ] ) ? call_user_func_array( $fst_test_filters[ $hook ], array_merge( array( $value ), $args ) ) : $value;
}

function get_current_user_id() {
    global $fst_test_user_id;
    return $fst_test_user_id;
}

function wp_unslash( $value ) {
    return $value;
}

/**
 * The order form's nonce: only the literal "valid" passes.
 */
function wp_verify_nonce( $nonce, $action = -1 ) {
    return 'valid' === $nonce ? 1 : false;
}

class WP_Error {
    private $code;
    private $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code    = $code;
        $this->message = $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }
}

// ---------------------------------------------------------------------------
// WooCommerce doubles — just what FST_Order::add_tracking() calls.
// ---------------------------------------------------------------------------

class FST_Test_Order_Item {
    private $quantity;
    private $meta;
    private $product_id;
    private $variation_id;
    private $name;

    public function __construct( $quantity = 1, array $meta = array(), $product_id = 0, $variation_id = 0, $name = 'Item' ) {
        $this->quantity     = $quantity;
        $this->meta         = $meta;
        $this->product_id   = (int) $product_id;
        $this->variation_id = (int) $variation_id;
        $this->name         = (string) $name;
    }

    public function get_meta( $key, $single = true ) {
        return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
    }

    public function get_product_id() {
        return $this->product_id;
    }

    public function get_variation_id() {
        return $this->variation_id;
    }

    public function get_name() {
        return $this->name;
    }

    public function get_quantity() {
        return $this->quantity;
    }

    /**
     * The product as it is today: an entry of $fst_test_products (product
     * id => object with get_image_id()), or false for a deleted product.
     */
    public function get_product() {
        global $fst_test_products;
        return isset( $fst_test_products[ $this->product_id ] ) ? $fst_test_products[ $this->product_id ] : false;
    }
}

class WC_Order {
    private $id;
    private $item_ids;
    private $meta;
    private $status;
    public $notes = array();

    /** @var array item id => quantity, for items that are not a single fish. */
    public $quantities = array();

    /** @var int How often save() ran. */
    public $saves = 0;

    /** @var string[] Keys a copy's save() added a row for while a row of that key was stored (a second row in a real store). */
    public $second_rows = array();

    /** @var array item id => item meta (e.g. the Sticker giveaway's `_fh_sticker`). */
    public $item_meta = array();

    /** @var array item id => array( product id, variation id ). */
    public $item_products = array();

    /** @var array item id => the line's name as on the order. */
    public $item_names = array();

    /** @var string The customer's first name and e-mail address. */
    public $billing_first_name = '';
    public $billing_email      = '';

    /** @var callable|null Called by save() with the order, so a test can look at the moment a status change is saved. */
    public static $on_save = null;

    public function get_billing_first_name() {
        return $this->billing_first_name;
    }

    public function get_billing_email() {
        return $this->billing_email;
    }

    public function get_formatted_billing_full_name() {
        return trim( $this->billing_first_name . ' Example' );
    }

    public function get_edit_order_url() {
        return 'https://shop.example/wp-admin/post.php?post=' . $this->id . '&action=edit';
    }

    public function __construct( $id, array $item_ids = array(), array $meta = array(), $status = 'processing' ) {
        $this->id       = (int) $id;
        $this->item_ids = $item_ids;
        $this->meta     = $meta;
        $this->status   = $status;
        foreach ( array_keys( $meta ) as $key ) {
            $this->meta_ids[ $key ] = self::$next_meta_id++;
        }
    }

    /** @var array meta key => the id of its stored row (as WC_Meta_Data carries it). */
    private $meta_ids = array();

    /** @var int The next meta row id, shared by every order (like an auto-increment column). */
    public static $next_meta_id = 1;

    public function update_meta_data( $key, $value ) {
        $this->meta[ $key ] = $value;
        if ( ! isset( $this->meta_ids[ $key ] ) ) {
            $this->meta_ids[ $key ] = self::$next_meta_id++;
        }
    }

    public function delete_meta_data( $key ) {
        unset( $this->meta[ $key ], $this->meta_ids[ $key ] );
    }

    /** WC_Data::add_meta_data(): a new row (with $unique, the old rows of the key go). */
    public function add_meta_data( $key, $value, $unique = false ) {
        unset( $this->meta_ids[ $key ] );
        $this->update_meta_data( $key, $value );
    }

    /**
     * The stored order, as a copy's save() reaches it: add a row (its new
     * id), update the row with this id (false when it is gone: nothing is
     * written, as WooCommerce's UPDATE of a missing meta id), the rows.
     */
    public function fst_test_add_row( $key, $value ) {
        if ( array_key_exists( $key, $this->meta ) ) {
            // A real store would now hold two rows of this key.
            $this->second_rows[] = $key;
        }
        $this->meta[ $key ]     = $value;
        $this->meta_ids[ $key ] = self::$next_meta_id++;
        return $this->meta_ids[ $key ];
    }

    public function fst_test_update_row( $meta_id, $key, $value ) {
        if ( ! isset( $this->meta_ids[ $key ] ) || $this->meta_ids[ $key ] !== (int) $meta_id ) {
            return false;
        }
        $this->meta[ $key ] = $value;
        return true;
    }

    /**
     * An UPDATE of the row with this id, answered as the order stores
     * answer it (MySQL's rows changed): true only when the row is there
     * and its value is different; false when it is gone (nothing written)
     * or already holds this value.
     */
    public function fst_test_change_row( $meta_id, $key, $value ) {
        if ( ! isset( $this->meta_ids[ $key ] ) || $this->meta_ids[ $key ] !== (int) $meta_id ) {
            return false;
        }
        if ( $this->meta[ $key ] === $value ) {
            return false;
        }
        $this->meta[ $key ] = $value;
        return true;
    }

    /** The stored rows as the order stores' read_meta() gives them. */
    public function fst_test_rows() {
        $rows = array();
        foreach ( $this->meta as $key => $value ) {
            $rows[] = (object) array( 'meta_id' => isset( $this->meta_ids[ $key ] ) ? $this->meta_ids[ $key ] : 0, 'meta_key' => $key, 'meta_value' => $value );
        }
        return $rows;
    }

    /**
     * The meta as WooCommerce hands it out: objects with id, key, value.
     *
     * @return object[]
     */
    public function get_meta_data() {
        $list = array();
        foreach ( $this->meta as $key => $value ) {
            $list[] = (object) array( 'id' => isset( $this->meta_ids[ $key ] ) ? $this->meta_ids[ $key ] : 0, 'key' => $key, 'value' => $value );
        }
        return $list;
    }

    /** @var int How often the meta was read again from the store (read_meta_data( true )). */
    public $meta_reads = 0;

    /** WC_Data::read_meta_data(): this double's meta is the store, so only counted. */
    public function read_meta_data( $force_read = false ) {
        $this->meta_reads++;
    }

    /** The order store double (used with HPOS on). */
    public function get_data_store() {
        return new FST_Test_Order_Store();
    }

    /**
     * Delete the stored meta row with this id, as one DELETE would: true
     * when a row went, false when there was none (another request had it).
     *
     * @param int $meta_id
     * @return bool
     */
    public function fst_test_delete_row( $meta_id ) {
        $key = array_search( (int) $meta_id, $this->meta_ids, true );
        if ( false === $key ) {
            return false;
        }
        unset( $this->meta[ $key ], $this->meta_ids[ $key ] );
        return true;
    }

    public function get_id() {
        return $this->id;
    }

    public function get_order_number() {
        return (string) $this->id;
    }

    public function get_meta( $key ) {
        return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
    }

    /** Whether the order has a meta row under $key (what a meta EXISTS query finds). */
    public function has_meta( $key ) {
        return array_key_exists( $key, $this->meta );
    }

    /** @var string What the customer paid for shipping, and how much of it was refunded. */
    public $shipping_total    = '0.00';
    public $shipping_refunded = 0;

    public function get_shipping_total() {
        return $this->shipping_total;
    }

    public function get_total_shipping_refunded() {
        return $this->shipping_refunded;
    }

    public function get_items() {
        $items = array();
        foreach ( $this->item_ids as $item_id ) {
            $items[ $item_id ] = new FST_Test_Order_Item(
                isset( $this->quantities[ $item_id ] ) ? $this->quantities[ $item_id ] : 1,
                isset( $this->item_meta[ $item_id ] ) ? $this->item_meta[ $item_id ] : array(),
                isset( $this->item_products[ $item_id ] ) ? $this->item_products[ $item_id ][0] : 0,
                isset( $this->item_products[ $item_id ] ) ? $this->item_products[ $item_id ][1] : 0,
                isset( $this->item_names[ $item_id ] ) ? $this->item_names[ $item_id ] : 'Item'
            );
        }
        return $items;
    }

    public function get_status() {
        return $this->status;
    }

    public function set_status( $status, $note = '' ) {
        $this->status = $status;
        if ( '' !== $note ) {
            $this->status_notes[] = $note;
        }
    }

    /** @var string[] The notes passed with set_status() / update_status(). */
    public $status_notes = array();

    public function update_status( $status, $note = '' ) {
        $this->set_status( $status, $note );
        $this->save();
        return true;
    }

    public function has_status( $statuses ) {
        return in_array( $this->status, (array) $statuses, true );
    }

    public function add_order_note( $note, $is_customer_note = false ) {
        $this->notes[] = $note;
    }

    public function save() {
        $this->saves++;
        if ( self::$on_save ) {
            call_user_func( self::$on_save, $this );
        }
        return $this->id;
    }
}

/** @var bool Whether the HPOS order tables are the active store (Automattic\WooCommerce\Utilities\OrderUtil stub). */
$fst_test_hpos = false;

/** @var callable|null Run once just before a meta row is deleted by id: "another request" between a read and its claim. */
$fst_test_before_row_delete = null;

/** @var array Every delete of a meta row by id: array( 'cpt' | 'hpos', meta id ). */
$fst_test_row_deletes = array();

/** Run the one-shot $fst_test_before_row_delete callback, if one is set. */
function fst_test_run_before_row_delete() {
    global $fst_test_before_row_delete;
    if ( $fst_test_before_row_delete ) {
        $callback                   = $fst_test_before_row_delete;
        $fst_test_before_row_delete = null;
        fst_test_call_hook( $callback );
    }
}

/**
 * WordPress's delete_metadata_by_mid() for the posts store: true when the
 * row was there and is gone.
 */
function delete_metadata_by_mid( $meta_type, $meta_id ) {
    global $fst_test_orders, $fst_test_row_deletes;
    fst_test_run_before_row_delete();
    $fst_test_row_deletes[] = array( 'cpt', (int) $meta_id );
    foreach ( $fst_test_orders as $order ) {
        if ( $order->fst_test_delete_row( $meta_id ) ) {
            return true;
        }
    }
    return false;
}

/** @var callable|null Run once just before an order store reads an order's meta rows (read_meta()). */
$fst_test_before_meta_read = null;

/** @var callable|null Run once just after an order store read an order's meta rows (read_meta()). */
$fst_test_after_meta_read = null;

/** @var callable|null Run once just before / just after a meta row is updated by id (the store's update_meta(), update_metadata_by_mid()). */
$fst_test_before_row_update = null;
$fst_test_after_row_update  = null;

/** @var array Every update of a meta row by id: array( 'cpt' | 'hpos', meta id, answer ). */
$fst_test_row_updates = array();

/** Run a one-shot callback held in a global, if one is set. */
function fst_test_run_once( $name ) {
    if ( ! empty( $GLOBALS[ $name ] ) ) {
        $callback         = $GLOBALS[ $name ];
        $GLOBALS[ $name ] = null;
        fst_test_call_hook( $callback );
    }
}

/**
 * Update one stored meta row by id, as the order stores do: the answer is
 * whether a row was changed. Without copies ($fst_test_order_copies off)
 * the order object IS the stored order, so its update_meta_data() has
 * already written the value: the answer is then whether the row is there.
 */
function fst_test_update_row_by_id( $kind, $stored, $meta_id, $key, $value ) {
    global $fst_test_orders, $fst_test_row_updates, $fst_test_order_copies;
    fst_test_run_once( 'fst_test_before_row_update' );
    $answer = false;
    foreach ( null === $stored ? $fst_test_orders : array( $stored ) as $order ) {
        if ( ! $fst_test_order_copies && $order->fst_test_update_row( $meta_id, $key, $value ) ) {
            $answer = true;
            break;
        }
        if ( $fst_test_order_copies && $order->fst_test_change_row( $meta_id, $key, $value ) ) {
            $answer = true;
            break;
        }
    }
    $fst_test_row_updates[] = array( $kind, (int) $meta_id, $answer );
    fst_test_run_once( 'fst_test_after_row_update' );
    return $answer;
}

/**
 * WordPress's update_metadata_by_mid() for the posts store: true when the
 * row was there and its value changed, false otherwise.
 */
function update_metadata_by_mid( $meta_type, $meta_id, $meta_value, $meta_key = false ) {
    return fst_test_update_row_by_id( 'cpt', null, $meta_id, $meta_key, $meta_value );
}

/** @var callable|null Run once when a copy of an order (FST_Test_Order_Copy) starts to save its meta. */
$fst_test_before_meta_save = null;

/** @var callable|null Run once when a copy of an order hands out its meta list (get_meta_data()): between a read and a claim. */
$fst_test_on_get_meta_data = null;

/** @var array Every read_meta() of an order store: the order id. And every clear_cached_data(): the ids. */
$fst_test_meta_reads   = array();
$fst_test_cache_clears = array();

/**
 * The order data store (the posts store's and the HPOS store's methods the
 * plugin calls): delete_meta() answers whether a row went; read_meta()
 * reads the stored rows (meta_id, meta_key, meta_value); clear_cached_data().
 */
class FST_Test_Order_Store {
    public function delete_meta( &$order, $meta ) {
        global $fst_test_row_deletes;
        fst_test_run_before_row_delete();
        $fst_test_row_deletes[] = array( 'hpos', (int) $meta->id );
        return $order->fst_test_delete_row( $meta->id );
    }

    public function read_meta( &$order ) {
        global $fst_test_before_meta_read, $fst_test_meta_reads;
        if ( $fst_test_before_meta_read ) {
            $callback                  = $fst_test_before_meta_read;
            $fst_test_before_meta_read = null;
            fst_test_call_hook( $callback );
        }
        $stored                = $order instanceof FST_Test_Order_Copy ? $order->store : $order;
        $fst_test_meta_reads[] = $stored->get_id();
        $rows                  = $stored->fst_test_rows();
        fst_test_run_once( 'fst_test_after_meta_read' );
        return $rows;
    }

    /** The HPOS store's update_meta(): true only when a row was changed. */
    public function update_meta( &$order, $meta ) {
        $stored = $order instanceof FST_Test_Order_Copy ? $order->store : $order;
        return fst_test_update_row_by_id( 'hpos', $stored, $meta->id, $meta->key, $meta->value );
    }

    public function clear_cached_data( array $order_ids ) {
        global $fst_test_cache_clears;
        $fst_test_cache_clears[] = $order_ids;
        return array_fill_keys( $order_ids, true );
    }
}

/**
 * One request's copy of an order: its meta is read from the stored order
 * when the copy is made and on read_meta_data(), and written back only by
 * save() — row by row by meta id, as WC_Data::save_meta_data() does (an
 * update of a row that is gone writes nothing). Everything else (items,
 * notes, status) is the stored order's.
 */
class FST_Test_Order_Copy extends WC_Order {
    /** @var WC_Order The stored order. */
    public $store;

    /** @var array[] id, key, value, state ('' / 'changed' / 'deleted'); id 0 = not stored yet. */
    private $rows = array();

    public function __construct( WC_Order $store ) {
        $this->store = $store;
        $this->load();
    }

    private function load() {
        $this->rows = array();
        foreach ( $this->store->get_meta_data() as $meta ) {
            $this->rows[] = array( 'id' => (int) $meta->id, 'key' => $meta->key, 'value' => $meta->value, 'state' => '' );
        }
    }

    public function read_meta_data( $force_read = false ) {
        $this->meta_reads++;
        $this->store->meta_reads++;
        $this->load();
    }

    public function get_meta( $key ) {
        foreach ( $this->rows as $row ) {
            if ( $row['key'] === $key && 'deleted' !== $row['state'] ) {
                return $row['value'];
            }
        }
        return '';
    }

    public function has_meta( $key ) {
        foreach ( $this->rows as $row ) {
            if ( $row['key'] === $key && 'deleted' !== $row['state'] ) {
                return true;
            }
        }
        return false;
    }

    public function get_meta_data() {
        global $fst_test_on_get_meta_data;
        if ( $fst_test_on_get_meta_data ) {
            $callback                  = $fst_test_on_get_meta_data;
            $fst_test_on_get_meta_data = null;
            fst_test_call_hook( $callback );
        }
        $list = array();
        foreach ( $this->rows as $row ) {
            if ( 'deleted' !== $row['state'] ) {
                $list[] = (object) array( 'id' => $row['id'], 'key' => $row['key'], 'value' => $row['value'] );
            }
        }
        return $list;
    }

    public function update_meta_data( $key, $value ) {
        foreach ( $this->rows as $i => $row ) {
            if ( $row['key'] === $key && 'deleted' !== $row['state'] ) {
                $this->rows[ $i ]['value'] = $value;
                if ( $row['id'] ) {
                    $this->rows[ $i ]['state'] = 'changed';
                }
                return;
            }
        }
        $this->rows[] = array( 'id' => 0, 'key' => $key, 'value' => $value, 'state' => '' );
    }

    public function delete_meta_data( $key ) {
        foreach ( $this->rows as $i => $row ) {
            if ( $row['key'] === $key ) {
                if ( $row['id'] ) {
                    $this->rows[ $i ]['state'] = 'deleted';
                } else {
                    unset( $this->rows[ $i ] );
                }
            }
        }
    }

    public function add_meta_data( $key, $value, $unique = false ) {
        if ( $unique ) {
            $this->delete_meta_data( $key );
        }
        $this->rows[] = array( 'id' => 0, 'key' => $key, 'value' => $value, 'state' => '' );
    }

    public function fst_test_delete_row( $meta_id ) {
        return $this->store->fst_test_delete_row( $meta_id );
    }

    public function save() {
        global $fst_test_before_meta_save;
        if ( $fst_test_before_meta_save ) {
            $callback                  = $fst_test_before_meta_save;
            $fst_test_before_meta_save = null;
            fst_test_call_hook( $callback );
        }
        foreach ( $this->rows as $i => $row ) {
            if ( 'deleted' === $row['state'] ) {
                $this->store->fst_test_delete_row( $row['id'] );
                unset( $this->rows[ $i ] );
            } elseif ( ! $row['id'] ) {
                $this->rows[ $i ]['id'] = $this->store->fst_test_add_row( $row['key'], $row['value'] );
            } elseif ( 'changed' === $row['state'] ) {
                $this->store->fst_test_update_row( $row['id'], $row['key'], $row['value'] );
                $this->rows[ $i ]['state'] = '';
            }
        }
        return $this->store->save();
    }

    public function get_id() {
        return $this->store->get_id();
    }

    public function get_order_number() {
        return $this->store->get_order_number();
    }

    public function get_items() {
        return $this->store->get_items();
    }

    public function get_status() {
        return $this->store->get_status();
    }

    public function set_status( $status, $note = '' ) {
        $this->store->set_status( $status, $note );
    }

    public function update_status( $status, $note = '' ) {
        return $this->store->update_status( $status, $note );
    }

    public function has_status( $statuses ) {
        return $this->store->has_status( $statuses );
    }

    public function add_order_note( $note, $is_customer_note = false ) {
        $this->store->add_order_note( $note, $is_customer_note );
    }

    public function get_shipping_total() {
        return $this->store->get_shipping_total();
    }

    public function get_total_shipping_refunded() {
        return $this->store->get_total_shipping_refunded();
    }

    public function get_billing_first_name() {
        return $this->store->get_billing_first_name();
    }

    public function get_billing_email() {
        return $this->store->get_billing_email();
    }

    public function get_formatted_billing_full_name() {
        return $this->store->get_formatted_billing_full_name();
    }

    public function get_edit_order_url() {
        return $this->store->get_edit_order_url();
    }
}

require_once __DIR__ . '/order-util-stub.php';

// ---------------------------------------------------------------------------
// MySQL's named locks (GET_LOCK / RELEASE_LOCK), per database session.
// ---------------------------------------------------------------------------

/**
 * @var string The database session of the code running now: each request
 * run with fst_test_as_request() is one, a Fiber is one, the rest of a
 * test is 'main'.
 */
$fst_test_session      = 'main';
$fst_test_last_session = 0;

/**
 * @var string How GET_LOCK answers: 'serialize' (a lock another session
 * holds is waited for: a Fiber is suspended until it is free; code that is
 * not in a Fiber — a request run from a hook of another one — is run again
 * once the holder lets the lock go), 'busy' (the wait ran out: 0) or
 * 'none' (the database gives no named locks: NULL and an error).
 */
$fst_test_lock_mode = 'serialize';

/** @var array lock name => array( session, how often taken ). */
$fst_test_locks = array();

/** @var array Every GET_LOCK / RELEASE_LOCK: array( 'get' | 'release', name, session, answer ). */
$fst_test_lock_log = array();

/** @var int The most named locks one session held at once. */
$fst_test_lock_most_held = 0;

/** @var array lock name => callables to run once that lock is free (requests that waited). */
$fst_test_lock_waiting = array();

/** Thrown by GET_LOCK outside a Fiber when another session holds the lock. */
class FST_Test_Lock_Wait extends Exception {
    public $lock_name;
}

/** The session of the code running now. */
function fst_test_session_now() {
    if ( class_exists( 'Fiber' ) && Fiber::getCurrent() ) {
        return 'fiber' . spl_object_id( Fiber::getCurrent() );
    }
    return $GLOBALS['fst_test_session'];
}

/**
 * Run a hook's callback (another request coming in at that moment). When
 * that request has to wait for a named lock the running request holds, it
 * is run again as soon as the lock is free, as MySQL makes it wait.
 */
function fst_test_call_hook( $callback, array $args = array() ) {
    try {
        call_user_func_array( $callback, $args );
    } catch ( FST_Test_Lock_Wait $wait ) {
        $GLOBALS['fst_test_lock_waiting'][ $wait->lock_name ][] = function () use ( $callback, $args ) {
            fst_test_call_hook( $callback, $args );
        };
    }
}

/** Locks held by $session now. */
function fst_test_locks_held_by( $session ) {
    $held = 0;
    foreach ( $GLOBALS['fst_test_locks'] as $lock ) {
        if ( $lock[0] === $session ) {
            $held++;
        }
    }
    return $held;
}

/** SELECT GET_LOCK( name, timeout ): '1', '0' or null. */
function fst_test_get_lock( $name ) {
    global $fst_test_locks, $fst_test_lock_log, $fst_test_lock_mode, $fst_test_lock_most_held, $wpdb;
    $session = fst_test_session_now();
    if ( 'none' === $fst_test_lock_mode ) {
        $wpdb->last_error   = 'Named locks are not available on this server.';
        $fst_test_lock_log[] = array( 'get', $name, $session, null );
        return null;
    }
    if ( 'busy' === $fst_test_lock_mode ) {
        $fst_test_lock_log[] = array( 'get', $name, $session, '0' );
        return '0';
    }
    while ( isset( $fst_test_locks[ $name ] ) && $fst_test_locks[ $name ][0] !== $session ) {
        if ( ! ( class_exists( 'Fiber' ) && Fiber::getCurrent() ) ) {
            $wait            = new FST_Test_Lock_Wait( 'waits for ' . $name );
            $wait->lock_name = $name;
            throw $wait;
        }
        $GLOBALS['fst_test_fiber_waits_for'][ $session ] = $name;
        Fiber::suspend( 'lock-wait' );
        unset( $GLOBALS['fst_test_fiber_waits_for'][ $session ] );
    }
    if ( isset( $fst_test_locks[ $name ] ) ) {
        $fst_test_locks[ $name ][1]++;
    } else {
        $fst_test_locks[ $name ] = array( $session, 1 );
    }
    $fst_test_lock_most_held = max( $fst_test_lock_most_held, fst_test_locks_held_by( $session ) );
    $fst_test_lock_log[]     = array( 'get', $name, $session, '1' );
    return '1';
}

/** SELECT RELEASE_LOCK( name ): '1' (it was this session's), '0' (another's) or null (nobody's). */
function fst_test_release_lock( $name ) {
    global $fst_test_locks, $fst_test_lock_log, $fst_test_lock_waiting;
    $session = fst_test_session_now();
    if ( ! isset( $fst_test_locks[ $name ] ) ) {
        $fst_test_lock_log[] = array( 'release', $name, $session, null );
        return null;
    }
    if ( $fst_test_locks[ $name ][0] !== $session ) {
        $fst_test_lock_log[] = array( 'release', $name, $session, '0' );
        return '0';
    }
    if ( --$fst_test_locks[ $name ][1] <= 0 ) {
        unset( $fst_test_locks[ $name ] );
    }
    $fst_test_lock_log[] = array( 'release', $name, $session, '1' );
    while ( ! isset( $fst_test_locks[ $name ] ) && ! empty( $fst_test_lock_waiting[ $name ] ) ) {
        $next = array_shift( $fst_test_lock_waiting[ $name ] );
        $next();
    }
    return '1';
}

/** @var array Every line written to WooCommerce's logger: array( level, message, source ). */
$fst_test_log_lines = array();

function wc_get_logger() {
    return new class() {
        public function log( $level, $message, $context = array() ) {
            $GLOBALS['fst_test_log_lines'][] = array( $level, $message, isset( $context['source'] ) ? $context['source'] : '' );
        }
        public function warning( $message, $context = array() ) {
            $this->log( 'warning', $message, $context );
        }
        public function notice( $message, $context = array() ) {
            $this->log( 'notice', $message, $context );
        }
        public function info( $message, $context = array() ) {
            $this->log( 'info', $message, $context );
        }
    };
}

// ---------------------------------------------------------------------------
// In-memory $wpdb.
// ---------------------------------------------------------------------------

/**
 * Understands exactly what FST_Shipment and FST_Supplies need: insert /
 * update / delete by column => value, `SELECT * FROM t [WHERE a = x [AND
 * b = y | AND b != y]] [ORDER BY c ASC|DESC] [LIMIT n]`, and the stock sum `SELECT
 * supply_id, SUM(col) AS total FROM t WHERE supply_id > 0 GROUP BY
 * supply_id`. Any other query throws, so a test never passes on a query the
 * fake silently ignored. Text is compared without regard to letter case,
 * like MySQL's default collation.
 */
class FST_Test_WPDB {
    public $prefix    = 'wp_';
    public $insert_id = 0;

    /** @var string[] Every SELECT that ran, so a test can count them. */
    public $queries = array();

    /** @var array table => list of rows (column => value). */
    public $tables = array();

    /** Columns of wp_fst_shipments with their defaults, as in the activator. */
    private $shipment_defaults = array(
        'id'                  => 0,
        'order_id'            => 0,
        'tracking_number'     => '',
        'carrier'             => 'ups',
        'status'              => 'unknown',
        'status_detail'       => null,
        'ship_date'           => null,
        'est_delivery'        => null,
        'delivered_date'      => null,
        'last_checked'        => null,
        'last_event_at'       => null,
        'tracking_data'       => null,
        'line_item_ids'       => null,
        'easypost_tracker_id' => '',
        'tracker_provider'    => '',
        'check_count'         => 0,
        'label_cost'          => null,
        'box_weight'          => null,
        'box_dims'            => null,
        'label_source'        => null,
        'created_at'          => null,
        'updated_at'          => null,
    );

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $n = 0;
        return preg_replace_callback(
            '/%[ds]/',
            function ( $m ) use ( &$n, $args ) {
                $value = $args[ $n ];
                $n++;
                return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
            },
            $query
        );
    }

    public function insert( $table, $data, $format = null ) {
        $defaults = $table === $this->prefix . 'fst_shipments' ? $this->shipment_defaults : array( 'id' => 0 );

        $this->insert_id++;
        $row       = array_merge( $defaults, $data );
        $row['id'] = $this->insert_id;

        $this->tables[ $table ][] = $row;
        return 1;
    }

    /** @var callable|null Run once before / after the next update of wp_fst_shipments (a box's cost columns). */
    public $before_update = null;
    public $after_update  = null;

    /** @var bool The next update of wp_fst_shipments fails (returns false) and writes nothing. */
    public $fail_next_update = false;

    public function update( $table, $data, $where ) {
        if ( $table === $this->prefix . 'fst_shipments' ) {
            if ( $this->before_update ) {
                $callback            = $this->before_update;
                $this->before_update = null;
                fst_test_call_hook( $callback );
            }
            if ( $this->fail_next_update ) {
                $this->fail_next_update = false;
                return false;
            }
            $result = $this->update_rows( $table, $data, $where );
            if ( $this->after_update ) {
                $callback           = $this->after_update;
                $this->after_update = null;
                fst_test_call_hook( $callback );
            }
            return $result;
        }
        return $this->update_rows( $table, $data, $where );
    }

    private function update_rows( $table, $data, $where ) {
        $changed = 0;
        if ( empty( $this->tables[ $table ] ) ) {
            return 0;
        }
        foreach ( $this->tables[ $table ] as $index => $row ) {
            if ( $this->matches( $row, $where ) ) {
                $this->tables[ $table ][ $index ] = array_merge( $row, $data );
                $changed++;
            }
        }
        return $changed;
    }

    public function delete( $table, $where, $format = null ) {
        $deleted = 0;
        if ( empty( $this->tables[ $table ] ) ) {
            return 0;
        }
        foreach ( $this->tables[ $table ] as $index => $row ) {
            if ( $this->matches( $row, $where ) ) {
                unset( $this->tables[ $table ][ $index ] );
                $deleted++;
            }
        }
        $this->tables[ $table ] = array_values( $this->tables[ $table ] );
        return $deleted;
    }

    /** @var string The last statement's error ('' = none). */
    public $last_error = '';

    /** The two named-lock statements; any other single value throws. */
    public function get_var( $sql ) {
        $this->last_error = '';
        if ( preg_match( "/^SELECT GET_LOCK\\( '([^']+)', (\\d+) \\)$/", trim( $sql ), $m ) ) {
            return fst_test_get_lock( $m[1] );
        }
        if ( preg_match( "/^SELECT RELEASE_LOCK\\( '([^']+)' \\)$/", trim( $sql ), $m ) ) {
            return fst_test_release_lock( $m[1] );
        }
        throw new RuntimeException( 'FST_Test_WPDB::get_var() does not understand: ' . $sql );
    }

    public function get_row( $sql ) {
        $rows = $this->get_results( $sql );
        return empty( $rows ) ? null : $rows[0];
    }

    public function get_results( $sql ) {
        $sql = trim( preg_replace( '/\s+/', ' ', $sql ) );

        // The stock sums: one row per supply.
        if ( preg_match( '/^SELECT supply_id, SUM\((\w+)\) AS total FROM (\w+) WHERE supply_id > 0 GROUP BY supply_id$/', $sql, $m ) ) {
            $this->queries[] = $sql;

            $totals = array();
            foreach ( isset( $this->tables[ $m[2] ] ) ? $this->tables[ $m[2] ] : array() as $row ) {
                if ( (int) $row['supply_id'] > 0 ) {
                    $totals[ (int) $row['supply_id'] ] = ( isset( $totals[ (int) $row['supply_id'] ] ) ? $totals[ (int) $row['supply_id'] ] : 0 ) + (float) $row[ $m[1] ];
                }
            }
            $objects = array();
            foreach ( $totals as $supply_id => $total ) {
                $objects[] = (object) array( 'supply_id' => $supply_id, 'total' => number_format( $total, 2, '.', '' ) );
            }
            return $objects;
        }

        if ( ! preg_match( '/^SELECT \* FROM (\w+)(?: WHERE (.+?))?(?: ORDER BY (\w+) (ASC|DESC))?(?: LIMIT (\d+))?$/', $sql, $m ) ) {
            throw new Exception( 'FST_Test_WPDB cannot run: ' . $sql );
        }
        $this->queries[] = $sql;

        $where = array();
        $not   = array(); // `column != value` conditions.
        foreach ( isset( $m[2] ) && '' !== $m[2] ? explode( ' AND ', $m[2] ) : array() as $condition ) {
            if ( ! preg_match( '/^(\w+) (=|!=) (\d+|\'(?:[^\'\\\\]|\\\\.)*\')$/', trim( $condition ), $c ) ) {
                throw new Exception( 'FST_Test_WPDB cannot run: ' . $sql );
            }
            $value = "'" === $c[3][0] ? stripslashes( substr( $c[3], 1, -1 ) ) : (int) $c[3];
            if ( '!=' === $c[2] ) {
                $not[ $c[1] ] = $value;
            } else {
                $where[ $c[1] ] = $value;
            }
        }

        $rows = array();
        foreach ( isset( $this->tables[ $m[1] ] ) ? $this->tables[ $m[1] ] : array() as $row ) {
            if ( ! $this->matches( $row, $where ) ) {
                continue;
            }
            foreach ( $not as $column => $value ) {
                if ( array_key_exists( $column, $row ) && 0 === strcasecmp( (string) $row[ $column ], (string) $value ) ) {
                    continue 2;
                }
            }
            $rows[] = $row;
        }

        if ( ! empty( $m[3] ) ) {
            $column     = $m[3];
            $descending = 'DESC' === $m[4];
            usort(
                $rows,
                function ( $a, $b ) use ( $column, $descending ) {
                    $order = is_numeric( $a[ $column ] ) && is_numeric( $b[ $column ] )
                        ? $a[ $column ] - $b[ $column ]
                        : strcmp( (string) $a[ $column ], (string) $b[ $column ] );
                    if ( 0 === $order || 0.0 === $order ) {
                        $order = $a['id'] - $b['id'];
                    }
                    return $descending ? -$order : $order;
                }
            );
        }

        if ( ! empty( $m[5] ) ) {
            $rows = array_slice( $rows, 0, (int) $m[5] );
        }

        $objects = array();
        foreach ( $rows as $row ) {
            $objects[] = (object) $row;
        }
        return $objects;
    }

    /**
     * A stored row, straight from the table (no query).
     */
    public function row( $table, $id ) {
        foreach ( isset( $this->tables[ $table ] ) ? $this->tables[ $table ] : array() as $row ) {
            if ( (int) $row['id'] === (int) $id ) {
                return $row;
            }
        }
        return null;
    }

    private function matches( array $row, array $where ) {
        foreach ( $where as $column => $value ) {
            if ( ! array_key_exists( $column, $row ) || 0 !== strcasecmp( (string) $row[ $column ], (string) $value ) ) {
                return false;
            }
        }
        return true;
    }
}

// ---------------------------------------------------------------------------
// Tiny assertion harness.
// ---------------------------------------------------------------------------

$fst_test_passed = 0;
$fst_test_failed = 0;

function fst_assert_same( $expected, $actual, $label ) {
    global $fst_test_passed, $fst_test_failed;
    if ( $expected === $actual ) {
        $fst_test_passed++;
        echo "  ok   {$label}\n";
        return;
    }
    $fst_test_failed++;
    echo "  FAIL {$label}\n";
    echo '       expected: ' . var_export( $expected, true ) . "\n";
    echo '       actual:   ' . var_export( $actual, true ) . "\n";
}

function fst_assert_error( $result, $expected_code, $label ) {
    global $fst_test_failed;
    if ( ! is_wp_error( $result ) ) {
        $fst_test_failed++;
        echo "  FAIL {$label}\n";
        echo '       expected WP_Error ' . $expected_code . ', got: ' . var_export( $result, true ) . "\n";
        return;
    }
    fst_assert_same( $expected_code, $result->get_error_code(), $label );
}

/**
 * Print the totals and exit 0 (all passed) or 1.
 */
function fst_test_finish() {
    global $fst_test_passed, $fst_test_failed;
    echo "\n{$fst_test_passed} passed, {$fst_test_failed} failed\n";
    exit( $fst_test_failed > 0 ? 1 : 0 );
}

require_once ABSPATH . 'includes/carriers/class-fst-carrier.php';
require_once ABSPATH . 'includes/carriers/class-fst-carrier-ups.php';
require_once ABSPATH . 'includes/carriers/class-fst-carrier-usps.php';
require_once ABSPATH . 'includes/class-fst-label-cost.php';
require_once ABSPATH . 'includes/class-fst-supplies.php';
require_once ABSPATH . 'includes/class-fst-ship-mode.php';
require_once ABSPATH . 'includes/class-fst-waiting-cost.php';
require_once ABSPATH . 'includes/class-fst-shipment.php';
require_once ABSPATH . 'includes/class-fst-settings.php';
require_once ABSPATH . 'includes/class-fst-order.php';
