<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/remember_device.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/users.php';

const WOMGO_LOGIN_TOKEN_TTL_MINUTES = 20;
const WOMGO_PENDING_REGISTRATION_TTL_MINUTES = 20;

// Sign-in links are single-use, but email scanners / link prefetchers (Outlook
// SafeLinks, antivirus proxies, etc.) and double-clicks can "consume" the link
// moments before the human opens it. Allow the same token to log the same user
// in for a short window after it was first consumed so those visitors don't hit
// a spurious "link already used" error.
const WOMGO_LOGIN_TOKEN_REUSE_GRACE_SECONDS = 600;

function womgo_normalize_email(string $raw): string
{
    return strtolower(trim($raw));
}

function womgo_token_hash(string $plainToken): string
{
    return hash('sha256', $plainToken);
}

function womgo_token_valid_format(string $plainToken): bool
{
    return preg_match('/^[a-f0-9]{64}$/', $plainToken) === 1;
}

function womgo_public_base_url(): string
{
    if (defined('WOMGO_PUBLIC_BASE_URL')) {
        $u = trim((string) WOMGO_PUBLIC_BASE_URL);
        if ($u !== '') {
            return rtrim($u, '/');
        }
    }
    $scheme = womgo_session_https_only_cookie() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'womgo.com');

    return $scheme . '://' . $host;
}

/** Secret for HMAC-signed links (digest unsubscribe, etc.). */
function womgo_signing_secret(): string
{
    if (defined('WOMGO_SIGNING_SECRET') && trim((string) WOMGO_SIGNING_SECRET) !== '') {
        return trim((string) WOMGO_SIGNING_SECRET);
    }
    $base = defined('WOMGO_PUBLIC_BASE_URL') ? (string) WOMGO_PUBLIC_BASE_URL : '';
    $db = defined('WOMGO_DB_NAME') ? (string) WOMGO_DB_NAME : '';
    $pass = defined('WOMGO_DB_PASS') ? (string) WOMGO_DB_PASS : '';

    return 'womgo|' . $base . '|' . $db . '|' . $pass;
}

function womgo_verify_login_url(string $plainToken): string
{
    return womgo_public_base_url() . '/verify-login.php?token=' . rawurlencode($plainToken);
}

/* ----------------------------------------------------------------------------
 * Login tokens — used for existing users
 * ------------------------------------------------------------------------- */

/**
 * Issue a one-shot magic-link token for $userId. Removes any earlier
 * unconsumed token for the same user so only the most recent link works.
 *
 * @return array{plain:string,id:int}
 */
function womgo_login_token_issue(
    PDO $pdo,
    string $userId,
    bool $rememberDevice,
    string $returnTarget
): array {
    if (womgo_parse_uuid($userId) === null) {
        throw new InvalidArgumentException('Invalid user id.');
    }
    $ret = womgo_safe_return_target($returnTarget);
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null;

    $pdo->prepare('DELETE FROM login_tokens WHERE user_id = ? AND consumed_at IS NULL')->execute([$userId]);
    $pdo->prepare('DELETE FROM login_tokens WHERE expires_at < (NOW() - INTERVAL 1 DAY)')->execute();

    $plain = bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('now'))
        ->modify('+' . WOMGO_LOGIN_TOKEN_TTL_MINUTES . ' minutes')
        ->format('Y-m-d H:i:s');

    $pdo->prepare(
        'INSERT INTO login_tokens (user_id, token_hash, remember_device, return_target, expires_at, requested_ip)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        womgo_token_hash($plain),
        $rememberDevice ? 1 : 0,
        $ret,
        $expires,
        $ip,
    ]);

    return [
        'plain' => $plain,
        'id' => (int) $pdo->lastInsertId(),
    ];
}

/**
 * Find an active (unconsumed, unexpired) token by its raw value.
 *
 * @return array{id:int,user_id:string,remember_device:bool,return_target:string,expires_at:string}|null
 */
