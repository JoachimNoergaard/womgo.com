<?php

declare(strict_types=1);

require_once __DIR__ . '/uuid.php';

function womgo_session_https_only_cookie(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
}

function womgo_session_remember_seconds(): int
{
    return 86400 * 90;
}

/**
 * @return array{path: string, domain: string, secure: bool, httponly: bool, samesite: string}
 */
function womgo_session_cookie_params_effective(): array
{
    $p = session_get_cookie_params();
    $ss = $p['samesite'] ?? 'Lax';
    if (!is_string($ss) || $ss === '') {
        $ss = 'Lax';
    }

    return [
        'path' => (string) ($p['path'] ?? '/'),
        'domain' => (string) ($p['domain'] ?? ''),
        'secure' => (bool) ($p['secure'] ?? false) || womgo_session_https_only_cookie(),
        'httponly' => (bool) ($p['httponly'] ?? true),
        'samesite' => $ss,
    ];
}

function womgo_session_refresh_auth_cookie(bool $rememberDevice): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $cp = womgo_session_cookie_params_effective();
    $opts = [
        'expires' => $rememberDevice ? time() + womgo_session_remember_seconds() : 0,
        'path' => $cp['path'],
        'secure' => $cp['secure'],
        'httponly' => $cp['httponly'],
        'samesite' => $cp['samesite'],
    ];
    if ($cp['domain'] !== '') {
        $opts['domain'] = $cp['domain'];
    }
    setcookie(session_name(), session_id(), $opts);
    if ($rememberDevice) {
        $_SESSION['womgo_remember_device'] = true;
    } else {
        unset($_SESSION['womgo_remember_device']);
    }
}

function womgo_session_expire_auth_cookie(): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $cp = womgo_session_cookie_params_effective();
    $opts = [
        'expires' => time() - 43200,
        'path' => $cp['path'],
        'secure' => $cp['secure'],
        'httponly' => $cp['httponly'],
        'samesite' => $cp['samesite'],
    ];
    if ($cp['domain'] !== '') {
        $opts['domain'] = $cp['domain'];
    }
    setcookie(session_name(), '', $opts);
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', (string) womgo_session_remember_seconds());
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => womgo_session_https_only_cookie(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (!empty($_SESSION['womgo_remember_device'])) {
        womgo_session_refresh_auth_cookie(true);
    }
}

/**
 * Safe redirect target: same-app PHP files only.
 */
function womgo_safe_return_target(string $raw): string
{
    $t = rawurldecode(trim($raw));
    if ($t === '' || str_contains($t, '..') || str_contains($t, "\0")) {
        return 'index.php';
    }
    if (preg_match('/^(?:[A-Za-z0-9][A-Za-z0-9._-]*\/)?[A-Za-z0-9][A-Za-z0-9._-]*\.php(\?[A-Za-z0-9_=&.,%-]*)?$/', $t) !== 1) {
        return 'index.php';
    }

    return $t;
}

function womgo_is_public_page(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    $base = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

    // Packing lists are open by default: anyone with the URL can view one
    // read-only. The page enforces that only the owner can edit.
    if ($base === 'packing-list.php') {
        return true;
    }

    // The import format docs are public so an AI assistant can read the schema;
    // the page only allows importing for signed-in trip editors.
    if ($base === 'import-itinerary.php') {
        return true;
    }

    // The AI planning helper and the plain-text data format file are public so
    // an AI assistant can read the format and the traveller can share the link.
    if ($base === 'plan-with-ai.php' || $base === 'itinerary-format.php') {
        return true;
    }

    return $base === 'landing.php'
        || $base === 'login.php'
        || $base === 'logout.php'
        || $base === 'about.php'
        || $base === 'register.php'
        || $base === 'verify-login.php'
        || $base === 'verify-email-change.php'
        || $base === 'digest-unsubscribe.php'
        || $base === 'trip.php'
        || $base === 'file.php';
}

/** Browser digest runner; login/secret is checked in womgo_digest_web_authorize(). */
function womgo_is_digest_web_page(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }
    $base = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

    return $base === 'mail-next-day-plan.php' || $base === 'send-daily-itinerary.php';
}

