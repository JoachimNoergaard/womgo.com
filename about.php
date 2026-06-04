<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

womgo_layout_start([
    'title' => 'About — womgo',
    'brandWordmark' => true,
]);
?>
<div class="about-page">
    <div class="about-hero">
        <?php echo womgo_brand_logo_html('auth'); ?>
        <?php echo womgo_brand_wordmark_html('auth'); ?>
    </div>

    <div class="card card-lg about-card">
        <ol class="about-points">
            <li><strong>wom</strong>go means <em>word of mouth</em> — and then <em>go</em>.</li>
            <li>With the help from people you trust, we make it easy to plan a trip and find the best and right things to do.</li>
            <li>Later we will connect you with ratings from your friends and their recommendations — information you can trust, and which cannot be tampered with.</li>
            <li>Womgo is your friend all the way from planning, while traveling and to keep your memories alive.</li>
            <li>Independent always and free for now.</li>
        </ol>
        <?php if ($user !== null) { ?>
        <div class="btn-row about-actions">
            <a class="btn" href="index.php">Your trips</a>
        </div>
        <?php } else { ?>
        <div class="btn-row about-actions">
            <a class="btn" href="login.php?return=<?php echo womgo_h(rawurlencode('index.php')); ?>">Sign in</a>
            <a class="btn secondary" href="register.php">Create account</a>
        </div>
        <?php } ?>
    </div>
</div>
<?php
womgo_layout_end();
