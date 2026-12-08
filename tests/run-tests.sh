#!/bin/bash
# End-to-end tests for the guard. Starts PHP's built-in server on a fake WordPress (no real WordPress needed),
# sends requests with curl and checks responses, headers, the fake database and the mail log.
# Needs: php, curl, bash. Takes about 70 seconds (the guard waits 60 seconds after the WooCommerce files change).
# Usage: tests/run-tests.sh   (PHP=/path/to/php and PORT=8765 can be overridden)
T="$(cd "$(dirname "$0")" && pwd)"; ROOT="$T/.."
P="${PHP:-php}"; PORT="${PORT:-8765}"; U="http://127.0.0.1:$PORT"
KEY="test-key"
WORK="$(cd "$(mktemp -d "${TMPDIR:-/tmp}/wcg-tests.XXXXXX")" && pwd -P)"   # real path: PHP reports resolved paths in errors
O="$WORK/site"; export SITE_DIR="$O"
H="$WORK/headers"; B="$WORK/body"; J="$WORK/jar"
PASS=0; FAIL=0
db()   { "$P" "$T/db.php" "$@"; }
req()  { rm -f "$H" "$B"; curl -s -D "$H" -o "$B" "$@"; }
code() { head -1 "$H" | awk '{print $2}'; }
hdr()  { grep -i '^x-wc-guard:' "$H" | head -1 | cut -d' ' -f2- | tr -d '\r'; }
last() { tail -1 "$O/request.log"; }
ok()   { if eval "$2"; then echo "PASS  $1"; PASS=$((PASS+1)); else echo "FAIL  $1"; FAIL=$((FAIL+1));
         echo "      code=$(code) x-wc-guard='$(hdr)' body='$(head -c 220 "$B" | tr '\n' ' ')'"; echo "      state=$(db guard)"; fi; }
clean(){ rm -f "$O"/flag-* "$O/config.php" "$O/mail.log" "$O/request.log" "$O/hook.log" "$J"; db reset "${1:-1}"; }
mails(){ [ -f "$O/mail.log" ] || { echo 0; return; }; grep -c "\"subject\":\"\[Example Shop\] [^\"]*$1" "$O/mail.log"; }
cleanup() { kill $SRV 2>/dev/null; rm -rf "$WORK"; }

# ---- build the fake site ----
M="$O/wp-content/mu-plugins"; W="$O/wp-content/plugins/woocommerce"
mkdir -p "$M/woocommerce-guard" "$W/src" "$W/includes" "$W/vendor"
cp "$ROOT/mu-plugins/0-woocommerce-guard.php" "$M/0-woocommerce-guard.php"
cp "$ROOT/mu-plugins/woocommerce-guard/guard.php" "$M/woocommerce-guard/guard.php"
cat > "$M/zzz-test.php" <<'PHP'
<?php
/* Test helpers: a fatal error in a file outside WooCommerce, a flush on request, and a log of the recovery hook. */
add_action('plugins_loaded', function () { if (is_file(ABSPATH . 'flag-other-file') && class_exists('WooCommerce', false)) test_other_file_fails(); }, 10);
add_action('wp_loaded', function () { if (isset($_GET['flush'])) flush_rewrite_rules(false); }, 20);
add_action('wcg_recovered', function ($info) { file_put_contents(ABSPATH . 'hook.log', json_encode($info) . "\n", FILE_APPEND); });
PHP
cat > "$W/woocommerce.php" <<'PHP'
<?php
/**
 * Plugin Name: WooCommerce
 * Version: 11.1.2
 */
