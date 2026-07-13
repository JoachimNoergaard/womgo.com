<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/users.php';

$pdo = womgo_pdo();
$rawToken = trim((string) ($_GET['token'] ?? ''));

function womgo_verify_email_change_redirect_error(string $reason): void
{
    $safe = in_array($reason, ['expired', 'used', 'invalid', 'conflict'], true) ? $reason : 'invalid';
    header('Location: account.php?verify_err=' . $safe, true, 303);
    exit;
}

if ($rawToken === '' || !womgo_token_valid_format($rawToken)) {
    womgo_verify_email_change_redirect_error('invalid');
}

$row = womgo_email_change_token_find_valid($pdo, $rawToken);
if ($row === null) {
    try {
        $h = womgo_token_hash($rawToken);
        $lookup = $pdo->prepare('SELECT consumed_at, expires_at FROM email_change_tokens WHERE token_hash = ? LIMIT 1');
        $lookup->execute([$h]);
        $probe = $lookup->fetch();
        if ($probe !== false) {
            if ($probe['consumed_at'] !== null) {
                womgo_verify_email_change_redirect_error('used');
            }
            womgo_verify_email_change_redirect_error('expired');
        }
    } catch (Throwable $e) {
        // fall through
    }
    womgo_verify_email_change_redirect_error('invalid');
}

$existing = womgo_user_find_by_email($pdo, $row['new_email']);
if ($existing !== null && $existing['id'] !== $row['user_id']) {
    womgo_email_change_token_consume($pdo, $row['id']);
    womgo_verify_email_change_redirect_error('conflict');
}

if (!womgo_email_change_token_consume($pdo, $row['id'])) {
    womgo_verify_email_change_redirect_error('used');
}

try {
    $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')
        ->execute([$row['new_email'], $row['user_id']]);
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Duplicate entry')) {
        womgo_verify_email_change_redirect_error('conflict');
    }
    throw $e;
}

$currentUserId = womgo_current_user_id();
if ($currentUserId === $row['user_id']) {
    $GLOBALS['womgo_cached_user_row'] = null;
    $pending = womgo_user_pending_email_change();
    if ($pending !== null && (int) $pending['id'] === $row['id']) {
        womgo_user_clear_pending_email_change();
    }
}

header('Location: account.php?flash=email_changed', true, 303);
exit;
