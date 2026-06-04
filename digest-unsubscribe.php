<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/itinerary-digest.php';

$pdo = womgo_pdo();

$userId = womgo_parse_uuid_param($_GET['user'] ?? $_POST['user'] ?? '');
$tripId = womgo_parse_uuid_param($_GET['trip'] ?? $_POST['trip'] ?? '');
$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));

$invalid = $userId === null
    || $tripId === null
    || $token === ''
    || !womgo_digest_unsubscribe_token_valid($userId, $tripId, $token);

$trip = null;
$participantOk = false;
$alreadyOptedOut = false;
$done = false;
$error = '';

if (!$invalid) {
    $trip = womgo_get_trip($pdo, $tripId);
    $participantOk = $trip !== null && womgo_digest_user_is_trip_participant($pdo, $userId, $tripId);
    if ($participantOk) {
        $alreadyOptedOut = womgo_digest_user_opted_out($pdo, $userId, $tripId);
    }
}

if (!$invalid && $participantOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        womgo_digest_opt_out($pdo, $userId, $tripId);
        $done = true;
        $alreadyOptedOut = true;
    } catch (PDOException $e) {
        $error = 'Could not save your preference. Please try again later.';
    }
}

womgo_layout_start([
    'title' => 'Unsubscribe — womgo',
    'bodyClass' => 'auth-page',
    'hideHeader' => true,
]);
?>
<div class="auth-shell">
    <div class="auth-card card card-lg">
        <?php if ($invalid || $trip === null || !$participantOk) { ?>
        <h1 class="auth-title">Link not valid</h1>
        <p class="auth-sub">This unsubscribe link is invalid or has expired.</p>
        <?php } elseif ($done || $alreadyOptedOut) { ?>
        <h1 class="auth-title">Unsubscribed</h1>
        <p class="auth-sub">You will no longer receive tomorrow’s plan emails for <strong><?php echo womgo_h((string) $trip['name']); ?></strong>.</p>
        <?php } else { ?>
        <h1 class="auth-title">Tomorrow’s plan emails</h1>
        <p class="auth-sub">Stop receiving daily reminders about what is planned tomorrow on <strong><?php echo womgo_h((string) $trip['name']); ?></strong>?</p>
        <?php if ($error !== '') { ?>
        <p class="form-error" role="alert"><?php echo womgo_h($error); ?></p>
        <?php } ?>
        <form method="post" action="digest-unsubscribe.php" class="auth-form">
            <input type="hidden" name="user" value="<?php echo womgo_h($userId); ?>">
            <input type="hidden" name="trip" value="<?php echo womgo_h($tripId); ?>">
            <input type="hidden" name="token" value="<?php echo womgo_h($token); ?>">
            <div class="btn-row">
                <button class="btn" type="submit">Unsubscribe</button>
            </div>
        </form>
        <?php } ?>
    </div>
</div>
<?php
womgo_layout_end();