function womgo_login_token_find_valid(PDO $pdo, string $plainToken): ?array
{
    if (!womgo_token_valid_format($plainToken)) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, user_id, remember_device, return_target, expires_at
         FROM login_tokens
         WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    $st->execute([womgo_token_hash($plainToken)]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'user_id' => (string) $row['user_id'],
        'remember_device' => (int) $row['remember_device'] === 1,
        'return_target' => womgo_safe_return_target((string) $row['return_target']),
        'expires_at' => (string) $row['expires_at'],
    ];
}

/**
 * Find a token that was consumed only moments ago (within the reuse grace
 * window) and is still otherwise valid. Lets the genuine human click succeed
 * even when an email scanner / prefetch consumed the single-use link first.
 *
 * @return array{id:int,user_id:string,remember_device:bool,return_target:string,expires_at:string}|null
 */
function womgo_login_token_find_recently_consumed(PDO $pdo, string $plainToken): ?array
{
    if (!womgo_token_valid_format($plainToken)) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, user_id, remember_device, return_target, expires_at
         FROM login_tokens
         WHERE token_hash = ?
           AND consumed_at IS NOT NULL
           AND consumed_at > (NOW() - INTERVAL ? SECOND)
           AND expires_at > NOW()
         LIMIT 1'
    );
    $st->execute([womgo_token_hash($plainToken), WOMGO_LOGIN_TOKEN_REUSE_GRACE_SECONDS]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'user_id' => (string) $row['user_id'],
        'remember_device' => (int) $row['remember_device'] === 1,
        'return_target' => womgo_safe_return_target((string) $row['return_target']),
        'expires_at' => (string) $row['expires_at'],
    ];
}

/**
 * Look up a token by its row id regardless of state — used by the polling tab
 * that asks "has the link been clicked yet?".
 *
 * @return array{id:int,user_id:string,remember_device:bool,return_target:string,expires_at:string,consumed_at:?string}|null
 */
function womgo_login_token_find_by_id(PDO $pdo, int $tokenId): ?array
{
    $st = $pdo->prepare(
        'SELECT id, user_id, remember_device, return_target, expires_at, consumed_at
         FROM login_tokens WHERE id = ? LIMIT 1'
    );
    $st->execute([$tokenId]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'user_id' => (string) $row['user_id'],
        'remember_device' => (int) $row['remember_device'] === 1,
        'return_target' => womgo_safe_return_target((string) $row['return_target']),
        'expires_at' => (string) $row['expires_at'],
        'consumed_at' => $row['consumed_at'] === null ? null : (string) $row['consumed_at'],
    ];
}

function womgo_login_token_consume(PDO $pdo, int $tokenId): bool
{
    $st = $pdo->prepare('UPDATE login_tokens SET consumed_at = NOW() WHERE id = ? AND consumed_at IS NULL');
    $st->execute([$tokenId]);

    return $st->rowCount() === 1;
}

/* ----------------------------------------------------------------------------
 * Pending registrations — used for new users (name + email)
 * ------------------------------------------------------------------------- */

/**
 * @return array{plain:string,id:int}
 */
