<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/rating-reminder.php';

$pdo = womgo_pdo();

$userId = womgo_parse_uuid_param($_GET['user'] ?? $_POST['user'] ?? '');
$tripId = womgo_parse_uuid_param($_GET['trip'] ?? $_POST['trip'] ?? '');
$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));

$invalid = $userId === null
    || $tripId === null
    || $token === ''
    || !womgo_rating_reminder_unsubscribe_token_valid($userId, $tripId, $token);

$trip = null;
$participantOk = false;
$alreadyOptedOut = false;
$done = false;
$error = '';

if (!$invalid) {
    $trip = womgo_get_trip($pdo, $tripId);
    $participantOk = $trip !== null && womgo_digest_user_is_trip_participant($pdo, $userId, $tripId);
    if ($participantOk) {
        $alreadyOptedOut = womgo_rating_reminder_user_opted_out($pdo, $userId, $tripId);
    }
}

if (!$invalid && $participantOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        womgo_rating_reminder_opt_out($pdo, $userId, $tripId);
        $done = true;
        $alreadyOptedOut = true;
    } catch (PDOException $e) {
        $error = womgo_t('rating_unsub.err_save');
    }
}

womgo_layout_start([
    'title' => womgo_t('rating_unsub.title'),
    'bodyClass' => 'auth-page',
    'hideHeader' => true,
]);
?>
<div class="auth-shell">
    <div class="auth-card card card-lg">
        <?php if ($invalid || $trip === null || !$participantOk) { ?>
        <h1 class="auth-title"><?php echo womgo_te('rating_unsub.invalid_title'); ?></h1>
        <p class="auth-sub"><?php echo womgo_te('rating_unsub.invalid_body'); ?></p>
        <?php } elseif ($done || $alreadyOptedOut) { ?>
        <h1 class="auth-title"><?php echo womgo_te('rating_unsub.done_title'); ?></h1>
        <p class="auth-sub"><?php echo womgo_t('rating_unsub.done_body', ['name' => '<strong>' . womgo_h((string) $trip['name']) . '</strong>']); ?></p>
        <?php } else { ?>
        <h1 class="auth-title"><?php echo womgo_te('rating_unsub.confirm_title'); ?></h1>
        <p class="auth-sub"><?php echo womgo_t('rating_unsub.confirm_body', ['name' => '<strong>' . womgo_h((string) $trip['name']) . '</strong>']); ?></p>
        <?php if ($error !== '') { ?>
        <p class="form-error" role="alert"><?php echo womgo_h($error); ?></p>
        <?php } ?>
        <form method="post" action="rating-reminder-unsubscribe.php" class="auth-form">
            <input type="hidden" name="user" value="<?php echo womgo_h($userId); ?>">
            <input type="hidden" name="trip" value="<?php echo womgo_h($tripId); ?>">
            <input type="hidden" name="token" value="<?php echo womgo_h($token); ?>">
            <div class="btn-row">
                <button class="btn" type="submit"><?php echo womgo_te('rating_unsub.button'); ?></button>
            </div>
        </form>
        <?php } ?>
    </div>
</div>
<?php
womgo_layout_end();
