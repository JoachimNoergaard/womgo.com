<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/uuid.php';

const WOMGO_REMEMBER_DEVICE_COOKIE = 'womgo_remember';
const WOMGO_REMEMBER_DEVICE_TTL_SECONDS = 86400 * 90;

function womgo_remember_device_cookie_options(int $expires): array
{
    $cp = womgo_session_cookie_params_effective();
    $opts = [
        'expires' => $expires,
        'path' => $cp['path'],
        'secure' => $cp['secure'],
        'httponly' => true,
        'samesite' => $cp['samesite'],
    ];
    if ($cp['domain'] !== '') {
        $opts['domain'] = $cp['domain'];
    }

    return $opts;
}

function womgo_remember_device_set_cookie(string $plainToken): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    setcookie(
        WOMGO_REMEMBER_DEVICE_COOKIE,
        $plainToken,
        womgo_remember_device_cookie_options(time() + WOMGO_REMEMBER_DEVICE_TTL_SECONDS),
    );
}

function womgo_remember_device_clear_cookie(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    setcookie(
        WOMGO_REMEMBER_DEVICE_COOKIE,
        '',
        womgo_remember_device_cookie_options(time() - 43200),
    );
    unset($_COOKIE[WOMGO_REMEMBER_DEVICE_COOKIE]);
}

/**
 * @return non-empty-string|null
 */
function womgo_remember_device_token_hash(string $plainToken): string
{
    return hash('sha256', $plainToken);
}

function womgo_remember_device_token_valid(string $plainToken): bool
{
    return preg_match('/^[a-f0-9]{64}$/', $plainToken) === 1;
}

function womgo_remember_device_plain_from_request(): ?string
{
    $raw = trim((string) ($_COOKIE[WOMGO_REMEMBER_DEVICE_COOKIE] ?? ''));
    if ($raw === '' || !womgo_remember_device_token_valid($raw)) {
        return null;
    }

    return $raw;
}

function womgo_remember_device_establish(PDO $pdo, string $userId): void
{
    if (womgo_parse_uuid($userId) === null) {
        return;
    }

    $expires = (new DateTimeImmutable('now'))
        ->modify('+' . WOMGO_REMEMBER_DEVICE_TTL_SECONDS . ' seconds')
        ->format('Y-m-d H:i:s');
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null;

    $existingPlain = womgo_remember_device_plain_from_request();
    if ($existingPlain !== null) {
        $existingHash = womgo_remember_device_token_hash($existingPlain);
        $st = $pdo->prepare(
            'SELECT 1 FROM remember_devices
             WHERE user_id = ? AND token_hash = ? AND expires_at > NOW()
             LIMIT 1'
        );
        $st->execute([$userId, $existingHash]);
        if ($st->fetch() !== false) {
            $pdo->prepare(
                'UPDATE remember_devices
                 SET expires_at = ?, last_used_at = NOW(), user_agent = ?
                 WHERE token_hash = ? AND user_id = ?'
            )->execute([$expires, $ua, $existingHash, $userId]);
            womgo_remember_device_set_cookie($existingPlain);

            return;
        }
    }

    $plain = bin2hex(random_bytes(32));
    $pdo->prepare(
        'INSERT INTO remember_devices (user_id, token_hash, expires_at, user_agent)
         VALUES (?, ?, ?, ?)'
    )->execute([
        $userId,
        womgo_remember_device_token_hash($plain),
        $expires,
        $ua,
    ]);

    womgo_remember_device_set_cookie($plain);
}

function womgo_remember_device_revoke(PDO $pdo, string $userId, bool $clearCookie = true): void
{
    if (womgo_parse_uuid($userId) !== null) {
        $pdo->prepare('DELETE FROM remember_devices WHERE user_id = ?')->execute([$userId]);
    }
    if ($clearCookie) {
        womgo_remember_device_clear_cookie();
    }
}

function womgo_remember_device_revoke_from_cookie(PDO $pdo): void
{
    $plain = womgo_remember_device_plain_from_request();
    if ($plain !== null) {
        $pdo->prepare('DELETE FROM remember_devices WHERE token_hash = ?')->execute([womgo_remember_device_token_hash($plain)]);
    }
    womgo_remember_device_clear_cookie();
}

/**
 * Restore a signed-in session from the long-lived device cookie when needed.
 */
function womgo_remember_device_try_restore(PDO $pdo): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if (womgo_current_user_id() !== null) {
        return;
    }

    $plain = womgo_remember_device_plain_from_request();
    if ($plain === null) {
        return;
    }

    try {
        $st = $pdo->prepare(
            'SELECT user_id FROM remember_devices
             WHERE token_hash = ? AND expires_at > NOW()
             LIMIT 1'
        );
        $st->execute([womgo_remember_device_token_hash($plain)]);
        $row = $st->fetch();
    } catch (PDOException $e) {
        return;
    }

    if ($row === false) {
        womgo_remember_device_clear_cookie();

        return;
    }

    $userId = (string) $row['user_id'];
    if (womgo_parse_uuid($userId) === null) {
        womgo_remember_device_clear_cookie();

        return;
    }

    $exists = $pdo->prepare('SELECT 1 FROM users WHERE id = ? LIMIT 1');
    $exists->execute([$userId]);
    if ($exists->fetch() === false) {
        womgo_remember_device_revoke($pdo, $userId, true);

        return;
    }

    $_SESSION['womgo_user_id'] = $userId;
    $_SESSION['womgo_remember_device'] = true;
    $GLOBALS['womgo_cached_user_row'] = null;
    session_regenerate_id(true);
    womgo_session_refresh_auth_cookie(true);
    womgo_remember_device_set_cookie($plain);

    try {
        $pdo->prepare('UPDATE remember_devices SET last_used_at = NOW() WHERE token_hash = ?')
            ->execute([womgo_remember_device_token_hash($plain)]);
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
    } catch (Throwable $e) {
        // best-effort
    }
}
