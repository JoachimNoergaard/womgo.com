<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';

$pdo = womgo_pdo();

$kind = (string) ($_GET['kind'] ?? '');

function womgo_file_send(string $absPath, string $filename, ?string $mime, bool $forceDownload): void
{
    if (!is_file($absPath)) {
        http_response_code(404);
        exit;
    }
    $size = filesize($absPath);
    if ($size === false) {
        $size = null;
    }
    $mimeFinal = $mime ?: 'application/octet-stream';
    header('X-Content-Type-Options: nosniff');
    $mtime = filemtime($absPath);
    $etag = $mtime !== false && is_int($size)
        ? '"' . dechex($size) . '-' . dechex($mtime) . '"'
        : null;
    if ($etag !== null) {
        header('ETag: ' . $etag);
        header('Cache-Control: ' . ($forceDownload ? 'private' : 'public') . ', max-age=3600, must-revalidate');
        $ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) : '';
        if ($ifNoneMatch === $etag) {
            http_response_code(304);
            exit;
        }
    } else {
        header('Cache-Control: ' . ($forceDownload ? 'private' : 'public') . ', max-age=3600');
    }
    header('Content-Type: ' . $mimeFinal);
    $disp = $forceDownload ? 'attachment' : 'inline';
    $safeName = str_replace(["\r", "\n", '"'], [' ', ' ', "'"], $filename);
    header('Content-Disposition: ' . $disp . '; filename="' . $safeName . '"');
    if (is_int($size)) {
        header('Content-Length: ' . (string) $size);
    }
    readfile($absPath);
    exit;
}

if ($kind === 'trip_image') {
    $tripId = womgo_parse_uuid_param($_GET['trip'] ?? '');
    if ($tripId === null) {
        http_response_code(404);
        exit;
    }
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null) {
        http_response_code(404);
        exit;
    }
    $rel = $trip['image_path'] ?? null;
    if (!is_string($rel) || $rel === '') {
        http_response_code(404);
        exit;
    }
    $abs = __DIR__ . '/' . ltrim($rel, '/');
    $name = is_string($trip['image_name'] ?? null) && (string) $trip['image_name'] !== '' ? (string) $trip['image_name'] : 'trip-image';
    $mime = is_string($trip['image_mime'] ?? null) ? (string) $trip['image_mime'] : null;
    womgo_file_send($abs, $name, $mime, false);
}

if ($kind === 'trip_attachment') {
    $attId = womgo_parse_uuid_param($_GET['id'] ?? '');
    if ($attId === null) {
        http_response_code(404);
        exit;
    }
    $att = womgo_get_trip_attachment_with_owner($pdo, $attId);
    if ($att === null) {
        http_response_code(404);
        exit;
    }
    $abs = __DIR__ . '/' . ltrim($att['file_path'], '/');
    $name = $att['original_name'] !== '' ? $att['original_name'] : 'attachment';
    $mime = $att['mime_type'] ?? null;
    $viewMeta = womgo_attachment_view_meta(is_string($mime) ? $mime : null, $name);
    womgo_file_send($abs, $name, $mime, !$viewMeta['inline']);
}

if ($kind === 'item_attachment') {
    $attId = womgo_parse_uuid_param($_GET['id'] ?? '');
    if ($attId === null) {
        http_response_code(404);
        exit;
    }
    $att = womgo_get_attachment_with_owner($pdo, $attId);
    if ($att === null) {
        http_response_code(404);
        exit;
    }
    $abs = __DIR__ . '/' . ltrim($att['file_path'], '/');
    $name = $att['original_name'] !== '' ? $att['original_name'] : 'attachment';
    $mime = $att['mime_type'] ?? null;
    $viewMeta = womgo_attachment_view_meta(is_string($mime) ? $mime : null, $name);
    womgo_file_send($abs, $name, $mime, !$viewMeta['inline']);
}

http_response_code(404);
exit;
