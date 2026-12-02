<?php
/**
 * GitHub-based plugin auto-updater (raw-branch pattern, no releases).
 *
 * Reads the plugin header version directly from the main branch on GitHub
 * and installs the main branch's zip. No releases or tags.
 *
 * Workflow:
 *   1. Bump the version in fishotel-shiptracker.php (header + FST_VERSION)
 *   2. Commit and push to main
 *   3. WordPress shows "update available" on the Plugins page (within six
 *      hours, or at once with the row's "Check for Updates" link)
 *
 * An update only replaces the files (since 1.10.1):
 *   - It never runs the activation hook. WordPress has two update methods.
 *     Plugin_Upgrader::bulk_upgrade() (the Plugins page's "update now",
 *     Dashboard > Updates, WP-CLI) leaves the plugin active throughout.
 *     Plugin_Upgrader::upgrade() (update.php?action=upgrade-plugin)
 *     deactivates it first, silently, and counts on a second browser
 *     request to activate it again; the background updater uses the same
 *     method without deactivating. So this class notes whether the plugin
 *     was active before WordPress touched it (remember_active()) and, when
 *     WordPress has deactivated it, puts that back itself, silently
 *     (restore_active()): no activation hook, and a plugin that was not
 *     active stays that way.
 *   - GitHub's zip unpacks to "<repo>-main/". The folder is renamed to the
 *     one the plugin is installed in BEFORE WordPress touches the installed
 *     plugin (fix_folder_name() on upgrader_source_selection). If that
 *     cannot be done, or the download is not this plugin, or it is older
 *     than what is installed, or the plugins folder cannot be written, the
 *     update stops there and nothing has changed.
 *   - Deactivate removes the update offer (withdraw_offer()): an inactive
 *     plugin's code is not loaded, so nothing above would run for it.
 *     The updater is created on every page load while the plugin is
 *     active, also when WooCommerce is not.
 *
 * @package FisHotel_ShipTracker
 */

defined( 'ABSPATH' ) || exit;

class FST_Updater {

    /** @var string Plugin basename */
    private $slug;

    /** @var string GitHub owner/repo */
    private $repo;

    /** @var string Current plugin version */
    private $version;

    /** @var string Absolute path to main plugin file */
    private $plugin_file;

    /** @var string Branch to track */
    private $branch = 'main';

    /** @var string Transient key for caching */
    private $cache_key = 'fst_github_update';

    /** @var int Cache lifetime in seconds (6 hours) */
    private $cache_ttl = 21600;

    /** @var bool|null Was the plugin active when its update started? null = no update of it in this request. */
    private $was_active = null;

    /** @var bool Was it active for the whole network (multisite)? */
    private $was_network_active = false;

    /** @var bool Deactivated in this request: no update is offered for it. */
    private $withdrawn = false;

    /**
     * Constructor.
     */
    public function __construct( $args ) {
        $this->slug        = $args['slug'];
        $this->repo        = $args['repo'];
        $this->version     = $args['version'];
        $this->plugin_file = $args['plugin_file'];

        // Core update hooks.
        add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
        add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );

        // The update itself. Priority 1: before WordPress deactivates the
        // plugin on the same filter at priority 10.
        add_filter( 'upgrader_pre_install', array( $this, 'remember_active' ), 1, 2 );
        add_filter( 'upgrader_source_selection', array( $this, 'fix_folder_name' ), 10, 4 );
        add_filter( 'upgrader_post_install', array( $this, 'after_install' ), 10, 3 );
        add_filter( 'upgrader_install_package_result', array( $this, 'after_package_result' ), 10, 2 );

        // Deactivate: take the update offer away. The code of an inactive
        // plugin is not loaded, so none of the above would run for it.
        add_action( 'deactivate_' . $this->slug, array( $this, 'withdraw_offer' ), 10, 0 );

