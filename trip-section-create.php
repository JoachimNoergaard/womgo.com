<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/trips.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: landing.php', true, 303);
    exit;
}

$tripId = womgo_parse_uuid_param($_POST['trip_id'] ?? '');
$title = trim((string) ($_POST['title'] ?? ''));
if ($tripId === null) {
    http_response_code(400);
    echo womgo_te('trip.not_found');
    exit;
}

try {
    womgo_require_trip_edit($pdo, $tripId, $user['id']);
    $sectionId = womgo_create_itinerary_section($pdo, $tripId, $user['id'], $title);
    header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true, 'fragment' => 'itinerary-section-' . $sectionId]), true, 303);
} catch (InvalidArgumentException $e) {
    header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true, 'query' => ['section_error' => '1']]), true, 303);
} catch (Throwable $e) {
    header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true, 'query' => ['section_error' => '1']]), true, 303);
}