defined('ABSPATH') || exit;
if (!defined('WC_PLUGIN_FILE')) define('WC_PLUGIN_FILE', __FILE__);
require __DIR__ . '/src/Autoloader.php';
require __DIR__ . '/src/Packages.php';
if (!test_wc_autoloader()) return;      // real WooCommerce: Autoloader::init() false, silent return (WC() still defined)
if (!class_exists('WooCommerce', false)) include_once __DIR__ . '/includes/class-woocommerce.php';
function WC() { return WooCommerce::instance(); }
$GLOBALS['woocommerce'] = WC();
PHP
cat > "$W/src/Autoloader.php" <<'PHP'
<?php
function test_wc_autoloader() { if (!is_readable(__DIR__ . '/../vendor/autoload_packages.php')) return false; require_once __DIR__ . '/../vendor/autoload_packages.php'; return true; }
PHP
echo '<?php // packages' > "$W/src/Packages.php"
echo '<?php // autoload' > "$W/vendor/autoload_packages.php"
cat > "$W/includes/class-woocommerce.php" <<'PHP'
<?php
final class WooCommerce {
    public $version = '11.1.2';
    private static $o = null;
    public static function instance() { if (self::$o === null) self::$o = new self(); return self::$o; }
    public function __construct() {
        if (is_file(ABSPATH . 'flag-wc-boot-error')) test_wc_boot_fails();   // fatal error while booting, inside the WooCommerce folder
        add_action('init', array($this, 'init'), 0);
    }
    public function init() { if (is_file(ABSPATH . 'flag-wc-init-error')) test_wc_init_fails(); }
}
function wc_get_orders($a) { return array(101, 102); }
PHP
find "$W" -type f -exec touch -t 202601010000 {} \;
db reset 1
SETUP_AT=$(date +%s)

"$P" -d display_errors=0 -d log_errors=1 -d error_log="$O/php-error.log" -d opcache.enable=0 -S 127.0.0.1:$PORT "$T/router.php" >/dev/null 2>&1 &
SRV=$!; trap cleanup EXIT; sleep 1

echo "== A1 healthy day"
clean 1
req "$U/?r=1";                  ok "front end 200, no guard header"        '[ "$(code)" = 200 ] && [ -z "$(hdr)" ] && grep -q "FRONT-OK wc=1" "$B"'
ok "front end: no writes, no extra queries" 'last | grep -q "\"writes\":\[\],\"queries\":0"'
req "$U/wp-admin/";             ok "admin 200, no notice"                  'grep -q "ADMIN-OK wc=1" "$B" && ! grep -q NOTICE "$B"'
ok "admin: no writes, no extra queries"     'last | grep -q "\"writes\":\[\],\"queries\":0"'
req "$U/wp-login.php";          ok "login 200"                             'grep -q "LOGIN-OK wc=1" "$B"'
req "$U/wp-cron.php";           ok "cron runs"                             'grep -q "CRON-OK wc=1" "$B"'
req "$U/wp-json/custom/v1/hook"; ok "custom REST route"                    'grep -q "REST-CUSTOM-OK wc=1" "$B"'
ok "state option never written"             '[ "$(db guard)" = "null" ]'