function womgo_pending_registration_issue(
    PDO $pdo,
    string $name,
    string $email,
    bool $rememberDevice,
    string $returnTarget
): array {
    $email = womgo_normalize_email($email);
    $ret = womgo_safe_return_target($returnTarget);
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null;
    // Remember the language the visitor is registering in (resolved from their
    // OS / browser), so the created account starts in that locale even if the
    // confirmation link is opened later on a different device.
    $locale = function_exists('womgo_locale') ? womgo_locale() : womgo_default_locale();
    $hasLocaleCol = womgo_db_add_column_if_missing($pdo, 'pending_registrations', 'locale', 'VARCHAR(8) NULL DEFAULT NULL AFTER requested_ip');

    $pdo->prepare('DELETE FROM pending_registrations WHERE email = ? AND user_id IS NULL')->execute([$email]);
    $pdo->prepare('DELETE FROM pending_registrations WHERE expires_at < (NOW() - INTERVAL 1 DAY)')->execute();

    $plain = bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('now'))
        ->modify('+' . WOMGO_PENDING_REGISTRATION_TTL_MINUTES . ' minutes')
        ->format('Y-m-d H:i:s');

    if ($hasLocaleCol) {
        $pdo->prepare(
            'INSERT INTO pending_registrations
                (token_hash, name, email, remember_device, return_target, expires_at, requested_ip, locale)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            womgo_token_hash($plain),
            mb_substr(trim($name), 0, 120),
            $email,
            $rememberDevice ? 1 : 0,
            $ret,
            $expires,
            $ip,
            $locale,
        ]);
    } else {
        $pdo->prepare(
            'INSERT INTO pending_registrations
                (token_hash, name, email, remember_device, return_target, expires_at, requested_ip)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            womgo_token_hash($plain),
            mb_substr(trim($name), 0, 120),
            $email,
            $rememberDevice ? 1 : 0,
            $ret,
            $expires,
            $ip,
        ]);
    }

    return [
        'plain' => $plain,
        'id' => (int) $pdo->lastInsertId(),
    ];
}

/**
 * @return array{id:int,name:string,email:string,remember_device:bool,return_target:string,expires_at:string,user_id:?string}|null
 */
function womgo_pending_registration_find_valid(PDO $pdo, string $plainToken): ?array
{
    if (!womgo_token_valid_format($plainToken)) {
        return null;
    }
    $hasLocaleCol = womgo_db_has_column($pdo, 'pending_registrations', 'locale');
    $localeCol = $hasLocaleCol ? ', locale' : '';
    $st = $pdo->prepare(
        'SELECT id, name, email, remember_device, return_target, expires_at, user_id' . $localeCol . '
         FROM pending_registrations
         WHERE token_hash = ? AND expires_at > NOW()
         LIMIT 1'
    );
    $st->execute([womgo_token_hash($plainToken)]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
        'remember_device' => (int) $row['remember_device'] === 1,
        'return_target' => womgo_safe_return_target((string) $row['return_target']),
        'expires_at' => (string) $row['expires_at'],
        'user_id' => $row['user_id'] === null ? null : (string) $row['user_id'],
        'locale' => ($hasLocaleCol && isset($row['locale']) && is_string($row['locale']) && $row['locale'] !== '')
            ? (string) $row['locale']
            : null,
    ];
}

/**
 * @return array{id:int,name:string,email:string,remember_device:bool,return_target:string,expires_at:string,user_id:?string}|null
 */
function womgo_pending_registration_find_by_id(PDO $pdo, int $pendingId): ?array
{
    $st = $pdo->prepare(
        'SELECT id, name, email, remember_device, return_target, expires_at, user_id
         FROM pending_registrations WHERE id = ? LIMIT 1'
    );
    $st->execute([$pendingId]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
        'remember_device' => (int) $row['remember_device'] === 1,
        'return_target' => womgo_safe_return_target((string) $row['return_target']),
        'expires_at' => (string) $row['expires_at'],
        'user_id' => $row['user_id'] === null ? null : (string) $row['user_id'],
    ];
}

function womgo_pending_registration_consume(PDO $pdo, int $pendingId): bool
{
    $st = $pdo->prepare('DELETE FROM pending_registrations WHERE id = ?');
    $st->execute([$pendingId]);

    return $st->rowCount() === 1;
}

/**
 * Atomically transition `user_id` from NULL → $userId on the pending row.
 * Returns true if the row was claimed by this call.
 */
function womgo_pending_registration_mark_user(PDO $pdo, int $pendingId, string $userId): bool
{
    $st = $pdo->prepare(
        'UPDATE pending_registrations SET user_id = ? WHERE id = ? AND user_id IS NULL'
    );
    $st->execute([$userId, $pendingId]);

    return $st->rowCount() === 1;
}

/* ----------------------------------------------------------------------------
 * User helpers
 * ------------------------------------------------------------------------- */

/**
 * @return array{id:string,name:string,email:string}|null
 */
