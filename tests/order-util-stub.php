<?php
/**
 * WooCommerce's OrderUtil, as far as the tests need it: which order store
 * is active. $GLOBALS['fst_test_hpos'] switches it (tests/bootstrap.php).
 *
 * @package FisHotel_ShipTracker
 */

namespace Automattic\WooCommerce\Utilities;

class OrderUtil {
    public static function custom_orders_table_usage_is_enabled() {
        return ! empty( $GLOBALS['fst_test_hpos'] );
    }
}
