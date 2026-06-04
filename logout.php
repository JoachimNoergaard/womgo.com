<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

$pdo = womgo_pdo();
womgo_remember_device_revoke_from_cookie($pdo);

$GLOBALS['womgo_cached_user_row'] = null;
if (session_status() === PHP_SESSION_ACTIVE) {
    womgo_session_expire_auth_cookie();
    $_SESSION = [];
    session_destroy();
}

header('Location: login.php', true, 303);
exit;