echo "== A2 simulation (no database, mail or lock)"
clean 1; H0=$(db hash)
req "$U/?wcg_sim=$KEY&mode=2&r=2"; ok "sim2 front end 503 with built-in page" '[ "$(code)" = 503 ] && grep -q "Brief maintenance" "$B" && grep -q "lang=\"en\"" "$B"'
ok "sim2 header"                        '[ "$(hdr)" = "sim2; maintenance; reason=sim; request=frontend" ]'
ok "sim2 response headers"              'grep -qi "^x-litespeed-cache-control: no-cache" "$H" && tr -d "\r" < "$H" | grep -qi "^retry-after: 300$" && grep -qi "^cache-control: no-cache" "$H"'
ok "sim2 sets an HttpOnly cookie"       'grep -i "^set-cookie: wcg_sim=2\." "$H" | grep -qi httponly'
req -c "$J" "$U/wp-admin/?wcg_sim=$KEY&mode=2"; ok "sim2 admin: WooCommerce stays loaded, banner shown" 'grep -q "ADMIN-OK wc=1" "$B" && grep -q "SIMULATION (mode 2)" "$B"'
ok "sim2 admin header"                  '[ "$(hdr)" = "sim2; maintenance; reason=sim; request=admin; wc=loaded" ]'
req -b "$J" "$U/?r=3";                  ok "front end 503 with the cookie"     '[ "$(code)" = 503 ]'
req -b "$J" "$U/wp-login.php";          ok "login with the cookie: loaded, 200" 'grep -q "LOGIN-OK wc=1" "$B" && [ "$(hdr)" = "sim2; maintenance; reason=sim; request=login; wc=loaded" ]'
req -b "$J" "$U/wp-json/custom/v1/hook"; ok "REST with the cookie: loaded"     'grep -q "REST-CUSTOM-OK wc=1" "$B"'
req "$U/?wcg_sim=$KEY&mode=1&r=4";      ok "sim1 with fresh files shows the blocker" '[ "$(hdr)" = "sim1; maintenance; reason=files-fresh; request=frontend" ] && [ "$(code)" = 503 ]'
req "$U/?wcg_sim=wrong&mode=2";         ok "wrong key does nothing"            '[ "$(code)" = 200 ] && [ -z "$(hdr)" ]'
req -b "wcg_sim=2.9999999999.deadbeef" "$U/?r=4b"; ok "forged cookie does nothing" '[ "$(code)" = 200 ] && [ -z "$(hdr)" ]'
req -b "wcg_sim=2.1000000000.deadbeef" "$U/?r=4c"; ok "expired cookie does nothing" '[ "$(code)" = 200 ]'
req -b "$J" -c "$J" "$U/?wcg_sim=$KEY&mode=0"; ok "mode=0 ends it"             '[ "$(hdr)" = "sim-ended" ]'
req -b "$J" "$U/?r=5";                  ok "back to normal"                    '[ "$(code)" = 200 ] && [ -z "$(hdr)" ]'
ok "database unchanged, no mail"        '[ "$(db hash)" = "$H0" ] && [ ! -f "$O/mail.log" ]'

echo "== A3 half-installed WooCommerce (vendor/autoload_packages.php missing)"
clean 1; mv "$W/vendor/autoload_packages.php" "$WORK/vendor.bak"
req "$U/?r=6";                  ok "front end 503, header is plain maintenance" '[ "$(code)" = 503 ] && [ "$(hdr)" = "maintenance" ] && grep -q "Brief maintenance" "$B"'
req "$U/wp-admin/";             ok "admin open, WC() undefined"            'grep -q "ADMIN-OK wc=0 WC()=0" "$B" && grep -q "vendor/autoload_packages.php" "$B"'
req "$U/wp-login.php";          ok "login open"                            'grep -q "LOGIN-OK wc=0" "$B"'
req "$U/wp-json/custom/v1/hook"; ok "custom REST route open"               'grep -q "REST-CUSTOM-OK wc=0" "$B"'
req "$U/wp-json/wp/v2/";        ok "core REST passes (no 503)"             '[ "$(code)" = 200 ]'
req "$U/?rest_route=/wp/v2/";   ok "rest_route parameter passes"           '[ "$(code)" = 200 ]'
req "$U/wp-cron.php";           ok "cron gets a short 503, no event runs"  '[ "$(code)" = 503 ] && ! grep -q CRON-OK "$B"'
req -X POST "$U/?wc-api=wc_gateway_callback"; ok "gateway callback gets plain 503" '[ "$(code)" = 503 ] && grep -q "503 Maintenance" "$B" && grep -qi "content-type: text/plain" "$H"'
req "$U/?wc-ajax=get_refreshed_fragments"; ok "wc-ajax gets plain 503"      '[ "$(code)" = 503 ] && grep -q "503 Maintenance" "$B"'
req "$U/wp-admin/?flush=1";     ok "rewrite rules are not written in mode 2" '[ "$(db get rewrite_rules)" = "$("$P" -r "echo serialize(array(\"rule\"=>\"initial\"));")" ]'
ok "outage written, no mail yet (120 s delay)" 'db guard | grep -q "\"outage\":" && [ "$(mails ALERT)" = 0 ]'
db guard-set outage -200
req "$U/?r=7";                  ok "alert mail after 120 s"                '[ "$(mails ALERT)" = 1 ]'
req "$U/?r=8"; req "$U/wp-admin/"; ok "at most one alert per hour"         '[ "$(mails ALERT)" = 1 ]'
ok "alert mail goes to the admin address" 'grep -q "\"to\":\[\"admin@example.com\"\]" "$O/mail.log"'
ok "alert mail names the reason"        'grep -q "vendor/autoload_packages.php" "$O/mail.log"'
mv "$WORK/vendor.bak" "$W/vendor/autoload_packages.php"
req "$U/?r=9";                  ok "files back: front end 200"             '[ "$(code)" = 200 ] && grep -q "FRONT-OK wc=1" "$B"'
ok "recovery mail lists orders to check" '[ "$(mails "running again")" = 1 ] && grep -q "#101, #102" "$O/mail.log"'
ok "rules flushed with WooCommerce, state cleared" 'last | grep -q "\"flush\"" && [ "$(db guard)" = "[]" ] && db get rewrite_rules | grep -q with-wc'
ok "wcg_recovered fired once with the outage data" '[ "$(wc -l < "$O/hook.log" | tr -d " ")" = 1 ] && grep -q "\"list_restored\":false" "$O/hook.log" && grep -q "\"duration\":[1-9]" "$O/hook.log"'
req "$U/?r=10";                 ok "next request: no writes"               'last | grep -q "\"writes\":\[\],\"queries\":0"'

