<?php
/**
 * Plain-PHP test: updating the plugin, or pressing Activate, never starts
 * the paid EasyPost "register every USPS package" run by itself.
 *
 *   php tests/safe-update-test.php
 *
 * Exit code 0 = all assertions passed, 1 = at least one failed.
 *
 * Why (1 Dec 2026): up to 1.10.0 the plugin's own updater moved the new
 * folder into place and then called activate_plugin(), not silently. On
 * the one WordPress update route that deactivates a plugin first
 * (update.php?action=upgrade-plugin) that ran the activation hook, and the
 * activation hook always set `fst_easypost_backfill_pending`: the next
 * tracking run then registered every USPS package on its way with EasyPost,
 * which charges for each one. Pressing Activate by hand did the same.
 *
 * What is checked, with no WordPress and no database:
 *  - an update is replayed the way WordPress runs it (the same filters in
 *    the same order, with the same arguments, for each of its routes), on
 *    real folders in a temporary directory: the plugin ends in the folder
 *    it was installed in, active exactly when it was active before, and
 *    the activation hook has not run; a folder that cannot be renamed, a
 *    download that is not this plugin and a download that is older than
 *    the installed version change nothing;
 *  - the update check: a lower version on GitHub is never offered, the
 *    answer is kept for six hours, "Check for Updates" asks again;
 *  - the activation rules: only a site whose stored database version is
 *    from before EasyPost support (below 1.1.0) gets the one-time run; a
 *    first install and a site at 1.1.0 or later never do;
 *  - the flag that 1.10.0 and earlier wrote is never acted on by this
 *    code and is removed, also when the OLD activation code wrote it
 *    during the update to this version; the database step to 1.5.0 still
 *    runs afterwards;
 *  - the request the settings button makes, and cancelling it;
 *  - the reviews of 1 Dec: a failed update on update.php ends active
 *    although WordPress kept a plugin list from while the folder was in
 *    its backup; an unwritable plugins folder is refused before anything
 *    is touched; the rename happens in upgrader_source_selection; the
 *    updater is created before the WooCommerce check; Deactivate takes
 *    the update offer away; the settings button's own checks; what the
 *    settings cell and the details window say.
 *
 * The test loads whatever the code under test has, so it can be run
 * against an older commit to see what fails there.
 *
 * @package FisHotel_ShipTracker
 */

if ( 'cli' !== PHP_SAPI ) {
    echo "Run this from the command line.\n";
    exit( 1 );
}

error_reporting( E_ALL );

$fst_root = dirname( __DIR__ );
$fst_fail = 0;
$fst_php_messages = array();

// Any PHP warning or notice from the plugin's code is kept and checked.
set_error_handler( function ( $no, $str, $file, $line ) {
    global $fst_php_messages;
    $fst_php_messages[] = $str . ' (' . basename( $file ) . ':' . $line . ')';
    return true;
} );

function fst_assert( $cond, $label ) {
    global $fst_fail;
    if ( $cond ) {
        echo "PASS $label\n";
    } else {
        $fst_fail++;
        echo "FAIL $label\n";
    }
}

function fst_assert_same( $expected, $actual, $label ) {
    if ( $expected === $actual ) {
        fst_assert( true, $label );
        return;
    }
    fst_assert( false, $label . "\n       expected: " . json_encode( $expected ) . "\n       got:      " . json_encode( $actual ) );
}

// ---------------------------------------------------------------------------
// A throwaway WordPress folder tree.
// ---------------------------------------------------------------------------

$fst_tmp = sys_get_temp_dir() . '/fst-safe-update-' . getmypid();

function fst_rmdir( $dir ) {
    if ( ! is_dir( $dir ) ) {
        return;
    }
    foreach ( scandir( $dir ) as $name ) {
        if ( '.' === $name || '..' === $name ) {
            continue;
        }
        $path = $dir . '/' . $name;
        if ( is_dir( $path ) && ! is_link( $path ) ) {
            fst_rmdir( $path );
        } else {
            unlink( $path );
        }
    }
    rmdir( $dir );
}

fst_rmdir( $fst_tmp );
mkdir( $fst_tmp . '/wp/wp-admin/includes', 0777, true );
mkdir( $fst_tmp . '/wp/wp-content/plugins', 0777, true );
register_shutdown_function( 'fst_rmdir', $fst_tmp );

define( 'ABSPATH', $fst_tmp . '/wp/' );
define( 'WP_CONTENT_DIR', $fst_tmp . '/wp/wp-content' );
define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

// FST_Activator::create_tables() loads wp-admin/includes/upgrade.php for dbDelta().
file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', "<?php\nfunction dbDelta( \$sql ) { \$GLOBALS['fst_t']['dbdelta'][] = \$sql; return array(); }\n" );

// The plugin's own constants, read from its main file so they follow it.
$fst_main_source = file_get_contents( $fst_root . '/fishotel-shiptracker.php' );
preg_match( "/define\( 'FST_VERSION', '([^']+)' \)/", $fst_main_source, $m );
define( 'FST_VERSION', $m[1] );
preg_match( "/define\( 'FST_DB_VERSION', '([^']+)' \)/", $fst_main_source, $m );
define( 'FST_DB_VERSION', $m[1] );
define( 'FST_PLUGIN_DIR', $fst_root . '/' );
define( 'FST_PLUGIN_BASENAME', 'fishotel-shiptracker/fishotel-shiptracker.php' );

// ---------------------------------------------------------------------------
// Stand-ins for WordPress.
// ---------------------------------------------------------------------------

/** Everything a test reads back. */
$fst_t = array(
    'options'         => array(),
    'transients'      => array(),
    'hooks'           => array(),
    'active'          => array(),
    'activate_calls'  => array(),
    'activation_runs' => 0,
    'http'            => array(),
    'http_answer'     => null,
    'dbdelta'         => array(),
    'serial_seeded'   => 0,
    'backfill_runs'   => 0,
    'easypost_keys'   => true,
    'redirects'       => array(),
    'can'             => true,
    'plugins_cache'   => null,
);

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

function is_wp_error( $thing ) {
    return $thing instanceof WP_Error;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['fst_t']['hooks'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
    return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    return add_filter( $hook, $callback, $priority, $accepted_args );
}

function remove_filter( $hook, $callback, $priority = 10 ) {
    if ( empty( $GLOBALS['fst_t']['hooks'][ $hook ][ $priority ] ) ) {
        return false;
    }
    foreach ( $GLOBALS['fst_t']['hooks'][ $hook ][ $priority ] as $i => $entry ) {
        if ( $entry[0] === $callback ) {
            unset( $GLOBALS['fst_t']['hooks'][ $hook ][ $priority ][ $i ] );
        }
    }
    return true;
}

function apply_filters( $hook, $value, ...$args ) {
    if ( empty( $GLOBALS['fst_t']['hooks'][ $hook ] ) ) {
        return $value;
    }
    $by_priority = $GLOBALS['fst_t']['hooks'][ $hook ];
    ksort( $by_priority );
    foreach ( $by_priority as $entries ) {
        foreach ( $entries as $entry ) {
            $value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $entry[1] ) ) );
        }
    }
    return $value;
}

function do_action( $hook, ...$args ) {
    if ( empty( $GLOBALS['fst_t']['hooks'][ $hook ] ) ) {
        return;
    }
    $by_priority = $GLOBALS['fst_t']['hooks'][ $hook ];
    ksort( $by_priority );
    foreach ( $by_priority as $entries ) {
        foreach ( $entries as $entry ) {
            call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
        }
    }
}

/** The priorities a hook has callbacks of the plugin's updater on. */
function fst_hook_priorities( $hook ) {
    $out = array();
    if ( ! empty( $GLOBALS['fst_t']['hooks'][ $hook ] ) ) {
        foreach ( $GLOBALS['fst_t']['hooks'][ $hook ] as $priority => $entries ) {
            foreach ( $entries as $entry ) {
                if ( is_array( $entry[0] ) && $entry[0][0] instanceof FST_Updater ) {
                    $out[] = $priority;
                }
            }
        }
    }
    sort( $out );
    return $out;
}

function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['fst_t']['options'] ) ? $GLOBALS['fst_t']['options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
    $GLOBALS['fst_t']['options'][ $name ] = $value;
    return true;
}

function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['fst_t']['options'] ) ) {
        return false;
    }
    $GLOBALS['fst_t']['options'][ $name ] = $value;
    return true;
}

