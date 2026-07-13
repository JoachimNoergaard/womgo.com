<?php

declare(strict_types=1);

/**
 * ECB exchange rates (via Frankfurter) with EUR as base. Keys are ISO currency codes;
 * values are how many units of that currency equal 1 EUR.
 *
 * @return array<string,float>|null
 */
function womgo_eur_base_exchange_rates(): ?array
{
    static $rates = null;
    if ($rates !== null) {
        return $rates;
    }

    $cacheFile = __DIR__ . '/../var/exchange-rates.json';
    $maxAge = 12 * 3600;

    if (is_readable($cacheFile)) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached)
            && isset($cached['fetched'], $cached['rates'])
            && is_array($cached['rates'])
            && time() - (int) $cached['fetched'] < $maxAge
        ) {
            $rates = womgo_normalize_eur_rates($cached['rates']);

            return $rates;
        }
    }

    $ctx = stream_context_create([
        'http' => [
            'timeout' => 4,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\n",
        ],
    ]);
    $raw = @file_get_contents('https://api.frankfurter.app/latest', false, $ctx);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['rates']) || !is_array($data['rates'])) {
        return null;
    }

    $rates = womgo_normalize_eur_rates($data['rates']);
    if ($rates === null) {
        return null;
    }

    $dir = dirname($cacheFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        $payload = json_encode([
            'fetched' => time(),
            'rates' => $rates,
        ]);
        if (is_string($payload)) {
            @file_put_contents($cacheFile, $payload);
        }
    }

    return $rates;
}

/**
 * @param array<string,mixed> $raw
 * @return array<string,float>|null
 */
function womgo_normalize_eur_rates(array $raw): ?array
{
    $out = ['EUR' => 1.0];
    foreach ($raw as $code => $rate) {
        if (!is_string($code) || !is_numeric($rate)) {
            continue;
        }
        $out[strtoupper($code)] = (float) $rate;
    }

    return isset($out['DKK']) ? $out : null;
}

/** Convert a decimal amount in the given currency to DKK using EUR-based ECB rates. */
function womgo_convert_amount_to_dkk(string $amount, string $currency, array $eurRates): ?string
{
    $currency = womgo_normalize_price_currency($currency);
    if ($currency === null) {
        return null;
    }
    if (!is_numeric($amount)) {
        return null;
    }
    $amount = number_format((float) $amount, 2, '.', '');
    if ($currency === 'DKK') {
        return $amount;
    }

    $dkkPerEur = $eurRates['DKK'] ?? null;
    $curPerEur = $eurRates[$currency] ?? null;
    if ($dkkPerEur === null || $curPerEur === null || $curPerEur <= 0) {
        return null;
    }

    return bcdiv(bcmul($amount, (string) $dkkPerEur, 8), (string) $curPerEur, 2);
}

/** Major currencies offered as display currency. @return list<string> */
function womgo_display_currency_codes(): array
{
    return ['EUR', 'DKK', 'SEK', 'NOK', 'GBP', 'USD', 'CHF', 'PLN', 'CZK', 'HUF', 'ISK', 'CAD', 'AUD', 'JPY'];
}

function womgo_is_supported_display_currency(string $code): bool
{
    return in_array(strtoupper(trim($code)), womgo_display_currency_codes(), true);
}

/** Major currencies offered in the expense breakdown dialog. @return list<string> */
function womgo_expense_display_currencies(): array
{
    return womgo_display_currency_codes();
}

function womgo_display_currency_cookie_name(): string
{
    return 'womgo_currency';
}

function womgo_default_display_currency(?string $locale = null): string
{
    $locale = $locale ?? (function_exists('womgo_locale') ? womgo_locale() : 'en');

    return match ($locale) {
        'fr' => 'EUR',
        default => 'DKK',
    };
}

/** Short label for the language menu trigger, e.g. kr. or DKK. */
function womgo_display_currency_short_label(string $code, ?string $locale = null): string
{
    $code = strtoupper(trim($code));
    $locale = $locale ?? (function_exists('womgo_locale') ? womgo_locale() : 'en');
    if ($code === 'DKK' && $locale === 'da') {
        return 'kr.';
    }

    return $code;
}