echo "== A4 circuit breaker (listed, fatal error in the WooCommerce folder while booting)"
clean 1; touch "$O/flag-wc-boot-error"
req "$U/wp-admin/";             ok "admin error is not counted"            '[ "$(code)" = 500 ] && grep -q WP-CRITICAL "$B" && [ "$(db guard)" = "null" ]'
req -X POST -d a=1 "$U/?r=11";  ok "POST error is not counted"             '[ "$(code)" = 500 ] && [ "$(db guard)" = "null" ]'
req "$U/?wp_scrape_key=x&wp_scrape_nonce=y"; ok "sandbox scrape is not counted" '[ "$(db guard)" = "null" ]'
req "$U/?r=12";                 ok "first front-end GET: maintenance page, n=1" '[ "$(code)" = 503 ] && grep -q "Brief maintenance" "$B" && db guard | grep -q "\"n\":1"'
req "$U/wp-admin/";             ok "with n=1 the breaker is closed (admin loads WooCommerce, 500)" '[ "$(code)" = 500 ]'
req "$U/?r=13";                 ok "second front-end GET: n=2"             '[ "$(code)" = 503 ] && db guard | grep -q "\"n\":2"'
req "$U/wp-admin/";             ok "breaker open: admin open, WooCommerce out" 'grep -q "ADMIN-OK wc=0" "$B" && grep -q "circuit breaker" "$B"'
req "$U/wp-json/custom/v1/hook"; ok "breaker open: REST open"              'grep -q "REST-CUSTOM-OK wc=0" "$B"'
req "$U/?r=14";                 ok "breaker open: front end 503 without error" '[ "$(code)" = 503 ] && [ "$(hdr)" = "maintenance" ] && ! grep -q WP-CRITICAL "$B"'
ok "alert mail sent at once (no delay)" '[ "$(mails ALERT)" = 1 ]'
ok "WooCommerce stays in the database list" 'db active | grep -q "^WC-LISTED$"'
db guard-set error.t -700
req "$U/wp-admin/";             ok "after 10 min admin still does not retry" 'grep -q "ADMIN-OK wc=0" "$B"'
req "$U/?r=15";                 ok "after 10 min one front-end GET retries (still broken, n=3)" '[ "$(code)" = 503 ] && db guard | grep -q "\"n\":3"'
req "$U/?r=16";                 ok "retry lock: no second retry at once"   '[ "$(code)" = 503 ] && db guard | grep -q "\"n\":3"'
rm -f "$O/flag-wc-boot-error"; db guard-set error.t -700; db lock wc_guard_try -3600
req "$U/?r=17";                 ok "fixed: the retry works, 200"           '[ "$(code)" = 200 ] && grep -q "FRONT-OK wc=1" "$B"'
ok "error record cleared, recovery mail sent" '[ "$(db guard)" = "[]" ] && [ "$(mails "running again")" = 1 ]'

