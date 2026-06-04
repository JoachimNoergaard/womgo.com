<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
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

$itemId = womgo_parse_uuid_param($data['item_id'] ?? '');
if ($itemId === null) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing item_id'], JSON_THROW_ON_ERROR);
    exit;
}

// A rating is required to leave a review; clearing is done with rating === null.
$ratingRaw = $data['rating'] ?? null;
$rating = $ratingRaw === null || $ratingRaw === '' ? null : womgo_parse_rating($ratingRaw);
if ($ratingRaw !== null && $ratingRaw !== '' && $rating === null) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Rating must be between 1 and 5'], JSON_THROW_ON_ERROR);
    exit;
}

$reviewNotes = is_string($data['review_notes'] ?? null) ? (string) $data['review_notes'] : '';
$location = is_string($data['location'] ?? null) ? (string) $data['location'] : '';

try {
    $item = womgo_get_trip_item($pdo, $itemId);
    if ($item === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Item not found'], JSON_THROW_ON_ERROR);
        exit;
    }
    if (!womgo_user_can_edit_trip($pdo, $item['trip_id'], $user['id'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Not allowed'], JSON_THROW_ON_ERROR);
        exit;
    }

    // Review notes only make sense alongside a rating; the location is kept
    // regardless so people can pin down the place even without a star rating.
    if ($rating === null) {
        $reviewNotes = '';
    }

    womgo_update_trip_item_rating($pdo, $itemId, $item['trip_id'], $rating, $reviewNotes, $location);

    $savedNotes = mb_substr(trim($reviewNotes), 0, WOMGO_REVIEW_NOTES_MAX);
    $savedLocation = mb_substr(trim($location), 0, 200);
    echo json_encode([
        'ok' => true,
        'rating' => $rating,
        'review_notes' => $savedNotes,
        'location' => $savedLocation,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not save rating'], JSON_THROW_ON_ERROR);
}
