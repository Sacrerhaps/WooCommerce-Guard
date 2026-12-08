<?php
/**
 * WooCommerce Guard: main file. Copyright 2026 Fatih Dağ. GPL-2.0-or-later. Install as wp-content/mu-plugins/woocommerce-guard/guard.php.
 * Loaded by mu-plugins/0-woocommerce-guard.php (WordPress does not load files in subfolders by itself).
 *
 * Mode 1, restore: the WooCommerce files are intact but the plugin is missing from the active plugin list
 *     (for example a plugin upgrade that disabled it and never turned it back on). WooCommerce is added to the list
 *     for the current request only. If the request reaches wp_loaded, the list is written to the database. If the
 *     request dies on the way, nothing is written. One attempt at a time (lock). Not tried while an update is running.
 * Mode 2, maintenance: WooCommerce cannot load. The front end gets a 503 maintenance page and wp-cron gets a short
 *     503 (events are not consumed). Admin, login, REST, MainWP and WP-CLI pass through unchanged, and the admin
 *     shows a red notice.
 *     Circuit breaker: if WooCommerce fails fatally while booting twice, it is removed from the plugin list on every
 *     request (at run time only). After 10 minutes, or when the WooCommerce files change, one front-end GET request
 *     tries again (at most one per minute).
 * Alerts: an email to WCG_ALERT_EMAIL and the admin email, at most one per hour, and a "recovered" email when
 *     WooCommerce is back. The action `wcg_recovered` fires when the site recovers.
 * Plugins screen: WooCommerce cannot be deactivated (single, bulk, REST) while the guard is on.
 * Simulation: ?wcg_sim=<key>&mode=1|2|0 sets a signed cookie for 10 minutes. No database writes, no locks, no mail.
 *     Off unless WCG_SIM_KEY_HASH is defined.
 * Cost on a healthy request: two cached autoload reads and two is_readable calls. No database writes or queries.
 *
 * Constants (all optional, define them in wp-config.php):
 *   WCG_ALERT_EMAIL                 extra recipient for alerts (the admin email always receives them)
 *   WCG_DISABLE_AUTO_REACTIVATE     true: no automatic re-adding, no Plugins screen lock, no alert mail.
 *                                   The 503 protection and the circuit breaker stay on.
 *   WCG_SIM_KEY_HASH                sha256 of the simulation key. Without it, simulation is off.
 *   WCG_MAINTENANCE_TITLE           title and heading of the built-in page
 *   WCG_MAINTENANCE_MESSAGE         message of the built-in page
 *   WCG_MAINTENANCE_LANG            lang attribute of the built-in page (default "en")
 *   WCG_MAINTENANCE_CONTACT_EMAIL   shown on the built-in page as a contact link
 *   WCG_MAINTENANCE_FILE            absolute path to your own .html or .htm page (up to 1 MB, no PHP tags)
 *   WCG_RETRY_AFTER                 seconds sent in the Retry-After header (default 300)
 *   WCG_REST_PREFIX                 REST URL prefix, default "wp-json"
 *
 * State lives in the option `wc_guard` (autoload). It is written only when something happens, always re-read and
 * merged before writing:
 *   outage    int     time the maintenance mode started; removed when WooCommerce is back
 *   alerted   int     the alert mail for this outage was sent; removed when WooCommerce is back
 *   error     array   boot error {t, fp, n, file, line, message}; the breaker is open when n >= 2
 *   updating  int     a WooCommerce update started (upgrader_pre_install); removed when the upgrader ends
 *   settled   string  fingerprint of the WooCommerce files when the upgrader finished
 *
 * To remove: delete the two files. Leftovers: the `wc_guard` option and a few `wc_guard_*.lock` rows (harmless).
 */