echo "== A5 error after init (WooCommerce listed): not counted"
clean 1; touch "$O/flag-wc-init-error"
req "$U/?r=18"; req "$U/?r=19"; ok "a fatal error after init never opens the breaker" '[ "$(code)" = 500 ] && [ "$(db guard)" = "null" ]'

echo "== A6 recovery mode"
clean 1; H0=$(db hash)
req -b "recovery=1" "$U/wp-admin/"; ok "WooCommerce paused for one admin: no notice, no writes" 'grep -q "ADMIN-OK wc=0" "$B" && ! grep -q NOTICE "$B" && [ "$(db hash)" = "$H0" ]'

echo "== A7 Plugins screen and the off constant"
clean 1
req "$U/wp-admin/cap";          ok "WooCommerce cannot be deactivated, label shown" 'grep -q "CAP do_not_allow" "$B" && grep -q "LINKS wcg_required,edit" "$B"'
touch "$O/flag-escape"
req "$U/wp-admin/cap";          ok "WCG_DISABLE_AUTO_REACTIVATE: no restriction" 'grep -q "CAP activate_plugins" "$B"'
db remove-wc
req "$U/?r=20";                 ok "constant set: not re-added, 503"       '[ "$(code)" = 503 ] && db active | grep -q NOT-LISTED'
db guard-set outage -1000; req "$U/?r=21"; ok "constant set: no alert mail" '[ "$(mails ALERT)" = 0 ]'

echo "== A8 loader"
clean 1; G="$M/woocommerce-guard/guard.php"; cp "$G" "$WORK/guard.bak"
printf '<?php\nfunction broken( {\n' > "$G"
req "$U/?r=22";                 ok "syntax error in the main file: site stays up" '[ "$(code)" = 200 ] && grep -q "FRONT-OK wc=1" "$B" && grep -q "could not load" "$O/php-error.log"'
req "$U/wp-json/custom/v1/hook"; ok "syntax error: REST stays up"          'grep -q "REST-CUSTOM-OK" "$B"'
cp "$WORK/guard.bak" "$G"; touch "$M/woocommerce-guard-off.txt"
req "$U/wp-admin/cap";          ok "off file: guard is not loaded"         'grep -q "CAP activate_plugins" "$B"'
rm -f "$M/woocommerce-guard-off.txt"
req "$U/wp-admin/cap";          ok "off file removed: guard loads again"   'grep -q "CAP do_not_allow" "$B"'

echo "== C1 maintenance page settings"
clean 1
cat > "$O/config.php" <<'PHP'
<?php
define('WCG_MAINTENANCE_TITLE', 'Back soon <b>&</b>');
define('WCG_MAINTENANCE_MESSAGE', 'We are updating the shop.');
define('WCG_MAINTENANCE_LANG', 'de');
define('WCG_MAINTENANCE_CONTACT_EMAIL', 'help@example.com');
define('WCG_RETRY_AFTER', 120);
PHP
req "$U/?wcg_sim=$KEY&mode=2";  ok "custom title and message"             'grep -q "We are updating the shop." "$B" && grep -q "<title>Back soon &lt;b&gt;&amp;&lt;/b&gt;</title>" "$B"'
ok "custom language"                    'grep -q "<html lang=\"de\">" "$B"'
ok "contact email shown as a link"      'grep -q "mailto:help@example.com" "$B"'
ok "custom Retry-After"                 'tr -d "\r" < "$H" | grep -qi "^retry-after: 120$"'
ok "no contact line without a contact email" 'clean 1; req "$U/?wcg_sim=$KEY&mode=2"; ! grep -q mailto "$B"'

