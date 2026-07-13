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

$action = trim((string) ($_POST['action'] ?? ''));
$tripId = womgo_parse_uuid_param($_POST['trip_id'] ?? '');
$sectionId = womgo_parse_uuid_param($_POST['section_id'] ?? '');
if ($tripId === null || $sectionId === null) {
    http_response_code(400);
    echo womgo_te('trip.not_found');
    exit;
}

try {
    womgo_require_trip_edit($pdo, $tripId, $user['id']);
    $sec = womgo_get_itinerary_section($pdo, $sectionId);
    if ($sec === null || $sec['trip_id'] !== $tripId) {
        throw new InvalidArgumentException('Section not found.');
    }
    if ($action === 'rename') {
        $title = trim((string) ($_POST['title'] ?? ''));
        womgo_rename_itinerary_section($pdo, $sectionId, $user['id'], $title);
        header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true, 'fragment' => 'itinerary-section-' . $sectionId]), true, 303);
        exit;
    }
    if ($action === 'delete') {
        womgo_delete_itinerary_section($pdo, $sectionId, $user['id']);
        header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true]), true, 303);
        exit;
    }
    throw new InvalidArgumentException('Invalid action.');
} catch (InvalidArgumentException $e) {
    header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true, 'query' => ['section_error' => '1']]), true, 303);
} catch (Throwable $e) {
    header('Location: ' . womgo_trip_page_href($tripId, ['offlineRefresh' => true, 'query' => ['section_error' => '1']]), true, 303);
}
