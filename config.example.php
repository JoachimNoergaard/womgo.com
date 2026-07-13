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

/**
 * Settle expense-splitting integration (optional). When Settle shares this
 * MySQL server, the app can create a Settle group from a trip and link to it.
 * Leave these unset to disable the "Add expense splitting" button.
 */
// define('WOMGO_SETTLE_BASE_URL', 'https://settle.womgo.com');
// define('WOMGO_SETTLE_DB_HOST', 'localhost');
// define('WOMGO_SETTLE_DB_NAME', 'settle');
// define('WOMGO_SETTLE_DB_USER', 'settle');
// define('WOMGO_SETTLE_DB_PASS', '');
/** Shared secret for the signed SSO handoff to the Settle app. Must match the
 *  WOMGO_SETTLE_SSO_SECRET defined in Settle's own config. */
// define('WOMGO_SETTLE_SSO_SECRET', 'change-me-to-a-long-random-string');
/** Optional: absolute path to Settle's uploads/groups dir, to reuse trip covers as group images. */
// define('WOMGO_SETTLE_UPLOADS_DIR', '/absolute/path/to/settle/uploads/groups');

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

/** Nightly rating reminder: hour (24h) to send unrated-item summaries for today. */
define('WOMGO_RATING_REMINDER_SEND_HOUR', 23);

/** Optional: allow cron/mail-next-day-plan.php without login when ?key= matches (bookmark for ops). */
// define('WOMGO_DIGEST_WEB_SECRET', 'change-me-to-a-long-random-string');

/** Optional: dedicated secret for signed links (digest unsubscribe). Falls back to install-specific default if unset. */
// define('WOMGO_SIGNING_SECRET', 'change-me-to-a-long-random-string');

/** Optional: restrict the browser digest runner to these emails (signed-in users only). */
// define('WOMGO_ADMIN_EMAILS', ['joachimnorgaard@gmail.com']);
