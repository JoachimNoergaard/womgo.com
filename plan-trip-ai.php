<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: landing.php?return=' . rawurlencode('plan-trip-ai.php'), true, 303);
    exit;
}

$dest = trim((string) ($_GET['dest'] ?? ''));
$start = trim((string) ($_GET['start'] ?? ''));
$end = trim((string) ($_GET['end'] ?? ''));
$duration = trim((string) ($_GET['duration'] ?? ''));
$desc = trim((string) ($_GET['desc'] ?? ''));
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dest = trim((string) ($_POST['dest'] ?? ''));
    $start = trim((string) ($_POST['start'] ?? ''));
    $end = trim((string) ($_POST['end'] ?? ''));
    $duration = trim((string) ($_POST['duration'] ?? ''));
    $desc = trim((string) ($_POST['desc'] ?? ''));

    if ($dest === '') {
        $error = womgo_t('planai.q_err_dest');
    } else {
        // Be lenient: ignore unparseable dates rather than blocking the user.
        $startNorm = $start === '' ? null : womgo_parse_date_input($start);
        $endNorm = $end === '' ? null : womgo_parse_date_input($end);
        if ($startNorm !== null && $endNorm !== null && $endNorm < $startNorm) {
            $endNorm = null;
        }

        // Create the trip from the same input we use to seed the AI prompt, so the
        // traveller can import the AI's suggestions straight back into it.
        $tripId = womgo_uuid_v4();
        $pdo->prepare(
            'INSERT INTO trips (id, owner_user_id, name, destination, start_date, end_date, description)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tripId,
            $user['id'],
            mb_substr($dest, 0, 160),
            mb_substr($dest, 0, 200),
            $startNorm,
            $endNorm,
            $desc === '' ? null : $desc,
        ]);

        $params = array_filter([
            'trip' => $tripId,
            'dest' => $dest,
            'start' => (string) ($startNorm ?? ''),
            'end' => (string) ($endNorm ?? ''),
            'duration' => $duration,
            'desc' => $desc,
        ], static fn ($v) => $v !== '');
        header('Location: plan-with-ai.php?' . http_build_query($params), true, 303);
        exit;
    }
}

womgo_layout_start([
    'title' => womgo_t('planai.q_title'),
    'brandWordmark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="index.php" aria-label="<?php echo womgo_te('common.back'); ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo womgo_te('planai.q_heading'); ?></h1>
        <p class="page-subtitle"><?php echo womgo_te('planai.q_subtitle'); ?></p>
    </div>
</div>

<?php if ($error !== '') {
    womgo_flash('err', $error);
} ?>

<div class="card card-lg">
    <form method="post" action="plan-trip-ai.php" novalidate>
        <div class="field">
            <label for="dest"><?php echo womgo_te('planai.q_dest'); ?></label>
            <input type="text" id="dest" name="dest" maxlength="200" required
                   value="<?php echo womgo_h($dest); ?>"
                   placeholder="<?php echo womgo_h(womgo_t('planai.q_dest_ph')); ?>" autofocus>
        </div>

        <div class="field">
            <label><?php echo womgo_te('planai.q_dates'); ?></label>
            <div class="field-grid">
                <div class="field">
                    <label for="start" class="label-like"><?php echo womgo_te('planai.q_start'); ?></label>
                    <input type="date" id="start" name="start" lang="<?php echo womgo_h(womgo_date_input_lang()); ?>" value="<?php echo womgo_h($start); ?>">
                </div>
                <div class="field">
                    <label for="end" class="label-like"><?php echo womgo_te('planai.q_end'); ?></label>
                    <input type="date" id="end" name="end" lang="<?php echo womgo_h(womgo_date_input_lang()); ?>" value="<?php echo womgo_h($end); ?>">
                </div>
            </div>
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('planai.q_dates_hint'); ?></p>
        </div>

        <div class="plan-ai-or" aria-hidden="true"><span><?php echo womgo_te('planai.q_or'); ?></span></div>

        <div class="field">
            <label for="duration"><?php echo womgo_te('planai.q_duration'); ?></label>
            <input type="text" id="duration" name="duration" maxlength="80"
                   value="<?php echo womgo_h($duration); ?>"
                   placeholder="<?php echo womgo_h(womgo_t('planai.q_duration_ph')); ?>">
        </div>

        <div class="field">
            <label for="desc"><?php echo womgo_te('planai.q_desc'); ?></label>
            <textarea id="desc" name="desc" rows="5"
                      placeholder="<?php echo womgo_h(womgo_t('planai.q_desc_ph')); ?>"><?php echo womgo_h($desc); ?></textarea>
        </div>

        <div class="btn-row" style="margin-top:0.5rem">
            <span class="btn-row-hint"><?php echo womgo_te('planai.q_submit_hint'); ?></span>
            <button class="btn" type="submit"><?php echo womgo_te('planai.q_submit'); ?></button>
            <a class="btn secondary" href="index.php"><?php echo womgo_te('common.cancel'); ?></a>
        </div>
    </form>
</div>
<?php
womgo_layout_end();
