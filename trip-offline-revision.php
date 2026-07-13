<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/trips.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_THROW_ON_ERROR);
    exit;
}

$tripId = womgo_parse_uuid_param($_GET['id'] ?? '');
if ($tripId === null) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing trip id'], JSON_THROW_ON_ERROR);
    exit;
}

$pdo = womgo_pdo();
$trip = womgo_get_trip($pdo, $tripId);
if ($trip === null) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Trip not found'], JSON_THROW_ON_ERROR);
    exit;
}

echo json_encode([
    'ok' => true,
    'revision' => womgo_trip_offline_revision($pdo, $tripId),
], JSON_THROW_ON_ERROR);
