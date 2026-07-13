<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: landing.php', true, 303);
    exit;
}

$schemaReady = womgo_db_schema_ready($pdo);
$trips = [];
if ($schemaReady) {
    $trips = womgo_list_trips_for_user($pdo, $user['id']);
}

womgo_layout_start([
    'title' => 'Your trips — womgo',
    'brandWordmark' => true,
    'brandWatermark' => true,
]);

if (!$schemaReady) { ?>
    <div class="card">
        <h1 class="page-title"><?php echo womgo_te('setup.title'); ?></h1>
        <p class="page-subtitle"><?php echo womgo_te('setup.subtitle'); ?></p>
        <p>Run the SQL in <code>sql/schema.sql</code> against the database configured in <code>config.php</code> and reload this page.</p>
    </div>
<?php } else { ?>
<div class="page-header-row">
    <div>
        <h1 class="page-title"><?php echo womgo_te('trips.heading'); ?></h1>
        <p class="page-subtitle"><?php echo womgo_te('trips.welcome', ['name' => $user['name'] !== '' ? ', ' . $user['name'] : '']); ?></p>
    </div>
    <button type="button" class="btn" id="newTripBtn" aria-haspopup="dialog" aria-controls="newTripDialog"><?php echo womgo_te('trips.new_trip'); ?></button>
</div>

<?php if ($trips === []) { ?>
<div class="trips-empty">
    <h2><?php echo womgo_te('trips.empty_title'); ?></h2>
    <p><?php echo womgo_te('trips.empty_body'); ?></p>
    <p style="margin-top:1rem"><button type="button" class="btn" id="newTripBtnEmpty"><?php echo womgo_te('trips.empty_cta'); ?></button></p>
</div>
<?php } else {
    $datedTrips = [];
    $dreamTrips = [];
    foreach ($trips as $t) {
        $isDream = ($t['start_date'] ?? null) === null && ($t['end_date'] ?? null) === null;
        if ($isDream) {
            $dreamTrips[] = $t;
        } else {
            $datedTrips[] = $t;
        }
    }

    $renderTripCard = static function (array $t): void {
        $idQ = rawurlencode($t['id']);
        $name = womgo_h($t['name']);
        $dest = $t['destination'] !== '' ? womgo_h($t['destination']) : womgo_te('trips.destination_tbd');
        $datesLabel = womgo_h(womgo_trip_date_range_label($t['start_date'], $t['end_date']));
        $hasImage = is_string($t['image_path'] ?? null) && (string) $t['image_path'] !== '';
        $isShared = empty($t['is_owner']);
        ?>
    <li class="trip-card<?php echo $hasImage ? ' trip-card--image' : ''; ?>">
        <a href="trip.php?id=<?php echo $idQ; ?>">
            <span class="trip-card-banner<?php echo $hasImage ? ' trip-card-banner--image' : ''; ?>" aria-hidden="true">
                <?php if ($hasImage) { ?>
                <img src="<?php echo womgo_h('file.php?kind=trip_image&trip=' . $idQ . '&v=' . substr(md5((string) ($t['image_path'] ?? '')), 0, 10)); ?>"
                     alt="" width="800" height="120" loading="lazy" decoding="async">
                <?php } ?>
            </span>
            <h2 class="trip-card-name"><?php echo $name; ?><?php if ($isShared) { ?> <span class="trip-card-shared"><?php echo womgo_te('trips.shared'); ?></span><?php } ?></h2>
            <p class="trip-card-destination"><?php echo $dest; ?></p>
            <span class="trip-card-dates"><?php echo $datesLabel; ?></span>
        </a>
    </li>
    <?php };
    ?>
<?php if ($dreamTrips !== []) { ?>
<details class="dreams-section" id="dreamsSection">
    <summary class="dreams-summary">
        <svg class="dreams-summary-chevron" xmlns="http://www.w3.org/2000/svg" width="16" height="16"
             viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
             stroke-linejoin="round" aria-hidden="true">
            <path d="m9 18 6-6-6-6"/>
        </svg>
        <span class="dreams-summary-title"><?php echo womgo_te('trips.dreams_title'); ?></span>
        <span class="dreams-summary-count"><?php echo count($dreamTrips); ?></span>
    </summary>
    <ul class="trip-list dreams-list">
        <?php foreach ($dreamTrips as $t) { $renderTripCard($t); } ?>
    </ul>
</details>
<script>
(function () {
    var el = document.getElementById('dreamsSection');
    if (!el) { return; }
    var storeKey = 'womgo.dreams.open';
    try {
        var saved = window.localStorage.getItem(storeKey);
        if (saved === '1') { el.open = true; }
        else if (saved === '0') { el.open = false; }
    } catch (_) {}
    el.addEventListener('toggle', function () {
        try { window.localStorage.setItem(storeKey, el.open ? '1' : '0'); } catch (_) {}
    });
})();
</script>
<?php } ?>
<?php if ($datedTrips !== []) { ?>
<?php if ($dreamTrips !== []) { ?>
<h2 class="section-title trips-section-title"><?php echo womgo_te('trips.section_trips'); ?></h2>
<?php } ?>
<ul class="trip-list">
    <?php foreach ($datedTrips as $t) { $renderTripCard($t); } ?>
</ul>
<?php } ?>
<?php } ?>

<dialog class="trip-notif-dialog" id="newTripDialog" aria-labelledby="newTripDialogTitle">
    <div class="trip-notif-dialog__inner">
        <div class="trip-notif-dialog__head">
            <h2 id="newTripDialogTitle" class="trip-notif-dialog__title"><?php echo womgo_te('trips.new_trip_title'); ?></h2>
            <button type="button" class="trip-notif-dialog__close" id="newTripClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
        </div>
        <div class="new-trip-choices">
            <a class="new-trip-choice" href="trip-edit.php">
                <span class="new-trip-choice__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                    </svg>
                </span>
                <span class="new-trip-choice__text">
                    <span class="new-trip-choice__title"><?php echo womgo_te('trips.new_trip_manual'); ?></span>
                    <span class="new-trip-choice__desc"><?php echo womgo_te('trips.new_trip_manual_desc'); ?></span>
                </span>
            </a>
            <a class="new-trip-choice" href="plan-trip-ai.php">
                <span class="new-trip-choice__icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m12 3 1.9 4.6L18.5 9.5 13.9 11.4 12 16l-1.9-4.6L5.5 9.5l4.6-1.9Z"/><path d="M19 14v4"/><path d="M21 16h-4"/>
                    </svg>
                </span>
                <span class="new-trip-choice__text">
                    <span class="new-trip-choice__title"><?php echo womgo_te('trips.new_trip_ai'); ?></span>
                    <span class="new-trip-choice__desc"><?php echo womgo_te('trips.new_trip_ai_desc'); ?></span>
                </span>
            </a>
        </div>
    </div>
</dialog>
<script>
(function () {
    var dlg = document.getElementById('newTripDialog');
    if (!dlg) { return; }
    var openers = [document.getElementById('newTripBtn'), document.getElementById('newTripBtnEmpty')];
    function open() {
        if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    }
    function close() {
        if (typeof dlg.close === 'function') { dlg.close(); } else { dlg.removeAttribute('open'); }
    }
    openers.forEach(function (b) { if (b) { b.addEventListener('click', open); } });
    var closeBtn = document.getElementById('newTripClose');
    if (closeBtn) { closeBtn.addEventListener('click', close); }
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
})();
</script>
<?php }

womgo_layout_end();
