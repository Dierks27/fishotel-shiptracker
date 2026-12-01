<?php
/**
 * The one-time "register the USPS packages that are on their way with
 * EasyPost" run: who may ask for it, and how the request is kept.
 *
 * EasyPost charges for every package it tracks, so this run must never
 * start by itself. Up to 1.10.0 it was started by an option,
 * `fst_easypost_backfill_pending`, that the activation hook set on EVERY
 * activation, and the plugin's own updater ran the activation hook on one
 * of WordPress's update routes. Since 1.10.1:
 *
 * - That option is never acted on. This code never reads it to decide
 *   anything and removes it wherever it meets it (retire_old_flag()): on
 *   every page load before the tracker exists, at the start of every
 *   tracking run, in the database step and on activation. It matters
 *   because the update TO this version is run by the old code: on
 *   update.php?action=upgrade-plugin the old updater, still in memory,
 *   calls the old activation hook, which writes the option once more.
 *
 * - The run is driven by a request under a new name that only this code
 *   writes (make()), from two places: the database step of a site that
 *   comes from before EasyPost support (stored database version below
 *   1.1.0), and the button under ShipTracker > Settings > Carriers, which
 *   says how many packages it would register and asks first.
 *
 * Loaded with the activator, before the rest of the plugin: the
 * activation hook runs when nothing else is loaded yet.
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Backfill_Request {

    /** The request this code writes and the tracker acts on. */
    const OPTION = 'fst_easypost_backfill_request';

    /** What 1.10.0 and earlier wrote on every activation. Never acted on; removed. */
    const OLD_FLAG = 'fst_easypost_backfill_pending';

    /** The first database version with EasyPost support. */
    const EASYPOST_DB_VERSION = '1.1.0';

    /** Who may ask: the upgrade of a site from before EasyPost support, and the settings button. */
    const SOURCES = array( 'old-site-upgrade', 'settings' );

    /**
     * Remove the option that 1.10.0 and earlier wrote.
     *
     * The old code stored it as an autoloaded option, so the quick form
     * looks in the options WordPress has loaded already and costs no
     * query on a page load. $force asks the database (tracking runs,
     * the database step, activation).
     *
     * @param bool $force Delete without looking first.
     * @return bool Whether it was there and is now removed.
     */
    public static function retire_old_flag( $force = false ) {
        if ( ! $force && function_exists( 'wp_load_alloptions' ) ) {
            $loaded = wp_load_alloptions();
            if ( is_array( $loaded ) && ! array_key_exists( self::OLD_FLAG, $loaded ) ) {
                return false;
            }
        }
        return (bool) delete_option( self::OLD_FLAG );
    }

    /**
     * Is this stored database version from before EasyPost support?
     *
     * Only a version that is really stored counts. No stored version is a
     * first install (or files copied in): there is nothing to register.
     *
     * @param mixed $stored get_option( 'fst_db_version', false ) from before it is updated.
     * @return bool
     */
    public static function is_pre_easypost_version( $stored ) {
        if ( ! is_string( $stored ) || ! preg_match( '/^\d+(\.\d+)*$/', $stored ) ) {
            return false;
        }
        return version_compare( $stored, self::EASYPOST_DB_VERSION, '<' );
    }

    /**
     * Ask for the run. The next tracking run with an EasyPost key saved
     * does it, once.
     *
     * @param string $source One of SOURCES.
     * @return bool False when the source is not one of them.
     */
    public static function make( $source ) {
        if ( ! in_array( $source, self::SOURCES, true ) ) {
            return false;
        }
        update_option( self::OPTION, array(
            'source'  => $source,
            'time'    => time(),
            'version' => defined( 'FST_VERSION' ) ? FST_VERSION : '',
        ), false );
        return true;
    }

    /**
     * The waiting request, or null. Anything that is not the array make()
     * writes (a bare "yes", say) is not a request.
     *
     * @return array|null { source, time, version }
     */
    public static function get() {
        $request = get_option( self::OPTION, false );
        if ( ! is_array( $request ) || empty( $request['source'] ) || ! in_array( $request['source'], self::SOURCES, true ) ) {
            return null;
        }
        return $request;
    }

    /**
     * @return bool
     */
    public static function is_waiting() {
        return null !== self::get();
    }

    /**
     * Drop the request: cancelled by the owner, or done.
     */
    public static function cancel() {
        delete_option( self::OPTION );
    }

    /**
     * How many USPS packages the run would register now: on their way,
     * not yet with EasyPost.
     *
     * @return int
     */
    public static function count_shipments() {
        if ( ! class_exists( 'FST_Shipment' ) ) {
            return 0;
        }
        return count( (array) FST_Shipment::get_active_for_easypost_backfill() );
    }
}
