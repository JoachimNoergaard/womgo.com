<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/auth.php';

$pdo = womgo_pdo();
womgo_remember_device_revoke_from_cookie($pdo);

$GLOBALS['womgo_cached_user_row'] = null;
if (session_status() === PHP_SESSION_ACTIVE) {
    womgo_session_expire_auth_cookie();
    $_SESSION = [];
    session_destroy();
}

$landingUrl = womgo_public_base_url() . '/' . ltrim(womgo_web_href('landing.php?signed_out=1'), '/');
header('Location: ' . $landingUrl, true, 303);
exit;