echo "== C2 custom maintenance file"
clean 1
printf '<!doctype html><html><body>CUSTOM-PAGE-MARK</body></html>' > "$O/page.html"
echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/page.html');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "valid .html file is served with 503" '[ "$(code)" = 503 ] && grep -q CUSTOM-PAGE-MARK "$B" && grep -qi "^retry-after: 300" "$H"'
cp "$O/page.html" "$O/page.htm"; echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/page.htm');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok ".htm is accepted"                      'grep -q CUSTOM-PAGE-MARK "$B"'
cp "$O/page.html" "$O/page-upper.HTML"; echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/page-upper.HTML');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "upper-case extension is accepted"      'grep -q CUSTOM-PAGE-MARK "$B"'
printf '<?xml version="1.0"?><html><body>XML-DECL-MARK</body></html>' > "$O/page.html"; echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/page.html');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "an XML declaration is allowed"         'grep -q XML-DECL-MARK "$B"'
printf '<html><body>PHP-MARK <?php echo 1; ?></body></html>' > "$O/page.html"
req "$U/?wcg_sim=$KEY&mode=2";  ok "<?php tag: file rejected, built-in page" '[ "$(code)" = 503 ] && ! grep -q PHP-MARK "$B" && grep -q "Brief maintenance" "$B"'
printf '<html><body>SHORT-MARK <?= 1 ?></body></html>' > "$O/page.html"
req "$U/?wcg_sim=$KEY&mode=2";  ok "<?= tag: file rejected"                '! grep -q SHORT-MARK "$B" && grep -q "Brief maintenance" "$B"'
printf '<html><body>SHORT2-MARK <? echo 1; ?></body></html>' > "$O/page.html"
req "$U/?wcg_sim=$KEY&mode=2";  ok "short open tag: file rejected"         '! grep -q SHORT2-MARK "$B" && grep -q "Brief maintenance" "$B"'
"$P" -r 'echo "<html><body>BIG-MARK", str_repeat("x", 1048576), "</body></html>";' > "$O/page.html"
req "$U/?wcg_sim=$KEY&mode=2";  ok "file over 1 MB: rejected"              '! grep -q BIG-MARK "$B" && grep -q "Brief maintenance" "$B"'
"$P" -r 'echo "<html><body>EDGE-MARK", str_repeat("x", 1048576 - 40), "</body></html>";' > "$O/page.html"
req "$U/?wcg_sim=$KEY&mode=2";  ok "file just under 1 MB: accepted"        'grep -q EDGE-MARK "$B"'
printf 'TXT-MARK' > "$O/page.txt"; echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/page.txt');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "wrong extension: rejected"             '! grep -q TXT-MARK "$B" && grep -q "Brief maintenance" "$B"'
printf '<?php echo "PHPFILE-MARK";' > "$O/page.php"; echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/page.php');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok ".php file: rejected and not executed" '! grep -q PHPFILE-MARK "$B" && grep -q "Brief maintenance" "$B"'
echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/missing.html');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "missing file: built-in page"           '[ "$(code)" = 503 ] && grep -q "Brief maintenance" "$B"'
: > "$O/empty.html"; echo "<?php define('WCG_MAINTENANCE_FILE', __DIR__ . '/empty.html');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "empty file: built-in page"             'grep -q "Brief maintenance" "$B"'