function delete_option( $name ) {
    if ( ! array_key_exists( $name, $GLOBALS['fst_t']['options'] ) ) {
        return false;
    }
    unset( $GLOBALS['fst_t']['options'][ $name ] );
    return true;
}

function wp_load_alloptions() {
    return $GLOBALS['fst_t']['options'];
}

function get_transient( $key ) {
    return array_key_exists( $key, $GLOBALS['fst_t']['transients'] ) ? $GLOBALS['fst_t']['transients'][ $key ]['value'] : false;
}

function set_transient( $key, $value, $ttl = 0 ) {
    $GLOBALS['fst_t']['transients'][ $key ] = array( 'value' => $value, 'ttl' => $ttl );
    return true;
}

function delete_transient( $key ) {
    unset( $GLOBALS['fst_t']['transients'][ $key ] );
    return true;
}

function get_site_transient( $key ) {
    return get_transient( 'site:' . $key );
}

function delete_site_transient( $key ) {
    return delete_transient( 'site:' . $key );
}

/** As WordPress: the value goes through pre_set_site_transient_<name> before it is stored. */
function set_site_transient( $key, $value, $ttl = 0 ) {
    $value = apply_filters( 'pre_set_site_transient_' . $key, $value, $key );
    return set_transient( 'site:' . $key, $value, $ttl );
}

function _n( $single, $plural, $number, $domain = 'default' ) {
    return 1 === (int) $number ? $single : $plural;
}

function date_i18n( $format, $timestamp = false ) {
    return gmdate( $format, false === $timestamp ? time() : (int) $timestamp );
}

function wp_update_plugins() {
    $GLOBALS['fst_t']['wp_update_plugins'] = 1 + ( isset( $GLOBALS['fst_t']['wp_update_plugins'] ) ? $GLOBALS['fst_t']['wp_update_plugins'] : 0 );
    // As WordPress: it stores the transient, which is when the plugin's check runs.
    $transient          = new stdClass();
    $transient->checked = array( FST_PLUGIN_BASENAME => '0' );
    apply_filters( 'pre_set_site_transient_update_plugins', $transient );
}

function wp_remote_get( $url, $args = array() ) {
    $GLOBALS['fst_t']['http'][] = $url;
    return $GLOBALS['fst_t']['http_answer'];
}

function wp_remote_retrieve_response_code( $response ) {
    return is_array( $response ) ? $response['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
    return is_array( $response ) ? $response['body'] : '';
}

function get_plugin_data( $file, $markup = true, $translate = true ) {
    $source = (string) @file_get_contents( $file );
    $data   = array( 'Name' => '', 'Version' => '', 'Author' => '', 'PluginURI' => '', 'Description' => '' );
    foreach ( array( 'Name' => 'Plugin Name', 'Version' => 'Version', 'Author' => 'Author', 'PluginURI' => 'Plugin URI', 'Description' => 'Description' ) as $key => $header ) {
        if ( preg_match( '/^[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi', $source, $m ) ) {
            $data[ $key ] = trim( $m[1] );
        }
    }
    return $data;
}

function is_plugin_active( $plugin ) {
    return in_array( $plugin, $GLOBALS['fst_t']['active'], true );
}

function is_plugin_active_for_network( $plugin ) {
    return false;
}

/**
 * As WordPress's get_plugins(): the plugins in wp-content/plugins, read
 * once and then kept for the rest of the request (WordPress keeps the list
 * in its object cache, group 'plugins', until wp_clean_plugins_cache()).
 */
function get_plugins( $plugin_folder = '' ) {
    if ( is_array( $GLOBALS['fst_t']['plugins_cache'] ) ) {
        return $GLOBALS['fst_t']['plugins_cache'];
    }
    $list = array();
    foreach ( (array) glob( WP_PLUGIN_DIR . '/*/*.php' ) as $file ) {
        $data = get_plugin_data( $file );
        if ( '' !== $data['Name'] ) {
            $list[ basename( dirname( $file ) ) . '/' . basename( $file ) ] = $data;
        }
    }
    $GLOBALS['fst_t']['plugins_cache'] = $list;
    return $list;
}

function wp_cache_delete( $key, $group = '' ) {
    if ( 'plugins' === $key && 'plugins' === $group ) {
        $GLOBALS['fst_t']['plugins_cache'] = null;
    }
    return true;
}

function wp_clean_plugins_cache( $clear_update_cache = true ) {
    if ( $clear_update_cache ) {
        delete_site_transient( 'update_plugins' );
    }
    wp_cache_delete( 'plugins', 'plugins' );
}

/**
 * As WordPress's activate_plugin(): validate_plugin() first (the file
 * must be there AND in the list get_plugins() gives, which may be the
 * list kept from earlier in the request); nothing when the plugin is
 * active already; the activation hook runs unless $silent.
 */
function activate_plugin( $plugin, $redirect = '', $network_wide = false, $silent = false ) {
    $GLOBALS['fst_t']['activate_calls'][] = array( 'plugin' => $plugin, 'silent' => (bool) $silent );
    if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
        return new WP_Error( 'plugin_not_found', 'Plugin file does not exist.' );
    }
    $installed = get_plugins();
    if ( ! isset( $installed[ $plugin ] ) ) {
        return new WP_Error( 'no_plugin_header', 'The plugin does not have a valid header.' );
    }
    if ( is_plugin_active( $plugin ) ) {
        return null;
    }
    if ( ! $silent ) {
        $GLOBALS['fst_t']['activation_runs']++;
    }
    $GLOBALS['fst_t']['active'][] = $plugin;
    return null;
}

function deactivate_plugins( $plugins, $silent = false ) {
    $GLOBALS['fst_t']['active'] = array_values( array_diff( $GLOBALS['fst_t']['active'], (array) $plugins ) );
}

function plugin_basename( $file ) {
    return ltrim( str_replace( WP_PLUGIN_DIR, '', $file ), '/' );
}

function trailingslashit( $value ) {
    return rtrim( $value, '/\\' ) . '/';
}

function untrailingslashit( $value ) {
    return rtrim( $value, '/\\' );
}

function current_user_can( $capability ) {
    return $GLOBALS['fst_t']['can'];
}

function wp_verify_nonce( $nonce, $action = -1 ) {
    return 'valid' === $nonce ? 1 : false;
}

function wp_nonce_url( $url, $action = -1 ) {
    return $url . '&_wpnonce=valid';
}

function admin_url( $path = '' ) {
    return 'http://shop.invalid/wp-admin/' . $path;
}

class FST_Test_Redirect extends Exception {
}

function wp_safe_redirect( $location ) {
    $GLOBALS['fst_t']['redirects'][] = $location;
    // The plugin calls exit after a redirect; the test must go on.
    throw new FST_Test_Redirect( $location );
}

function esc_url( $value ) {
    return $value;
}

function esc_attr( $value ) {
    return htmlspecialchars( (string) $value, ENT_QUOTES );
}

function esc_html( $value ) {
    return htmlspecialchars( (string) $value, ENT_QUOTES );
}

function esc_html__( $text, $domain = 'default' ) {
    return $text;
}

function __( $text, $domain = 'default' ) {
    return $text;
}

