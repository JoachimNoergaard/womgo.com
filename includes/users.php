<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

function womgo_user_normalize_email(string $email): string
{
    return strtolower(trim($email));
}

/**
 * Optional E.164 phone; empty input becomes null.
 */
function womgo_user_normalize_phone_optional(string $phoneRaw): ?string
{
    $phoneTrim = trim($phoneRaw);
    if ($phoneTrim === '') {
        return null;
    }
    $compact = preg_replace('/\s+/', '', $phoneTrim);
    if (strncasecmp($compact, '+45', 3) !== 0 && !str_starts_with($compact, '+')) {
        $digits = preg_replace('/\D+/', '', $compact);
        if ($digits !== '' && strlen($digits) === 8) {
            $compact = '+45' . $digits;
        } elseif ($digits !== '' && strlen($digits) === 10 && str_starts_with($digits, '45')) {
            $compact = '+' . $digits;
        } elseif ($digits !== '' && strlen($digits) === 9 && str_starts_with($digits, '0')) {
            $rest = substr($digits, 1);
            if (strlen($rest) === 8 && $rest[0] !== '0') {
                $compact = '+45' . $rest;
            }
        }
    }
    if (!preg_match('/^\+[1-9]\d{6,14}$/', $compact)) {
        return null;
    }

    return $compact;
}

/**
 * @return array{id:string,name:string,email:string,phone:string,created_at:string}|null
 */
function womgo_user_find_by_email(PDO $pdo, string $email): ?array
{
    $hasPhone = womgo_db_has_column($pdo, 'users', 'phone');
    $cols = 'id, name, email, created_at' . ($hasPhone ? ', phone' : '');
    $st = $pdo->prepare('SELECT ' . $cols . ' FROM users WHERE email = ? LIMIT 1');
    $st->execute([womgo_user_normalize_email($email)]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (string) $row['id'],
        'name' => (string) ($row['name'] ?? ''),
        'email' => (string) $row['email'],
        'phone' => $hasPhone ? (string) ($row['phone'] ?? '') : '',
        'created_at' => (string) $row['created_at'],
    ];
}

/**
 * @return array{id:string,name:string,email:string,phone:string,created_at:string}|null
 */
function womgo_user_find_by_phone(PDO $pdo, string $phone): ?array
{
    if (!womgo_db_has_column($pdo, 'users', 'phone')) {
        return null;
    }
    $phone = trim($phone);
    if ($phone === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT id, name, email, phone, created_at FROM users WHERE phone = ? LIMIT 1');
    $st->execute([$phone]);
    $row = $st->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'id' => (string) $row['id'],
        'name' => (string) ($row['name'] ?? ''),
        'email' => (string) $row['email'],
        'phone' => (string) ($row['phone'] ?? ''),
        'created_at' => (string) $row['created_at'],
    ];
}

/**
 * Update name and optional phone (not email — use email-change verification flow).
 *
 * @return array{ok: bool, error: string}
 */
function womgo_user_update_name_and_phone(PDO $pdo, string $userId, string $nameRaw, string $phoneRaw): array
{
    $name = trim($nameRaw);
    if ($name === '') {
        return ['ok' => false, 'error' => womgo_t('account.err_name')];
    }
    $len = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($len > 120) {
        return ['ok' => false, 'error' => womgo_t('account.err_name_long')];
    }

    $phoneNorm = womgo_user_normalize_phone_optional($phoneRaw);
    if (trim($phoneRaw) !== '' && $phoneNorm === null) {
        return ['ok' => false, 'error' => womgo_t('account.err_phone')];
    }

    if ($phoneNorm !== null) {
        $existingPhone = womgo_user_find_by_phone($pdo, $phoneNorm);
        if ($existingPhone !== null && $existingPhone['id'] !== $userId) {
            return ['ok' => false, 'error' => womgo_t('account.err_phone_in_use')];
        }
    }

    womgo_db_ensure_users_phone($pdo);
    $pdo->prepare('UPDATE users SET name = ?, phone = ? WHERE id = ?')
        ->execute([$name, $phoneNorm, $userId]);

    return ['ok' => true, 'error' => ''];
}

function womgo_user_pending_email_change(): ?array
{
    $pv = $_SESSION['womgo_pending_email_change'] ?? null;
    if (!is_array($pv) || !isset($pv['email']) || !isset($pv['id'])) {
        return null;
    }

    return [
        'id' => (int) $pv['id'],
        'email' => (string) $pv['email'],
    ];
}

function womgo_user_clear_pending_email_change(): void
{
    unset($_SESSION['womgo_pending_email_change']);
}
