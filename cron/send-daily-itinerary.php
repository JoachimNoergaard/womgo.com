<?php
declare(strict_types=1);

/**
 * Send tomorrow's itinerary digest emails to trip participants.
 *
 * Schedule at 20:00 in WOMGO_DIGEST_TIMEZONE (default Europe/Copenhagen), e.g.:
 *   0 20 * * * /usr/bin/php /home/USER/womgo.com/cron/send-daily-itinerary.php >> /home/USER/logs/womgo-digest.log 2>&1
 *
 * Options:
 *   --force            Run even if the current hour is not WOMGO_DIGEST_SEND_HOUR (20).
 *   --date=YYYY-MM-DD  Digest for this date instead of tomorrow (testing).
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only. Use cron/mail-next-day-plan.php in the browser.\n");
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

require_once $root . '/includes/itinerary-digest.php';

$force = false;
$digestDate = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
        continue;
    }
    if (str_starts_with($arg, '--date=')) {
        $digestDate = substr($arg, 7);
    }
}

$pdo = womgo_pdo();
$result = womgo_run_digest_job($pdo, $digestDate, $force);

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
    "[%s] digest for %s: %d trip(s), %d sent, %d skipped, %d failed\n",
    $result['now']->format('Y-m-d H:i:s T'),
    $stats['tomorrow'],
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