function wp_unslash( $value ) {
    return $value;
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function current_time( $type ) {
    return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' );
}

function flush_rewrite_rules() {
    return true;
}

function wp_die( $message = '' ) {
    throw new Exception( 'wp_die: ' . $message );
}

/** WooCommerce is there. */
class WooCommerce {
}

class FST_Test_WPDB {
    public $prefix = 'wp_';
    public function get_charset_collate() {
        return '';
    }
}
$wpdb = new FST_Test_WPDB();

/**
 * WordPress's filesystem object, on the real temporary folders. With
 * $refuse_moves set, every move the PLUGIN asks for fails (the test's own
 * stand-in for WordPress core moves folders with rename()).
 */
class FST_Test_Filesystem {
    public $refuse_moves = false;
    public $moves        = array();
    public $deletes      = array();

    public function wp_plugins_dir() {
        return WP_PLUGIN_DIR . '/';
    }
    public function wp_content_dir() {
        return WP_CONTENT_DIR . '/';
    }
    public function exists( $path ) {
        return file_exists( $path );
    }
    public function is_dir( $path ) {
        return is_dir( $path );
    }
    public function is_file( $path ) {
        return is_file( $path );
    }
    public function get_contents( $path ) {
        return is_file( $path ) ? file_get_contents( $path ) : false;
    }
    /** @var string[] Folders that cannot be written (a host where plugins/ belongs to another user). */
    public $unwritable = array();
    public function is_writable( $path ) {
        return file_exists( $path ) && ! in_array( rtrim( $path, '/' ), $this->unwritable, true );
    }
    public function move( $from, $to, $overwrite = false ) {
        $this->moves[] = array( $from, $to );
        if ( $this->refuse_moves ) {
            return false;
        }
        if ( file_exists( $to ) ) {
            if ( ! $overwrite ) {
                return false;
            }
            fst_rmdir( rtrim( $to, '/' ) );
        }
        return rename( rtrim( $from, '/' ), rtrim( $to, '/' ) );
    }
    public function delete( $path, $recursive = false ) {
        $this->deletes[] = $path;
        $path            = rtrim( $path, '/' );
        if ( is_dir( $path ) ) {
            fst_rmdir( $path );
            return true;
        }
        return is_file( $path ) ? unlink( $path ) : false;
    }
}
$wp_filesystem = new FST_Test_Filesystem();

// The plugin's other classes, as far as the code under test calls them.
class FST_Letters {
    public static function seed_serial_counter() {
        $GLOBALS['fst_t']['serial_seeded']++;
    }
}

class FST_EasyPost {
    public static function has_credentials() {
        return $GLOBALS['fst_t']['easypost_keys'];
    }
    public static function backfill_active_shipments() {
        $GLOBALS['fst_t']['backfill_runs']++;
        return array( 'registered' => 2, 'skipped' => 0, 'errors' => 0, 'error_details' => array() );
    }
}

class FST_Shipment {
    public static function get_due_for_poll( $limit = 100 ) {
        return array();
    }
    public static function get_active_for_easypost_backfill() {
        return isset( $GLOBALS['fst_t']['backfill_rows'] ) ? $GLOBALS['fst_t']['backfill_rows'] : array(
            (object) array( 'id' => 1, 'status' => 'in_transit', 'created_at' => '2026-11-20 10:00:00' ),
            (object) array( 'id' => 2, 'status' => 'unknown', 'created_at' => '2025-03-02 09:00:00' ),
        );
    }
}

// ---------------------------------------------------------------------------
// The code under test.
// ---------------------------------------------------------------------------

$fst_has_request_class = file_exists( $fst_root . '/includes/class-fst-backfill-request.php' );
if ( $fst_has_request_class ) {
    require_once $fst_root . '/includes/class-fst-backfill-request.php';
}
require_once $fst_root . '/includes/class-fst-activator.php';
require_once $fst_root . '/includes/class-fst-tracker.php';
require_once $fst_root . '/includes/class-fst-updater.php';

const FST_T_OLD_FLAG = 'fst_easypost_backfill_pending';
const FST_T_REQUEST  = 'fst_easypost_backfill_request';

/**
 * One tracking run, as cron fires it: a new request (the tracker hooks
 * itself up), then the fst_poll_shipments action. Returns how many times
 * the paid EasyPost run started in it.
 */
function fst_tracking_run() {
    $before                  = $GLOBALS['fst_t']['backfill_runs'];
    $GLOBALS['fst_t']['hooks'] = array();
    new FST_Tracker();
    do_action( 'fst_poll_shipments' );
    return $GLOBALS['fst_t']['backfill_runs'] - $before;
}

/** A clean options table with the given rows. */
function fst_site( array $options ) {
    $GLOBALS['fst_t']['options']       = $options;
    $GLOBALS['fst_t']['easypost_keys'] = true;
    $GLOBALS['fst_t']['serial_seeded'] = 0;
}

function fst_request_waiting() {
    return class_exists( 'FST_Backfill_Request' ) && FST_Backfill_Request::is_waiting();
}

// ---------------------------------------------------------------------------
// 1. An update, replayed the way WordPress runs it.
// ---------------------------------------------------------------------------

/** Writes a plugin folder with a main file of the given version. */
function fst_write_plugin( $dir, $version, $main = 'fishotel-shiptracker.php' ) {
    if ( ! is_dir( $dir . '/includes' ) ) {
        mkdir( $dir . '/includes', 0777, true );
    }
    if ( '' !== $main ) {
        file_put_contents( $dir . '/' . $main, "<?php\n/**\n * Plugin Name: FisHotel ShipTracker\n * Version: {$version}\n * Author: FisHotel\n */\n" );
    }
    file_put_contents( $dir . '/includes/class-kept.php', "<?php // {$version}\n" );
}

/** The folders in wp-content/plugins, sorted. */
function fst_plugin_folders() {
    $out = array();
    foreach ( scandir( WP_PLUGIN_DIR ) as $name ) {
        if ( '.' !== $name[0] ) {
            $out[] = $name;
        }
    }
    sort( $out );
    return $out;
}

/**
 * Replays one plugin update as WP_Upgrader::install_package() runs it
 * (wp-admin/includes/class-wp-upgrader.php), for one of WordPress's routes:
 *
 *   'upgrade'  Plugin_Upgrader::upgrade() in a browser
 *              (update.php?action=upgrade-plugin): WordPress deactivates the
 *              plugin on upgrader_pre_install, priority 10;
 *   'cron'     the same method from the background updater: no deactivation;
 *   'bulk'     Plugin_Upgrader::bulk_upgrade() (the Plugins page's
 *              "update now", Dashboard > Updates, WP-CLI): no deactivation,
 *              and hook_extra has no 'type' / 'action'.
 *
 * @param string $route      See above.
 * @param array  $args       installed_folder, installed_version, zip_folder,
 *                           zip_version, zip_main (file name; '' = none),
 *                           active (bool), refuse_moves (bool), undo_rename
 *                           (another filter renames the folder back),
 *                           refuse_late_moves (moves fail from then on),
 *                           plugin (the plugin WordPress is updating),
 *                           list_cached (something on the page reads the
 *                           plugin list while the installed folder is in
 *                           the temporary backup, so WordPress keeps a list
 *                           without the plugin), fail_after_backup (the
 *                           install fails after the backup was made: a
 *                           full disk, a copy that stops half way),
 *                           plugins_unwritable (wp-content/plugins cannot
 *                           be written, its subfolders can).
 * @return array State afterwards: also 'selected' (the folder name
 *               upgrader_source_selection gave back) and 'stage' (where
 *               the update stopped: pre_install, source_selection,
 *               install, post_install).
 */
function fst_replay_update( $route, array $args = array() ) {
    global $wp_filesystem, $fst_t;

    $args = array_merge( array(
        'installed_folder'  => 'fishotel-shiptracker',
        'installed_version' => '1.10.1',
        'zip_folder'        => 'fishotel-shiptracker-main',
        'zip_version'       => '1.10.2',
        'zip_main'          => 'fishotel-shiptracker.php',
        'active'            => true,
        'refuse_moves'      => false,
        'undo_rename'       => false,
        'refuse_late_moves' => false,
        'plugin'            => null,
        'list_cached'       => false,
        'fail_after_backup' => false,
        'plugins_unwritable' => false,
    ), $args );

    // A clean site: the installed plugin, an unrelated plugin, no leftovers.
    fst_rmdir( WP_CONTENT_DIR );
    mkdir( WP_PLUGIN_DIR, 0777, true );
    $slug = $args['installed_folder'] . '/fishotel-shiptracker.php';
    fst_write_plugin( WP_PLUGIN_DIR . '/' . $args['installed_folder'], $args['installed_version'] );
    fst_write_plugin( WP_PLUGIN_DIR . '/another-plugin', '3.0.0', 'another-plugin.php' );

    $fst_t['hooks']           = array();
    $fst_t['transients']      = array();
    $fst_t['active']          = $args['active'] ? array( $slug, 'another-plugin/another-plugin.php' ) : array( 'another-plugin/another-plugin.php' );
    $fst_t['activate_calls']  = array();
    $fst_t['activation_runs'] = 0;
    $fst_t['plugins_cache']   = null;
    $wp_filesystem            = new FST_Test_Filesystem();
    if ( $args['plugins_unwritable'] ) {
        $wp_filesystem->unwritable = array( WP_PLUGIN_DIR );
    }

    // The running (installed) plugin registers its updater on plugins_loaded.
    new FST_Updater( array(
        'slug'        => $slug,
        'repo'        => 'example-owner/fishotel-shiptracker',
        'version'     => $args['installed_version'],
        'plugin_file' => WP_PLUGIN_DIR . '/' . $slug,
    ) );

    $plugin     = null === $args['plugin'] ? $slug : $args['plugin'];
    $folder     = dirname( $plugin );
    $hook_extra = array(
        'plugin'      => $plugin,
        'temp_backup' => array( 'slug' => $folder, 'src' => WP_PLUGIN_DIR, 'dir' => 'plugins' ),
    );
    if ( 'bulk' !== $route ) {
        $hook_extra['type']   = 'plugin';
        $hook_extra['action'] = 'update';
    }

    // WordPress adds its own filters when the update starts, after the plugin's.
    if ( 'upgrade' === $route ) {
        add_filter( 'upgrader_pre_install', function ( $response, $extra ) {
            if ( is_plugin_active( $extra['plugin'] ) ) {
                deactivate_plugins( $extra['plugin'], true );
            }
            return $response;
        }, 10, 2 );
    }

    // Download + unzip: wp-content/upgrade/<zip name>/<zip folder>/.
    $working = WP_CONTENT_DIR . '/upgrade/package-main';
    fst_write_plugin( $working . '/' . $args['zip_folder'], $args['zip_version'], $args['zip_main'] );
    $source = $working . '/' . $args['zip_folder'] . '/';

    $wp_filesystem->refuse_moves = $args['refuse_moves'];

    // Another plugin's filter that gives the folder its zip name back,
    // after the updater renamed it.
    if ( $args['undo_rename'] ) {
        add_filter( 'upgrader_source_selection', function ( $src ) use ( $working, $args ) {
            global $wp_filesystem;
            if ( ! is_wp_error( $src ) ) {
                rename( rtrim( $src, '/' ), $working . '/' . $args['zip_folder'] );
                $wp_filesystem->refuse_moves = $args['refuse_late_moves'];
                return $working . '/' . $args['zip_folder'] . '/';
            }
            return $src;
        }, 20, 1 );
    }

    $state  = array( 'error' => '', 'selected' => '', 'stage' => '' );
    $backup = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/' . $folder;
    $result = apply_filters( 'upgrader_pre_install', true, $hook_extra );
    if ( is_wp_error( $result ) ) {
        $state['stage'] = 'pre_install';
    }

    if ( ! is_wp_error( $result ) ) {
        $result = apply_filters( 'upgrader_source_selection', $source, $working, new stdClass(), $hook_extra );
        if ( is_wp_error( $result ) ) {
            $state['stage'] = 'source_selection';
        } else {
            $state['selected'] = basename( rtrim( $result, '/' ) );
        }
    }

    if ( ! is_wp_error( $result ) && $args['plugins_unwritable'] ) {
        // As WordPress 7.1 on such a host: the folder cannot be renamed into
        // the backup, so it is copied there and emptied; removing it then
        // fails ("Could not remove the old plugin"), putting it back fails
        // too, and the backup is deleted at the end of the request anyway.
        mkdir( dirname( $backup ), 0777, true );
        rename( WP_PLUGIN_DIR . '/' . $folder, $backup );
        mkdir( WP_PLUGIN_DIR . '/' . $folder );
        $result         = new WP_Error( 'remove_old_failed', 'Could not remove the old plugin.' );
        $state['stage'] = 'install';
        add_action( 'shutdown', function () use ( $backup ) {
            fst_rmdir( $backup );
        }, 100, 0 );
    }

    if ( ! is_wp_error( $result ) ) {
        $source = $result;
        // The installed folder goes to the temporary backup.
        mkdir( dirname( $backup ), 0777, true );
        rename( WP_PLUGIN_DIR . '/' . $folder, $backup );
        if ( $args['list_cached'] ) {
            get_plugins();
        }
    }

    if ( ! is_wp_error( $result ) && $args['fail_after_backup'] ) {
        $result         = new WP_Error( 'remove_old_failed', 'Could not remove the old plugin.' );
        $state['stage'] = 'install';
    }

    if ( ! is_wp_error( $result ) ) {
        // The unzipped folder goes into wp-content/plugins under its own name.
        $name        = basename( rtrim( $source, '/' ) );
        $destination = WP_PLUGIN_DIR . '/' . $name . '/';
        fst_rmdir( rtrim( $destination, '/' ) );
        rename( rtrim( $source, '/' ), rtrim( $destination, '/' ) );
        fst_rmdir( $working );

        $install = array(
            'source'             => $source,
            'source_files'       => array( 'fishotel-shiptracker.php', 'includes' ),
            'destination'        => $destination,
            'destination_name'   => $name,
            'local_destination'  => WP_PLUGIN_DIR,
            'remote_destination' => $destination,
            'clear_destination'  => true,
        );
        $response = apply_filters( 'upgrader_post_install', true, $hook_extra, $install );
        $result   = is_wp_error( $response ) ? $response : $install;
        if ( is_wp_error( $response ) ) {
            $state['stage'] = 'post_install';
        }
    }

    $result = apply_filters( 'upgrader_install_package_result', $result, $hook_extra );

    if ( is_wp_error( $result ) ) {
        $state['error'] = $result->get_error_code();
        // WordPress puts the backup back at shutdown, priority 10.
        add_action( 'shutdown', function () use ( $backup, $folder, $args ) {
            // (On the unwritable folder this fails: the empty folder cannot be removed.)
            if ( is_dir( $backup ) && ! $args['plugins_unwritable'] ) {
                fst_rmdir( WP_PLUGIN_DIR . '/' . $folder );
                rename( $backup, WP_PLUGIN_DIR . '/' . $folder );
            }
        }, 10, 0 );
    }
    do_action( 'shutdown' );

    $installed        = WP_PLUGIN_DIR . '/' . $slug;
    $state['folders'] = fst_plugin_folders();
    $state['version'] = is_file( $installed ) ? get_plugin_data( $installed )['Version'] : '(no plugin file)';
    $state['kept']    = is_file( dirname( $installed ) . '/includes/class-kept.php' );
    $state['active']  = is_plugin_active( $slug );
    $state['other']   = is_plugin_active( 'another-plugin/another-plugin.php' );
    $state['hook']    = $fst_t['activation_runs'];
    $state['loud']    = count( array_filter( $fst_t['activate_calls'], function ( $call ) {
        return ! $call['silent'];
    } ) );
    $state['calls']   = count( $fst_t['activate_calls'] );
    $state['working'] = is_dir( $working ) ? scandir( $working ) : array();
    return $state;
}

$fst_two_folders = array( 'another-plugin', 'fishotel-shiptracker' );

echo "An update through each WordPress route (GitHub's zip: folder fishotel-shiptracker-main)\n";

foreach ( array(
    'upgrade' => 'update.php?action=upgrade-plugin (WordPress deactivates the plugin first)',
    'bulk'    => 'the Plugins page "update now", Dashboard > Updates, WP-CLI (bulk_upgrade)',
    'cron'    => 'the background updater',
) as $route => $name ) {
    $s = fst_replay_update( $route );
    fst_assert_same( '', $s['error'], "$name: the update goes through" );
    fst_assert_same( $fst_two_folders, $s['folders'], '... the plugin is in the folder it was installed in, and no fishotel-shiptracker-main is left' );
    fst_assert( '1.10.2' === $s['version'] && $s['kept'], '... with the new version and its files' );
    fst_assert( true === $s['active'], '... and is active, as before' );
    fst_assert_same( 0, $s['hook'], '... the activation hook did not run' );
    fst_assert_same( 0, $s['loud'], '... activate_plugin() was never called without "silent"' );
}

$s = fst_replay_update( 'upgrade', array( 'active' => false ) );
fst_assert( false === $s['active'] && 0 === $s['calls'] && '1.10.2' === $s['version'], 'a plugin that was NOT active before the update is updated and left inactive (no activate_plugin() at all)' );

$s = fst_replay_update( 'bulk', array( 'active' => false ) );
fst_assert( false === $s['active'] && 0 === $s['calls'], '... on the bulk route too' );

$s = fst_replay_update( 'upgrade', array( 'installed_folder' => 'ShipTracker-Shop', 'zip_folder' => 'fishotel-shiptracker-main' ) );
fst_assert_same( array( 'ShipTracker-Shop', 'another-plugin' ), $s['folders'], 'installed in a folder with another name: the update stays in that folder' );
fst_assert( $s['active'] && '1.10.2' === $s['version'] && 0 === $s['hook'], '... active, new version, no activation hook' );

$s = fst_replay_update( 'bulk', array( 'zip_folder' => 'fishotel-shiptracker' ) );
fst_assert( '' === $s['error'] && $fst_two_folders === $s['folders'] && '1.10.2' === $s['version'], 'a zip whose folder already has the right name is installed as it is' );

echo "\nWhen something goes wrong, nothing is lost and nothing is left behind\n";

foreach ( array( 'upgrade', 'bulk' ) as $route ) {
    $s = fst_replay_update( $route, array( 'refuse_moves' => true ) );
    fst_assert( '' !== $s['error'], "$route: a folder that cannot be renamed stops the update with an error" );
    fst_assert_same( $fst_two_folders, $s['folders'], '... no second copy of the plugin is left in wp-content/plugins' );
    fst_assert( '1.10.1' === $s['version'] && $s['kept'], '... the installed version and its files are still there' );
    fst_assert( true === $s['active'] && 0 === $s['hook'], '... and the plugin is active again, without the activation hook' );
}

// Another plugin's filter undoes the rename after the updater made it.
$s = fst_replay_update( 'upgrade', array( 'undo_rename' => true ) );
fst_assert( '' === $s['error'] && $fst_two_folders === $s['folders'] && '1.10.2' === $s['version'] && $s['active'] && 0 === $s['hook'], 'the rename undone by another plugin: the new files are still moved into the plugin\'s folder, active, no activation hook' );
$s = fst_replay_update( 'upgrade', array( 'undo_rename' => true, 'refuse_late_moves' => true ) );
fst_assert( '' !== $s['error'] && $fst_two_folders === $s['folders'] && '1.10.1' === $s['version'] && $s['kept'] && $s['active'] && 0 === $s['hook'], '... and when that move fails too: no second copy, the previous version is back, active, no activation hook' );

// The rename itself happens in upgrader_source_selection, before WordPress
// touches the installed plugin (not only in the safety net after it).
foreach ( array( 'upgrade', 'bulk', 'cron' ) as $route ) {
    $s = fst_replay_update( $route );
    fst_assert_same( 'fishotel-shiptracker', $s['selected'], "$route: the downloaded folder already has the plugin's folder name when WordPress installs it (upgrader_source_selection)" );
}
foreach ( array( 'upgrade', 'bulk' ) as $route ) {
    $s = fst_replay_update( $route, array( 'refuse_moves' => true ) );
    fst_assert_same( 'source_selection', $s['stage'], "$route: a rename that fails stops the update right there, before WordPress makes its backup" );
}

// Review of 1 Dec, finding 1: WordPress kept a plugin list from while the
// folder was in its temporary backup, so activate_plugin() said "no valid
// header" and the plugin stayed switched off.
$s = fst_replay_update( 'upgrade', array( 'fail_after_backup' => true, 'list_cached' => true ) );
fst_assert( '' !== $s['error'] && '1.10.1' === $s['version'] && $s['kept'] && $fst_two_folders === $s['folders'], 'update.php: the install fails AFTER the backup was made: the installed version is put back' );
fst_assert( true === $s['active'] && 0 === $s['hook'], '... and is active again, without the activation hook, although WordPress kept a plugin list from while the folder was away' );
$s = fst_replay_update( 'upgrade', array( 'list_cached' => true ) );
fst_assert( '' === $s['error'] && '1.10.2' === $s['version'] && true === $s['active'] && 0 === $s['hook'], 'update.php with that kept list and a good download: updated and active again, no activation hook' );
foreach ( array( 'bulk', 'cron' ) as $route ) {
    $s = fst_replay_update( $route, array( 'fail_after_backup' => true, 'list_cached' => true ) );
    fst_assert( '1.10.1' === $s['version'] && true === $s['active'] && 0 === $s['hook'], "$route: the same failure: the installed version is back and still active" );
}

// Review of 1 Dec, finding 2: wp-content/plugins cannot be written. WordPress
// would empty the plugin's folder, fail, and delete its own backup.
foreach ( array( 'upgrade', 'bulk' ) as $route ) {
    $s = fst_replay_update( $route, array( 'plugins_unwritable' => true ) );
    fst_assert( '' !== $s['error'] && 'source_selection' === $s['stage'], "$route: wp-content/plugins cannot be written: the update is refused before anything is touched" );
    fst_assert( '1.10.1' === $s['version'] && $s['kept'] && true === $s['active'] && 0 === $s['hook'], '... every file of the installed version is still there, and it is active' );
}

$s = fst_replay_update( 'upgrade', array( 'zip_main' => '' ) );
fst_assert( '' !== $s['error'] && '1.10.1' === $s['version'] && $s['active'] && 0 === $s['hook'] && $fst_two_folders === $s['folders'], 'a download that is not this plugin (no fishotel-shiptracker.php in it) is refused; the installed version stays, active' );

$s = fst_replay_update( 'upgrade', array( 'installed_version' => '1.9.18', 'zip_version' => '1.9.14' ) );
fst_assert( '' !== $s['error'] && '1.9.18' === $s['version'] && $s['active'] && 0 === $s['hook'] && $fst_two_folders === $s['folders'], 'a download OLDER than the installed version (main 1.9.14 over 1.9.18) is refused: never a downgrade' );

$s = fst_replay_update( 'bulk', array( 'installed_version' => '1.9.18', 'zip_version' => '1.9.14' ) );
fst_assert( '' !== $s['error'] && '1.9.18' === $s['version'] && $s['active'], '... on the bulk route too' );

$s = fst_replay_update( 'bulk', array( 'installed_version' => '1.10.1', 'zip_version' => '1.10.1' ) );
fst_assert( '' === $s['error'] && '1.10.1' === $s['version'], 'the same version again is allowed (it changes nothing)' );

echo "\nOther plugins and uploads are left alone\n";

$s = fst_replay_update( 'upgrade', array( 'plugin' => 'another-plugin/another-plugin.php', 'zip_folder' => 'another-plugin', 'zip_main' => 'another-plugin.php', 'zip_version' => '3.1.0' ) );
fst_assert( '' === $s['error'] && $fst_two_folders === $s['folders'] && '1.10.1' === $s['version'], "another plugin's update is not touched by the updater" );
fst_assert( 0 === $s['calls'] && false === $s['other'], '... and the updater activates nothing (WordPress handles that plugin itself)' );
fst_assert( array() === $wp_filesystem->moves && array() === $wp_filesystem->deletes, '... and moves or deletes nothing' );

// An uploaded zip ("Replace current with uploaded"): hook_extra has no 'plugin'.
$fst_t['hooks'] = array();
new FST_Updater( array( 'slug' => FST_PLUGIN_BASENAME, 'repo' => 'example-owner/fishotel-shiptracker', 'version' => '1.10.1', 'plugin_file' => WP_PLUGIN_DIR . '/' . FST_PLUGIN_BASENAME ) );
$wp_filesystem  = new FST_Test_Filesystem();
$upload_source  = WP_CONTENT_DIR . '/upgrade/upload/fishotel-shiptracker/';
$upload_extra   = array( 'type' => 'plugin', 'action' => 'install' );
fst_assert_same( $upload_source, apply_filters( 'upgrader_source_selection', $upload_source, dirname( $upload_source ), new stdClass(), $upload_extra ), 'an uploaded zip (no plugin named in hook_extra) keeps its own folder' );
fst_assert_same( true, apply_filters( 'upgrader_post_install', true, $upload_extra, array( 'destination' => WP_PLUGIN_DIR . '/fishotel-shiptracker/', 'destination_name' => 'fishotel-shiptracker', 'remote_destination' => WP_PLUGIN_DIR . '/fishotel-shiptracker/' ) ), '... and nothing is done after it is installed' );
fst_assert( array() === $wp_filesystem->moves && array() === $fst_t['activate_calls'], '... no move, no activation' );

echo "\nThe hooks the updater uses\n";

$pre = fst_hook_priorities( 'upgrader_pre_install' );
fst_assert( array() !== $pre && max( $pre ) < 10, 'it notes whether the plugin is active BEFORE WordPress deactivates it (upgrader_pre_install, priority below 10)' );
fst_assert( array() !== fst_hook_priorities( 'upgrader_source_selection' ), 'it renames the folder before WordPress touches the installed plugin (upgrader_source_selection)' );
$updater_source = file_get_contents( $fst_root . '/includes/class-fst-updater.php' );
preg_match_all( '/\bactivate_plugin\s*\(([^;]*);/', $updater_source, $calls );
$loud = 0;
foreach ( $calls[1] as $call_args ) {
    if ( ! preg_match( '/,\s*true\s*\)\s*$/', trim( $call_args ) ) ) {
        $loud++;
    }
}
fst_assert_same( 0, $loud, 'every activate_plugin() call in the updater passes "silent" (the activation hook cannot run from it)' );

// The updater must exist whenever ShipTracker is active, also while
// WooCommerce is off (review of 1 Dec, finding 3): otherwise WordPress
// installs GitHub's folder under its own name.
$init_body = '';
if ( preg_match( '/public function init\(\) \{(.*?)\n    \}/s', $fst_main_source, $m ) ) {
    $init_body = $m[1];
}
fst_assert_same( 1, preg_match_all( '/^\s*new FST_Updater\s*\(/m', $fst_main_source ), 'the main file creates the updater, once, as a statement of its own (nothing can skip it)' );
$updater_at = preg_match( '/^\s*new FST_Updater\(/m', $init_body, $m, PREG_OFFSET_CAPTURE ) ? $m[0][1] : false;
$wc_at      = strpos( $init_body, "class_exists( 'WooCommerce' )" );
fst_assert( false !== $updater_at && false !== $wc_at && $updater_at < $wc_at, '... on every page load, BEFORE the WooCommerce check (FisHotel_ShipTracker::init)' );
$require_at = strpos( $fst_main_source, "require_once FST_PLUGIN_DIR . 'includes/class-fst-updater.php'" );
$ctor_body  = preg_match( '/private function __construct\(\) \{(.*?)\n    \}/s', $fst_main_source, $m ) ? $m[1] : '';
fst_assert( false !== strpos( $ctor_body, "includes/class-fst-updater.php'" ) || ( false !== $require_at && false !== strpos( $init_body, "includes/class-fst-updater.php'" ) && strpos( $init_body, "includes/class-fst-updater.php'" ) < $updater_at ), '... with its file loaded before that' );

echo "\nDeactivate takes the update offer away\n";

// Deactivate: the plugin's code is not loaded any more, so no folder fix
// would run. An offer left in WordPress's list would install GitHub's
// folder beside the plugin.
fst_rmdir( WP_CONTENT_DIR );
mkdir( WP_PLUGIN_DIR, 0777, true );
fst_write_plugin( WP_PLUGIN_DIR . '/fishotel-shiptracker', '1.10.1' );
$fst_t['hooks']       = array();
$fst_t['transients']  = array();
$fst_t['http']        = array();
$fst_t['http_answer'] = array( 'code' => 200, 'body' => "<?php\n/**\n * Plugin Name: FisHotel ShipTracker\n * Version: 1.10.2\n */\n" );
new FST_Updater( array( 'slug' => FST_PLUGIN_BASENAME, 'repo' => 'example-owner/fishotel-shiptracker', 'version' => '1.10.1', 'plugin_file' => WP_PLUGIN_DIR . '/' . FST_PLUGIN_BASENAME ) );
$offer           = new stdClass();
$offer->checked  = array( FST_PLUGIN_BASENAME => '1.10.1', 'another-plugin/another-plugin.php' => '3.0.0' );
$offer->response = array( 'another-plugin/another-plugin.php' => (object) array( 'new_version' => '3.1.0' ) );
set_site_transient( 'update_plugins', $offer );
$offer = get_site_transient( 'update_plugins' );
fst_assert( isset( $offer->response[ FST_PLUGIN_BASENAME ] ), 'while active, 1.10.2 on main is offered' );
do_action( 'deactivate_' . FST_PLUGIN_BASENAME, false );
$offer = get_site_transient( 'update_plugins' );
fst_assert( is_object( $offer ) && ! isset( $offer->response[ FST_PLUGIN_BASENAME ] ), 'pressing Deactivate removes the offer from WordPress\'s update list' );
fst_assert( is_object( $offer ) && isset( $offer->response['another-plugin/another-plugin.php'] ), '... and leaves other plugins\' offers alone' );
set_site_transient( 'update_plugins', $offer );
$offer = get_site_transient( 'update_plugins' );
fst_assert( ! isset( $offer->response[ FST_PLUGIN_BASENAME ] ), '... and it does not come back when WordPress saves the list again in the same request' );

// ---------------------------------------------------------------------------
// 2. The update check.
// ---------------------------------------------------------------------------
echo "\nThe update check\n";

/** A fresh updater on a site with the given installed version; returns the transient after one check. */
function fst_check( $installed, $on_github, $stale_offer = false, $fresh = true ) {
    global $fst_t;
    if ( $fresh ) {
        fst_rmdir( WP_CONTENT_DIR );
        mkdir( WP_PLUGIN_DIR, 0777, true );
        fst_write_plugin( WP_PLUGIN_DIR . '/fishotel-shiptracker', $installed );
        $fst_t['hooks']      = array();
        $fst_t['transients'] = array();
        $fst_t['http']       = array();
        new FST_Updater( array( 'slug' => FST_PLUGIN_BASENAME, 'repo' => 'example-owner/fishotel-shiptracker', 'version' => $installed, 'plugin_file' => WP_PLUGIN_DIR . '/' . FST_PLUGIN_BASENAME ) );
    }
    $fst_t['http_answer'] = null === $on_github
        ? array( 'code' => 404, 'body' => 'Not Found' )
        : array( 'code' => 200, 'body' => "<?php\n/**\n * Plugin Name: FisHotel ShipTracker\n * Version: {$on_github}\n */\n" );
    $transient           = new stdClass();
    $transient->checked  = array( FST_PLUGIN_BASENAME => $installed );
    $transient->response = array();
    if ( $stale_offer ) {
        $transient->response[ FST_PLUGIN_BASENAME ] = (object) array( 'new_version' => '1.9.99', 'package' => 'https://example.invalid/stale.zip' );
    }
    return apply_filters( 'pre_set_site_transient_update_plugins', $transient );
}

$t = fst_check( '1.9.18', '1.9.14' );
fst_assert( ! isset( $t->response[ FST_PLUGIN_BASENAME ] ), 'main has 1.9.14, the site has 1.9.18: no update is offered (never a downgrade)' );
$t = fst_check( '1.9.18', '1.9.14', true );
fst_assert( ! isset( $t->response[ FST_PLUGIN_BASENAME ] ), '... and an offer left over from before is taken away' );
$t = fst_check( '1.10.1', '1.10.1' );
fst_assert( ! isset( $t->response[ FST_PLUGIN_BASENAME ] ), 'the same version: no update is offered' );
$t = fst_check( '1.9.18', '1.10.1' );
fst_assert( isset( $t->response[ FST_PLUGIN_BASENAME ] ) && '1.10.1' === $t->response[ FST_PLUGIN_BASENAME ]->new_version, 'main has 1.10.1, the site has 1.9.18: the update is offered' );
fst_assert( isset( $t->response[ FST_PLUGIN_BASENAME ] ) && 'https://github.com/example-owner/fishotel-shiptracker/archive/refs/heads/main.zip' === $t->response[ FST_PLUGIN_BASENAME ]->package, "... with the main branch's zip as the download" );
fst_assert( 1 === count( $fst_t['http'] ) && 0 === strpos( $fst_t['http'][0], 'https://raw.githubusercontent.com/example-owner/fishotel-shiptracker/main/fishotel-shiptracker.php' ), '... read from the plugin file on the main branch (one request)' );
fst_assert_same( 21600, isset( $fst_t['transients']['fst_github_update'] ) ? $fst_t['transients']['fst_github_update']['ttl'] : 0, 'the answer is kept for six hours' );

fst_check( '1.9.18', '1.10.2', false, false );
fst_assert_same( 1, count( $fst_t['http'] ), 'a second check inside the six hours asks GitHub nothing' );

// "Check for Updates" on the Plugins page.
$links = apply_filters( 'plugin_row_meta', array(), FST_PLUGIN_BASENAME );
fst_assert( 1 === count( $links ) && false !== strpos( $links[0], 'Check for Updates' ) && false !== strpos( $links[0], 'fst_check_update=1' ), 'the plugin\'s row has a "Check for Updates" link' );
fst_assert_same( array(), apply_filters( 'plugin_row_meta', array(), 'another-plugin/another-plugin.php' ), '... and other plugins\' rows do not' );

$fst_php_messages = array();
$_GET             = array( 'fst_check_update' => '1' );
do_action( 'admin_init' );
fst_assert( 1 === count( $fst_t['http'] ) && array() === $fst_t['redirects'], 'the link without its security code does nothing' );
fst_assert_same( array(), $fst_php_messages, '... and writes no PHP warning to the log' );

$_GET = array( 'fst_check_update' => '1', '_wpnonce' => 'valid' );
try {
    do_action( 'admin_init' );
} catch ( FST_Test_Redirect $e ) {
    // Expected: the plugin redirects back to the Plugins page.
}
fst_assert( 2 === count( $fst_t['http'] ), '"Check for Updates" asks GitHub again at once, inside the six hours' );
fst_assert( 1 === count( $fst_t['redirects'] ) && false !== strpos( $fst_t['redirects'][0], 'plugins.php' ), '... and goes back to the Plugins page' );

/** The line the Plugins page shows after "Check for Updates". */
function fst_checked_notice() {
    $_GET = array( 'fst_checked' => '1' );
    ob_start();
    do_action( 'admin_notices' );
    $_GET = array();
    return trim( strip_tags( ob_get_clean() ) );
}
fst_assert_same( 'FisHotel ShipTracker 1.10.2 is available (you have 1.9.18). Use "update now" in its row below.', html_entity_decode( fst_checked_notice(), ENT_QUOTES ), '... where one line says what was found: a newer version' );
$fst_t['transients']['fst_github_update'] = array( 'value' => array( 'version' => '1.9.14', 'package' => 'x' ), 'ttl' => 21600 );
fst_assert_same( 'Checked just now: you have FisHotel ShipTracker 1.9.18 and there is no newer version to install.', fst_checked_notice(), '... nothing newer (main is behind the site)' );
$fst_t['transients']['fst_github_update'] = array( 'value' => array(), 'ttl' => 1800 );
fst_assert( false !== strpos( fst_checked_notice(), 'could not reach GitHub' ), '... or that GitHub could not be reached' );
$_GET = array();
fst_assert_same( '', ( function () {
    ob_start();
    do_action( 'admin_notices' );
    return ob_get_clean();
} )(), 'no line on the Plugins page without a check' );

$t = fst_check( '1.9.18', null );
fst_assert( ! isset( $t->response[ FST_PLUGIN_BASENAME ] ), 'GitHub not reachable: no update is offered' );
fst_check( '1.9.18', null, false, false );
fst_assert_same( 1, count( $fst_t['http'] ), '... and it is not asked again on every page (the failure is kept for a while)' );
fst_assert( isset( $fst_t['transients']['fst_github_update'] ) && $fst_t['transients']['fst_github_update']['ttl'] > 0 && $fst_t['transients']['fst_github_update']['ttl'] <= 3600, '... for an hour at most' );

// ---------------------------------------------------------------------------
// 3. Activation: when the one-time EasyPost run is asked for.
// ---------------------------------------------------------------------------
echo "\nPressing Activate (or deactivate, then activate; or a restore from a backup)\n";

fst_site( array( 'fst_db_version' => '1.4.0' ) );
FST_Activator::activate();
fst_assert_same( 0, fst_tracking_run(), 'a site at database 1.4.0 (as live): the next tracking run does not start the EasyPost run' );
fst_assert( ! array_key_exists( FST_T_OLD_FLAG, $fst_t['options'] ) && ! fst_request_waiting(), '... nothing is left waiting for a later run either' );
fst_assert_same( FST_DB_VERSION, get_option( 'fst_db_version' ), '... and activation still does its real work (tables, database version)' );
fst_assert( $fst_t['serial_seeded'] > 0 && array() !== $fst_t['dbdelta'], '... (letter serial counter, dbDelta)' );

fst_site( array( 'fst_db_version' => FST_DB_VERSION ) );
FST_Activator::activate();
FST_Activator::activate();
fst_assert_same( 0, fst_tracking_run(), 'a site already on this version, activated twice: no EasyPost run' );

fst_site( array( 'fst_db_version' => '1.1.0' ) );
FST_Activator::activate();
fst_assert_same( 0, fst_tracking_run(), 'a site at database 1.1.0 (the first with EasyPost support): no EasyPost run' );

fst_site( array() );
$fst_t['easypost_keys'] = false;
FST_Activator::activate();
fst_assert_same( 0, fst_tracking_run(), 'a first install, no EasyPost key yet: no EasyPost run' );
$fst_t['easypost_keys'] = true;
fst_assert_same( 0, fst_tracking_run(), '... and none later, when a key is saved (nothing was left waiting)' );
fst_assert_same( FST_DB_VERSION, get_option( 'fst_db_version' ), '... the first install is set up as before' );

fst_site( array( 'fst_db_version' => '1.0.0' ) );
FST_Activator::activate();
fst_assert_same( 1, fst_tracking_run(), 'a site from BEFORE EasyPost support (database 1.0.0): the one-time run is still asked for' );
fst_assert_same( 0, fst_tracking_run(), '... once' );

echo "\nThe database step on a page load (FST_Activator::maybe_update)\n";

fst_site( array( 'fst_db_version' => '1.0.0' ) );
$fst_t['easypost_keys'] = false;
FST_Activator::maybe_update();
fst_assert_same( 0, fst_tracking_run(), 'from database 1.0.0 with no EasyPost key: nothing runs yet' );
$fst_t['easypost_keys'] = true;
fst_assert_same( 1, fst_tracking_run(), '... and the one-time run starts at the first tracking run after a key is saved' );
fst_assert_same( 0, fst_tracking_run(), '... once' );

fst_site( array( 'fst_db_version' => '1.4.0' ) );
FST_Activator::maybe_update();
fst_assert( FST_DB_VERSION === get_option( 'fst_db_version' ) && $fst_t['serial_seeded'] > 0, 'from database 1.4.0: the step to ' . FST_DB_VERSION . ' runs and the letter serial counter is seeded' );
fst_assert_same( 0, fst_tracking_run(), '... with no EasyPost run' );

fst_site( array() );
FST_Activator::maybe_update();
fst_assert_same( 0, fst_tracking_run(), 'no stored database version at all (files copied in, never activated): tables are made, no EasyPost run' );

// ---------------------------------------------------------------------------
// 4. The flag that 1.10.0 and earlier wrote.
// ---------------------------------------------------------------------------
echo "\nThe old flag (fst_easypost_backfill_pending) is never acted on\n";

// The update from 1.9.18 through update.php?action=upgrade-plugin: the OLD
// activation code, still in memory, has just written the flag and its own
// database version; the next request loads this code.
fst_site( array( 'fst_db_version' => '1.4.0', FST_T_OLD_FLAG => 'yes', 'fst_activated' => true ) );
fst_assert_same( 0, fst_tracking_run(), 'written by the old activation code during the update, EasyPost key saved: the tracking run of this code does not start the EasyPost run' );
fst_assert( ! array_key_exists( FST_T_OLD_FLAG, $fst_t['options'] ), '... and removes the flag' );
fst_assert_same( 0, fst_tracking_run(), '... and the next run does nothing either' );

fst_site( array( 'fst_db_version' => '1.4.0', FST_T_OLD_FLAG => 'yes' ) );
FST_Activator::maybe_update();
fst_assert( ! array_key_exists( FST_T_OLD_FLAG, $fst_t['options'] ), 'the database step removes the flag' );
fst_assert( FST_DB_VERSION === get_option( 'fst_db_version' ) && $fst_t['serial_seeded'] > 0, '... and still goes from 1.4.0 (written by the old activation code) to ' . FST_DB_VERSION . ' and seeds the letter serial counter' );
fst_assert( ! fst_request_waiting() && 0 === fst_tracking_run(), '... without asking for the EasyPost run' );

fst_site( array( 'fst_db_version' => FST_DB_VERSION, FST_T_OLD_FLAG => 'yes' ) );
FST_Activator::activate();
fst_assert( ! array_key_exists( FST_T_OLD_FLAG, $fst_t['options'] ) && 0 === fst_tracking_run(), 'activation removes the flag too' );

fst_assert( $fst_has_request_class && method_exists( 'FST_Backfill_Request', 'retire_old_flag' ), 'the request has its own class (includes/class-fst-backfill-request.php)' );
if ( $fst_has_request_class && method_exists( 'FST_Backfill_Request', 'retire_old_flag' ) ) {
    fst_site( array( 'fst_db_version' => FST_DB_VERSION, FST_T_OLD_FLAG => 'yes' ) );
    FST_Backfill_Request::retire_old_flag();
    fst_assert( ! array_key_exists( FST_T_OLD_FLAG, $fst_t['options'] ), 'FST_Backfill_Request::retire_old_flag() removes it' );
    fst_assert_same( false, FST_Backfill_Request::retire_old_flag(), '... and does nothing when it is not there' );
}

// The first thing this code does on a page load, before the tracker (and so
// any cron callback) exists.
$init = '';
if ( preg_match( '/public function init\(\) \{(.*?)\n    \}/s', $fst_main_source, $m ) ) {
    $init = $m[1];
}
$retire_at = strpos( $init, 'FST_Backfill_Request::retire_old_flag(' );
$hooks_at  = strpos( $init, '$this->init_hooks()' );
fst_assert( false !== $retire_at && false !== $hooks_at && $retire_at < $hooks_at, 'on every page load the flag is removed BEFORE the tracker and its cron callbacks are set up (FisHotel_ShipTracker::init)' );
fst_assert( false === strpos( file_get_contents( $fst_root . '/includes/class-fst-tracker.php' ), "get_option( '" . FST_T_OLD_FLAG . "'" ), 'the tracker no longer reads the old flag' );
$writes = 0;
foreach ( array_merge( glob( $fst_root . '/includes/*.php' ), glob( $fst_root . '/includes/*/*.php' ), array( $fst_root . '/fishotel-shiptracker.php' ) ) as $file ) {
    $writes += preg_match_all( "/(update_option|add_option)\(\s*'" . FST_T_OLD_FLAG . "'/", file_get_contents( $file ) );
}
fst_assert_same( 0, $writes, 'no code writes the old flag any more' );

// ---------------------------------------------------------------------------
// 5. The request (the settings button).
// ---------------------------------------------------------------------------
echo "\nThe request the settings button makes\n";

if ( $fst_has_request_class ) {
    fst_site( array( 'fst_db_version' => FST_DB_VERSION ) );
    fst_assert_same( false, FST_Backfill_Request::is_waiting(), 'nothing is waiting on a site that never asked' );
    fst_assert_same( 2, FST_Backfill_Request::count_shipments(), 'the button can say how many USPS packages it would register' );

    FST_Backfill_Request::make( 'settings' );
    fst_assert_same( true, FST_Backfill_Request::is_waiting(), 'pressing the button leaves a request waiting' );
    FST_Backfill_Request::cancel();
    fst_assert( ! FST_Backfill_Request::is_waiting() && 0 === fst_tracking_run(), 'cancelled before the tracking run: nothing is registered' );

    FST_Backfill_Request::make( 'settings' );
    fst_assert_same( 1, fst_tracking_run(), 'not cancelled: the next tracking run registers them' );
    fst_assert( ! FST_Backfill_Request::is_waiting() && 0 === fst_tracking_run(), '... once' );

    fst_assert_same( false, FST_Backfill_Request::make( 'something-else' ), 'a request from an unknown source is not stored' );
    fst_site( array( 'fst_db_version' => FST_DB_VERSION, FST_T_REQUEST => 'yes' ) );
    fst_assert( ! FST_Backfill_Request::is_waiting() && 0 === fst_tracking_run(), 'a bare "yes" under the new name (not what this code writes) is not a request' );

    fst_assert_same( true, FST_Backfill_Request::is_pre_easypost_version( '1.0.0' ), 'database 1.0.0 is from before EasyPost support' );
    fst_assert_same( false, FST_Backfill_Request::is_pre_easypost_version( '1.1.0' ), '1.1.0 is not' );
    fst_assert_same( false, FST_Backfill_Request::is_pre_easypost_version( false ), 'no stored version (a first install) is not' );
    fst_assert_same( false, FST_Backfill_Request::is_pre_easypost_version( '' ), 'an empty stored version is not' );
} else {
    fst_assert( false, 'the request class is missing (includes/class-fst-backfill-request.php)' );
}

// The settings button's own checks (AJAX fst_easypost_backfill).
$ajax_body = preg_match( '/public function ajax_easypost_backfill\(\) \{(.*?)\n    \}/s', $fst_main_source, $m ) ? $m[1] : '';
$first_act = min( array_filter( array( strpos( $ajax_body, 'FST_Backfill_Request::make(' ), strpos( $ajax_body, 'FST_Backfill_Request::cancel(' ) ), 'is_int' ) ?: array( 0 ) );
$nonce_at  = strpos( $ajax_body, "check_ajax_referer( 'fst_nonce', 'nonce' )" );
$cap_at    = strpos( $ajax_body, "current_user_can( 'manage_woocommerce' )" );
fst_assert( false !== $nonce_at && $nonce_at < $first_act, 'the settings button checks its security code before it asks for or cancels anything' );
fst_assert( false !== $cap_at && $cap_at < $first_act && preg_match( "/current_user_can\( 'manage_woocommerce' \) \)\s*\{\s*wp_send_json_error/", $ajax_body ), '... and that the user may manage the shop (else it stops)' );
fst_assert( false === strpos( $ajax_body, 'Asked for.' ) && false !== strpos( $ajax_body, 'You can cancel it here until then' ), '... and after the press it says in plain words when it happens and that it can be cancelled' );

echo "\nWhat the settings cell says (Settings > Carriers > EasyPost)\n";

if ( ! function_exists( 'esc_html_e' ) ) {
    function esc_html_e( $text, $domain = 'default' ) {
        echo $text;
    }
}
require_once $fst_root . '/includes/class-fst-settings.php';
fst_site( array( 'fst_db_version' => FST_DB_VERSION ) );
$cell = html_entity_decode( strip_tags( FST_Settings::backfill_box_html() ), ENT_QUOTES );
fst_assert( false === stripos( $cell, 'on their way are not registered' ) && false === stripos( $cell, 'on its way is not registered' ), 'the count never calls the rows "on their way" (old Unknown / Label Created records are counted too)' );
fst_assert( false !== strpos( $cell, '2 USPS packages' ) && false !== stripos( $cell, 'old records' ), '... it says how many, and that old records are counted' );
fst_assert( false !== strpos( $cell, '1 of them' ) && false !== strpos( $cell, 'Unknown' ), '... how many of them are still "Unknown" or "Label Created"' );
fst_assert( false !== strpos( $cell, 'March 2, 2025' ), '... and when the oldest one was added' );
fst_assert( 0 === strpos( trim( $cell ), 'While an EasyPost key is saved and USPS routing is not' ), 'the first line says when a new USPS package is registered by itself (a key saved, routing not "Never")' );
fst_assert( false === strpos( $cell, 'never done by itself' ), '... and does not say "never done by itself" (an upgrade from before EasyPost support still asks once)' );
$confirm = preg_match( '/data-confirm="([^"]*)"/', FST_Settings::backfill_box_html(), $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
fst_assert( false !== stripos( $confirm, 'charges' ) && false !== stripos( $confirm, 'old records' ), 'the confirm question names the cost and that old records are included' );

echo "\nThe details window\n";

fst_check( '1.10.1', '1.10.2' );
$info = apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'fishotel-shiptracker' ) );
fst_assert( is_object( $info ) && false !== strpos( $info->sections['changelog'], '/blob/main/CHANGELOG.md' ), 'its Changelog tab links to the CHANGELOG on the main branch (not to the commit list)' );

