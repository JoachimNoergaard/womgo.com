<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/trips.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_THROW_ON_ERROR);
    exit;
}

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not signed in'], JSON_THROW_ON_ERROR);
    exit;
}

$raw = file_get_contents('php://input');
if ($raw === false || $raw === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty body'], JSON_THROW_ON_ERROR);
    exit;
}

try {
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON'], JSON_THROW_ON_ERROR);
    exit;
}

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid payload'], JSON_THROW_ON_ERROR);
    exit;
}

$tripId = womgo_parse_uuid_param($data['trip_id'] ?? '');
$warningKey = trim((string) ($data['warning_key'] ?? ''));
if ($tripId === null || $warningKey === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing trip_id or warning_key'], JSON_THROW_ON_ERROR);
    exit;
}

try {
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null || !womgo_user_can_edit_trip($pdo, $tripId, $user['id'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Not allowed'], JSON_THROW_ON_ERROR);
        exit;
    }
    womgo_ignore_trip_warning($pdo, $tripId, $user['id'], $warningKey);
    echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not ignore warning'], JSON_THROW_ON_ERROR);
}