echo "== C3 alert recipients"
clean 1; mv "$W/vendor/autoload_packages.php" "$WORK/vendor.bak"
echo "<?php define('WCG_ALERT_EMAIL', 'ops@example.com');" > "$O/config.php"
db guard-set outage -200
req "$U/?r=40";                 ok "alert goes to WCG_ALERT_EMAIL and the admin" 'grep -q "\"to\":\[\"ops@example.com\",\"admin@example.com\"\]" "$O/mail.log"'
clean 1
echo "<?php define('WCG_ALERT_EMAIL', 'ADMIN@example.com');" > "$O/config.php"
db guard-set outage -200; req "$U/?r=41"; ok "same address in other case: one recipient" 'grep -q "\"to\":\[\"ADMIN@example.com\"\]" "$O/mail.log"'
clean 1
echo "<?php define('WCG_ALERT_EMAIL', 'not-an-address');" > "$O/config.php"
db guard-set outage -200; req "$U/?r=42"; ok "invalid WCG_ALERT_EMAIL is ignored" 'grep -q "\"to\":\[\"admin@example.com\"\]" "$O/mail.log"'
ok "mail subject starts with the site name" 'grep -q "\"subject\":\"\[Example Shop\] ALERT" "$O/mail.log"'
mv "$WORK/vendor.bak" "$W/vendor/autoload_packages.php"

echo "== C4 REST prefix"
clean 1; mv "$W/vendor/autoload_packages.php" "$WORK/vendor.bak"
echo "<?php define('WCG_REST_PREFIX', 'api-prefix');" > "$O/config.php"
req "$U/api-prefix/x/y";        ok "custom prefix is treated as REST"      '[ "$(code)" = 200 ]'
req "$U/wp-json/x";             ok "default prefix is no longer REST"      '[ "$(code)" = 503 ]'
req "$U/api-prefixes";          ok "prefix match needs a path boundary"    '[ "$(code)" = 503 ]'
rm -f "$O/config.php"
req "$U/wp-json";               ok "default prefix without trailing path"  '[ "$(code)" = 200 ]'
mv "$WORK/vendor.bak" "$W/vendor/autoload_packages.php"

echo "== C5 simulation off without a key hash"
clean 1; touch "$O/flag-nosim"
req "$U/?wcg_sim=$KEY&mode=2";  ok "no WCG_SIM_KEY_HASH: simulation request ignored" '[ "$(code)" = 200 ] && [ -z "$(hdr)" ]'
ok "no cookie is set"                   '! grep -qi "^set-cookie" "$H"'
clean 1; touch "$O/flag-nosim"
echo "<?php define('WCG_SIM_KEY_HASH', 'not-a-hash');" > "$O/config.php"
req "$U/?wcg_sim=$KEY&mode=2";  ok "a malformed hash keeps simulation off" '[ "$(code)" = 200 ] && [ -z "$(hdr)" ]'
clean 1
req "$U/?wcg_sim=$KEY&mode=2";  ok "the valid test hash turns it on"      '[ "$(code)" = 503 ]'

echo "== C6 multisite"
clean 1; mv "$W/vendor/autoload_packages.php" "$WORK/vendor.bak"; echo "<?php define('TEST_MULTISITE', true);" > "$O/config.php"
req "$U/?r=43";                 ok "multisite: guard stays out of the way" '[ "$(code)" = 200 ] && [ -z "$(hdr)" ] && [ "$(db guard)" = "null" ]'
mv "$WORK/vendor.bak" "$W/vendor/autoload_packages.php"

# ---- wait until the WooCommerce folder is older than the settle time ----
WAIT=$((SETUP_AT + 62 - $(date +%s))); [ $WAIT -gt 0 ] && { echo "   (waiting $WAIT s for the settle time)"; sleep $WAIT; }

echo "== B1 mode 1 (files intact, not in the list)"
clean 0
req "$U/?r=30";                 ok "front end 200, WooCommerce loaded in the same request" '[ "$(code)" = 200 ] && grep -q "FRONT-OK wc=1" "$B"'
ok "header says restore, written"       '[ "$(hdr)" = "restore; written=1" ]'
ok "trial response is not cacheable"    'grep -qi "^x-litespeed-cache-control: no-cache" "$H"'
ok "list written to the database"       'db active | grep -q "^WC-LISTED$"'
ok "restore mail sent"                  '[ "$(mails "enabled it again")" = 1 ]'
ok "wcg_recovered fired with list_restored" 'grep -q "\"list_restored\":true" "$O/hook.log" && grep -q "\"outage_started\":0" "$O/hook.log"'
req "$U/?r=31";                 ok "next request is normal, no writes"     '[ -z "$(hdr)" ] && last | grep -q "\"writes\":\[\],\"queries\":0"'
clean 0
req "$U/wp-admin/";             ok "mode 1 also works on an admin request" 'grep -q "ADMIN-OK wc=1" "$B" && db active | grep -q "^WC-LISTED$"'

