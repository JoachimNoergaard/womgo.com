<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/packing.php';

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
try {
    $data = $raw === false || $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON'], JSON_THROW_ON_ERROR);
    exit;
}
if (!is_array($data)) {
    $data = [];
}

$kind = (string) ($data['kind'] ?? '');
$id = womgo_parse_uuid_param($data['id'] ?? '');
$checked = !empty($data['checked']);

if ($id === null || ($kind !== 'item' && $kind !== 'section')) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_THROW_ON_ERROR);
    exit;
}

try {
    womgo_ensure_packing_schema($pdo);
    if ($kind === 'section') {
        $ok = womgo_set_packing_section_checked($pdo, $id, $user['id'], $checked);
        echo json_encode(['ok' => $ok, 'section_checked' => $checked], JSON_THROW_ON_ERROR);
    } else {
        $res = womgo_set_packing_item_checked($pdo, $id, $user['id'], $checked);
        echo json_encode($res, JSON_THROW_ON_ERROR);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not save'], JSON_THROW_ON_ERROR);
}
