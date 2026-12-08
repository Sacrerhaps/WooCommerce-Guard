<?php
/* Fake wp-settings.php. Same load order as WordPress: error handler, shutdown hook, mu-plugins, plugins,
   plugins_loaded, init, wp_loaded. Site files live in SITE_DIR. */
$root = rtrim(getenv('SITE_DIR') ?: (__DIR__ . '/site'), '/') . '/';
define('ABSPATH', $root);
define('WP_CONTENT_DIR', $root . 'wp-content');
define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
define('WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('AUTH_SALT', 'test-salt');
if (!is_file($root . 'flag-nosim')) define('WCG_SIM_KEY_HASH', hash('sha256', 'test-key'));
if (is_file($root . 'flag-escape')) define('WCG_DISABLE_AUTO_REACTIVATE', true);
if (is_file($root . 'config.php')) require $root . 'config.php';   // extra WCG_* constants written by a test
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($path, '/wp-admin/') === 0) {
    define('WP_ADMIN', true);
    $_SERVER['SCRIPT_NAME'] = $path === '/wp-admin/admin-ajax.php' ? $path : '/wp-admin/index.php';
} elseif ($path === '/wp-login.php') {
    $_SERVER['SCRIPT_NAME'] = '/wp-login.php';
} elseif ($path === '/wp-cron.php') {
    define('DOING_CRON', true);
    $_SERVER['SCRIPT_NAME'] = '/wp-cron.php';
} else {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
}
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
require __DIR__ . '/stubs.php';
$GLOBALS['wpdb'] = new FakeWpdb();

register_shutdown_function(function () {   // class-wp-fatal-error-handler.php: handle() then display_default_error_template (exit=false)
    $e = error_get_last();
    if (!$e || !in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) return;
    if (defined('WP_SANDBOX_SCRAPING') && WP_SANDBOX_SCRAPING) return;
    if (is_admin() || !headers_sent()) {
        $m = apply_filters('wp_php_error_message', '<p>There has been a critical error on this website.</p>', $e);
        if (!headers_sent()) http_response_code(500);
        echo strip_tags($m) . "\nWP-CRITICAL-ERROR\n";
    }
});
register_shutdown_function('shutdown_action_hook');

$mu = glob(WPMU_PLUGIN_DIR . '/*.php'); sort($mu);
foreach ($mu as $f) include_once $f;
do_action('muplugins_loaded');
if (isset($_REQUEST['wp_scrape_key'])) define('WP_SANDBOX_SCRAPING', true);
$GLOBALS['pagenow'] = basename($_SERVER['SCRIPT_NAME']);
register_shutdown_function(function () use ($path) {   // request log for the tests
    file_put_contents(ABSPATH . 'request.log', json_encode(array('path' => $path, 'writes' => $GLOBALS['__writes'], 'queries' => $GLOBALS['__queries'], 'alloptions' => $GLOBALS['__alloptions'], 'events' => $GLOBALS['__events'])) . "\n", FILE_APPEND);
});

foreach ((array) get_option('active_plugins', array()) as $p) {
    if (isset($_COOKIE['recovery']) && $p === 'woocommerce/woocommerce.php') continue;   // recovery mode: WooCommerce paused
    if (is_file(WP_PLUGIN_DIR . '/' . $p)) include_once WP_PLUGIN_DIR . '/' . $p;
}
do_action('plugins_loaded');
do_action('setup_theme');
do_action('after_setup_theme');
do_action('init');
do_action('wp_loaded');

$wc = class_exists('WooCommerce', false) ? 1 : 0;
if (defined('DOING_CRON')) { echo "CRON-OK wc=$wc\n"; exit; }
if (is_admin()) {
    if ($path === '/wp-admin/cap') {
        echo 'CAP ' . implode(',', apply_filters('map_meta_cap', array('activate_plugins'), 'deactivate_plugin', 1, array('woocommerce/woocommerce.php'))) . "\n";
        echo 'LINKS ' . implode(',', array_keys(apply_filters('plugin_action_links_woocommerce/woocommerce.php', array('edit' => 'x')))) . "\n";
        exit;
    }
    if ($path === '/wp-admin/upgrade') {   // Plugin_Upgrader::upgrade() with the automatic skin, reduced
        apply_filters('upgrader_pre_install', true, array('plugin' => 'woocommerce/woocommerce.php', 'temp_backup' => array()));
        $l = get_option('active_plugins', array());
        update_option('active_plugins', array_values(array_diff($l, array('woocommerce/woocommerce.php'))));   // silent disable
        $b = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/woocommerce';
        @mkdir($b, 0777, true);
        touch(WP_PLUGIN_DIR . '/woocommerce/woocommerce.php');                                            // new files
        add_action('shutdown', function () use ($b) { @rmdir($b); }, 100);                                // delete_temp_backup @100
        echo "UPGRADE-DONE\n";
        exit;
    }
    ob_start(); do_action('admin_notices'); $n = trim(strip_tags(ob_get_clean()));
    echo "ADMIN-OK wc=$wc WC()=" . (function_exists('WC') ? 1 : 0) . "\n" . ($n !== '' ? 'NOTICE: ' . preg_replace('/\s+/', ' ', $n) . "\n" : '');
    exit;
}
if ($path === '/wp-login.php') { echo "LOGIN-OK wc=$wc\n"; exit; }
if (strpos($path, '/wp-json/') === 0 || strpos($path, '/api-prefix/') === 0 || isset($_GET['rest_route'])) {
    echo strpos($path, '/wp-json/custom/v1/hook') === 0 ? "REST-CUSTOM-OK wc=$wc\n" : "{\"rest\":\"ok\",\"wc\":$wc}\n";
    exit;
}
echo "FRONT-OK wc=$wc\n";
