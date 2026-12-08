# Changelog

All notable changes to this project are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.0.0] - 2026-12-08

### Added
- Mode 1: when WooCommerce is intact but missing from the active plugin list, add it for the current request and write the list only if the request reaches `wp_loaded`.
- Mode 2: when WooCommerce cannot load, serve a 503 maintenance page on the front end and a short 503 to wp-cron, gateway callbacks and AJAX. Admin, login, REST, MainWP and WP-CLI pass through.
- Circuit breaker: after two fatal errors while WooCommerce boots, take WooCommerce out of the plugin list at run time and retry from one front-end GET every 10 minutes or when its files change.
- Alert mail on outages longer than 120 seconds, at most one per hour, and a recovery mail that lists orders worth checking.
- `wcg_recovered` action, `X-WC-Guard` response header and the `wc_guard` state option.
- Plugins screen lock: WooCommerce cannot be deactivated one by one, in bulk or through REST while the guard is on.
- Simulation through a signed 10 minute cookie, off unless `WCG_SIM_KEY_HASH` is defined.
- Settings through constants: `WCG_ALERT_EMAIL`, `WCG_DISABLE_AUTO_REACTIVATE`, `WCG_SIM_KEY_HASH`, `WCG_MAINTENANCE_TITLE`, `WCG_MAINTENANCE_MESSAGE`, `WCG_MAINTENANCE_LANG`, `WCG_MAINTENANCE_CONTACT_EMAIL`, `WCG_MAINTENANCE_FILE`, `WCG_RETRY_AFTER`, `WCG_REST_PREFIX`.
- Custom maintenance page from a `.html` or `.htm` file of up to 1 MB. Files with PHP tags are rejected.
- Loader that catches errors in the main file, and an off switch file, `woocommerce-guard-off.txt`.
- End-to-end test suite on PHP's built-in server with stub WordPress functions.
