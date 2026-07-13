<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/db.php';

function womgo_user_email_is_admin(string $email): bool
{
    if (!defined('WOMGO_ADMIN_EMAILS') || !is_array(WOMGO_ADMIN_EMAILS) || WOMGO_ADMIN_EMAILS === []) {
        return true;
    }
    $normalized = strtolower(trim($email));
    foreach (WOMGO_ADMIN_EMAILS as $allowed) {
        if (strtolower(trim((string) $allowed)) === $normalized) {
            return true;
        }
    }

    return false;
}

/**
 * Allow browser access when signed in (optionally admin-only), or when WOMGO_DIGEST_WEB_SECRET matches ?key= / POST key.
 */
function womgo_digest_web_authorize(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $secret = defined('WOMGO_DIGEST_WEB_SECRET') ? trim((string) WOMGO_DIGEST_WEB_SECRET) : '';
    if ($secret !== '') {
        $keyRaw = $_POST['key'] ?? $_GET['key'] ?? '';
        $key = is_string($keyRaw) ? trim($keyRaw) : '';
        if ($key !== '' && hash_equals($secret, $key)) {
            return;
        }
    }

    if (womgo_current_user_id() !== null) {
        $user = womgo_current_user_row(womgo_pdo());
        if ($user !== null && womgo_user_email_is_admin((string) $user['email'])) {
            return;
        }
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Forbidden</title></head><body>';
        echo '<p>You do not have permission to run the itinerary digest.</p>';
        $home = function_exists('womgo_web_href') ? womgo_web_href('index.php') : 'index.php';
        echo '<p><a href="' . htmlspecialchars($home, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">Back to trips</a></p></body></html>';
        exit;
    }

    $ret = womgo_current_return_target();
    header('Location: landing.php?return=' . rawurlencode($ret), true, 303);
    exit;
}
