<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: login.php', true, 303);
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
        <h1 class="page-title">Database setup needed</h1>
        <p class="page-subtitle">It looks like the womgo tables haven't been created yet.</p>
        <p>Run the SQL in <code>sql/schema.sql</code> against the database configured in <code>config.php</code> and reload this page.</p>
    </div>
<?php } else { ?>
<div class="page-header-row">
    <div>
        <h1 class="page-title">Your trips</h1>
        <p class="page-subtitle">Welcome back<?php echo $user['name'] !== '' ? ', ' . womgo_h($user['name']) : ''; ?>. Pick up where you left off or start something new.</p>
    </div>
    <a class="btn" href="trip-edit.php">+ New trip</a>
</div>

<?php if ($trips === []) { ?>
<div class="trips-empty">
    <h2>No trips yet</h2>
    <p>Start planning your next adventure — a weekend break, a long road trip, a city escape.</p>
    <p style="margin-top:1rem"><a class="btn" href="trip-edit.php">Plan my first trip</a></p>
</div>
<?php } else { ?>
<ul class="trip-list">
    <?php foreach ($trips as $t) {
        $idQ = rawurlencode($t['id']);
        $name = womgo_h($t['name']);
        $dest = $t['destination'] !== '' ? womgo_h($t['destination']) : 'Destination to be decided';
        $datesLabel = womgo_h(womgo_trip_date_range_label($t['start_date'], $t['end_date']));
        $hasImage = is_string($t['image_path'] ?? null) && (string) $t['image_path'] !== '';
        $isShared = empty($t['is_owner']);
        ?>
    <li class="trip-card">
        <a href="trip.php?id=<?php echo $idQ; ?>">
            <span class="trip-card-banner<?php echo $hasImage ? ' trip-card-banner--image' : ''; ?>" aria-hidden="true">
                <?php if ($hasImage) { ?>
                <img src="<?php echo womgo_h('file.php?kind=trip_image&trip=' . $idQ); ?>"
                     alt="" width="800" height="120" loading="lazy" decoding="async">
                <?php } ?>
            </span>
            <h2 class="trip-card-name"><?php echo $name; ?><?php if ($isShared) { ?> <span class="trip-card-shared">Shared</span><?php } ?></h2>
            <p class="trip-card-destination"><?php echo $dest; ?></p>
            <span class="trip-card-dates"><?php echo $datesLabel; ?></span>
        </a>
    </li>
    <?php } ?>
</ul>
<?php } ?>
<?php }

womgo_layout_end();