// ---------------------------------------------------------------------------
// 6. The zip WordPress downloads.
// ---------------------------------------------------------------------------
echo "\nThe main-branch zip\n";

$ignored = array();
foreach ( file( $fst_root . '/.gitattributes', FILE_IGNORE_NEW_LINES ) as $line ) {
    if ( preg_match( '/^(\S+)\s+export-ignore\s*$/', $line, $m ) ) {
        $ignored[] = $m[1];
    }
}
sort( $ignored );
fst_assert_same( array( '/.gitattributes', '/.github', '/.gitignore', '/CLAUDE.md', '/tests' ), $ignored, 'what the zip leaves out: tests, .github, CLAUDE.md, the two git files; nothing else' );
$needed = array();
foreach ( array_merge( glob( $fst_root . '/*.php' ), glob( $fst_root . '/includes/*.php' ), glob( $fst_root . '/includes/*/*.php' ), glob( $fst_root . '/admin/views/*.php' ) ) as $file ) {
    if ( preg_match( '/(require|include)(_once)?[^;]*(tests\/|\.github|CLAUDE\.md|\.gitattributes|\.gitignore)/', file_get_contents( $file ) ) ) {
        $needed[] = basename( $file );
    }
}
fst_assert_same( array(), $needed, 'no plugin file loads anything the zip leaves out' );

restore_error_handler();
echo 0 === $fst_fail ? "\nALL PASSED\n" : "\n{$fst_fail} FAILED\n";
exit( 0 === $fst_fail ? 0 : 1 );
