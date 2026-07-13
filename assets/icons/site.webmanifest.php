<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600, must-revalidate');

$manifest = [
    'name' => 'womgo',
    'short_name' => 'womgo',
    'description' => 'Plan your trips',
    'start_url' => '/offline-start.html',
    'scope' => '/',
    'display' => 'standalone',
    'theme_color' => '#095c58',
    'background_color' => '#095c58',
    'icons' => [
        [
            'src' => womgo_asset_url('assets/icons/android-chrome-192x192.png'),
            'sizes' => '192x192',
            'type' => 'image/png',
            'purpose' => 'any',
        ],
        [
            'src' => womgo_asset_url('assets/icons/android-chrome-512x512.png'),
            'sizes' => '512x512',
            'type' => 'image/png',
            'purpose' => 'any',
        ],
    ],
];

echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