echo "== B2 one attempt at a time"
clean 0; db lock wc_guard_try +0
req "$U/?r=32";                 ok "lock held: front end 503"              '[ "$(code)" = 503 ] && db active | grep -q NOT-LISTED'
req "$U/wp-admin/";             ok "lock held: admin opens without WooCommerce" 'grep -q "ADMIN-OK wc=0" "$B" && grep -q "testing WooCommerce right now" "$B"'

echo "== B2b MainWP requests do not try"
clean 0
req -X POST -d "mainwpsignature=x&function=sync" "$U/"; ok "MainWP: passes without WooCommerce, takes no lock" 'grep -q "FRONT-OK wc=0" "$B" && [ "$(db get wc_guard_try.lock)" = MISSING ]'
req "$U/?r=37";                 ok "next front-end request does mode 1"    '[ "$(hdr)" = "restore; written=1" ]'

echo "== B3 trial fails (not listed, broken boot): nothing is written"
clean 0; touch "$O/flag-wc-boot-error"
req "$U/?r=33";                 ok "trial request: maintenance page, n=1"  '[ "$(code)" = 503 ] && db guard | grep -q "\"n\":1"'
ok "the list was not written"           'db active | grep -q NOT-LISTED'
req "$U/wp-json/custom/v1/hook"; ok "lock held: REST open without WooCommerce" 'grep -q "REST-CUSTOM-OK wc=0" "$B"'
db lock wc_guard_try -3600
req "$U/wp-admin/";             ok "second trial on an admin request: 500, n=2" '[ "$(code)" = 500 ] && db guard | grep -q "\"n\":2"'
db lock wc_guard_try -3600
req "$U/wp-admin/";             ok "breaker open: admin opens, no trial"   'grep -q "ADMIN-OK wc=0" "$B"'
ok "the list is still not written"      'db active | grep -q NOT-LISTED'

echo "== B4 on a trial request, errors in other files count too"
clean 0; touch "$O/flag-other-file"
req "$U/?r=34";                 ok "error in another file during a trial: n=1, list not written" 'db guard | grep -q "\"n\":1" && db active | grep -q NOT-LISTED'

echo "== B5 sim1 with settled files"
clean 1; H0=$(db hash)
req "$U/?wcg_sim=$KEY&mode=1&r=35"; ok "sim1: 200, restore, WooCommerce loaded, no writes" '[ "$(code)" = 200 ] && [ "$(hdr)" = "sim1; restore; request=frontend; wc=loaded" ] && [ "$(db hash)" = "$H0" ]'

echo "== B6 upgrader (upgrade() with the automatic skin)"
clean 1; db guard-set updating +0; db remove-wc
req "$U/wp-admin/";             ok "update mark set: no trial"             'grep -q "ADMIN-OK wc=0" "$B" && grep -q "update is running" "$B"'
clean 1
req "$U/wp-admin/upgrade";      ok "upgrader: out of the list, mark removed, settled written" 'db active | grep -q NOT-LISTED && db guard | grep -q "\"settled\":" && ! db guard | grep -q "\"updating\""'
req "$U/?r=36";                 ok "next request: files are fresh but settled, so mode 1, 200" '[ "$(code)" = 200 ] && [ "$(hdr)" = "restore; written=1" ] && db active | grep -q "^WC-LISTED$"'
clean 1; touch -t 202601010000 "$W/woocommerce.php"; db guard-set updating -1000; db remove-wc
req "$U/wp-admin/";             ok "stale update mark (older than 5 min) is ignored" 'grep -q "ADMIN-OK wc=1" "$B"'

echo
echo "RESULT: $PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