/** Path prefix for assets and links when the script lives in a subdirectory (e.g. cron/). */
function womgo_web_base_href(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    if (isset($GLOBALS['womgo_web_base_href']) && is_string($GLOBALS['womgo_web_base_href'])) {
        $cached = $GLOBALS['womgo_web_base_href'];

        return $cached;
    }
    $cached = '';
    if (PHP_SAPI !== 'cli') {
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        if (str_contains($script, DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR)) {
            $cached = '../';
        }
    }

    return $cached;
}

function womgo_web_href(string $path): string
{
    return womgo_web_base_href() . ltrim($path, '/');
}

/**
 * Cache-busting query for a static file under the site root (e.g. assets/style.css).
 * Uses filemtime so clients keep long-lived cache entries but fetch again when the file changes.
 */
function womgo_asset_version(string $webPath): string
{
    static $cache = [];
    $path = ltrim($webPath, '/');
    if (($queryPos = strpos($path, '?')) !== false) {
        $path = substr($path, 0, $queryPos);
    }
    if ($path === 'assets/style.php') {
        return womgo_style_bundle_version();
    }
    if (array_key_exists($path, $cache)) {
        return $cache[$path];
    }
    $fsPath = dirname(__DIR__) . '/' . $path;
    $cache[$path] = is_file($fsPath) ? '?v=' . (string) filemtime($fsPath) : '';

    return $cache[$path];
}

/**
 * Version token for assets/style.php — bumps when style.css or any local url() asset changes.
 */
function womgo_style_bundle_version(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $assetsDir = dirname(__DIR__) . '/assets';
    $cssPath = $assetsDir . '/style.css';
    if (!is_file($cssPath)) {
        $cached = '';

        return $cached;
    }

    $mtime = filemtime($cssPath);
    $bundleMtime = $mtime !== false ? $mtime : 0;
    $css = file_get_contents($cssPath);
    if (is_string($css)
        && preg_match_all("/url\\(['\"]?(?!https?:\\/\\/|data:)([^)\"']+)['\"]?\\)/i", $css, $matches) > 0
    ) {
        foreach ($matches[1] as $rel) {
            $assetPath = realpath($assetsDir . '/' . trim((string) $rel));
            if ($assetPath !== false && is_file($assetPath) && str_starts_with($assetPath, $assetsDir)) {
                $assetMtime = filemtime($assetPath);
                if ($assetMtime !== false) {
                    $bundleMtime = max($bundleMtime, $assetMtime);
                }
            }
        }
    }

    $cached = '?v=' . (string) $bundleMtime;

    return $cached;
}

/** Web path to a static asset, with a version query when the file exists on disk. */
function womgo_asset_href(string $path): string
{
    $normalized = ltrim($path, '/');
    $pathOnly = $normalized;
    if (($queryPos = strpos($normalized, '?')) !== false) {
        $pathOnly = substr($normalized, 0, $queryPos);
    }

    return womgo_web_href($pathOnly . womgo_asset_version($pathOnly));
}

/** Absolute URL to a static asset (for manifests, Open Graph, etc.). */
function womgo_asset_url(string $path): string
{
    if (defined('WOMGO_PUBLIC_BASE_URL') && trim((string) WOMGO_PUBLIC_BASE_URL) !== '') {
        $base = rtrim((string) WOMGO_PUBLIC_BASE_URL, '/');
    } else {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');
        $base = ($https ? 'https' : 'http') . '://' . ((string) ($_SERVER['HTTP_HOST'] ?? 'womgo.com'));
    }

    return $base . '/' . ltrim(womgo_asset_href($path), '/');
}

/**
 * Link to a trip page. Set offlineRefresh after an edit so the saved offline copy is updated.
 *
 * @param array<string, scalar|null> $query
 */
