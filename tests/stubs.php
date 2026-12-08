<?php
/* Minimal stand-ins for the WordPress functions the guard calls. State lives in db.json inside the test site. */
$GLOBALS['wp_filter'] = array(); $GLOBALS['wp_actions'] = array(); $GLOBALS['wp_current_filter'] = array();
$GLOBALS['__cache'] = array(); $GLOBALS['__queries'] = 0; $GLOBALS['__alloptions'] = 0; $GLOBALS['__writes'] = array(); $GLOBALS['__events'] = array();

function __cbid($cb) {
    if (is_string($cb)) return $cb;
    if (is_array($cb)) return (is_object($cb[0]) ? spl_object_hash($cb[0]) : $cb[0]) . '::' . $cb[1];
    return spl_object_hash($cb);
}
function add_filter($t, $cb, $p = 10, $n = 1) { $GLOBALS['wp_filter'][$t][$p][__cbid($cb)] = array($cb, $n); return true; }
function add_action($t, $cb, $p = 10, $n = 1) { return add_filter($t, $cb, $p, $n); }
function remove_filter($t, $cb, $p = 10) {
    $id = __cbid($cb);
    if (isset($GLOBALS['wp_filter'][$t][$p][$id])) { unset($GLOBALS['wp_filter'][$t][$p][$id]); return true; }
    return false;
}
function apply_filters($t, $v, ...$a) {
    if (empty($GLOBALS['wp_filter'][$t])) return $v;
    $GLOBALS['wp_current_filter'][] = $t;
    $h = $GLOBALS['wp_filter'][$t]; ksort($h);
    foreach ($h as $cbs) foreach ($cbs as $c) $v = call_user_func_array($c[0], array_slice(array_merge(array($v), $a), 0, $c[1]));
    array_pop($GLOBALS['wp_current_filter']);
    return $v;
}
function do_action($t, ...$a) {
    $GLOBALS['wp_actions'][$t] = ($GLOBALS['wp_actions'][$t] ?? 0) + 1;
    if (empty($GLOBALS['wp_filter'][$t])) return;
    $GLOBALS['wp_current_filter'][] = $t;
    $h = $GLOBALS['wp_filter'][$t]; ksort($h);
    foreach ($h as $cbs) foreach ($cbs as $c) call_user_func_array($c[0], array_slice($a, 0, $c[1]));
    array_pop($GLOBALS['wp_current_filter']);
}
function did_action($t) { return $GLOBALS['wp_actions'][$t] ?? 0; }
function shutdown_action_hook() { do_action('shutdown'); }

function __db_load() { $f = ABSPATH . 'db.json'; return is_file($f) ? (json_decode(file_get_contents($f), true) ?: array()) : array(); }
function __db_save($db) { file_put_contents(ABSPATH . 'db.json', json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX); }
function wp_load_alloptions($force = false) {
    if (!isset($GLOBALS['__cache']['alloptions'])) {
        $GLOBALS['__alloptions']++;
        $all = array();
        foreach (__db_load() as $k => $r) if ($r['a'] === 'on') $all[$k] = $r['v'];
        $GLOBALS['__cache']['alloptions'] = $all;
    }
    return $GLOBALS['__cache']['alloptions'];
}
function wp_cache_delete($k, $g = '') { unset($GLOBALS['__cache'][$k]); return true; }
function maybe_unserialize($v) {
    if (is_string($v) && preg_match('/^(a|s|i|b|d|N):/', $v)) { $u = @unserialize($v); if ($u !== false || $v === 'b:0;') return $u; }
    return $v;
}
function get_option($name, $def = false) {
    $all = wp_load_alloptions();
    if (array_key_exists($name, $all)) {
        $v = maybe_unserialize($all[$name]);
    } else {
        $GLOBALS['__queries']++;
        $db = __db_load();
        if (!isset($db[$name])) return $def;
        $v = maybe_unserialize($db[$name]['v']);
    }
    return apply_filters("option_{$name}", $v, $name);
}
function update_option($name, $value, $autoload = null) {
    $old = get_option($name);
    $value = apply_filters("pre_update_option_{$name}", $value, $old, $name);
    if ($value === $old || serialize($value) === serialize($old)) return false;
    $db = __db_load();
    $db[$name] = array('v' => serialize($value), 'a' => $autoload === false ? 'off' : 'on');
    __db_save($db);
    $GLOBALS['__writes'][] = $name;
    if (isset($GLOBALS['__cache']['alloptions']) && $db[$name]['a'] === 'on') $GLOBALS['__cache']['alloptions'][$name] = serialize($value);
    do_action("update_option_{$name}", $old, $value, $name);
    return true;
}

class FakeWpdb {
    public $options = 'wp_options';
    public function prepare($q, ...$a) { return array('q' => $q, 'a' => $a); }
    public function query($p) {
        $GLOBALS['__queries']++;
        $db = __db_load();
        if (strpos($p['q'], 'INSERT IGNORE') === 0) {
            list($n, $v) = $p['a'];
            if (isset($db[$n])) return 0;
            $db[$n] = array('v' => (string) $v, 'a' => 'off'); __db_save($db); $GLOBALS['__writes'][] = $n; return 1;
        }
        if (strpos($p['q'], 'UPDATE') === 0) {
            list($v, $n, $old) = $p['a'];
            if (isset($db[$n]) && (string) $db[$n]['v'] === (string) $old) { $db[$n]['v'] = (string) $v; __db_save($db); $GLOBALS['__writes'][] = $n; return 1; }
            return 0;
        }
        return 0;
    }
    public function get_var($p) { $GLOBALS['__queries']++; $db = __db_load(); $n = $p['a'][0]; return isset($db[$n]) ? $db[$n]['v'] : null; }
}

function wp_installing() { return false; }
function is_multisite() { return defined('TEST_MULTISITE'); }
function is_admin() { return defined('WP_ADMIN') && WP_ADMIN; }
function is_ssl() { return false; }
function wp_normalize_path($p) { $p = str_replace('\\', '/', (string) $p); return preg_replace('|(?<=.)/+|', '/', $p); }
function get_file_data($f, $h) {
    $s = (string) @file_get_contents($f, false, null, 0, 8192); $o = array();
    foreach ($h as $k => $n) $o[$k] = preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote($n, '/') . ':(.*)$/mi', $s, $m) ? trim($m[1]) : '';
    return $o;
}
function wp_mail($to, $s, $b) { file_put_contents(ABSPATH . 'mail.log', json_encode(array('to' => $to, 'subject' => $s, 'body' => $b), JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND); return true; }
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return (string) $s; }
function wp_specialchars_decode($s, $q = ENT_NOQUOTES) { return htmlspecialchars_decode((string) $s, $q); }
function admin_url($p = '') { return 'http://127.0.0.1:8765/wp-admin/' . $p; }
function site_url($p = '') { return 'http://127.0.0.1:8765/' . $p; }
function current_user_can($c) { return true; }
function wp_date($f, $t) { return date($f, (int) $t); }
function flush_rewrite_rules($hard = true) {
    $GLOBALS['__events'][] = 'flush';
    update_option('rewrite_rules', array('rule' => class_exists('WooCommerce', false) ? 'with-wc' : 'without-wc', 't' => microtime(true)));
}
function wp_is_recovery_mode() { return isset($_COOKIE['recovery']); }
function get_current_user_id() { return 1; }
function is_plugin_active($p) { return in_array($p, (array) get_option('active_plugins', array()), true); }
