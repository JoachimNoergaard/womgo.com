<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';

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

$itemId = womgo_parse_uuid_param($_POST['item_id'] ?? '');
if ($itemId === null) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing item_id'], JSON_THROW_ON_ERROR);
    exit;
}

$item = womgo_get_trip_item($pdo, $itemId);
if ($item === null || !womgo_user_can_edit_trip($pdo, (string) $item['trip_id'], $user['id'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Not allowed'], JSON_THROW_ON_ERROR);
    exit;
}

$created = womgo_store_item_attachments($pdo, $itemId, $_FILES['attachments'] ?? null);
if ($created === []) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No files uploaded'], JSON_THROW_ON_ERROR);
    exit;
}

echo json_encode(['ok' => true, 'count' => count($created)], JSON_THROW_ON_ERROR);
