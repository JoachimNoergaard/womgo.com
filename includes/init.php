<?php

declare(strict_types=1);

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Setup needed</title></head><body>';
    echo '<h1>Setup needed</h1>';
    echo '<p><code>config.php</code> is missing. Copy <code>config.example.php</code> to <code>config.php</code> and fill in the database and SMTP settings.</p>';
    echo '</body></html>';
    exit;
}

require_once $configPath;

if (!defined('WOMGO_DB_HOST')) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Setup needed</title></head><body>';
    echo '<h1>Setup needed</h1>';
    echo '<p><code>config.php</code> must define <code>WOMGO_DB_HOST</code> (see <code>config.example.php</code>).</p>';
    echo '</body></html>';
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/remember_device.php';

if (PHP_SAPI !== 'cli') {
    womgo_remember_device_try_restore(womgo_pdo());
}

womgo_ensure_logged_in_user();