function womgo_set_display_currency_cookie(string $currency): void
{
    $currency = strtoupper(trim($currency));
    $_COOKIE[womgo_display_currency_cookie_name()] = $currency;
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(womgo_display_currency_cookie_name(), $currency, [
        'expires' => time() + 86400 * 365,
        'path' => '/',
        'secure' => womgo_session_https_only_cookie(),
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}

function womgo_user_stored_display_currency(): ?string
{
    if (PHP_SAPI === 'cli' || !function_exists('womgo_current_user_id') || womgo_current_user_id() === null) {
        return null;
    }
    try {
        $row = womgo_current_user_row(womgo_pdo());
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    $code = $row['display_currency'] ?? null;

    return is_string($code) && womgo_is_supported_display_currency($code) ? strtoupper($code) : null;
}

function womgo_persist_user_display_currency(string $currency): void
{
    if (PHP_SAPI === 'cli' || !function_exists('womgo_current_user_id') || womgo_current_user_id() === null) {
        return;
    }
    if (!womgo_is_supported_display_currency($currency)) {
        return;
    }
    try {
        $pdo = womgo_pdo();
        if (!womgo_db_add_column_if_missing($pdo, 'users', 'display_currency', 'CHAR(3) NULL DEFAULT NULL AFTER locale')) {
            return;
        }
        $st = $pdo->prepare('UPDATE users SET display_currency = ? WHERE id = ?');
        $st->execute([strtoupper($currency), womgo_current_user_id()]);
        if (isset($GLOBALS['womgo_cached_user_row']) && is_array($GLOBALS['womgo_cached_user_row'])) {
            $GLOBALS['womgo_cached_user_row']['display_currency'] = strtoupper($currency);
        }
    } catch (PDOException $e) {
        // Cookie still carries the choice.
    }
}

function womgo_resolve_display_currency(): string
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $stored = womgo_user_stored_display_currency();
    if ($stored !== null) {
        $resolved = $stored;

        return $resolved;
    }

    $cookie = $_COOKIE[womgo_display_currency_cookie_name()] ?? null;
    if (is_string($cookie) && womgo_is_supported_display_currency($cookie)) {
        $resolved = strtoupper($cookie);

        return $resolved;
    }

    $resolved = womgo_default_display_currency();

    return $resolved;
}

/**
 * Build a URL that switches display currency, preserving the current page and query string.
 */
function womgo_display_currency_switch_url(string $currency): string
{
    $req = (string) ($_SERVER['REQUEST_URI'] ?? 'index.php');
    $parsed = parse_url($req);
    $path = (string) ($parsed['path'] ?? 'index.php');
    if ($path === '') {
        $path = 'index.php';
    }
    $query = [];
    if (isset($parsed['query'])) {
        parse_str((string) $parsed['query'], $query);
    }
    $query['currency'] = strtoupper($currency);

    return $path . '?' . http_build_query($query);
}

/**
 * @param array<string,float> $eurRates
 * @param list<string> $currencies
 * @return array<string,float>
 */
function womgo_eur_rates_for_currencies(array $eurRates, array $currencies): array
{
    $out = [];
    foreach ($currencies as $code) {
        if (isset($eurRates[$code])) {
            $out[$code] = $eurRates[$code];
        }
    }

    return $out;
}

/** @return list<string> Sorted ISO codes with live ECB rates (includes EUR). */
function womgo_live_exchange_rate_codes(): array
{
    $rates = womgo_eur_base_exchange_rates();
    if ($rates === null) {
        return ['EUR'];
    }
    $codes = array_keys($rates);
    sort($codes);

    return $codes;
}

/** Convert a DKK amount to another currency using EUR-based ECB rates. */
function womgo_convert_dkk_to_currency(string $dkkAmount, string $targetCurrency, array $eurRates): ?string
{
    $targetCurrency = womgo_normalize_price_currency($targetCurrency);
    if ($targetCurrency === null || !is_numeric($dkkAmount)) {
        return null;
    }
    $dkkAmount = number_format((float) $dkkAmount, 2, '.', '');
    if ($targetCurrency === 'DKK') {
        return $dkkAmount;
    }

    $dkkPerEur = $eurRates['DKK'] ?? null;
    $targetPerEur = $eurRates[$targetCurrency] ?? null;
    if ($dkkPerEur === null || $targetPerEur === null || $dkkPerEur <= 0) {
        return null;
    }

    return bcdiv(bcmul($dkkAmount, (string) $targetPerEur, 8), (string) $dkkPerEur, 2);
}