function womgo_find_user_by_email(PDO $pdo, string $email): ?array
{
    $email = womgo_normalize_email($email);
    $st = $pdo->prepare('SELECT id, name, email FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (string) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
    ];
}

function womgo_create_user(PDO $pdo, string $name, string $email): string
{
    $id = womgo_uuid_v4();
    $pdo->prepare('INSERT INTO users (id, name, email) VALUES (?, ?, ?)')
        ->execute([$id, trim($name), womgo_normalize_email($email)]);

    return $id;
}

function womgo_wants_json_response(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }
    if (isset($_POST['verify_poll']) && (string) $_POST['verify_poll'] === '1') {
        return true;
    }

    return str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
}

/**
 * @return array{status:'verified',redirect:string}|array{status:'pending'}|array{status:'error',message:string}
 */
function womgo_login_pending_verify_check(PDO $pdo): array
{
    $pv = $_SESSION['womgo_pending_verify'] ?? null;
    if (!is_array($pv) || ($pv['kind'] ?? '') !== 'login' || !isset($pv['id'])) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'No pending sign-in to check — please request a new link.'];
    }

    try {
        $tokenRow = womgo_login_token_find_by_id($pdo, (int) $pv['id']);
    } catch (PDOException $e) {
        return ['status' => 'error', 'message' => 'Could not check the sign-in status — please try again.'];
    }

    if ($tokenRow === null) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'That sign-in link has expired — please request a new one.'];
    }

    $expTs = strtotime($tokenRow['expires_at']);
    if ($expTs !== false && $expTs < time() && $tokenRow['consumed_at'] === null) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'That sign-in link has expired — please request a new one.'];
    }

    if ($tokenRow['consumed_at'] === null) {
        return ['status' => 'pending'];
    }

    $existsSt = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $existsSt->execute([$tokenRow['user_id']]);
    if ($existsSt->fetch() === false) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'Your account could not be found. Please contact support.'];
    }

    $userSt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
    $userSt->execute([$tokenRow['user_id']]);
    $userRow = $userSt->fetch();
    if ($userRow !== false) {
        womgo_claim_trip_member_invites_for_user($pdo, $tokenRow['user_id'], (string) $userRow['email']);
    }
    womgo_mark_user_logged_in($pdo, $tokenRow['user_id'], $tokenRow['remember_device']);
    unset($_SESSION['womgo_pending_verify']);

    return ['status' => 'verified', 'redirect' => $tokenRow['return_target']];
}

/**
 * @return array{status:'verified',redirect:string}|array{status:'pending'}|array{status:'error',message:string}
 */
function womgo_register_pending_verify_check(PDO $pdo): array
{
    $pv = $_SESSION['womgo_pending_verify'] ?? null;
    if (!is_array($pv) || ($pv['kind'] ?? '') !== 'register' || !isset($pv['id'])) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'No pending registration to check — please start again.'];
    }

    try {
        $pending = womgo_pending_registration_find_by_id($pdo, (int) $pv['id']);
    } catch (PDOException $e) {
        return ['status' => 'error', 'message' => 'Could not check the verification status — please try again.'];
    }

    if ($pending === null) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'That confirmation link has expired — please register again.'];
    }

    $expTs = strtotime($pending['expires_at']);
    if ($pending['user_id'] === null && $expTs !== false && $expTs < time()) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'That confirmation link has expired — please register again.'];
    }

    if ($pending['user_id'] === null) {
        return ['status' => 'pending'];
    }

    $existsSt = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $existsSt->execute([$pending['user_id']]);
    if ($existsSt->fetch() === false) {
        unset($_SESSION['womgo_pending_verify']);

        return ['status' => 'error', 'message' => 'Your account could not be found. Please contact support.'];
    }

    $newUserId = (string) $pending['user_id'];
    womgo_claim_trip_member_invites_for_user($pdo, $newUserId, (string) $pending['email']);
    womgo_mark_user_logged_in($pdo, $newUserId, $pending['remember_device']);
    unset($_SESSION['womgo_pending_verify']);

    return ['status' => 'verified', 'redirect' => $pending['return_target']];
}

