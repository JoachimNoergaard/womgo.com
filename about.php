<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

womgo_layout_start([
    'title' => womgo_t('about.title'),
    'brandWordmark' => true,
    'guestNavMenu' => $user === null,
]);
?>
<div class="about-page">
    <div class="about-hero">
        <?php echo womgo_brand_logo_html('auth'); ?>
        <?php echo womgo_brand_wordmark_html('auth'); ?>
    </div>

    <div class="card card-lg about-card">
        <ol class="about-points">
            <li><?php echo womgo_t('about.point1'); ?></li>
            <li><?php echo womgo_te('about.point2'); ?></li>
            <li><?php echo womgo_te('about.point3'); ?></li>
            <li><?php echo womgo_te('about.point4'); ?></li>
            <li><?php echo womgo_te('about.point5'); ?></li>
        </ol>
        <?php if ($user !== null) { ?>
        <div class="btn-row about-actions">
            <a class="btn" href="index.php"><?php echo womgo_te('trips.heading'); ?></a>
        </div>
        <?php } else { ?>
        <div class="btn-row about-actions">
            <a class="btn" href="landing.php?return=<?php echo womgo_h(rawurlencode('index.php')); ?>"><?php echo womgo_te('nav.sign_in'); ?></a>
            <a class="btn secondary" href="register.php"><?php echo womgo_te('nav.create_account'); ?></a>
        </div>
        <?php } ?>
    </div>
</div>
<?php
womgo_layout_end();
