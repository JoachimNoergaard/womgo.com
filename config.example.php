<?php

declare(strict_types=1);

/**
 * Copy this file to config.php and adjust the values for your environment.
 */

define('WOMGO_DB_HOST', 'localhost');
define('WOMGO_DB_NAME', 'womgo');
define('WOMGO_DB_USER', 'womgo');
define('WOMGO_DB_PASS', '');

define('WOMGO_PUBLIC_BASE_URL', 'https://womgo.com');

define('WOMGO_SMTP_HOST', 'mail.example.com');
define('WOMGO_SMTP_PORT', 587);
define('WOMGO_SMTP_USER', 'info@example.com');
define('WOMGO_SMTP_PASS', '');
define('WOMGO_SMTP_FROM_EMAIL', 'info@example.com');
define('WOMGO_SMTP_FROM_NAME', 'Womgo');
define('WOMGO_SMTP_DEBUG', false);

/** Daily itinerary digest: timezone and hour (24h) to send. */
define('WOMGO_DIGEST_TIMEZONE', 'Europe/Copenhagen');
define('WOMGO_DIGEST_SEND_HOUR', 20);

/** Optional: allow cron/mail-next-day-plan.php without login when ?key= matches (bookmark for ops). */
// define('WOMGO_DIGEST_WEB_SECRET', 'change-me-to-a-long-random-string');

/** Optional: dedicated secret for signed links (digest unsubscribe). Falls back to install-specific default if unset. */
// define('WOMGO_SIGNING_SECRET', 'change-me-to-a-long-random-string');

/** Optional: restrict the browser digest runner to these emails (signed-in users only). */
// define('WOMGO_ADMIN_EMAILS', ['joachimnorgaard@gmail.com']);
