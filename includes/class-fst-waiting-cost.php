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

    /** write() outcomes: stored and waiting; a box took what this change wrote over, so it was stored as a new waiting cost; a box took this very amount, so nothing waits. */
    const WRITTEN       = 'written';
    const WRITTEN_AGAIN = 'written_again';
    const ON_BOX        = 'on_box';

    /**
     * Store a waiting cost on an order. An unchanged amount and source keep
     * the day they were saved and who saved them.
     *
     * One waiting cost is on a box or waiting, never both, and a saved
     * change is never silently dropped. So a change of a stored cost is
     * decided by whether its update of the cost row landed (the row was
     * there when it was written — update_cost_row()), never by the row
     * being gone afterwards:
     * - it landed: never written again. When the row is gone afterwards a
     *   box took the new amount in the same moment ($outcome ON_BOX).
     * - it did not land (a box had already taken the old amount): the
     *   change is written as a NEW waiting cost ($outcome WRITTEN_AGAIN).
     * An unchanged re-save writes nothing; when its row is gone a box took
     * exactly this cost ($outcome ON_BOX, false returned).
     *
     * @param WC_Order    $order
     * @param string      $cost    Normalised amount.
     * @param string|null $source  Normalised source.
     * @param string      $outcome Set to WRITTEN, WRITTEN_AGAIN, ON_BOX or '' (unchanged, still waits).
     * @return bool Whether anything was written.
     */
    public static function write( $order, $cost, $source, &$outcome = null ) {
        $outcome = '';
        $before  = self::get( $order );
        $id      = $before ? self::cost_row_id( $order ) : 0;
        if ( $before && $before['label_cost'] === $cost && $before['label_source'] === $source ) {
            if ( $id && ! self::stored_row( $order, $id ) ) {
                self::reload( $order );
                $outcome = self::ON_BOX;
            }
            return false;
        }

        if ( ! $id ) {
            $order->update_meta_data( self::META_COST, $cost );
        }
        $order->update_meta_data( self::META_SOURCE, null === $source ? '' : $source );
        $order->update_meta_data( self::META_DATE, current_time( 'mysql' ) );
        $order->update_meta_data( self::META_BY, function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 );
        $order->save();
        if ( ! $id ) {
            $outcome = self::WRITTEN;
            return true;
        }

        // The amount last: a box that takes the cost from here on takes the
        // new source with it.
        if ( self::update_cost_row( $order, $id, $cost ) ) {
            $outcome = self::stored_row( $order, $id ) ? self::WRITTEN : self::ON_BOX;
            self::reload( $order );
            return true;
        }

        $outcome = self::WRITTEN_AGAIN;
        self::write_new( $order, $cost, $source );
        return true;
    }

    /**
     * Update the `_fst_waiting_cost` row by its meta id and say whether the
     * update LANDED: the row was there when the amount was written.
     *
     * The answer is the active store's own: HPOS — the order data store's
     * update_meta() (WooCommerce's UPDATE by meta id on wc_orders_meta,
     * true only when a row changed; it also keeps the posts copy in step in
     * compatibility mode); posts store — update_metadata_by_mid(), exactly
     * what WooCommerce's posts order store calls for this update (and whose
     * answer it drops), true only when a row changed. Both also say false
     * for a row that already held this amount (only the source changes, or
     * another request wrote the same amount), so the row is read by its
     * meta id just before: false from the store with that row holding this
     * amount is an update that landed; with the row gone it did not.
     *
     * @param WC_Order $order
     * @param int      $meta_id
     * @param string   $cost
     * @return bool
     */
    private static function update_cost_row( $order, $meta_id, $cost ) {
        $held = self::stored_row( $order, $meta_id );
        if ( ! $held ) {
            return false;
        }
        // The order object holds the new amount too: a save the store makes
        // of the object itself (HPOS) then copies nothing old.
        $order->update_meta_data( self::META_COST, $cost );
        if ( self::hpos() ) {
            $changed = $order->get_data_store()->update_meta( $order, (object) array( 'id' => (int) $meta_id, 'key' => self::META_COST, 'value' => $cost ) );
        } else {
            $changed = update_metadata_by_mid( 'post', (int) $meta_id, $cost, self::META_COST );
        }
        if ( $changed ) {
            return true;
        }
        return isset( $held->meta_value ) && is_scalar( $held->meta_value ) && (string) $held->meta_value === (string) $cost;
    }

    /**
     * Write a waiting cost as new rows: the order's meta is read again from
     * the store, then the four keys are added (WooCommerce deletes the rows
     * of a key it still knows and adds a new one).
     *
     * @param WC_Order    $order
     * @param string      $cost
     * @param string|null $source
     */
    private static function write_new( $order, $cost, $source ) {
        self::reload( $order );
        $order->add_meta_data( self::META_COST, $cost, true );
        $order->add_meta_data( self::META_SOURCE, null === $source ? '' : $source, true );
        $order->add_meta_data( self::META_DATE, current_time( 'mysql' ), true );
        $order->add_meta_data( self::META_BY, function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0, true );
        $order->save();
    }

    /**
     * The meta id of the order object's `_fst_waiting_cost` row (0 = none known).
     *
     * @param WC_Order $order
     * @return int
     */
    private static function cost_row_id( $order ) {
        if ( ! method_exists( $order, 'get_meta_data' ) ) {
            return 0;
        }
        foreach ( $order->get_meta_data() as $meta ) {
            if ( self::META_COST === $meta->key && ! empty( $meta->id ) ) {
                return (int) $meta->id;
            }
        }
        return 0;
    }

    /**
     * The order's meta rows as they are stored now, read through the active
     * order store (its read_meta(); with HPOS its cache of the order is
     * cleared first, so the rows come from the table).
     *
     * @param WC_Order $order
     * @return object[] meta_id, meta_key, meta_value.
     */
    private static function stored_rows( $order ) {
        if ( ! method_exists( $order, 'get_data_store' ) ) {
            return array();
        }
        $store = $order->get_data_store();
        if ( self::hpos() ) {
            $store->clear_cached_data( array( $order->get_id() ) );
        }
        $rows = $store->read_meta( $order );
        return is_array( $rows ) ? $rows : array();
    }

    /**
     * One stored meta row of the order by its id, or null when it is gone.
     *
     * @param WC_Order $order
     * @param int      $meta_id
     * @return object|null
     */
    private static function stored_row( $order, $meta_id ) {
        foreach ( self::stored_rows( $order ) as $row ) {
            if ( isset( $row->meta_id ) && (int) $row->meta_id === (int) $meta_id ) {
                return $row;
            }
        }
        return null;
    }

    /**
     * What a cost row read from the store held, with the source, date and
     * who of the same read — get()'s shape — or null when that row is gone
     * or does not read as an amount.
     *
     * @param object[] $rows    stored_rows() result.
     * @param int      $meta_id The cost row.
     * @return array|null
     */
    private static function from_rows( array $rows, $meta_id ) {
        $values = array();
        $cost   = null;
        foreach ( $rows as $row ) {
            if ( ! isset( $row->meta_id, $row->meta_key ) ) {
                continue;
            }
            if ( (int) $row->meta_id === (int) $meta_id ) {
                $cost = $row->meta_value;
            } elseif ( ! array_key_exists( $row->meta_key, $values ) ) {
                $values[ $row->meta_key ] = $row->meta_value;
            }
        }
        if ( ! is_scalar( $cost ) || '' === trim( (string) $cost ) ) {
            return null;
        }
        $cost = FST_Label_Cost::parse_money( (string) $cost );
        if ( null === $cost || is_wp_error( $cost ) ) {
            return null;
        }
        $text = function ( $key ) use ( $values ) {
            return isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ? (string) $values[ $key ] : '';
        };
        return array(
            'label_cost'   => $cost,
            'label_source' => '' !== $text( self::META_SOURCE ) ? $text( self::META_SOURCE ) : null,
            'date'         => '' !== $text( self::META_DATE ) ? $text( self::META_DATE ) : null,
            'by'           => absint( $text( self::META_BY ) ),
        );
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
     * Remove what waits on an order, as a claim: only when this request's
     * delete of the cost row removed it.
     *
     * @param WC_Order $order
     * @return array|null What was removed (get() shape, as the store held it), or null
     *                    (nothing waited, or a box took it in the same moment).
     */
    public static function remove( $order ) {
        return self::claim( $order );
    }

    /**
     * Claim the waiting cost of $order for one box: only one request can
     * have it, however close together two come (two tabs, a double click).
     *
     * The claim is the delete of the `_fst_waiting_cost` meta row by its id
     * in the active order store, and the request whose delete removed the
     * row has it (see delete_meta_row()). What it has is what the store
     * held just before that delete: the cost row read by its id (with the
     * source, date and who of the same read), not the copy of the order
     * this request read earlier — the owner may have changed it since. The other three keys are then
     * removed through the order object and saved, which also clears
     * WooCommerce's caches of the order. A request that loses gets null and
     * writes nothing.
     *
     * @param WC_Order $order
     * @return array|null get() result as it was claimed, or null (nothing waits / taken by another request).
     */
    public static function claim( $order ) {
        if ( ! self::get( $order ) || ! method_exists( $order, 'get_meta_data' ) ) {
            return null;
        }

        $waiting = null;
        foreach ( $order->get_meta_data() as $meta ) {
            if ( self::META_COST !== $meta->key || empty( $meta->id ) ) {
                continue;
            }
            $now = self::from_rows( self::stored_rows( $order ), (int) $meta->id );
            if ( $now && self::delete_meta_row( $order, $meta ) ) {
                $waiting = $now;
            }
            break;
        }
        if ( ! $waiting ) {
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
