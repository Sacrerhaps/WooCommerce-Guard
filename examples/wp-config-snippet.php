<?php
/*
 * Example settings for WooCommerce Guard. Everything is optional and commented out.
 * Copy the lines you need into wp-config.php, above the line that says
 * "That's all, stop editing".
 */

// Extra recipient for alert and recovery mail. The site admin email always receives them too.
// define('WCG_ALERT_EMAIL', 'ops@example.com');

// Turn off automatic re-adding of WooCommerce, the Plugins screen lock and the alert mail.
// The maintenance page and the circuit breaker stay on.
// define('WCG_DISABLE_AUTO_REACTIVATE', true);

// Simulation is off unless this is defined. The value is the sha256 of a key you choose.
// Create it with: php -r "echo hash('sha256', 'choose-a-long-random-key');"
// Then open https://example.com/?wcg_sim=THE-KEY&mode=2 to see the maintenance page
// (mode=1 shows what would block an automatic restore, mode=0 ends the simulation).
// define('WCG_SIM_KEY_HASH', '0000000000000000000000000000000000000000000000000000000000000000');

// Built-in maintenance page.
// define('WCG_MAINTENANCE_TITLE', 'Brief maintenance');
// define('WCG_MAINTENANCE_MESSAGE', 'The store is being updated and will be back in a few minutes.');
// define('WCG_MAINTENANCE_LANG', 'en');
// define('WCG_MAINTENANCE_CONTACT_EMAIL', 'help@example.com');

// Your own page instead. Absolute path, .html or .htm, up to 1 MB, no PHP tags.
// Inline CSS and images as data URIs: the page is served while the shop is down.
// define('WCG_MAINTENANCE_FILE', '/var/www/example.com/maintenance.html');

// Seconds in the Retry-After header. Default 300.
// define('WCG_RETRY_AFTER', 300);

// REST URL prefix, if you changed it with the rest_url_prefix filter. Default "wp-json".
// define('WCG_REST_PREFIX', 'wp-json');
