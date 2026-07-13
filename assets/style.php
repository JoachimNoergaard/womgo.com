<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/session.php';

$cssPath = __DIR__ . '/style.css';
if (!is_readable($cssPath)) {
    http_response_code(404);
    exit;
}

$mtime = filemtime($cssPath);
if ($mtime === false) {
    http_response_code(500);
    exit;
}

header('Content-Type: text/css; charset=utf-8');
header('Cache-Control: public, max-age=31536000, immutable');

$bundleVersion = ltrim(womgo_style_bundle_version(), '?v=');
$etag = '"' . $bundleVersion . '"';
header('ETag: ' . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit;
}

$css = file_get_contents($cssPath);
$assetsDir = __DIR__;

$css = preg_replace_callback(
    "/url\\((['\"]?)(?!https?:\\/\\/|data:)([^)\"']+)\\1\\)/i",
    static function (array $matches) use ($assetsDir): string {
        $quote = $matches[1];
        $rel = trim($matches[2]);
        $fsPath = realpath($assetsDir . '/' . $rel);
        if ($fsPath === false || !is_file($fsPath) || !str_starts_with($fsPath, $assetsDir)) {
            return $matches[0];
        }
        $versioned = $rel . '?v=' . (string) filemtime($fsPath);
        $q = $quote !== '' ? $quote : '"';

        return 'url(' . $q . $versioned . $q . ')';
    },
    $css
) ?? $css;

echo $css;
