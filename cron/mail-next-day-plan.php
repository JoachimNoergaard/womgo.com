<?php
declare(strict_types=1);

/**
 * Run the daily itinerary digest from the browser (testing or manual send).
 *
 * Requires sign-in, or WOMGO_DIGEST_WEB_SECRET in config.php matching ?key= on the URL.
 * CLI cron: send-daily-itinerary.php in this folder.
 */

$root = dirname(__DIR__);

require_once $root . '/includes/init.php';
require_once $root . '/includes/digest-web.php';
require_once $root . '/includes/itinerary-digest.php';

if (!function_exists('womgo_digest_web_authorize')) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Setup error</title></head><body>';
    echo '<p>Missing <code>includes/digest-web.php</code> on the server. Upload the latest project files and try again.</p>';
    echo '</body></html>';
    exit;
}

womgo_digest_web_authorize();

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

$tz = womgo_digest_timezone();
$now = new DateTimeImmutable('now', $tz);
$sendHour = womgo_digest_send_hour();
$defaultDigestDate = womgo_digest_tomorrow_ymd($tz);

$formDate = $defaultDigestDate;
$formForce = false;
$ran = false;
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['digest_action'] ?? '') === 'run') {
    $formDate = trim((string) ($_POST['digest_date'] ?? ''));
    $formForce = isset($_POST['force']) && (string) $_POST['force'] === '1';
    $result = womgo_run_digest_job($pdo, $formDate !== '' ? $formDate : null, $formForce);
    $ran = true;
}

$webSecretSet = defined('WOMGO_DIGEST_WEB_SECRET') && trim((string) WOMGO_DIGEST_WEB_SECRET) !== '';
$keyFromRequest = trim((string) ($_POST['key'] ?? $_GET['key'] ?? ''));

womgo_layout_start([
    'title' => 'Send daily itinerary — womgo',
    'brandWordmark' => true,
]);
?>
<div class="page-header-row">
    <div>
        <h1 class="page-title">Send daily itinerary</h1>
        <p class="page-subtitle">Email tomorrow’s itinerary to trip participants (same job as the cron script).</p>
    </div>
    <a class="btn secondary" href="<?php echo womgo_h(womgo_web_href('index.php')); ?>">Back to trips</a>
</div>

<div class="card card-lg digest-run-card">
    <p class="hint digest-run-meta">
        Timezone: <strong><?php echo womgo_h($tz->getName()); ?></strong> ·
        Now: <strong><?php echo womgo_h($now->format('Y-m-d H:i')); ?></strong> ·
        Scheduled hour: <strong><?php echo sprintf('%02d:00', $sendHour); ?></strong>
    </p>
    <?php if ($user !== null) { ?>
    <p class="hint">Signed in as <?php echo womgo_h($user['email']); ?>.</p>
    <?php } elseif ($webSecretSet) { ?>
    <p class="hint">Authorized via digest secret key.</p>
    <?php } ?>

    <form method="post" action="mail-next-day-plan.php<?php
        echo $keyFromRequest !== '' ? '?key=' . womgo_h(rawurlencode($keyFromRequest)) : '';
    ?>" class="digest-run-form">
        <?php if ($keyFromRequest !== '') { ?>
        <input type="hidden" name="key" value="<?php echo womgo_h($keyFromRequest); ?>">
        <?php } ?>
        <input type="hidden" name="digest_action" value="run">
        <div class="field">
            <label for="digest_date">Digest date</label>
            <input type="date" id="digest_date" name="digest_date" required
                value="<?php echo womgo_h($formDate); ?>">
            <p class="hint" style="margin:0.4rem 0 0">Items scheduled on this date are included. Default is tomorrow (<?php echo womgo_h(womgo_fmt_date($defaultDigestDate)); ?>).</p>
        </div>
        <div class="field">
            <label class="check-row">
                <input type="checkbox" name="force" value="1"<?php echo $formForce ? ' checked' : ''; ?>>
                <span>Force send (ignore scheduled hour)</span>
            </label>
            <p class="hint" style="margin:0.4rem 0 0">Cron only runs at <?php echo sprintf('%02d:00', $sendHour); ?> local time unless forced.</p>
        </div>
        <div class="btn-row digest-run-submit">
            <button class="btn" type="submit" onclick="return confirm('Send itinerary digest emails now?');">Run digest</button>
        </div>
    </form>
</div>

<?php if ($ran && $result !== null) {
    if ($result['skipped']) { ?>
<div class="card digest-run-result digest-run-result--skipped">
    <h2 class="section-title">Skipped</h2>
    <p><?php echo womgo_h($result['skip_message']); ?></p>
    <p class="hint">Enable <strong>Force send</strong> and run again.</p>
</div>
    <?php } elseif ($result['error'] !== '') { ?>
<div class="card digest-run-result digest-run-result--error">
    <h2 class="section-title">Error</h2>
    <p><?php echo womgo_h($result['error']); ?></p>
</div>
    <?php } elseif ($result['stats'] !== null) {
        $stats = $result['stats'];
        $ok = $stats['failed'] === 0;
        ?>
<div class="card digest-run-result<?php echo $ok ? ' digest-run-result--ok' : ' digest-run-result--error'; ?>">
    <h2 class="section-title"><?php echo $ok ? 'Done' : 'Completed with errors'; ?></h2>
    <p class="digest-run-summary">
        Digest for <strong><?php echo womgo_h(womgo_fmt_date($stats['tomorrow'])); ?></strong>
        (<?php echo womgo_h($stats['tomorrow']); ?>)
        at <?php echo womgo_h($result['now']->format('Y-m-d H:i T')); ?>.
    </p>
    <ul class="digest-run-stats">
        <li><strong><?php echo (int) $stats['trips']; ?></strong> trip(s) with items on that date</li>
        <li><strong><?php echo (int) $stats['sent']; ?></strong> email(s) sent</li>
        <li><strong><?php echo (int) $stats['skipped']; ?></strong> skipped (already sent)</li>
        <li><strong><?php echo (int) $stats['failed']; ?></strong> failed</li>
    </ul>
        <?php if ($stats['errors'] !== []) { ?>
    <h3 class="digest-run-errors-title">Errors</h3>
    <ul class="digest-run-errors">
            <?php foreach ($stats['errors'] as $err) { ?>
        <li><?php echo womgo_h($err); ?></li>
            <?php } ?>
    </ul>
        <?php } ?>
</div>
    <?php }
} ?>

<div class="card digest-run-help">
    <h2 class="section-title">Cron</h2>
    <p class="hint" style="margin:0">For production, schedule <code>cron/send-daily-itinerary.php</code> at <?php echo sprintf('%02d:00', $sendHour); ?> in <?php echo womgo_h($tz->getName()); ?>.</p>
</div>

<?php
womgo_layout_end();