function womgo_mark_user_logged_in(PDO $pdo, string $userId, bool $rememberDevice): void
{
    $_SESSION['womgo_user_id'] = $userId;
    $GLOBALS['womgo_cached_user_row'] = null;
    session_regenerate_id(true);
    if ($rememberDevice) {
        womgo_remember_device_establish($pdo, $userId);
        womgo_session_refresh_auth_cookie(true);
    } else {
        womgo_remember_device_revoke_from_cookie($pdo);
        womgo_session_refresh_auth_cookie(false);
    }
    try {
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
    } catch (Throwable $e) {
        // best-effort; never block login.
    }
}

/* ----------------------------------------------------------------------------
 * Email senders
 * ------------------------------------------------------------------------- */

/**
 * Build and send the "click to sign in" email for an existing user.
 *
 * @return array{ok: bool, error: string}
 */
function womgo_login_token_send_email(string $email, string $name, string $plainToken, ?string $locale = null): array
{
    $locale = $locale ?? (function_exists('womgo_locale') ? womgo_locale() : womgo_default_locale());
    $link = womgo_verify_login_url($plainToken);
    $linkEsc = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ttl = (int) WOMGO_LOGIN_TOKEN_TTL_MINUTES;

    $greetingText = $name !== ''
        ? womgo_t_locale($locale, 'email.greeting_named', ['name' => $name])
        : womgo_t_locale($locale, 'email.greeting');
    $greetingEsc = htmlspecialchars($greetingText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $bodyHtml = womgo_t_locale($locale, 'email.signin_body', ['app' => '<strong>womgo</strong>']);
    $buttonText = htmlspecialchars(womgo_t_locale($locale, 'email.signin_button'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $copyLinkText = htmlspecialchars(womgo_t_locale($locale, 'email.copy_link'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $expiresText = htmlspecialchars(womgo_t_locale($locale, 'email.expires_line', ['minutes' => $ttl]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ignoreText = htmlspecialchars(womgo_t_locale($locale, 'email.ignore_line'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#1e293b;max-width:520px">'
        . '<p style="margin:0 0 1rem">' . $greetingEsc . '</p>'
        . '<p style="margin:0 0 1rem">' . $bodyHtml . '</p>'
        . '<p style="margin:1.25rem 0">'
        .   '<a href="' . $linkEsc . '" '
        .       'style="display:inline-block;background:#095c58;color:#ffffff;text-decoration:none;'
        .       'padding:0.7rem 1.2rem;border-radius:0.5rem;font-weight:600">' . $buttonText . '</a>'
        . '</p>'
        . '<p style="margin:0 0 0.5rem;color:#475569;font-size:13px">' . $copyLinkText . '</p>'
        . '<p style="margin:0 0 1rem;word-break:break-all;font-size:13px">'
        .   '<a href="' . $linkEsc . '" style="color:#095c58">' . $linkEsc . '</a>'
        . '</p>'
        . '<p style="margin:1rem 0 0;color:#64748b;font-size:12px">' . $expiresText . ' ' . $ignoreText . '</p>'
        . '</div>';

    $plain = $greetingText . "\n\n"
        . womgo_t_locale($locale, 'email.signin_plain_intro') . "\n\n"
        . $link . "\n\n"
        . womgo_t_locale($locale, 'email.expires_line', ['minutes' => $ttl]) . "\n"
        . womgo_t_locale($locale, 'email.ignore_line') . "\n";

    return womgo_send_mail($email, $name, womgo_t_locale($locale, 'email.signin_subject'), $html, $plain);
}

/**
 * Build and send the welcome verification email for a new (unverified) user.
 *
 * @return array{ok: bool, error: string}
 */
function womgo_pending_registration_send_email(string $email, string $name, string $plainToken, ?string $locale = null): array
{
    $locale = $locale ?? (function_exists('womgo_locale') ? womgo_locale() : womgo_default_locale());
    $link = womgo_verify_login_url($plainToken);
    $linkEsc = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ttl = (int) WOMGO_PENDING_REGISTRATION_TTL_MINUTES;

    $greetingText = $name !== ''
        ? womgo_t_locale($locale, 'email.greeting_named', ['name' => $name])
        : womgo_t_locale($locale, 'email.greeting');
    $greetingEsc = htmlspecialchars($greetingText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $bodyHtml = womgo_t_locale($locale, 'email.confirm_body', ['app' => '<strong>womgo</strong>']);
    $buttonText = htmlspecialchars(womgo_t_locale($locale, 'email.confirm_button'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $copyLinkText = htmlspecialchars(womgo_t_locale($locale, 'email.copy_link'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $expiresText = htmlspecialchars(womgo_t_locale($locale, 'email.expires_line', ['minutes' => $ttl]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ignoreText = htmlspecialchars(womgo_t_locale($locale, 'email.ignore_line'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#1e293b;max-width:520px">'
        . '<p style="margin:0 0 1rem">' . $greetingEsc . '</p>'
        . '<p style="margin:0 0 1rem">' . $bodyHtml . '</p>'
        . '<p style="margin:1.25rem 0">'
        .   '<a href="' . $linkEsc . '" '
        .       'style="display:inline-block;background:#095c58;color:#ffffff;text-decoration:none;'
        .       'padding:0.7rem 1.2rem;border-radius:0.5rem;font-weight:600">' . $buttonText . '</a>'
        . '</p>'
        . '<p style="margin:0 0 0.5rem;color:#475569;font-size:13px">' . $copyLinkText . '</p>'
        . '<p style="margin:0 0 1rem;word-break:break-all;font-size:13px">'
        .   '<a href="' . $linkEsc . '" style="color:#095c58">' . $linkEsc . '</a>'
        . '</p>'
        . '<p style="margin:1rem 0 0;color:#64748b;font-size:12px">' . $expiresText . ' ' . $ignoreText . '</p>'
        . '</div>';

    $plain = $greetingText . "\n\n"
        . womgo_t_locale($locale, 'email.confirm_plain_intro') . "\n\n"
        . $link . "\n\n"
        . womgo_t_locale($locale, 'email.expires_line', ['minutes' => $ttl]) . "\n"
        . womgo_t_locale($locale, 'email.ignore_line') . "\n";

    return womgo_send_mail($email, $name, womgo_t_locale($locale, 'email.confirm_subject'), $html, $plain);
}

/* ----------------------------------------------------------------------------
 * Email change tokens — verify new address before updating users.email
 * ------------------------------------------------------------------------- */

function womgo_verify_email_change_url(string $plainToken): string
{
    return womgo_public_base_url() . '/verify-email-change.php?token=' . rawurlencode($plainToken);
}

/**
 * @return array{plain:string,id:int}
 */
function womgo_email_change_token_issue(PDO $pdo, string $userId, string $newEmail): array
{
    if (womgo_parse_uuid($userId) === null) {
        throw new InvalidArgumentException('Invalid user id.');
    }
    $newEmail = womgo_user_normalize_email($newEmail);
    if ($newEmail === '' || filter_var($newEmail, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Invalid email.');
    }
    womgo_db_ensure_email_change_tokens($pdo);

    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : null;
    $pdo->prepare('DELETE FROM email_change_tokens WHERE user_id = ? AND consumed_at IS NULL')->execute([$userId]);
    $pdo->prepare('DELETE FROM email_change_tokens WHERE expires_at < (NOW() - INTERVAL 1 DAY)')->execute();

    $plain = bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('now'))
        ->modify('+' . WOMGO_LOGIN_TOKEN_TTL_MINUTES . ' minutes')
        ->format('Y-m-d H:i:s');

    $pdo->prepare(
        'INSERT INTO email_change_tokens (user_id, new_email, token_hash, expires_at, requested_ip)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$userId, $newEmail, womgo_token_hash($plain), $expires, $ip]);

    return ['plain' => $plain, 'id' => (int) $pdo->lastInsertId()];
}

/**
 * @return array{id:int,user_id:string,new_email:string,expires_at:string}|null
 */
function womgo_email_change_token_find_valid(PDO $pdo, string $plainToken): ?array
{
    if (!womgo_token_valid_format($plainToken)) {
        return null;
    }
    try {
        womgo_db_ensure_email_change_tokens($pdo);
    } catch (Throwable $e) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, user_id, new_email, expires_at
         FROM email_change_tokens
         WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    $st->execute([womgo_token_hash($plainToken)]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'user_id' => (string) $row['user_id'],
        'new_email' => womgo_user_normalize_email((string) $row['new_email']),
        'expires_at' => (string) $row['expires_at'],
    ];
}

function womgo_email_change_token_consume(PDO $pdo, int $tokenId): bool
{
    $st = $pdo->prepare('UPDATE email_change_tokens SET consumed_at = NOW() WHERE id = ? AND consumed_at IS NULL');

    return $st->execute([$tokenId]) && $st->rowCount() > 0;
}

function womgo_email_change_token_cancel(PDO $pdo, int $tokenId, string $userId): void
{
    $pdo->prepare('DELETE FROM email_change_tokens WHERE id = ? AND user_id = ? AND consumed_at IS NULL')
        ->execute([$tokenId, $userId]);
}

/**
 * @return array{ok: bool, error: string}
 */
function womgo_email_change_send_email(string $newEmail, string $name, string $plainToken, ?string $locale = null): array
{
    $locale = $locale ?? (function_exists('womgo_locale') ? womgo_locale() : womgo_default_locale());
    $link = womgo_verify_email_change_url($plainToken);
    $linkEsc = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ttl = (int) WOMGO_LOGIN_TOKEN_TTL_MINUTES;

    $greetingText = $name !== ''
        ? womgo_t_locale($locale, 'email.greeting_named', ['name' => $name])
        : womgo_t_locale($locale, 'email.greeting');
    $greetingEsc = htmlspecialchars($greetingText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $bodyHtml = womgo_t_locale($locale, 'email.change_body', ['app' => '<strong>womgo</strong>']);
    $buttonText = htmlspecialchars(womgo_t_locale($locale, 'email.change_button'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $copyLinkText = htmlspecialchars(womgo_t_locale($locale, 'email.copy_link'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $expiresText = htmlspecialchars(womgo_t_locale($locale, 'email.expires_line', ['minutes' => $ttl]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ignoreText = htmlspecialchars(womgo_t_locale($locale, 'email.ignore_line'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#1e293b;max-width:520px">'
        . '<p style="margin:0 0 1rem">' . $greetingEsc . '</p>'
        . '<p style="margin:0 0 1rem">' . $bodyHtml . '</p>'
        . '<p style="margin:1.25rem 0">'
        .   '<a href="' . $linkEsc . '" '
        .       'style="display:inline-block;background:#095c58;color:#ffffff;text-decoration:none;'
        .       'padding:0.7rem 1.2rem;border-radius:0.5rem;font-weight:600">' . $buttonText . '</a>'
        . '</p>'
        . '<p style="margin:0 0 0.5rem;color:#475569;font-size:13px">' . $copyLinkText . '</p>'
        . '<p style="margin:0 0 1rem;word-break:break-all;font-size:13px">'
        .   '<a href="' . $linkEsc . '" style="color:#095c58">' . $linkEsc . '</a>'
        . '</p>'
        . '<p style="margin:1rem 0 0;color:#64748b;font-size:12px">' . $expiresText . ' ' . $ignoreText . '</p>'
        . '</div>';

    $plain = $greetingText . "\n\n"
        . womgo_t_locale($locale, 'email.change_plain_intro') . "\n\n"
        . $link . "\n\n"
        . womgo_t_locale($locale, 'email.expires_line', ['minutes' => $ttl]) . "\n"
        . womgo_t_locale($locale, 'email.ignore_line') . "\n";

    return womgo_send_mail($newEmail, $name, womgo_t_locale($locale, 'email.change_subject'), $html, $plain);
}
