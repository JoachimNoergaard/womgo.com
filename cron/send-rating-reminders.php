<?php
declare(strict_types=1);

/**
 * Send nightly rating reminder emails to trip participants.
 *
 * Schedule at WOMGO_RATING_REMINDER_SEND_HOUR (default 23:00) in WOMGO_DIGEST_TIMEZONE, e.g.:
 *   0 23 * * * /usr/bin/php /home/USER/womgo.com/cron/send-rating-reminders.php >> /home/USER/logs/womgo-rating-reminder.log 2>&1
 *
 * Options:
 *   --force            Run even if the current hour is not WOMGO_RATING_REMINDER_SEND_HOUR (23).
 *   --date=YYYY-MM-DD  Remind for this date instead of today (testing).
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only. Use cron/mail-rating-reminders.php in the browser.\n");
    exit(1);
}

$root = dirname(__DIR__);
$configPath = $root . '/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "config.php missing.\n");
    exit(1);
}
require_once $configPath;

if (!defined('WOMGO_DB_HOST')) {
    fwrite(STDERR, "Database not configured.\n");
    exit(1);
}

require_once $root . '/includes/rating-reminder.php';

$force = false;
$reminderDate = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
        continue;
    }
    if (str_starts_with($arg, '--date=')) {
        $reminderDate = substr($arg, 7);
    }
}

$pdo = womgo_pdo();
$result = womgo_run_rating_reminder_job($pdo, $reminderDate, $force);

if ($result['skipped']) {
    fwrite(STDERR, 'Skipped: ' . $result['skip_message'] . "\n");
    exit(0);
}

if ($result['error'] !== '') {
    fwrite(STDERR, $result['error'] . "\n");
    exit(1);
}

if ($result['stats'] === null) {
    fwrite(STDERR, "No stats returned.\n");
    exit(1);
}

$stats = $result['stats'];
$line = sprintf(
    "[%s] rating reminders for %s: %d trip(s), %d sent, %d skipped, %d failed\n",
    $result['now']->format('Y-m-d H:i:s T'),
    $stats['reminder_date'],
    $stats['trips'],
    $stats['sent'],
    $stats['skipped'],
    $stats['failed']
);
fwrite(STDOUT, $line);
foreach ($stats['errors'] as $err) {
    fwrite(STDERR, "  error: {$err}\n");
}

exit($stats['failed'] > 0 ? 1 : 0);
