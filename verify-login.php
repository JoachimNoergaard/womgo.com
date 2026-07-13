<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/trips.php';

$pdo = womgo_pdo();
$rawToken = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));

function womgo_verify_login_redirect_error(string $reason): void
{
    $safe = in_array($reason, ['expired', 'used', 'invalid', 'conflict'], true) ? $reason : 'invalid';
    header('Location: landing.php?verify_err=' . $safe, true, 303);
    exit;
}

if ($rawToken === '' || !womgo_token_valid_format($rawToken)) {
    womgo_verify_login_redirect_error('invalid');
}

$loginRow = womgo_login_token_find_valid($pdo, $rawToken);

// A single-use link can be consumed by an email scanner / prefetch (or a
// double-click) just before the human opens it. Within a short grace window,
// re-accept the same token so the genuine click still signs the user in.
$loginWithinGrace = false;
if ($loginRow === null) {
    $loginRow = womgo_login_token_find_recently_consumed($pdo, $rawToken);
    $loginWithinGrace = $loginRow !== null;
}

if ($loginRow !== null) {
    $exists = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $exists->execute([$loginRow['user_id']]);
    if ($exists->fetch() === false) {
        womgo_verify_login_redirect_error('invalid');
    }
    if (!womgo_login_token_consume($pdo, $loginRow['id']) && !$loginWithinGrace) {
        womgo_verify_login_redirect_error('used');
    }
    $userSt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
    $userSt->execute([$loginRow['user_id']]);
    $userRow = $userSt->fetch();
    if ($userRow !== false) {
        womgo_claim_trip_member_invites_for_user($pdo, $loginRow['user_id'], (string) $userRow['email']);
    }
    womgo_mark_user_logged_in($pdo, $loginRow['user_id'], $loginRow['remember_device']);
    header('Location: ' . $loginRow['return_target'], true, 303);
    exit;
}

$pending = womgo_pending_registration_find_valid($pdo, $rawToken);

if ($pending !== null) {
    $alreadyVerified = $pending['user_id'] ?? null;
    $existingForEmail = null;
    if ($alreadyVerified === null) {
        $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $st->execute([$pending['email']]);
        $row = $st->fetch();
        if ($row !== false) {
            $existingForEmail = (string) $row['id'];
        }
    }

    if ($existingForEmail !== null) {
        womgo_pending_registration_consume($pdo, $pending['id']);
        womgo_verify_login_redirect_error('conflict');
    }

    if ($alreadyVerified !== null && $alreadyVerified !== '') {
        $newUserId = (string) $alreadyVerified;
    } else {
        $newUserId = womgo_uuid_v4();
        // Locale chosen during registration (from the registrant's OS/browser),
        // falling back to the locale resolved for this request.
        $pendingLocale = (isset($pending['locale']) && is_string($pending['locale']) && $pending['locale'] !== '')
            ? $pending['locale']
            : (function_exists('womgo_locale') ? womgo_locale() : womgo_default_locale());
        $userHasLocaleCol = womgo_db_add_column_if_missing($pdo, 'users', 'locale', 'VARCHAR(8) NULL DEFAULT NULL AFTER email');
        try {
            $pdo->beginTransaction();
            if ($userHasLocaleCol && isset(womgo_supported_locales()[$pendingLocale])) {
                $pdo->prepare('INSERT INTO users (id, name, email, locale) VALUES (?, ?, ?, ?)')
                    ->execute([$newUserId, $pending['name'], $pending['email'], $pendingLocale]);
            } else {
                $pdo->prepare('INSERT INTO users (id, name, email) VALUES (?, ?, ?)')
                    ->execute([$newUserId, $pending['name'], $pending['email']]);
            }
            if (!womgo_pending_registration_mark_user($pdo, $pending['id'], $newUserId)) {
                $pdo->rollBack();
                womgo_verify_login_redirect_error('used');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $msg = $e instanceof PDOException ? $e->getMessage() : '';
            if (str_contains($msg, 'Duplicate entry')) {
                womgo_pending_registration_consume($pdo, $pending['id']);
                womgo_verify_login_redirect_error('conflict');
            }
            throw $e;
        }
    }

    womgo_claim_trip_member_invites_for_user($pdo, $newUserId, (string) $pending['email']);
    womgo_mark_user_logged_in($pdo, $newUserId, $pending['remember_device']);
    header('Location: ' . $pending['return_target'], true, 303);
    exit;
}

// Token didn't match an active row — distinguish between expired, used, and invalid.
try {
    $h = womgo_token_hash($rawToken);
    $lookup = $pdo->prepare('SELECT consumed_at, expires_at FROM login_tokens WHERE token_hash = ? LIMIT 1');
    $lookup->execute([$h]);
    $probe = $lookup->fetch();
    if ($probe !== false) {
        if ($probe['consumed_at'] !== null) {
            womgo_verify_login_redirect_error('used');
        }
        womgo_verify_login_redirect_error('expired');
    }
    $lookup2 = $pdo->prepare('SELECT expires_at, user_id FROM pending_registrations WHERE token_hash = ? LIMIT 1');
    $lookup2->execute([$h]);
    $probe2 = $lookup2->fetch();
    if ($probe2 !== false) {
        if ($probe2['user_id'] !== null) {
            womgo_verify_login_redirect_error('used');
        }
        womgo_verify_login_redirect_error('expired');
    }
} catch (Throwable $e) {
    // fall through
}

womgo_verify_login_redirect_error('invalid');