        // "Check for Updates" link on the Plugins page.
        add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 2 );

        // Handle the manual check request, and say what it found.
        add_action( 'admin_init', array( $this, 'handle_manual_check' ) );
        add_action( 'admin_notices', array( $this, 'checked_notice' ) );
    }

    /**
     * Add "Check for Updates" link to the plugin row meta on the Plugins page.
     */
    public function plugin_row_meta( $links, $file ) {
        if ( $file !== $this->slug ) {
            return $links;
        }

        $check_url = wp_nonce_url(
            admin_url( 'plugins.php?fst_check_update=1' ),
            'fst_check_update'
        );

        $links[] = '<a href="' . esc_url( $check_url ) . '">' . esc_html__( 'Check for Updates', 'fishotel-shiptracker' ) . '</a>';

        return $links;
    }

    /**
     * Handle the manual "Check for Updates" click.
     */
    public function handle_manual_check() {
        if ( ! isset( $_GET['fst_check_update'] ) ) {
            return;
        }

        if ( ! current_user_can( 'update_plugins' ) ) {
            return;
        }

        $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'fst_check_update' ) ) {
            return;
        }

        delete_transient( $this->cache_key );
        delete_site_transient( 'update_plugins' );
        wp_update_plugins();

        wp_safe_redirect( admin_url( 'plugins.php?fst_checked=1' ) );
        exit;
    }

    /**
     * After "Check for Updates": one line on the Plugins page saying what
     * the check found (it reads the answer the check has just stored).
     */
    public function checked_notice() {
        if ( ! isset( $_GET['fst_checked'] ) || ! current_user_can( 'update_plugins' ) ) {
            return;
        }

        $remote    = get_transient( $this->cache_key );
        $installed = $this->installed_version();
        $class     = 'notice-info';

        if ( ! is_array( $remote ) || empty( $remote['version'] ) ) {
            $class   = 'notice-warning';
            $message = __( 'FisHotel ShipTracker could not reach GitHub to check for an update. Nothing was changed. Try again in a few minutes.', 'fishotel-shiptracker' );
        } elseif ( version_compare( $remote['version'], $installed, '>' ) ) {
            $message = sprintf(
                /* translators: 1: available version, 2: installed version */
                __( 'FisHotel ShipTracker %1$s is available (you have %2$s). Use "update now" in its row below.', 'fishotel-shiptracker' ),
                $remote['version'],
                $installed
            );
        } else {
            $message = sprintf(
                /* translators: %s: installed version */
                __( 'Checked just now: you have FisHotel ShipTracker %s and there is no newer version to install.', 'fishotel-shiptracker' ),
                $installed
            );
        }

        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
    }

    /**
     * Check GitHub for a newer version and inject it into the update transient.
     */
    public function check_for_update( $transient ) {
        if ( $this->withdrawn && is_object( $transient ) ) {
            unset( $transient->response[ $this->slug ] );
            return $transient;
        }

        if ( empty( $transient->checked ) ) {
            return $transient;
        }

        $remote = $this->get_remote_info();

        if ( ! $remote ) {
            return $transient;
        }

        // Read the on-disk version so that after an in-request update
        // we compare against the newly installed version.
        $current_version = $this->installed_version();

        // Only a HIGHER version on main is an update. A lower one (main
        // behind the site) is never offered, and an offer left over from
        // before is taken away.
        if ( version_compare( $remote['version'], $current_version, '>' ) ) {
            $transient->response[ $this->slug ] = (object) array(
                'slug'         => dirname( $this->slug ),
                'plugin'       => $this->slug,
                'new_version'  => $remote['version'],
                'url'          => 'https://github.com/' . $this->repo,
                'package'      => $remote['package'],
                'icons'        => array(),
                'banners'      => array(),
                'tested'       => '',
                'requires'     => '5.8',
                'requires_php' => '7.4',
            );
        } else {
            unset( $transient->response[ $this->slug ] );
        }

        return $transient;
    }

    /**
     * Deactivate (the owner pressing it, not WordPress's silent deactivation
     * during an update): remove this plugin's offer from WordPress's update
     * list. Once inactive, its code is not loaded, so the folder fix would
     * not run and an update would install GitHub's folder
     * ("fishotel-shiptracker-main") beside the plugin. WordPress's next full
     * check builds the list without it; it comes back after Activate.
     */
    public function withdraw_offer() {
        $this->withdrawn = true;

        $transient = get_site_transient( 'update_plugins' );
        if ( is_object( $transient ) && isset( $transient->response[ $this->slug ] ) ) {
            unset( $transient->response[ $this->slug ] );
            // check_for_update() runs again on this save and keeps it out.
            set_site_transient( 'update_plugins', $transient );
        }
    }

    /**
     * Provide plugin info for the "View Details" popup.
     */
    public function plugin_info( $result, $action, $args ) {
        if ( 'plugin_information' !== $action ) {
            return $result;
        }

        if ( ! isset( $args->slug ) || dirname( $this->slug ) !== $args->slug ) {
            return $result;
        }

        $remote = $this->get_remote_info();

        if ( ! $remote ) {
            return $result;
        }

        $plugin_data = get_plugin_data( $this->plugin_file );

        return (object) array(
            'name'          => $plugin_data['Name'],
            'slug'          => dirname( $this->slug ),
            'version'       => $remote['version'],
            'author'        => $plugin_data['Author'],
            'homepage'      => $plugin_data['PluginURI'],
            'requires'      => '5.8',
            'requires_php'  => '7.4',
            'tested'        => '',
            'download_link' => $remote['package'],
            'sections'      => array(
                'description' => $plugin_data['Description'],
                'changelog'   => '<p><a href="' . esc_url( 'https://github.com/' . $this->repo . '/blob/' . $this->branch . '/CHANGELOG.md' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'What changed in each version (CHANGELOG)', 'fishotel-shiptracker' ) . '</a></p>',
            ),
        );
    }

    /**
     * The version of the plugin file on disk (the running code's version
     * when the file cannot be read).
     *
     * @return string
     */
    private function installed_version() {
        if ( function_exists( 'get_plugin_data' ) && file_exists( $this->plugin_file ) ) {
            $plugin_data = get_plugin_data( $this->plugin_file, false, false );
            if ( ! empty( $plugin_data['Version'] ) ) {
                return $plugin_data['Version'];
            }
        }
        return $this->version;
    }

    /**
     * Is this WordPress updating THIS plugin? Both update methods name the
     * plugin in hook_extra; an uploaded zip ("Replace current with
     * uploaded") and every other plugin's update do not.
     *
     * @param mixed $hook_extra
     * @return bool
     */
    private function is_own_update( $hook_extra ) {
        return is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $this->slug;
    }

    /**
     * Before the update: note whether the plugin is active.
     *
     * upgrader_pre_install, priority 1. On update.php?action=upgrade-plugin
     * WordPress deactivates the plugin on this same filter at priority 10.
     *
     * @param bool|WP_Error $response
     * @param array         $hook_extra
     * @return bool|WP_Error Unchanged.
     */
    public function remember_active( $response, $hook_extra = array() ) {
        if ( $this->is_own_update( $hook_extra ) && function_exists( 'is_plugin_active' ) ) {
            $this->was_active         = (bool) is_plugin_active( $this->slug );
            $this->was_network_active = function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $this->slug );
        }
        return $response;
    }

    /**
     * After the update, or after it failed: when the plugin was active
     * before and WordPress has deactivated it for the update, make it
     * active again, SILENTLY (no activation hook). Nothing happens when it
     * is still active, when it was not active before, or when its file is
     * not there (WordPress is still putting the old version back).
     */
    public function restore_active() {
        if ( true !== $this->was_active ) {
            return;
        }
        if ( ! function_exists( 'is_plugin_active' ) || ! function_exists( 'activate_plugin' ) || is_plugin_active( $this->slug ) ) {
            return;
        }
        if ( ! file_exists( WP_PLUGIN_DIR . '/' . $this->slug ) ) {
            return;
        }
        // WordPress's activation looks the plugin up in its list of
        // plugins, which it keeps for the whole request. That list may have
        // been read while the folder was in WordPress's temporary backup (an
        // update that failed after the backup was made), and then does not
        // name the plugin: the activation would be refused and the plugin
        // would stay switched off. Read the folder again first.
        if ( function_exists( 'wp_clean_plugins_cache' ) ) {
            wp_clean_plugins_cache( false );
        } elseif ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( 'plugins', 'plugins' );
        }
        activate_plugin( $this->slug, '', $this->was_network_active, true );
    }

    /**
     * Give the unpacked folder the name of the folder the plugin is
     * installed in, before WordPress installs it.
     *
     * GitHub's zip unpacks to "<repo>-main/"; WordPress installs a folder
     * under its own name, so without this the update would land beside the
     * plugin instead of in its place. This runs on upgrader_source_selection:
     * the folder is still in WordPress's working directory and the installed
     * plugin has not been touched, so every refusal here leaves the site
     * exactly as it was.
     *
     * @param string|WP_Error $source        The unpacked folder.
     * @param string          $remote_source The working directory it is in.
     * @param WP_Upgrader     $upgrader
     * @param array           $hook_extra
     * @return string|WP_Error The folder to install, or why not.
     */
    public function fix_folder_name( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
        global $wp_filesystem;

        if ( is_wp_error( $source ) || ! $this->is_own_update( $hook_extra ) || ! is_object( $wp_filesystem ) ) {
            return $source;
        }

        $folder    = dirname( $this->slug );
        $main_file = basename( $this->slug );
        $from      = untrailingslashit( $source );

        // A single-file plugin has no folder to name.
        if ( '.' === $folder || '' === $folder ) {
            return $source;
        }

        // A plugins folder that cannot be written: WordPress would copy the
        // installed plugin to its backup, empty the folder, fail to remove
        // it, fail to put the backup back and then delete the backup. Stop
        // here, while nothing has been touched.
        $plugins_dir = untrailingslashit( method_exists( $wp_filesystem, 'wp_plugins_dir' ) ? $wp_filesystem->wp_plugins_dir() : WP_PLUGIN_DIR );
        if ( method_exists( $wp_filesystem, 'is_writable' ) && ( ! $wp_filesystem->is_writable( $plugins_dir ) || ( $wp_filesystem->exists( $plugins_dir . '/' . $folder ) && ! $wp_filesystem->is_writable( $plugins_dir . '/' . $folder ) ) ) ) {
            return new WP_Error(
                'fst_update_unwritable',
                __( 'WordPress cannot write to the plugins folder, so the update cannot be installed. Nothing was changed: the installed version is still in place.', 'fishotel-shiptracker' )
            );
        }

        // Is it this plugin at all?
        if ( ! $wp_filesystem->exists( $from . '/' . $main_file ) ) {
            return new WP_Error(
                'fst_update_not_this_plugin',
                __( 'The update that was downloaded is not FisHotel ShipTracker. Nothing was changed: the installed version is still in place.', 'fishotel-shiptracker' )
            );
        }

        // Never a downgrade: the main branch may be behind this site.
        $contents = $wp_filesystem->get_contents( $from . '/' . $main_file );
        if ( is_string( $contents ) && preg_match( '/^[\s*]*Version:\s*(\d[^\s]*)\s*$/mi', $contents, $matches ) ) {
            $installed = $this->installed_version();
            if ( version_compare( $matches[1], $installed, '<' ) ) {
                return new WP_Error(
                    'fst_update_older',
                    sprintf(
                        /* translators: 1: downloaded version, 2: installed version */
                        __( 'The update that was downloaded is version %1$s, which is older than the installed version %2$s. Nothing was changed.', 'fishotel-shiptracker' ),
                        $matches[1],
                        $installed
                    )
                );
            }
        }

        if ( basename( $from ) === $folder ) {
            return $source;
        }

        $to = dirname( $from ) . '/' . $folder;

        if ( $wp_filesystem->exists( $to ) || ! $wp_filesystem->move( $from, $to ) ) {
            return new WP_Error(
                'fst_update_rename_failed',
                __( 'The update was downloaded, but its folder could not be given the plugin\'s folder name. Nothing was changed: the installed version is still in place.', 'fishotel-shiptracker' )
            );
        }

        return trailingslashit( $to );
    }

    /**
     * After WordPress installed the new files.
     *
     * The folder already has its name (fix_folder_name()), so normally the
     * only thing left is the active state. No activation hook runs here or
     * anywhere else in an update: the activation hook is for the owner
     * pressing Activate.
     *
     * @param bool|WP_Error $response   True, or an error from an earlier filter.
     * @param array         $hook_extra
     * @param array         $result     WordPress's install result.
     * @return bool|WP_Error
     */
    public function after_install( $response, $hook_extra = array(), $result = array() ) {
        global $wp_filesystem;

        if ( is_wp_error( $response ) || ! $this->is_own_update( $hook_extra ) ) {
            return $response;
        }

        // Safety net: something (another plugin's filter) undid the rename
        // and the new files are in a folder with another name. Move them;
        // if that cannot be done, leave no second copy of the plugin behind
        // when WordPress still has the previous version to put back.
        $folder    = dirname( $this->slug );
        $installed = isset( $result['destination_name'] ) ? (string) $result['destination_name'] : '';

        if ( '' !== $installed && '.' !== $folder && $installed !== $folder && is_object( $wp_filesystem ) && ! empty( $result['remote_destination'] ) ) {
            $from = untrailingslashit( $result['remote_destination'] );
            $to   = dirname( $from ) . '/' . $folder;

            if ( $wp_filesystem->exists( $to ) || ! $wp_filesystem->move( $from, $to ) ) {
                if ( ! empty( $hook_extra['temp_backup'] ) ) {
                    $wp_filesystem->delete( $from, true );
                }
                return new WP_Error(
                    'fst_move_failed',
                    __( 'The update could not be moved into the plugin\'s folder. The previous version is being put back.', 'fishotel-shiptracker' )
                );
            }
        }

        $this->restore_active();

        delete_transient( $this->cache_key );

        return $response;
    }

    /**
     * After the whole install step, also when it failed.
     *
     * On update.php?action=upgrade-plugin WordPress has deactivated the
     * plugin by now. If the update then failed, WordPress leaves it
     * deactivated; it was active before, so it is made active again
     * (silently): at once when its files were never touched, or at the end
     * of the request, after WordPress has put the previous version back
     * (shutdown, priority 10).
     *
     * @param array|WP_Error $result
     * @param array          $hook_extra
     * @return array|WP_Error Unchanged.
     */
    public function after_package_result( $result, $hook_extra = array() ) {
        if ( $this->is_own_update( $hook_extra ) && true === $this->was_active ) {
            $this->restore_active();
            if ( is_wp_error( $result ) ) {
                add_action( 'shutdown', array( $this, 'restore_active' ), 20, 0 );
            }
        }
        return $result;
    }

    /**
     * Get remote version info from GitHub (cached).
     *
     * Reads the raw plugin header from the main branch to get the version,
     * and uses the branch archive ZIP as the download package.
     *
     * @return array|false { 'version' => '1.6.5', 'package' => 'https://...' }
     */
    private function get_remote_info() {
        $cached = get_transient( $this->cache_key );

        if ( false !== $cached ) {
            return ! empty( $cached ) ? $cached : false;
        }

        // The time on the end and the no-cache header get past GitHub's
        // own few minutes of caching, so a push to main is seen at once
        // (the same as the shop's other plugins).
        $url = sprintf(
            'https://raw.githubusercontent.com/%s/%s/fishotel-shiptracker.php?nocache=%d',
            $this->repo,
            $this->branch,
            time()
        );

        $response = wp_remote_get( $url, array(
            'headers' => array(
                'User-Agent'    => 'FisHotel-ShipTracker/' . $this->version,
                'Cache-Control' => 'no-cache',
            ),
            'timeout' => 10,
        ) );

        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
            set_transient( $this->cache_key, array(), 1800 );
            return false;
        }

        $body = wp_remote_retrieve_body( $response );

        // Extract "Version: x.y.z" from the plugin header.
        if ( ! preg_match( '/^[\s*]*Version:\s*(.+)$/mi', $body, $matches ) ) {
            set_transient( $this->cache_key, array(), 1800 );
            return false;
        }

        $version = trim( $matches[1] );

        if ( ! preg_match( '/^\d+\.\d+/', $version ) ) {
            set_transient( $this->cache_key, array(), 1800 );
            return false;
        }

        $package = sprintf(
            'https://github.com/%s/archive/refs/heads/%s.zip',
            $this->repo,
            $this->branch
        );

        $info = array(
            'version' => $version,
            'package' => $package,
        );

        set_transient( $this->cache_key, $info, $this->cache_ttl );
        return $info;
    }

    /**
     * Clear the cached data.
     */
    public function clear_cache() {
        delete_transient( $this->cache_key );
    }
}