function womgo_trip_page_href(string $tripId, array $opts = []): string
{
    $offlineRefresh = (bool) ($opts['offlineRefresh'] ?? false);
    /** @var array<string, scalar|null> $query */
    $query = $opts['query'] ?? [];
    $fragment = trim((string) ($opts['fragment'] ?? ''));

    $params = array_merge(['id' => $tripId], $query);
    if ($offlineRefresh) {
        $params['offlineRefresh'] = '1';
    }

    $href = 'trip.php?' . http_build_query($params);
    if ($fragment !== '') {
        $href .= '#' . ltrim($fragment, '#');
    }

    return $href;
}

/**
 * Link to a specific itinerary item on the trip page (scroll target via #itinerary-item-{id}).
 */
function womgo_trip_item_itinerary_href(string $tripId, string $itemId, ?string $focusDateYmd = null): string
{
    $opts = ['fragment' => 'itinerary-item-' . $itemId];
    if ($focusDateYmd !== null && $focusDateYmd !== '') {
        $opts['query'] = ['date' => $focusDateYmd];
    }

    return womgo_trip_page_href($tripId, $opts);
}

function womgo_current_return_target(): string
{
    if (PHP_SAPI === 'cli') {
        return 'index.php';
    }
    $req = (string) ($_SERVER['REQUEST_URI'] ?? 'index.php');
    $parsed = parse_url($req);
    $path = ltrim((string) ($parsed['path'] ?? ''), '/');
    if ($path === '' || str_ends_with($path, '/')) {
        $path = 'index.php';
    }
    $file = basename($path);
    if ($file === 'landing.php'
        || $file === 'login.php'
        || $file === 'logout.php'
        || $file === 'register.php'
        || $file === 'verify-login.php'
    ) {
        return 'index.php';
    }
    $query = isset($parsed['query']) ? (string) $parsed['query'] : '';
    $ret = $path . ($query !== '' ? '?' . $query : '');

    return womgo_safe_return_target($ret);
}

function womgo_current_user_id(): ?string
{
    return womgo_parse_uuid(isset($_SESSION['womgo_user_id']) ? (string) $_SESSION['womgo_user_id'] : '');
}

function womgo_ensure_logged_in_user(): void
{
    if (womgo_is_public_page() || womgo_is_digest_web_page()) {
        return;
    }
    if (womgo_current_user_id() !== null) {
        return;
    }
    $ret = womgo_current_return_target();
    header('Location: landing.php?return=' . rawurlencode($ret), true, 303);
    exit;
}

$GLOBALS['womgo_cached_user_row'] = null;

/**
 * @return array{id:string,name:string,email:string,phone:string,locale:?string,created_at:string,last_login_at:?string}|null
 */
function womgo_current_user_row(PDO $pdo): ?array
{
    $uid = womgo_current_user_id();
    if ($uid === null) {
        return null;
    }
    if ($GLOBALS['womgo_cached_user_row'] !== null) {
        return $GLOBALS['womgo_cached_user_row'];
    }
    $hasLocale = womgo_db_has_column($pdo, 'users', 'locale');
    $hasPhone = womgo_db_has_column($pdo, 'users', 'phone');
    $cols = 'id, name, email, created_at, last_login_at'
        . ($hasLocale ? ', locale' : '')
        . ($hasPhone ? ', phone' : '');
    $st = $pdo->prepare('SELECT ' . $cols . ' FROM users WHERE id = ?');
    $st->execute([$uid]);
    $row = $st->fetch();
    if ($row === false) {
        $_SESSION = [];
        return null;
    }
    $locale = $hasLocale && $row['locale'] !== null && (string) $row['locale'] !== ''
        ? (string) $row['locale']
        : null;
    $GLOBALS['womgo_cached_user_row'] = [
        'id' => (string) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
        'phone' => $hasPhone ? (string) ($row['phone'] ?? '') : '',
        'locale' => $locale,
        'created_at' => (string) $row['created_at'],
        'last_login_at' => $row['last_login_at'] === null ? null : (string) $row['last_login_at'],
    ];

    return $GLOBALS['womgo_cached_user_row'];
}

function womgo_post_wants_remember_device(): bool
{
    return isset($_POST['stay_logged_in']) && (string) $_POST['stay_logged_in'] === '1';
}