if (!defined('ABSPATH')) exit;
if (!class_exists('WC_Guard', false)) {

final class WC_Guard {
    const WC       = 'woocommerce/woocommerce.php';
    const OPT      = 'wc_guard';
    const SETTLE   = 60;    // seconds to wait after the last touch of the WooCommerce files
    const FRESH    = 180;  // the temporary backup folder is this young: files are being swapped (seconds)
    const MARK     = 300;  // lifetime of our own "WooCommerce is updating" mark if the upgrader dies (seconds)
    const RETRY    = 600;  // retry interval while the breaker is open (seconds)
    const DELAY    = 120;  // no alert mail before maintenance mode lasted this long; normal update gaps stay quiet (seconds)
    const DEFAULT_RETRY_AFTER = 300;
    const MAX_PAGE_BYTES = 1048576;

    private static $path = '/', $sim = 0, $mode = '', $reason = '', $type = null;
    private static $trial = false;   // this request is testing WooCommerce (mode 1 or breaker retry)
    private static $remove = false, $add = false, $state = null;

    /* ================= 1) mu-plugin time: decide before plugins load ================= */
    public static function boot() {
        if (wp_installing() || is_multisite()) return;
        $p = isset($_SERVER['REQUEST_URI']) ? explode('?', (string) $_SERVER['REQUEST_URI'], 2)[0] : '/';
        self::$path = '/' . ltrim($p, '/');

        add_action('plugins_loaded', array(__CLASS__, 'check'), PHP_INT_MIN);
        add_filter('wp_php_error_message', array(__CLASS__, 'error_filter'), 1, 2);   // before the WordPress error screen
        register_shutdown_function(array(__CLASS__, 'on_shutdown'));                 // backup if the WordPress screen never shows
        add_filter('upgrader_pre_install', array(__CLASS__, 'update_started'), 5, 2);   // before the @10 hook that disables WooCommerce
        add_action('update_option_active_plugins', array(__CLASS__, 'list_changed'), 10, 2);
        if (!self::escape()) {
            add_filter('map_meta_cap', array(__CLASS__, 'capability'), 10, 4);
            add_filter('plugin_action_links_' . self::WC, array(__CLASS__, 'action_links'), PHP_INT_MAX);
        }
        self::sim_resolve();

        $active = get_option('active_plugins', array());
        $listed = is_array($active) && in_array(self::WC, $active, true);
        $dir    = WP_PLUGIN_DIR . '/woocommerce/';
        $missing = !is_readable($dir . 'woocommerce.php') ? 'woocommerce.php'
                 : (!is_readable($dir . 'vendor/autoload_packages.php') ? 'vendor/autoload_packages.php' : '');
        $state  = self::state();

        if ($missing !== '') {                     // without vendor, WooCommerce half-loads: WC() exists, classes do not. Do not load it.
            self::maintenance('files-missing:' . $missing);
            self::$remove = $listed;
        } elseif (self::breaker_open($state)) {
            self::maintenance('wc-error');
            self::$remove = $listed;
        } elseif (self::$sim === 2) {
            self::maintenance('sim');
        } elseif (!$listed || self::$sim === 1) {
            $block = self::restore_blocker($state);
            if ($block !== '') {
                self::maintenance($block);
            } elseif (self::$sim || self::$trial || self::lock('wc_guard_try', 60)) {
                self::$mode  = 'restore';
                self::$trial = true;
                self::$add   = !$listed;
            } else {
                self::maintenance('trial-running');
            }
        }
        if (self::$sim && self::$mode === 'maintenance' && $listed && self::request_type() === 'frontend') self::$remove = true;
        /* The filter is on only while plugins load and is removed at the start of plugins_loaded. If it stayed,
           activate/deactivate_plugins could read the filtered list and write it to the database. */
        if (self::$remove || self::$add) add_filter('option_active_plugins', array(__CLASS__, 'filter_list'), PHP_INT_MAX);
        if (self::$trial || self::$sim) self::no_cache();
    }

    public static function filter_list($list) {
        $list = is_array($list) ? $list : array();
        if (self::$remove) $list = array_values(array_diff($list, array(self::WC)));
        if (self::$add && !in_array(self::WC, $list, true)) { $list[] = self::WC; sort($list); }
        return $list;
    }

    private static function maintenance($reason) { self::$mode = 'maintenance'; self::$reason = $reason; }

    /* Is the breaker open? If it is open but expired (or the files changed), one front-end GET request retries. */
    private static function breaker_open($state) {
        $e = isset($state['error']) && is_array($state['error']) ? $state['error'] : array();
        if ((int) (isset($e['n']) ? $e['n'] : 0) < 2) return false;                  // a single failure does not close the site
        $wait = (isset($e['fp']) ? $e['fp'] : '') === self::fingerprint() && time() - (int) (isset($e['t']) ? $e['t'] : 0) < self::RETRY;
        if ($wait || self::$sim || !self::frontend_get() || !self::lock('wc_guard_try', 60)) return true;
        self::$trial = true;
        return false;
    }

    /* Reason not to restore: '' means go ahead. Only called while WooCommerce is not in the list. */
    private static function restore_blocker($state) {
        if (self::escape()) return 'escape';
        $type = self::request_type();
        if ($type === 'cli' || $type === 'mainwp') return $type;   // MainWP exits at init and never reaches wp_loaded
        if (!empty($state['updating']) && time() - (int) $state['updating'] < self::MARK) return 'update-running';
        $dir = WP_PLUGIN_DIR . '/woocommerce/';
        $last = (int) @filectime($dir);
        foreach (array('woocommerce.php', 'src/Autoloader.php', 'src/Packages.php', 'includes/class-woocommerce.php', 'vendor/autoload_packages.php') as $f) {
            if (!is_readable($dir . $f)) return 'files-missing:' . $f;
            $last = max($last, (int) @filemtime($dir . $f));
        }
        if (empty($state['settled']) || $state['settled'] !== self::fingerprint()) {   // the upgrader did not report that it finished: wait
            $backup = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/woocommerce';       // upgrade() moves the old folder here
            if (@is_dir($backup) && time() - max((int) @filectime($backup), (int) @filemtime(dirname($backup))) < self::FRESH) return 'temp-backup';
            if (time() - $last < self::SETTLE) return 'files-fresh';
        }
        $v = get_file_data($dir . 'woocommerce.php', array('v' => 'Version'));          // mixed copy: read both sides, they must agree
        $s = (string) @file_get_contents($dir . 'includes/class-woocommerce.php', false, null, 0, 8192);
        if (!empty($v['v']) && preg_match('/\$version\s*=\s*[\'"]([^\'"]+)[\'"]/', $s, $m) && $m[1] !== $v['v']) return 'version-mismatch';
        return '';
    }

    /* Fingerprint of the WooCommerce files. A change lets the breaker retry without waiting. */
    private static function fingerprint() {
        clearstatcache();
        $dir = WP_PLUGIN_DIR . '/woocommerce/';
        $p = array((int) @filectime($dir));
        foreach (array('woocommerce.php', 'includes/class-woocommerce.php', 'vendor/autoload_packages.php') as $f) {
            $p[] = (int) @filemtime($dir . $f) . ':' . (int) @filesize($dir . $f);
        }
        return md5(implode('|', $p));
    }

    /* function_exists('WC') is not enough: WC() is defined at compile time, and a half-loaded WooCommerce has no class. */
    private static function wc_loaded() {
        return class_exists('WooCommerce', false) && isset($GLOBALS['woocommerce']) && $GLOBALS['woocommerce'] instanceof WooCommerce;
    }

    /* Request type. $pagenow and REST_REQUEST do not exist yet, so use constants, the script name and the URL. */
    private static function request_type() {
        if (self::$type === null) {
            $script = isset($_SERVER['PHP_SELF']) && preg_match('#([^/]+\.php)([?/].*?)?$#i', (string) $_SERVER['PHP_SELF'], $m) ? strtolower($m[1]) : '';
            $rest = '/' . trim(self::cfg('WCG_REST_PREFIX', 'wp-json'), '/');
            if (defined('WP_CLI') && WP_CLI)                                       self::$type = 'cli';
            elseif (defined('DOING_CRON') && DOING_CRON)                           self::$type = 'cron';
            elseif (is_admin())                                                    self::$type = 'admin';   // includes admin-ajax and admin-post
            elseif ($script === 'wp-login.php')                                    self::$type = 'login';
            elseif (self::$path === $rest || strpos(self::$path, $rest . '/') === 0
                    || isset($_GET['rest_route']) || isset($_POST['rest_route']))   self::$type = 'rest';
            elseif (isset($_POST['mainwpsignature']))                              self::$type = 'mainwp';
            else                                                                   self::$type = 'frontend';
        }
        return self::$type;
    }

    private static function frontend_get() {
        $m = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        return self::request_type() === 'frontend' && ($m === 'GET' || $m === 'HEAD');
    }

    /* ================= 2) plugins_loaded @ PHP_INT_MIN: did WooCommerce load? ================= */
    public static function check() {
        remove_filter('option_active_plugins', array(__CLASS__, 'filter_list'), PHP_INT_MAX);
        $type = self::request_type();
        if (self::wc_loaded()) {
            try {
                if (self::$sim) {
                    self::header_note('sim' . self::$sim . '; ' . (self::$mode ?: 'normal') . (self::$mode === 'maintenance' ? '; reason=' . self::$reason : '') . '; request=' . $type . '; wc=loaded');
                    if (self::$mode === 'maintenance' && is_admin()) add_action('admin_notices', array(__CLASS__, 'notice'), 1);
                    return;
                }
                if (self::$mode === 'restore') self::header_note('restore');
                $s = self::state();
                if (self::$trial || !empty($s['outage']) || !empty($s['alerted']) || !empty($s['error'])) {
                    add_action('wp_loaded', array(__CLASS__, 'recovered'), PHP_INT_MIN);   // init is done; before redirects and exits
                }
            } catch (\Throwable $e) {
                self::log('check: ' . $e->getMessage());
            }
            return;
        }
        /* In a recovery-mode session WooCommerce is paused for that admin only. That is not a site failure. */
        if (!self::$sim && wp_is_recovery_mode()) return;
        if (self::$mode !== 'maintenance') self::maintenance(self::$mode === 'restore' ? 'wc-not-loaded:trial' : 'wc-not-loaded');
        try {
            add_filter('pre_update_option_rewrite_rules', array(__CLASS__, 'keep_rules'), PHP_INT_MAX, 2);   // no rules written without WooCommerce
            self::header_note(self::$sim ? 'sim' . self::$sim . '; maintenance; reason=' . self::$reason . '; request=' . $type : 'maintenance');
            if (!self::$sim && $type !== 'cli') self::alert();
        } catch (\Throwable $e) {
            self::log('check: ' . $e->getMessage());
        }
        if ($type === 'frontend') self::maintenance_page();   // exits; theme and front-end hooks never run
        if ($type === 'cron') self::short_503();              // wp-cron.php deletes the event before running it, so do not consume it
        if (is_admin()) add_action('admin_notices', array(__CLASS__, 'notice'), 1);
    }

    public static function keep_rules($new, $old) { return $old; }   // update_option sees equal values and does not write

    /* ================= 3) WooCommerce is back (wp_loaded @ PHP_INT_MIN): write, clean up, tell ================= */
    public static function recovered() {
        if (self::$sim || !self::wc_loaded()) return;
        try {
            $written = false;
            if (self::$mode === 'restore') {              // trial succeeded: read the list fresh from the database and write it
                wp_cache_delete('alloptions', 'options');
                $list = get_option('active_plugins', array());
                $list = is_array($list) ? $list : array();
                if (!in_array(self::WC, $list, true)) {
                    $list[] = self::WC;
                    sort($list);                          // same as activate_plugin
                    $written = (bool) update_option('active_plugins', $list);
                }
                self::header_note('restore; written=' . ($written ? '1' : '0'));
            }
            $s = self::fresh();
            $outage  = (int) (isset($s['outage']) ? $s['outage'] : 0);
            $alerted = !empty($s['alerted']);
            if ($outage || $alerted || isset($s['error'])) self::update(array(), array('outage', 'alerted', 'error'));
            if ($outage) {
                /* Rewrite rules may have been computed without WooCommerce. A same-version return does not flush them. */
                flush_rewrite_rules(false);
            }
            if ($alerted && self::lock('wc_guard_mail_fixed', 300)) {
                $body = 'Time: ' . self::fmt_time(time()) . "\nWooCommerce is running again. The front end is back to normal.\n";
                if ($outage) {
                    $body .= 'Outage: ' . self::fmt_time($outage) . ' to ' . self::fmt_time(time()) . ' (about ' . max(1, (int) round((time() - $outage) / 60)) . " min)\n";
                    try {
                        $ids = function_exists('wc_get_orders')
                            ? wc_get_orders(array('status' => array('pending', 'cancelled', 'failed'), 'date_modified' => '>=' . ($outage - HOUR_IN_SECONDS), 'limit' => 50, 'return' => 'ids'))
                            : array();
                        if ($ids) $body .= 'Payment gateway callbacks received during the outage got a 503. Compare these orders with your payment provider (pending, cancelled, failed): #' . implode(', #', $ids) . "\n";
                    } catch (\Throwable $e) {
                        $body .= "Check your payment provider for payments made during the outage.\n";
                    }
                }
                self::send_mail('WooCommerce is running again', $body);
            } elseif ($written && self::lock('wc_guard_mail_restored', HOUR_IN_SECONDS)) {
                $body = 'Time: ' . self::fmt_time(time()) . "\nWooCommerce was missing from the active plugin list. Its files were intact, so the guard added it back.\n"
                      . ($outage ? 'Time WooCommerce was not loaded (maintenance page on the front end): ' . self::fmt_time($outage) . ' to ' . self::fmt_time(time()) . "\n" : "Visitors did not see an outage.\n")
                      . "\nThis is normal right after a WooCommerce update (Plugin_Upgrader::upgrade() disables the plugin briefly; bulk_upgrade does not).\n"
                      . "If it repeats without an update, find out who disables WooCommerce (the server error log has a '[WooCommerce Guard]' line).\n";
                self::send_mail('WooCommerce had been disabled, the guard enabled it again', $body);
            }
            if ($outage || $alerted || $written) {
                /**
                 * Fires after the guard has seen WooCommerce come back.
                 *
                 * @param array $info {
                 *     @type int  $outage_started Unix time maintenance mode began, 0 if the front end never saw an outage.
                 *     @type int  $duration       Seconds in maintenance mode, 0 if none.
                 *     @type bool $list_restored  True if the guard wrote WooCommerce back into the active plugin list.
                 * }
                 */
                do_action('wcg_recovered', array(
                    'outage_started' => $outage,
                    'duration'       => $outage ? max(0, time() - $outage) : 0,
                    'list_restored'  => $written,
                ));
            }
        } catch (\Throwable $e) {
            self::log('recovered: ' . $e->getMessage());
        }
    }

    /* ================= 4) boot error (circuit breaker) ================= */
    public static function error_filter($message, $error = array()) {
        self::handle_error($error, true);
        return $message;
    }

    public static function on_shutdown() {
        $e = error_get_last();
        if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) self::handle_error($e, false);
    }

    /* Counted errors: (a) while a trial request runs, every fatal error before wp_loaded, whatever the file;
       (b) on other requests, only front-end GET errors before init whose file is inside the WooCommerce folder.
       Errors tied to admin or POST requests or to request data, and WordPress sandbox scrapes, are not counted. */
    private static function handle_error($e, $screen) {
        static $once = false;
        if ($once || self::$sim || !is_array($e)) return;
        $once = true;
        try {
            if ((defined('WP_SANDBOX_SCRAPING') && WP_SANDBOX_SCRAPING) || isset($_GET['wp_scrape_key']) || isset($_POST['wp_scrape_key']) || did_action('wp_loaded')) return;
            $file = wp_normalize_path((string) (isset($e['file']) ? $e['file'] : ''));
            $wc   = wp_normalize_path(WP_PLUGIN_DIR . '/woocommerce/');
            if (!self::$trial && (strpos($file, $wc) !== 0 || did_action('init') || !self::frontend_get())) return;
            $fp = self::fingerprint();
            $s  = self::fresh();
            $h  = isset($s['error']) && is_array($s['error']) ? $s['error'] : array();
            $n  = ((isset($h['fp']) ? $h['fp'] : '') === $fp && ((int) (isset($h['n']) ? $h['n'] : 0) >= 2 || time() - (int) (isset($h['t']) ? $h['t'] : 0) < self::RETRY)) ? (int) $h['n'] + 1 : 1;
            self::update(array('error' => array(
                't'       => time(),
                'fp'      => $fp,
                'n'       => $n,
                'file'    => str_replace(wp_normalize_path(ABSPATH), '', $file),
                'line'    => (int) (isset($e['line']) ? $e['line'] : 0),
                'message' => substr((string) (isset($e['message']) ? $e['message'] : ''), 0, 300),
            )));
            if ($screen && self::request_type() === 'frontend' && !headers_sent()) { self::$reason = 'wc-error'; self::maintenance_page(); }
        } catch (\Throwable $x) {
            /* silent: the WordPress error screen stays */
        }
    }

    /* ================= 5) upgrader: no trials while WooCommerce updates, try right after it ends ================= */
    public static function update_started($response, $extra = array()) {
        try {
            if (!self::$sim && is_array($extra) && (isset($extra['plugin']) ? $extra['plugin'] : '') === self::WC) {
                self::update(array('updating' => time()), array('settled'));
                add_action('shutdown', array(__CLASS__, 'update_finished'), 50, 0);   // after the error restore at @10
            }
        } catch (\Throwable $e) {
            self::log('update_started: ' . $e->getMessage());
        }
        return $response;
    }

    /* The list is not written here. The next request tests WooCommerce and writes it if it works. */
    public static function update_finished() {
        try {
            self::update(array('settled' => self::fingerprint()), array('updating'));
        } catch (\Throwable $e) {
            self::log('update_finished: ' . $e->getMessage());
        }
    }

    /* A silent disable does not run the deactivate_* hooks, but the option hook runs. Who did it: see the server log. */
    public static function list_changed($old, $new) {
        if (is_array($old) && in_array(self::WC, $old, true) && !(is_array($new) && in_array(self::WC, $new, true))) {
            self::log('WooCommerce left the active plugin list; request=' . self::request_type() . ' ' . substr(self::$path, 0, 200) . (did_action('init') ? ' user=' . get_current_user_id() : ''));
        }
    }

    /* ================= 6) Plugins screen ================= */
    /* Single, bulk (plugins.php) and REST deactivation all check the same meta capability. The list link too. */
    public static function capability($caps, $cap, $uid, $args) {
        return ($cap === 'deactivate_plugin' && isset($args[0]) && $args[0] === self::WC) ? array('do_not_allow') : $caps;
    }

    public static function action_links($links) {
        if (is_array($links) && is_plugin_active(self::WC)) {
            $links = array('wcg_required' => '<span style="color:#646970" title="WooCommerce Guard">Required by the guard</span>') + $links;
        }
        return $links;
    }

    public static function notice() {
        if (!current_user_can('edit_posts')) return;
        $s = self::state();
        $text = 'Reason: ' . self::reason_text(self::$reason) . '.';
        if (!self::$sim && !empty($s['outage'])) $text .= ' Since: ' . self::fmt_time($s['outage']) . '.';
        if (!empty($s['error']['message'])) $text .= ' Last WooCommerce error: ' . $s['error']['file'] . ':' . $s['error']['line'] . ' ' . $s['error']['message'];
        echo '<div class="notice notice-error" style="border-left-width:6px"><p style="font-size:14px"><strong>'
           . (self::$sim ? 'SIMULATION (mode ' . (int) self::$sim . '): not the real state. WooCommerce stays loaded in this admin and the front end shows the maintenance page. To end it, add ?wcg_sim=KEY&amp;mode=0 to the address or wait 10 minutes.'
                         : 'WooCommerce could not load. Visitors see a maintenance page.')
           . '</strong></p><p>' . esc_html($text) . ' <a href="' . esc_url(admin_url('plugins.php')) . '">Plugins</a></p></div>';
    }

    /* ================= 7) responses (no WordPress functions, no filters) ================= */
    public static function maintenance_page() {
        if (isset($_GET['wc-api']) || isset($_GET['wc-ajax']) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) self::short_503();   // gateway callbacks, AJAX, xmlrpc
        self::response_headers('text/html');
        $custom = self::custom_page();
        if ($custom !== null) { echo $custom; exit; }

        $title   = self::cfg('WCG_MAINTENANCE_TITLE', 'Brief maintenance');
        $message = self::cfg('WCG_MAINTENANCE_MESSAGE', 'The store is being updated and will be back in a few minutes. Thank you for your patience.');
        $lang    = self::cfg('WCG_MAINTENANCE_LANG', 'en');
        $contact = self::cfg('WCG_MAINTENANCE_CONTACT_EMAIL', '');
        $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
        echo '<!doctype html><html lang="' . $h($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<meta name="robots" content="noindex,nofollow"><title>' . $h($title) . '</title><style>'
           . ':root{--paper:#fafafa;--ink:#1d1d1f;--soft:rgba(29,29,31,.66);--line:rgba(29,29,31,.15)}'
           . '@media (prefers-color-scheme:dark){:root{--paper:#161618;--ink:#f2f2f3;--soft:rgba(242,242,243,.7);--line:rgba(242,242,243,.18)}}'
           . '*{box-sizing:border-box}html,body{margin:0;background:var(--paper);color:var(--ink)}'
           . 'body{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px 16px;font:16px/1.65 system-ui,-apple-system,"Segoe UI",sans-serif}'
           . 'main{max-width:520px;text-align:center}h1{font-weight:500;font-size:28px;line-height:1.25;margin:0 0 14px}'
           . 'p{margin:0 0 12px;color:var(--soft)}.c{margin-top:28px;padding-top:20px;border-top:1px solid var(--line)}a{color:inherit}'
           . '</style></head><body><main><h1>' . $h($title) . '</h1><p>' . $h($message) . '</p>'
           . ($contact !== '' ? '<p class="c"><a href="mailto:' . $h($contact) . '">' . $h($contact) . '</a></p>' : '')
           . '</main></body></html>';
        exit;
    }

    /**
     * The custom page, or null to use the built-in one. Accepted: a readable .html or .htm file of at most 1 MB
     * that contains no PHP tags. The file is read and printed, never included.
     */
    public static function custom_page() {
        $file = self::cfg('WCG_MAINTENANCE_FILE', '');
        if (!is_string($file) || $file === '' || !preg_match('/\.html?$/i', $file)) return null;
        if (!is_file($file) || !is_readable($file)) return null;
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_PAGE_BYTES) return null;
        $html = @file_get_contents($file);
        if (!is_string($html) || $html === '') return null;
        if (preg_match('/<\?(?!xml\b)/i', $html)) return null;     // <?php, <?= and short tags
        return $html;
    }

    public static function short_503() {
        self::response_headers('text/plain');
        echo "503 Maintenance\n";
        exit;
    }

    private static function response_headers($ctype) {
        self::no_cache();
        if (headers_sent()) return;
        /* The status line header is the only way to override the "500" PHP sets after a fatal error (http_response_code does not). */
        $proto = isset($_SERVER['SERVER_PROTOCOL']) && in_array($_SERVER['SERVER_PROTOCOL'], array('HTTP/1.1', 'HTTP/2', 'HTTP/2.0', 'HTTP/3'), true) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.0';
        header($proto . ' 503 Service Unavailable', true, 503);
        header('Retry-After: ' . max(0, (int) self::cfg('WCG_RETRY_AFTER', self::DEFAULT_RETRY_AFTER)));
        header('Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private');
        header('Content-Type: ' . $ctype . '; charset=utf-8');
    }

    /* Cache plugins read these constants; the header is for the server layer (LiteSpeed). */
    private static function no_cache() {
        if (!defined('LSCACHE_NO_CACHE')) define('LSCACHE_NO_CACHE', true);
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        if (!headers_sent()) header('X-LiteSpeed-Cache-Control: no-cache');
    }

    /* Only restore and maintenance are announced outside simulation; the internal reason is not shown to everyone. */
    private static function header_note($s) {
        self::no_cache();
        if (!headers_sent()) header('X-WC-Guard: ' . $s);
    }

    /* ================= 8) alert mail ================= */
    private static function alert() {
        $s = self::state();
        if (empty($s['outage'])) { self::update(array('outage' => time()), array(), true); $s = self::state(); }
        if (self::escape()) return;                                                   // switched off on purpose: no mail
        if (!empty($s['alerted']) && time() - (int) $s['alerted'] < HOUR_IN_SECONDS) return;
        $delay = strpos(self::$reason, 'wc-error') === 0 ? 0 : self::DELAY;            // breaker open: no waiting
        if (time() - (int) $s['outage'] < $delay || !self::lock('wc_guard_mail_alert', HOUR_IN_SECONDS)) return;
        self::update(array('alerted' => time()));
        $s = self::state();
        $body = 'Time: ' . self::fmt_time(time()) . "\n"
              . "Status: WooCommerce could not load. Visitors see a maintenance page (503). The admin is open.\n"
              . 'Reason: ' . self::reason_text(self::$reason) . "\n"
              . 'Outage started: ' . self::fmt_time($s['outage']) . "\n";
        if (!empty($s['error']['message'])) $body .= 'Last WooCommerce error: ' . $s['error']['file'] . ':' . $s['error']['line'] . ' ' . $s['error']['message'] . "\n";
        $body .= "\nWhat to do:\n"
               . '1) Sign in at ' . site_url('wp-login.php') . " and open Plugins: finish the interrupted update or activate WooCommerce.\n"
               . "2) When conditions allow, the guard turns WooCommerce back on itself and you get a \"running again\" mail.\n"
               . "Note: payment gateway callbacks get a 503 during the outage. The recovery mail lists orders to check.\n";
        self::send_mail('ALERT: WooCommerce could not load, the site shows a maintenance page', $body);
    }

    private static function send_mail($subject, $body) {
        if (self::$sim) return;
        $to = array();
        $extra = self::cfg('WCG_ALERT_EMAIL', '');
        if (is_string($extra) && $extra !== '' && is_email($extra)) $to[] = $extra;
        $admin = (string) get_option('admin_email', '');
        if ($admin !== '' && is_email($admin) && !in_array(strtolower($admin), array_map('strtolower', $to), true)) $to[] = $admin;
        if (!$to) return;
        try {
            wp_mail($to, '[' . wp_specialchars_decode((string) get_option('blogname', 'Site'), ENT_QUOTES) . '] ' . $subject, $body);
        } catch (\Throwable $e) {
            self::log('mail: ' . $e->getMessage());
        }
    }

    /* ================= 9) simulation ================= */
    private static function sim_resolve() {
        $hash = self::cfg('WCG_SIM_KEY_HASH', '');
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/i', $hash)) return;        // not defined: simulation is off
        $hash = strtolower($hash);
        $name = 'wcg_sim';
        if (isset($_GET[$name]) && is_string($_GET[$name])) {
            if (!hash_equals($hash, hash('sha256', trim($_GET[$name])))) return;           // wrong key: nothing happens
            $m = isset($_GET['mode']) ? (int) $_GET['mode'] : 0;
            if ($m !== 1 && $m !== 2) {
                self::cookie('', time() - 3600);
                self::header_note('sim-ended');
                return;
            }
            $end = time() + 600;
            self::cookie($m . '.' . $end . '.' . self::sign($hash, $m . '.' . $end), $end);
            self::$sim = $m;
        } elseif (isset($_COOKIE[$name]) && is_string($_COOKIE[$name])) {
            $p = explode('.', $_COOKIE[$name]);
            if (count($p) === 3 && ($p[0] === '1' || $p[0] === '2') && preg_match('/^\d{9,11}$/', $p[1]) && (int) $p[1] >= time()
                && hash_equals(self::sign($hash, $p[0] . '.' . $p[1]), $p[2])) {
                self::$sim = (int) $p[0];
            }
        }
    }

    private static function sign($hash, $s) {
        return hash_hmac('sha256', $s, $hash . '|' . (defined('AUTH_SALT') ? AUTH_SALT : ''));
    }

    private static function cookie($v, $end) {
        if (!headers_sent()) setcookie('wcg_sim', $v, array('expires' => $end, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
    }

    /* ================= helpers ================= */
    private static function cfg($name, $default) {
        return defined($name) ? constant($name) : $default;
    }

    /* State: read from the autoload cache. If the option does not exist there is no query either (get_option would query every request). */
    private static function state() {
        if (self::$state === null) {
            $all = wp_load_alloptions();
            $v = isset($all[self::OPT]) ? maybe_unserialize($all[self::OPT]) : array();
            self::$state = is_array($v) ? $v : array();
        }
        return self::$state;
    }

    /* Not the copy from the start of the request: the database. */
    private static function fresh() {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        self::$state = null;
        return self::state();
    }

    /* Read fresh, merge, write: what other requests wrote is not erased. $only_missing: add keys that are not set yet. */
    private static function update(array $set, array $remove = array(), $only_missing = false) {
        if (self::$sim) return;
        $s = self::fresh();
        foreach ($remove as $k) unset($s[$k]);
        foreach ($set as $k => $v) { if (!$only_missing || !isset($s[$k])) $s[$k] = $v; }
        self::$state = $s;
        update_option(self::OPT, $s, true);
    }

    /* Same pattern as WP_Upgrader::create_lock(): a conditional update, so one request wins a race. Rows do not autoload. */
    private static function lock($name, $seconds) {
        global $wpdb;
        if (self::$sim || !isset($wpdb)) return false;
        $o = $name . '.lock';
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'off')", $o, time()))) return true;
        $t = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $o));
        if ($t > time() - $seconds) return false;
        return (bool) $wpdb->query($wpdb->prepare("UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", time(), $o, $t));
    }

    private static function escape() { return defined('WCG_DISABLE_AUTO_REACTIVATE') && WCG_DISABLE_AUTO_REACTIVATE; }

    private static function fmt_time($t) { return wp_date('Y-m-d H:i:s', (int) $t); }

    private static function reason_text($reason) {
        $p = explode(':', (string) $reason, 2);
        $m = array(
            'sim'              => 'Simulation, not the real state',
            'files-missing'    => 'A WooCommerce file is missing (plugin folder incomplete or update interrupted)',
            'wc-error'         => 'WooCommerce failed fatally while booting (circuit breaker). It is retried every 10 minutes or when its files change',
            'escape'           => 'WooCommerce is not active and WCG_DISABLE_AUTO_REACTIVATE is defined (automatic re-adding is off)',
            'cli'              => 'WP-CLI request (no automatic re-adding)',
            'mainwp'           => 'MainWP request (the next request re-adds it)',
            'update-running'   => 'A WooCommerce update is running. The guard turns it on again when the update ends',
            'temp-backup'      => 'WooCommerce files are being swapped. The guard turns it on again when that ends',
            'files-fresh'      => 'WooCommerce files changed in the last minute. The guard turns it on again when copying ends',
            'version-mismatch' => 'WooCommerce files are from mixed versions (partial copy)',
            'trial-running'    => 'Another request is testing WooCommerce right now',
            'wc-not-loaded'    => 'WooCommerce is active but did not load',
        );
        return (isset($m[$p[0]]) ? $m[$p[0]] : $p[0]) . (isset($p[1]) ? ' (' . $p[1] . ')' : '');
    }

    private static function log($s) { error_log('[WooCommerce Guard] ' . $s); }
}

try {
    WC_Guard::boot();
} catch (\Throwable $wcg_boot_error) {
    error_log('[WooCommerce Guard] boot: ' . $wcg_boot_error->getMessage());
    unset($wcg_boot_error);
}

}
