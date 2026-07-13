<?php

declare(strict_types=1);

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Setup needed</title></head><body>';
    echo '<h1>Setup needed</h1>';
    echo '<p><code>config.php</code> is missing. Copy <code>config.example.php</code> to <code>config.php</code> and fill in the database and SMTP settings.</p>';
    echo '</body></html>';
    exit;
}

require_once $configPath;

if (!defined('WOMGO_DB_HOST')) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Setup needed</title></head><body>';
    echo '<h1>Setup needed</h1>';
    echo '<p><code>config.php</code> must define <code>WOMGO_DB_HOST</code> (see <code>config.example.php</code>).</p>';
    echo '</body></html>';
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/exchange-rates.php';
require_once __DIR__ . '/remember_device.php';

if (womgo_db_schema_ready(womgo_pdo())) {
    womgo_db_ensure_users_phone(womgo_pdo());
    womgo_db_ensure_email_change_tokens(womgo_pdo());
    womgo_db_ensure_attachment_uuid_ids(womgo_pdo());
    womgo_db_ensure_itinerary_sections(womgo_pdo());
}

if (PHP_SAPI !== 'cli') {
    womgo_remember_device_try_restore(womgo_pdo());

    $requestedCurrency = $_GET['currency'] ?? null;
    if (is_string($requestedCurrency) && womgo_is_supported_display_currency($requestedCurrency) && !headers_sent()) {
        $currencyCode = strtoupper($requestedCurrency);
        womgo_set_display_currency_cookie($currencyCode);
        womgo_persist_user_display_currency($currencyCode);
        $cleanUrl = preg_replace('/([?&])currency=[^&]*(&|$)/', '$1', (string) ($_SERVER['REQUEST_URI'] ?? 'index.php'));
        $cleanUrl = rtrim((string) $cleanUrl, '?&');
        if ($cleanUrl === '') {
            $cleanUrl = 'index.php';
        }
        header('Location: ' . $cleanUrl, true, 303);
        exit;
    }

    // Resolve (and persist) the interface language. When the locale arrives via
    // ?lang=, store it on the account (if signed in) and in a cookie, then
    // redirect to the clean URL so the param doesn't stick around in links.
    $requestedLang = $_GET['lang'] ?? null;
    if (is_string($requestedLang) && isset(womgo_supported_locales()[$requestedLang]) && !headers_sent()) {
        womgo_set_locale_cookie($requestedLang);
        womgo_persist_user_locale($requestedLang);
        $cleanUrl = preg_replace('/([?&])lang=[^&]*(&|$)/', '$1', (string) ($_SERVER['REQUEST_URI'] ?? 'index.php'));
        $cleanUrl = rtrim((string) $cleanUrl, '?&');
        if ($cleanUrl === '') {
            $cleanUrl = 'index.php';
        }
        header('Location: ' . $cleanUrl, true, 303);
        exit;
    }
    // First page view for a signed-in user who hasn't picked a language yet:
    // adopt the language their device/OS asks for (Accept-Language), honouring an
    // explicit cookie choice if one is already present, and save it to their
    // account. Doing this before resolving the locale means this very request
    // already renders in that language, and cron-sent emails (which have no
    // browser context) go out in the language they actually see on the site.
    if (womgo_current_user_id() !== null && womgo_user_stored_locale() === null) {
        $supported = womgo_supported_locales();
        $cookieLocale = $_COOKIE[womgo_locale_cookie_name()] ?? null;
        $adoptLocale = (is_string($cookieLocale) && isset($supported[$cookieLocale]))
            ? $cookieLocale
            : womgo_locale_from_accept_language($supported);
        womgo_persist_user_locale($adoptLocale);
    }
    if (womgo_current_user_id() !== null && womgo_user_stored_display_currency() === null) {
        $cookieCurrency = $_COOKIE[womgo_display_currency_cookie_name()] ?? null;
        $adoptCurrency = (is_string($cookieCurrency) && womgo_is_supported_display_currency($cookieCurrency))
            ? strtoupper($cookieCurrency)
            : womgo_default_display_currency(womgo_resolve_locale());
        womgo_persist_user_display_currency($adoptCurrency);
    }

    womgo_resolve_locale();
    womgo_resolve_display_currency();
}

womgo_ensure_logged_in_user();
