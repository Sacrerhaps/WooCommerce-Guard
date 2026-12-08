<?php
/* Test database helper (site/db.json). Usage: php db.php <command> [args...] */
$dir = getenv('SITE_DIR') ?: (__DIR__ . '/site');
$f = $dir . '/db.json';
$db = is_file($f) ? (json_decode(file_get_contents($f), true) ?: array()) : array();
$wc = 'woocommerce/woocommerce.php';
$c = $argv[1] ?? '';
$when = function ($v) { return preg_match('/^[+-]\d+$/', $v) ? time() + (int) $v : json_decode($v, true); };
switch ($c) {
    case 'reset':
        $l = array('cache-plugin/cache-plugin.php', 'payment-gateway/payment-gateway.php');
        if (($argv[2] ?? '1') === '1') $l[] = $wc;
        sort($l);
        $db = array(
            'active_plugins' => array('v' => serialize($l), 'a' => 'on'),
            'admin_email'    => array('v' => 'admin@example.com', 'a' => 'on'),
            'blogname'       => array('v' => 'Example Shop', 'a' => 'on'),
            'rewrite_rules'  => array('v' => serialize(array('rule' => 'initial')), 'a' => 'on'),
        );
        break;
    case 'active':
        echo in_array($wc, unserialize($db['active_plugins']['v']), true) ? "WC-LISTED\n" : "WC-NOT-LISTED\n"; exit;
    case 'remove-wc':
        $db['active_plugins']['v'] = serialize(array_values(array_diff(unserialize($db['active_plugins']['v']), array($wc)))); break;
    case 'guard':
        echo json_encode(isset($db['wc_guard']) ? unserialize($db['wc_guard']['v']) : null, JSON_UNESCAPED_SLASHES) . "\n"; exit;
    case 'guard-set':   // guard-set error.t -700 | guard-set outage -200 | guard-set updating +0
        $d = isset($db['wc_guard']) ? unserialize($db['wc_guard']['v']) : array();
        $p = explode('.', $argv[2]); $r = &$d; foreach ($p as $k) { if (!isset($r[$k]) || !is_array($r[$k])) $r[$k] = $r[$k] ?? array(); $r = &$r[$k]; }
        $r = $when($argv[3]); unset($r);
        $db['wc_guard'] = array('v' => serialize($d), 'a' => 'on'); break;
    case 'lock':        // lock wc_guard_try -3600
        $db[$argv[2] . '.lock'] = array('v' => (string) $when($argv[3]), 'a' => 'off'); break;
    case 'get':
        echo isset($db[$argv[2]]) ? $db[$argv[2]]['v'] : 'MISSING'; echo "\n"; exit;
    case 'hash':
        echo md5(file_exists($f) ? file_get_contents($f) : ''), "\n"; exit;
    default:
        fwrite(STDERR, "unknown command\n"); exit(1);
}
file_put_contents($f, json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
