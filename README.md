# WooCommerce Guard

[![tests](https://github.com/Sacrerhaps/woocommerce-guard/actions/workflows/tests.yml/badge.svg)](https://github.com/Sacrerhaps/woocommerce-guard/actions/workflows/tests.yml)

A must-use plugin that keeps a WooCommerce store from failing badly when WooCommerce itself cannot load. It turns WooCommerce back on when that is safe, shows visitors a proper 503 maintenance page when it is not, keeps the admin reachable, and emails you.

## Why

WooCommerce updates can leave a shop half broken. The updater disables the plugin, the copy is interrupted or the new files fail at boot, and the plugin stays off. Visitors get a white screen, a fatal error page or a shop with no cart. Search engines see 200 or 500 instead of 503. Payment gateways that call back during the outage get errors. Nobody notices until a customer writes in.

In one real case, an automatic plugin update disabled WooCommerce and never enabled it again. The files were fine. Adding the plugin back to the `active_plugins` option fixed it.

This plugin does two things about that. If the files are fine, it puts WooCommerce back. If they are not, it answers with a correct 503 and leaves everything else working so you can fix the problem.

## Install

Copy the contents of `mu-plugins/` into `wp-content/mu-plugins/`:

```
wp-content/mu-plugins/0-woocommerce-guard.php
wp-content/mu-plugins/woocommerce-guard/guard.php
```

WordPress loads the first file on every request. It loads `guard.php` inside a try/catch, so a syntax error in the main file cannot take the site down. Do not edit the loader.

There is nothing to activate. To remove the guard, delete both files. It leaves the `wc_guard` option and a few `wc_guard_*.lock` rows in `wp_options`. They are harmless.

To switch it off without deleting anything, create an empty file `wp-content/mu-plugins/woocommerce-guard-off.txt`. WordPress ignores `.txt` files, and the loader stops before loading the guard.

Requirements: PHP 7.4 or later, WordPress with WooCommerce. Single site only (see limits).

## Settings

All settings are constants. Put them in `wp-config.php`. None is required. `examples/wp-config-snippet.php` has all of them, commented out.

| Constant | Meaning |
| --- | --- |
| `WCG_ALERT_EMAIL` | Extra recipient for mail. The admin email always receives it. |
| `WCG_DISABLE_AUTO_REACTIVATE` | `true` turns off automatic re-adding, the Plugins screen lock and the alert mail. The 503 page and the circuit breaker stay on. |
| `WCG_SIM_KEY_HASH` | sha256 of your simulation key. Simulation is off unless this is defined. |
| `WCG_MAINTENANCE_TITLE` | Title and heading of the built-in page. |
| `WCG_MAINTENANCE_MESSAGE` | Text of the built-in page. |
| `WCG_MAINTENANCE_LANG` | `lang` attribute of the built-in page. Default `en`. |
| `WCG_MAINTENANCE_CONTACT_EMAIL` | Shown as a mail link on the built-in page. Hidden if not set. |
| `WCG_MAINTENANCE_FILE` | Absolute path to your own `.html` or `.htm` page. Up to 1 MB. Files with PHP tags are rejected. The built-in page is used if the file is missing or rejected. |
| `WCG_RETRY_AFTER` | Seconds in the `Retry-After` header. Default 300. |
| `WCG_REST_PREFIX` | REST URL prefix. Default `wp-json`. |

A custom page is read and printed, never executed. Use inline CSS and data URIs, because the page is served while the shop is down.

## How it works

The guard decides at mu-plugin time, before any plugin loads, and checks the result at the start of `plugins_loaded`.

### Mode 1: restore

WooCommerce files are intact but the plugin is not in the active list. The guard adds it to the list for the current request only. If the request gets as far as `wp_loaded`, the list is written to the database and you get a mail. If the request dies on the way, nothing was written, so a bad attempt cannot make things worse.

It does not try when:

- an update of WooCommerce is running
- the WooCommerce files changed in the last minute and the upgrader did not report that it finished
- the temporary backup folder of the upgrader is younger than 3 minutes
- the files are from two versions (the version in `woocommerce.php` differs from `includes/class-woocommerce.php`)
- another request is already trying (a lock row, one attempt at a time)
- the request is WP-CLI or MainWP
- `WCG_DISABLE_AUTO_REACTIVATE` is defined

### Mode 2: maintenance

WooCommerce cannot load: a file is missing, the version check failed, or it did not load. Then:

- The front end answers `503 Service Unavailable` with `Retry-After`, `noindex` and no-cache headers. Cache plugins are told not to store it.
- `wp-cron.php`, `wc-api`, `wc-ajax` and XML-RPC get a short plain text 503. Cron events are not consumed.
- Admin, login, REST, MainWP and WP-CLI pass through. Admin pages show a red notice with the reason.
- Rewrite rules are not written while WooCommerce is missing, so permalinks survive.

REST requests are recognised by the URL prefix (`wp-json` by default) or by `rest_route`.

### Circuit breaker

If WooCommerce is in the active list but dies with a fatal error while booting, one failure is ignored. Two in a row open the breaker. While it is open, WooCommerce is taken out of the plugin list at run time on every request (the database is not touched), and visitors see the 503 page instead of a fatal error.

After 10 minutes, or when the WooCommerce files change, one front-end GET request tries again. At most one retry per minute.

Counted errors: any fatal error on a request that is testing WooCommerce, and, on other requests, front-end GET errors before `init` that come from a file inside the WooCommerce folder. Errors on admin or POST requests, errors after `init`, and WordPress sandbox scrapes are not counted.

### Mail

On an outage, an alert goes to `WCG_ALERT_EMAIL` and the admin email, after the outage has lasted 120 seconds (or at once when the breaker opens), at most once an hour. When WooCommerce is back, a second mail says so and lists orders in `pending`, `cancelled` or `failed` status modified around the outage. Gateway callbacks during the outage got a 503, so those orders are worth comparing with your payment provider.

A mail is also sent when the guard re-adds WooCommerce to the plugin list.

### Plugins screen

While the guard is on, WooCommerce cannot be deactivated one by one, in bulk or through the REST API. The list shows "Required by the guard" in place of the Deactivate link.

### Recovery hook

```php
add_action('wcg_recovered', function (array $info) {
    // $info['outage_started']  int   Unix time maintenance mode began, 0 if none
    // $info['duration']        int   seconds in maintenance mode, 0 if none
    // $info['list_restored']   bool  the guard wrote WooCommerce back to the active list
});
```

It fires at `wp_loaded` on the first request after recovery. Use it to clear caches, ping a monitor or reopen a queue.

### Response header

Requests the guard handled carry `X-WC-Guard: restore; written=1` or `X-WC-Guard: maintenance`. Healthy requests carry no header. The internal reason is not exposed, except during simulation.

### State

One autoload option, `wc_guard`. It is written only when something happens and is always re-read and merged before writing.

| Key | Meaning |
| --- | --- |
| `outage` | Time maintenance mode began. Removed on recovery. |
| `alerted` | The alert mail was sent. Removed on recovery. |
| `error` | Last boot error: time, file fingerprint, count, file, line, message. |
| `updating` | A WooCommerce update started. Removed when the upgrader ends. |
| `settled` | Fingerprint of the files when the upgrader ended. |

On a healthy request the guard costs two reads from the autoload cache and two `is_readable` calls. It writes nothing and runs no query.

### Simulation

To see what visitors and admins would get without breaking anything:

1. Pick a long random key. Compute `php -r "echo hash('sha256', 'your-key');"`.
2. Define `WCG_SIM_KEY_HASH` with that value.
3. Open `https://example.com/?wcg_sim=your-key&mode=2`.

You get a signed cookie that lasts 10 minutes. The front end shows the 503 page. In the admin, WooCommerce stays loaded and a banner says it is a simulation. `mode=1` shows whether an automatic restore would be blocked. `mode=0` ends it. Simulation never writes to the database, never takes a lock and never sends mail.

## FAQ

**Does it fix a broken WooCommerce?**
No. It restores one case, a plugin that was switched off with intact files. For everything else it keeps the rest of the site working and tells you.

**Will it undo me deactivating WooCommerce on purpose?**
It will turn it back on at the next front-end request. Define `WCG_DISABLE_AUTO_REACTIVATE`, or create `woocommerce-guard-off.txt`, before you deactivate it.

**Does it slow the site down?**
A healthy request does two cached reads, two file checks, no writes and no queries.

**Is the maintenance page bad for SEO?**
A 503 with `Retry-After` is the signal search engines expect for a short outage. The page is `noindex` and not cacheable.

**What happens to payments during an outage?**
Gateway callbacks get a 503. Whether the gateway retries depends on the gateway. The recovery mail lists orders to compare with your provider's records.

**Can I use my own page?**
Yes, set `WCG_MAINTENANCE_FILE`.

**Which cache plugins does it work with?**
It sets `DONOTCACHEPAGE`, `LSCACHE_NO_CACHE` and sends `X-LiteSpeed-Cache-Control: no-cache`. A full-page cache that ignores those can still serve a stored copy of the 503 page. Check yours.

**It sent a mail but the site looks fine.**
The recovery mail follows an alert. Open the first one for the reason and the time.

## Limits

- Single site only. On multisite it does nothing.
- It protects against WooCommerce failing to load. It does not watch for broken checkout, bad prices or a failing payment gateway.
- It cannot catch a fatal error that happens before mu-plugins load, in `wp-config.php` or in a drop-in.
- It only knows the plugin as `woocommerce/woocommerce.php`. A renamed folder is not recognised.
- The breaker counts errors inside the WooCommerce folder. A fatal error in an add-on that crashes WooCommerce's boot is counted only on a request that is testing WooCommerce.
- Mail depends on `wp_mail`. If mail does not work on the server, no alert is sent. The `X-WC-Guard` header and the server error log (lines starting with `[WooCommerce Guard]`) still record what happened.
- Locks use rows in `wp_options`. A site without a working database gets no locks and no state.
- The mu-plugin must be on the file system. Hosts that block mu-plugins cannot run it.
- Tested against WordPress and WooCommerce behavior on PHP 7.4, 8.2 and 8.5 with stub functions, not against a live WordPress in CI.

## Disclaimer

This software is provided as is, without warranty of any kind. It changes which plugins are active and what visitors see during an outage. Test it on a staging copy first, keep backups, and do not treat it as a replacement for monitoring. See the license for the full terms.

## Tests

```
tests/run-tests.sh
```

It starts PHP's built-in server on a fake WordPress with stub functions and sends requests with `curl`. It needs `php`, `curl` and `bash`, and takes about 70 seconds because the guard waits 60 seconds after the WooCommerce files change. Set `PHP=/path/to/php` or `PORT=8765` to change the binary or port.

## License

GPL-2.0-or-later. See `LICENSE`. Copyright 2026 Fatih Dağ.
