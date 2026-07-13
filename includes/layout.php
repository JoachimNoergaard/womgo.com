<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/settle-link.php';

function womgo_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function womgo_request_user_agent(): string
{
    return isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
}

function womgo_is_ios_client(): bool
{
    $ua = womgo_request_user_agent();
    if ($ua === '') {
        return false;
    }
    if (preg_match('/iPhone|iPod|iPad/i', $ua) === 1) {
        return true;
    }

    return preg_match('/Macintosh.*AppleWebKit/i', $ua) === 1
        && preg_match('/Mobile/i', $ua) === 1;
}

function womgo_is_android_client(): bool
{
    $ua = womgo_request_user_agent();

    return $ua !== '' && preg_match('/Android/i', $ua) === 1;
}

function womgo_truncate_label(string $text, int $maxLength = 15): string
{
    if ($maxLength < 1) {
        return '';
    }
    if (mb_strlen($text) <= $maxLength) {
        return $text;
    }

    return mb_substr($text, 0, $maxLength) . '…';
}

/**
 * Escape text, turn http(s)/www URLs into links, preserve line breaks.
 */
function womgo_format_text_with_links(string $text): string
{
    $pattern = '~\b((?:https?://|www\.)[^\s<>"\'\]]+)~i';
    if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
        return nl2br(womgo_h($text), false);
    }

    $out = '';
    $offset = 0;
    foreach ($matches[0] as $match) {
        $start = $match[1];
        $rawUrl = $match[0];
        $out .= womgo_h(substr($text, $offset, $start - $offset));

        $url = $rawUrl;
        $suffix = '';
        while ($url !== '' && preg_match('/[.,;:!?)\]]$/u', $url)) {
            $suffix = substr($url, -1) . $suffix;
            $url = substr($url, 0, -1);
        }
        if ($url === '') {
            $out .= womgo_h($rawUrl);
        } else {
            $href = str_starts_with(strtolower($url), 'www.') ? 'https://' . $url : $url;
            $out .= '<a href="' . womgo_h($href) . '" target="_blank" rel="noopener noreferrer">'
                . womgo_h($url) . '</a>' . womgo_h($suffix);
        }
        $offset = $start + strlen($rawUrl);
    }
    $out .= womgo_h(substr($text, $offset));

    return nl2br($out, false);
}

/**
 * Randomly chosen body class selecting the auth background photo.
 */
function womgo_auth_background_class(): string
{
    $options = ['auth-bg-italianevening', 'auth-bg-kitesurfer', 'auth-bg-barcelona'];

    return $options[array_rand($options)];
}

/**
 * @param array{
 *   title?:string,
 *   bodyClass?:string,
 *   hideHeader?:bool,
 *   brandWordmark?:bool,
 *   brandWatermark?:bool,
 *   guestNavMenu?:bool,
 *   dataTripId?:string,
 *   og?:array{title?:string,description?:string,url?:string,type?:string,image?:string,site_name?:string}
 * } $opts
 */
function womgo_layout_start(array $opts = []): void
{
    $title = (string) ($opts['title'] ?? 'womgo — plan your trips');
    $hideHeader = (bool) ($opts['hideHeader'] ?? false);
    $og = $opts['og'] ?? null;
    $titleEsc = womgo_h($title);

    $bodyClasses = [];
    $extraBodyClass = trim((string) ($opts['bodyClass'] ?? ''));
    if ($extraBodyClass !== '') {
        $bodyClasses[] = $extraBodyClass;
    }
    if (!empty($opts['brandWatermark'])) {
        $bodyClasses[] = 'has-brand-watermark';
    }
    $bodyClassAttr = $bodyClasses !== [] ? implode(' ', $bodyClasses) : '';
    $dataTripId = trim((string) ($opts['dataTripId'] ?? ''));

    $GLOBALS['womgo_layout_brand_wordmark'] = (bool) ($opts['brandWordmark'] ?? false);
    $GLOBALS['womgo_layout_guest_nav_menu'] = (bool) ($opts['guestNavMenu'] ?? false);

    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="<?php echo womgo_h(womgo_locale()); ?>" prefix="og: https://ogp.me/ns#">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?php echo $titleEsc; ?></title>
<?php
    if (!is_array($og)) {
        $og = [];
    }
    // Fall back to the high-res app icon so link previews (e.g. womgo.com or a
    // trip with no cover image) always have an image to show.
    if (empty($og['image'])) {
        $og['image'] = womgo_default_og_image_url();
    }
    womgo_render_open_graph_meta($og);
?>
<meta name="theme-color" content="#095c58">
<?php womgo_render_favicon_links(); ?>
<link rel="stylesheet" href="<?php echo womgo_h(womgo_asset_href('assets/style.php')); ?>">
</head>
<body<?php
    echo $bodyClassAttr !== '' ? ' class="' . womgo_h($bodyClassAttr) . '"' : '';
    echo $dataTripId !== '' ? ' data-trip-id="' . womgo_h($dataTripId) . '"' : '';
?>>
<?php if (!$hideHeader) {
    womgo_render_header();
} ?>
<main class="container">
<?php
}

/**
 * @param array{scripts?: list<string>} $opts
 */
function womgo_layout_end(array $opts = []): void
{
    $scripts = $opts['scripts'] ?? [];
    foreach ($scripts as $src) {
        if ($src !== '') {
            echo '<script src="' . womgo_h(womgo_asset_href($src)) . '" defer></script>' . "\n";
        }
    }
    echo '<script src="' . womgo_h(womgo_asset_href('assets/offline-sw-register.js'))
        . '" defer data-sw-url="' . womgo_h(womgo_web_href('sw.js')) . '"></script>' . "\n";
    ?>
</main>
<footer class="site-footer">
    <div class="container">
        <span><?php echo womgo_te('footer.tagline'); ?></span>
        <span class="site-footer-meta">© <?php echo date('Y'); ?> womgo.com</span>
    </div>
</footer>
</body>
</html>
<?php
}

/**
 * Trigger that opens the language dialog. $variant 'menu' renders a dropdown
 * menu item; 'link' renders a plain nav link (logged-out header).
 */
function womgo_language_trigger_html(string $variant = 'menu'): string
{
    $current = womgo_locale();
    $name = womgo_supported_locales()[$current] ?? womgo_t('nav.language');
    $currency = womgo_resolve_display_currency();
    $currencyLabel = womgo_display_currency_short_label($currency, $current);
    $ariaLabel = womgo_h(womgo_t('nav.language'));
    $content = womgo_h($name) . ' <span class="site-nav-lang-sep" aria-hidden="true">|</span> ' . womgo_h($currencyLabel);

    if ($variant === 'menu') {
        return '<button type="button" class="site-nav-menu-lang" role="menuitem" aria-label="' . $ariaLabel . '" data-lang-open>' . $content . '</button>';
    }

    return '<button type="button" class="site-nav-lang-link" aria-label="' . $ariaLabel . '" data-lang-open>' . $content . '</button>';
}

/**
 * Modal dialog with language and display-currency dropdowns.
 */
function womgo_language_dialog_html(): string
{
    $current = womgo_locale();
    $currentCurrency = womgo_resolve_display_currency();
    $title = womgo_h(womgo_t('nav.language'));
    $languageLabel = womgo_h(womgo_t('nav.language'));
    $currencyLabel = womgo_h(womgo_t('nav.display_currency'));
    $close = womgo_h(womgo_t('common.close'));

    $html = '<dialog class="lang-dialog" id="langDialog" aria-labelledby="langDialogTitle">'
        . '<div class="lang-dialog__inner">'
        . '<div class="lang-dialog__head">'
        . '<h2 id="langDialogTitle" class="lang-dialog__title">' . $title . '</h2>'
        . '<button type="button" class="lang-dialog__close" id="langDialogClose" aria-label="' . $close . '">&times;</button>'
        . '</div>'
        . '<div class="lang-dialog__field">'
        . '<label class="lang-dialog__field-label" for="langDialogLocale">' . $languageLabel . '</label>'
        . '<select id="langDialogLocale" class="lang-dialog__field-select">';
    foreach (womgo_supported_locales() as $code => $label) {
        $selected = $code === $current ? ' selected' : '';
        $html .= '<option value="' . womgo_h($code) . '"' . $selected . '>' . womgo_h($label) . '</option>';
    }
    $html .= '</select></div>'
        . '<div class="lang-dialog__field lang-dialog__field--sep">'
        . '<label class="lang-dialog__field-label" for="langDialogCurrency">' . $currencyLabel . '</label>'
        . '<select id="langDialogCurrency" class="lang-dialog__field-select">';
    foreach (womgo_display_currency_codes() as $code) {
        $selected = $code === $currentCurrency ? ' selected' : '';
        $html .= '<option value="' . womgo_h($code) . '"' . $selected . '>' . womgo_h($code) . '</option>';
    }
    $html .= '</select></div></div></dialog>';

    return $html;
}

function womgo_render_header(): void
{
    $loggedIn = womgo_current_user_id() !== null;
    $userName = '';
    $userEmail = '';
    if ($loggedIn) {
        try {
            $u = womgo_current_user_row(womgo_pdo());
            if ($u !== null) {
                $userEmail = (string) $u['email'];
                $userName = $u['name'] !== '' ? $u['name'] : $userEmail;
            }
        } catch (Throwable $e) {
            $userName = '';
            $userEmail = '';
        }
    }
    $firstName = $userName;
    if ($userName !== '') {
        $parts = preg_split('/\s+/', trim($userName));
        if ($parts !== false && isset($parts[0]) && $parts[0] !== '') {
            $firstName = $parts[0];
        }
    }
    ?>
<header class="site-header">
    <div class="container site-header-inner">
        <a class="site-brand<?php echo !empty($GLOBALS['womgo_layout_brand_wordmark']) ? ' site-brand--wordmark' : ''; ?>" href="<?php echo womgo_h(womgo_web_href('index.php')); ?>" aria-label="womgo home">
        <?php if (!empty($GLOBALS['womgo_layout_brand_wordmark'])) {
            echo womgo_brand_lockup_html('header');
        } else { ?>
            <span class="site-brand-logo" aria-hidden="true">
                <svg viewBox="0 0 32 32" width="28" height="28" focusable="false">
                    <defs>
                        <linearGradient id="womgo-mark" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#095c58"/>
                            <stop offset="100%" stop-color="#fea82b"/>
                        </linearGradient>
                    </defs>
                    <path fill="url(#womgo-mark)" d="M16 3 L20 13 L30 14 L22 21 L24 30 L16 25 L8 30 L10 21 L2 14 L12 13 Z"/>
                </svg>
            </span>
            <span class="site-brand-text">womgo</span>
        <?php } ?>
        </a>
        <nav class="site-nav">
        <?php if ($loggedIn) { ?>
            <a class="site-nav-desktop-link" href="<?php echo womgo_h(womgo_web_href('packing-lists.php')); ?>"><?php echo womgo_te('nav.packing_lists'); ?></a>
            <a class="site-nav-desktop-link" href="<?php echo womgo_h(womgo_web_href('currency-calculator.php')); ?>"><?php echo womgo_te('nav.currency_calculator'); ?></a>
            <a class="site-nav-user" id="siteUserNameBtn" href="<?php echo womgo_h(womgo_web_href('account.php')); ?>"
                title="<?php echo womgo_te('nav.account'); ?>"><?php echo womgo_h($firstName); ?></a>
            <?php
            $womgoNavPage = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            $navMenuCurrencyOnly = $womgoNavPage === 'trip.php';
            // Pages that show no options menu at all.
            $navMenuHiddenPages = ['trip-edit.php', 'currency-calculator.php', 'packing-lists.php', 'packing-list.php', 'about.php'];
            if (!in_array($womgoNavPage, $navMenuHiddenPages, true)) { ?>
            <div class="site-nav-menu-wrap<?php echo $navMenuCurrencyOnly ? ' site-nav-menu-wrap--mobile-only' : ''; ?>">
                <button type="button" class="site-nav-user-btn" id="siteNavMenuBtn"
                    aria-haspopup="menu" aria-controls="siteNavMenu" aria-expanded="false"
                    aria-label="<?php echo womgo_te('nav.menu'); ?>" title="<?php echo womgo_te('nav.menu'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 12h18"/><path d="M3 6h18"/><path d="M3 18h18"/>
                    </svg>
                </button>
                <nav class="site-nav-menu" id="siteNavMenu" role="menu" hidden>
                    <?php if (!$navMenuCurrencyOnly) { ?>
                    <a class="site-nav-menu__mobile" role="menuitem" href="<?php echo womgo_h(womgo_web_href('packing-lists.php')); ?>"><?php echo womgo_te('nav.packing_lists'); ?></a>
                    <?php } ?>
                    <a class="site-nav-menu__mobile" role="menuitem" href="<?php echo womgo_h(womgo_web_href('currency-calculator.php')); ?>"><?php echo womgo_te('nav.currency_calculator'); ?></a>
                    <?php if (!$navMenuCurrencyOnly) {
                        $settleHref = womgo_settle_available()
                            ? womgo_settle_signed_in_url(womgo_settle_base_url() . '/index.php', $userEmail !== '' ? $userEmail : null)
                            : womgo_web_href('settle/womgo-sso.php');
                        ?>
                    <a role="menuitem" href="<?php echo womgo_h($settleHref); ?>" target="_blank" rel="noopener noreferrer" data-external-link="1"><?php echo womgo_te('nav.settle'); ?></a>
                    <a role="menuitem" href="<?php echo womgo_h(womgo_web_href('about.php')); ?>"><?php echo womgo_te('nav.about'); ?></a>
                    <?php echo womgo_language_trigger_html('menu'); ?>
                    <?php } ?>
                </nav>
            </div>
            <?php } ?>
        <?php } else {
            $signInReturn = womgo_current_return_target();
            $guestNavMenu = !empty($GLOBALS['womgo_layout_guest_nav_menu']);
            if ($guestNavMenu) { ?>
            <a href="<?php echo womgo_h(womgo_web_href('landing.php?return=' . rawurlencode($signInReturn))); ?>"><?php echo womgo_te('nav.sign_in'); ?></a>
            <div class="site-nav-menu-wrap">
                <button type="button" class="site-nav-user-btn" id="siteNavMenuBtn"
                    aria-haspopup="menu" aria-controls="siteNavMenu" aria-expanded="false"
                    aria-label="<?php echo womgo_te('nav.menu'); ?>" title="<?php echo womgo_te('nav.menu'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 12h18"/><path d="M3 6h18"/><path d="M3 18h18"/>
                    </svg>
                </button>
                <nav class="site-nav-menu" id="siteNavMenu" role="menu" hidden>
                    <a role="menuitem" href="<?php echo womgo_h(womgo_web_href('about.php')); ?>"><?php echo womgo_te('nav.about'); ?></a>
                    <a role="menuitem" href="<?php echo womgo_h(womgo_web_href('currency-calculator.php')); ?>"><?php echo womgo_te('nav.currency_calculator'); ?></a>
                    <a role="menuitem" href="<?php echo womgo_h(womgo_web_href('register.php?return=' . rawurlencode($signInReturn))); ?>"><?php echo womgo_te('nav.create_account'); ?></a>
                    <?php echo womgo_language_trigger_html('menu'); ?>
                </nav>
            </div>
            <?php } else { ?>
            <a href="<?php echo womgo_h(womgo_web_href('about.php')); ?>"><?php echo womgo_te('nav.about'); ?></a>
            <a href="<?php echo womgo_h(womgo_web_href('packing-lists.php')); ?>"><?php echo womgo_te('nav.packing_lists'); ?></a>
            <a href="<?php echo womgo_h(womgo_web_href('currency-calculator.php')); ?>"><?php echo womgo_te('nav.currency_calculator'); ?></a>
            <a href="<?php echo womgo_h(womgo_web_href('landing.php?return=' . rawurlencode($signInReturn))); ?>"><?php echo womgo_te('nav.sign_in'); ?></a>
            <a href="<?php echo womgo_h(womgo_web_href('register.php')); ?>"><?php echo womgo_te('nav.create_account'); ?></a>
            <?php echo womgo_language_trigger_html('link'); ?>
            <?php } ?>
        <?php } ?>
        </nav>
    </div>
</header>
<?php echo womgo_language_dialog_html(); ?>
<script>
(function () {
    var dlg = document.getElementById('langDialog');
    if (!dlg) { return; }
    var closeBtn = document.getElementById('langDialogClose');
    function openDlg() {
        if (typeof dlg.showModal === 'function') { dlg.showModal(); }
        else { dlg.setAttribute('open', ''); }
    }
    function closeDlg() {
        if (typeof dlg.close === 'function') { dlg.close(); }
        else { dlg.removeAttribute('open'); }
    }
    document.querySelectorAll('[data-lang-open]').forEach(function (trigger) {
        trigger.addEventListener('click', function (e) {
            e.preventDefault();
            openDlg();
        });
    });
    if (closeBtn) { closeBtn.addEventListener('click', closeDlg); }
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { closeDlg(); } });
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); closeDlg(); });
    var langSelect = document.getElementById('langDialogLocale');
    if (langSelect) {
        langSelect.addEventListener('change', function () {
            var code = langSelect.value;
            if (!code) { return; }
            var url = new URL(window.location.href);
            url.searchParams.set('lang', code);
            window.location.assign(url.toString());
        });
    }
    var currencySelect = document.getElementById('langDialogCurrency');
    if (currencySelect) {
        currencySelect.addEventListener('change', function () {
            var code = currencySelect.value;
            if (!code) { return; }
            var url = new URL(window.location.href);
            url.searchParams.set('currency', code);
            window.location.assign(url.toString());
        });
    }
})();
</script>
<script>
(function () {
    var menuBtn = document.getElementById('siteNavMenuBtn');
    var menu = document.getElementById('siteNavMenu');
    if (!menuBtn || !menu) {
        return;
    }
    var openMenu = function () {
        menu.hidden = false;
        menuBtn.setAttribute('aria-expanded', 'true');
        document.addEventListener('click', onDocClick, true);
        document.addEventListener('keydown', onKey);
    };
    var closeMenu = function () {
        menu.hidden = true;
        menuBtn.setAttribute('aria-expanded', 'false');
        document.removeEventListener('click', onDocClick, true);
        document.removeEventListener('keydown', onKey);
    };
    var onDocClick = function (e) {
        if (!menu.contains(e.target) && e.target !== menuBtn && !menuBtn.contains(e.target)) {
            closeMenu();
        }
    };
    var onKey = function (e) { if (e.key === 'Escape') { closeMenu(); } };
    menuBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        if (menu.hidden) { openMenu(); } else { closeMenu(); }
    });
})();
</script>
<?php
}

function womgo_flash(string $type, string $message): void
{
    $cls = $type === 'err' ? 'flash flash-err' : ($type === 'ok' ? 'flash flash-ok' : 'flash');
    echo '<p class="' . $cls . '">' . womgo_h($message) . '</p>';
}

function womgo_today_ymd(): string
{
    $tzName = defined('WOMGO_DIGEST_TIMEZONE') ? trim((string) WOMGO_DIGEST_TIMEZONE) : '';
    try {
        $tz = new DateTimeZone($tzName !== '' ? $tzName : date_default_timezone_get());
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }

    return (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}

/**
 * First calendar day of the trip (start_date, or earliest scheduled item day).
 */
function womgo_trip_first_day_ymd(array $trip, array $scheduledDates): ?string
{
    $start = $trip['start_date'] ?? null;
    if (is_string($start) && $start !== '') {
        return $start;
    }
    $min = null;
    foreach ($scheduledDates as $d) {
        if (!is_string($d) || $d === '') {
            continue;
        }
        if ($min === null || $d < $min) {
            $min = $d;
        }
    }

    return $min;
}

/**
 * Last calendar day of the trip (end_date, or latest scheduled item day).
 */
function womgo_trip_last_day_ymd(array $trip, array $scheduledDates): ?string
{
    $end = $trip['end_date'] ?? null;
    if (is_string($end) && $end !== '') {
        return $end;
    }
    $max = null;
    foreach ($scheduledDates as $d) {
        if (!is_string($d) || $d === '') {
            continue;
        }
        if ($max === null || $d > $max) {
            $max = $d;
        }
    }

    return $max;
}

function womgo_fmt_date(?string $ymd, string $fallback = '', ?string $localeOverride = null): string
{
    if ($ymd === null || $ymd === '' || $ymd === '0000-00-00') {
        return $fallback;
    }
    $ts = strtotime($ymd);
    if ($ts === false) {
        return $fallback;
    }

    $locale = $localeOverride ?? (function_exists('womgo_locale') ? womgo_locale() : 'en');
    if ($locale === 'en') {
        return date('D, j M Y', $ts);
    }

    $names = womgo_date_short_names($locale);
    $dow = $names['days'][(int) date('w', $ts)] ?? date('D', $ts);
    $mon = $names['months'][(int) date('n', $ts) - 1] ?? date('M', $ts);

    return $dow . ' ' . (int) date('j', $ts) . '. ' . $mon . ' ' . date('Y', $ts);
}

function womgo_fmt_time(?string $hms, string $fallback = ''): string
{
    if ($hms === null || $hms === '') {
        return $fallback;
    }
    $ts = strtotime('1970-01-01 ' . $hms);
    if ($ts === false) {
        return $fallback;
    }

    return date('H:i', $ts);
}

function womgo_fmt_duration(?int $minutes): string
{
    if ($minutes === null || $minutes <= 0) {
        return '';
    }
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    if ($h > 0 && $m > 0) {
        return womgo_t('dur.h_m', ['h' => $h, 'm' => $m]);
    }
    if ($h > 0) {
        return womgo_t($h === 1 ? 'dur.hour_one' : 'dur.hour_many', ['h' => $h]);
    }

    return womgo_t($m === 1 ? 'dur.min_one' : 'dur.min_many', ['m' => $m]);
}

/**
 * Subtitle for accommodation items, e.g. "for 1 night" or "for 3 nights until Fri, 6 Jun 2026".
 */
function womgo_accommodation_stay_subtitle(?string $checkIn, ?string $checkOut): string
{
    if ($checkOut === null || $checkOut === '') {
        return '';
    }
    $endFormatted = womgo_fmt_date($checkOut);
    if ($endFormatted === '') {
        return '';
    }
    $nights = null;
    if ($checkIn !== null && $checkIn !== '') {
        try {
            $start = new DateTimeImmutable($checkIn);
            $end = new DateTimeImmutable($checkOut);
            if ($end > $start) {
                $diff = (int) $start->diff($end)->days;
                if ($diff > 0) {
                    $nights = $diff;
                }
            }
        } catch (Throwable $e) {
            // ignore invalid dates
        }
    }
    if ($nights === 1) {
        return womgo_t('stay.one_night');
    }
    if ($nights !== null && $nights > 1) {
        return womgo_t('stay.many_nights', ['n' => $nights, 'date' => $endFormatted]);
    }

    return womgo_t('stay.until', ['date' => $endFormatted]);
}

function womgo_trip_date_range_label(?string $start, ?string $end): string
{
    $s = womgo_fmt_date($start);
    $e = womgo_fmt_date($end);
    if ($s === '' && $e === '') {
        return womgo_t('date.tbd');
    }
    if ($s !== '' && $e === '') {
        return womgo_t('date.from', ['date' => $s]);
    }
    if ($s === '' && $e !== '') {
        return womgo_t('date.until', ['date' => $e]);
    }
    if ($s === $e) {
        return $s;
    }

    return $s . ' → ' . $e;
}

/** Inclusive calendar days from start through end (both dates count). */
function womgo_trip_duration_days(?string $start, ?string $end): ?int
{
    if ($start === null || $start === '' || $start === '0000-00-00') {
        return null;
    }
    if ($end === null || $end === '' || $end === '0000-00-00') {
        return null;
    }
    try {
        $s = new DateTimeImmutable($start);
        $e = new DateTimeImmutable($end);
        if ($e < $s) {
            return null;
        }

        return (int) $s->diff($e)->days + 1;
    } catch (Throwable) {
        return null;
    }
}

function womgo_trip_duration_label(?string $start, ?string $end): ?string
{
    $days = womgo_trip_duration_days($start, $end);
    if ($days === null) {
        return null;
    }
    if ($days === 1) {
        return womgo_t('trip.duration_one');
    }

    return womgo_t('trip.duration_many', ['n' => $days]);
}

/**
 * Open Graph / Twitter Card tags for a shared trip page.
 *
 * @param array{name:string,destination:string,start_date:?string,end_date:?string,description:?string,image_path:?string,id:string} $trip
 * @return array{title:string,description:string,url:string,type:string,site_name:string,image?:string}
 */
function womgo_trip_open_graph_meta(array $trip): array
{
    if (!function_exists('womgo_public_base_url')) {
        require_once __DIR__ . '/auth.php';
    }

    $parts = [];
    $destination = trim((string) ($trip['destination'] ?? ''));
    if ($destination !== '') {
        $parts[] = $destination;
    }
    $hasDates = ($trip['start_date'] ?? null) !== null || ($trip['end_date'] ?? null) !== null;
    if ($hasDates) {
        $parts[] = womgo_trip_date_range_label($trip['start_date'] ?? null, $trip['end_date'] ?? null);
    }

    $description = trim(implode(' · ', $parts));
    if ($description === '') {
        $rawDesc = trim((string) ($trip['description'] ?? ''));
        if ($rawDesc !== '') {
            $description = preg_replace('/\s+/u', ' ', $rawDesc) ?? $rawDesc;
        }
    }
    if ($description === '') {
        $description = 'Trip itinerary on womgo';
    }
    if (mb_strlen($description) > 200) {
        $description = mb_substr($description, 0, 197) . '…';
    }

    $meta = [
        'title' => (string) $trip['name'],
        'description' => $description,
        'url' => womgo_public_base_url() . '/trip.php?id=' . rawurlencode((string) $trip['id']),
        'type' => 'website',
        'site_name' => 'womgo',
    ];

    $imagePath = $trip['image_path'] ?? null;
    if (is_string($imagePath) && $imagePath !== '') {
        $meta['image'] = womgo_public_base_url() . '/file.php?kind=trip_image&trip=' . rawurlencode((string) $trip['id']);
    }

    return $meta;
}

/**
 * Absolute URL to the default link-preview image (high-res app icon). Used when
 * a page or trip has no image of its own.
 */
function womgo_default_og_image_url(): string
{
    return womgo_asset_url('assets/icons/android-chrome-512x512.png');
}

/**
 * @param array{title?:string,description?:string,url?:string,type?:string,image?:string,site_name?:string} $og
 */
function womgo_render_open_graph_meta(array $og): void
{
    $title = trim((string) ($og['title'] ?? ''));
    $description = trim((string) ($og['description'] ?? ''));
    $url = trim((string) ($og['url'] ?? ''));
    $type = trim((string) ($og['type'] ?? 'website'));
    $image = trim((string) ($og['image'] ?? ''));
    $siteName = trim((string) ($og['site_name'] ?? 'womgo'));

    if ($description !== '') {
        echo '<meta name="description" content="' . womgo_h($description) . '">' . "\n";
    }
    if ($title !== '') {
        echo '<meta property="og:title" content="' . womgo_h($title) . '">' . "\n";
        echo '<meta name="twitter:title" content="' . womgo_h($title) . '">' . "\n";
    }
    if ($description !== '') {
        echo '<meta property="og:description" content="' . womgo_h($description) . '">' . "\n";
        echo '<meta name="twitter:description" content="' . womgo_h($description) . '">' . "\n";
    }
    if ($url !== '') {
        echo '<meta property="og:url" content="' . womgo_h($url) . '">' . "\n";
        echo '<link rel="canonical" href="' . womgo_h($url) . '">' . "\n";
    }
    if ($type !== '') {
        echo '<meta property="og:type" content="' . womgo_h($type) . '">' . "\n";
    }
    if ($siteName !== '') {
        echo '<meta property="og:site_name" content="' . womgo_h($siteName) . '">' . "\n";
    }
    if ($image !== '') {
        echo '<meta property="og:image" content="' . womgo_h($image) . '">' . "\n";
        echo '<meta name="twitter:image" content="' . womgo_h($image) . '">' . "\n";
        echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
    } else {
        echo '<meta name="twitter:card" content="summary">' . "\n";
    }
}

/**
 * Google Maps search URL for a free-text place or address.
 */
function womgo_google_maps_url(string $location): string
{
    $q = trim($location);
    if ($q === '') {
        return '';
    }

    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($q);
}

/**
 * Google web search URL for a free-text query (e.g. an itinerary item name).
 */
function womgo_google_search_url(string $query): string
{
    $q = trim($query);
    if ($q === '') {
        return '';
    }

    return 'https://www.google.com/search?q=' . rawurlencode($q);
}

/**
 * If a location string is an explicit http(s) URL (or a www. address), return a
 * normalized direct link to it. Plain place names / addresses return null so the
 * caller can fall back to a Google Maps search.
 */
function womgo_location_direct_url(string $location): ?string
{
    $s = trim($location);
    if ($s === '') {
        return null;
    }
    if (preg_match('~^https?://~i', $s) !== 1) {
        if (preg_match('~^www\.[^\s]+\.[^\s]+~i', $s) === 1) {
            $s = 'https://' . $s;
        } else {
            return null;
        }
    }
    if (preg_match('/\s/', $s) === 1) {
        return null;
    }
    if (filter_var($s, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($s);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    if (($scheme !== 'http' && $scheme !== 'https') || strpos($host, '.') === false) {
        return null;
    }

    return $s;
}

/**
 * SVG icon for an itinerary item type badge (Lucide icons in assets/icons/).
 */
function womgo_badge_type_icon_svg(string $type): string
{
    return match ($type) {
        'activity' => womgo_icon_svg('zap'),
        'accommodation' => womgo_icon_svg('bed-double'),
        'restaurant' => womgo_icon_svg('utensils'),
        'transport' => womgo_icon_svg('car'),
        'other' => womgo_icon_svg('circle'),
        default => '',
    };
}

/**
 * SVG icon for a transport mode on list item badges (Lucide icons in assets/icons/).
 */
function womgo_transport_mode_icon_svg(string $mode): string
{
    return match (trim($mode)) {
        'flight' => womgo_icon_svg('plane'),
        'ferry' => womgo_icon_svg('sailboat'),
        'train' => womgo_icon_svg('train-front'),
        'bus' => womgo_icon_svg('bus'),
        'bicycle' => womgo_icon_svg('bike'),
        'other' => womgo_icon_svg('circle'),
        'own_car', 'rented_car', 'taxi' => womgo_icon_svg('car'),
        default => womgo_icon_svg('car'),
    };
}

/**
 * Badge HTML for an itinerary item type (built with womgo_h on text parts).
 */
function womgo_item_type_badge_markup(string $type, string $label, ?string $iconSvg = null): string
{
    if (!in_array($type, ['transport', 'accommodation', 'restaurant', 'activity', 'other'], true)) {
        $type = 'activity';
    }
    $icon = $iconSvg ?? womgo_badge_type_icon_svg($type);

    return '<span class="badge badge-' . womgo_h($type) . '" title="' . womgo_h($label) . '" aria-label="' . womgo_h($label) . '">'
        . '<span class="badge-type-icon" aria-hidden="true">' . $icon . '</span>'
        . '<span class="badge-type-label">' . womgo_h($label) . '</span>'
        . '</span>';
}

/**
 * Label content for itinerary type filter buttons.
 */
function womgo_item_type_filter_button_content(string $type, string $label): string
{
    $icon = womgo_badge_type_icon_svg($type);

    return '<span class="badge-type-icon" aria-hidden="true">' . $icon . '</span>'
        . '<span class="badge-type-label">' . womgo_h($label) . '</span>';
}

/**
 * Icon and label for a transport mode on itinerary list items.
 *
 * @return array{label:string}|null
 */
function womgo_transport_mode_display(string $mode): ?array
{
    $mode = trim($mode);
    if ($mode === '') {
        return null;
    }

    return match ($mode) {
        'own_car' => ['label' => womgo_t('itemedit.mode_own_car')],
        'rented_car' => ['label' => womgo_t('itemedit.mode_rented_car')],
        'taxi' => ['label' => womgo_t('itemedit.mode_taxi')],
        'flight' => ['label' => womgo_t('itemedit.mode_flight')],
        'ferry' => ['label' => womgo_t('itemedit.mode_ferry')],
        'train' => ['label' => womgo_t('itemedit.mode_train')],
        'bus' => ['label' => womgo_t('itemedit.mode_bus')],
        'bicycle' => ['label' => womgo_t('itemedit.mode_bicycle')],
        'other' => ['label' => womgo_t('itemedit.mode_other')],
        default => null,
    };
}

/**
 * Badge HTML for a transport item with mode icon (not escaped — built with womgo_h).
 */
function womgo_transport_badge_markup(string $mode): string
{
    $display = womgo_transport_mode_display($mode);
    if ($display === null) {
        return '';
    }

    return womgo_item_type_badge_markup(
        'transport',
        $display['label'],
        womgo_transport_mode_icon_svg($mode),
    );
}

/** Normalize a flight number like "de 6632" → "DE6632", or null if invalid. */
function womgo_normalize_flight_number(string $raw): ?string
{
    $t = strtoupper(preg_replace('/[\s-]+/', '', trim($raw)) ?? '');
    if ($t === '' || strlen($t) > 16) {
        return null;
    }
    if (preg_match('/^[A-Z0-9]{3,16}$/', $t) !== 1) {
        return null;
    }
    if (!preg_match('/[A-Z]/', $t) || !preg_match('/\d/', $t)) {
        return null;
    }

    return $t;
}

function womgo_trip_com_flight_status_url(string $flightNumber): string
{
    $norm = womgo_normalize_flight_number($flightNumber);
    if ($norm === null) {
        return '';
    }

    return 'https://www.flightaware.com/';
}

function womgo_google_wallet_app_url(): string
{
    return 'https://www.android.com/payapp/';
}

/**
 * Parse a 1–5 star rating from form input. Empty / 0 means unrated (null).
 */
function womgo_parse_rating(mixed $raw): ?int
{
    if ($raw === null || $raw === '') {
        return null;
    }
    $n = (int) $raw;
    if ($n < 1 || $n > 5) {
        return null;
    }

    return $n;
}

/**
 * HTML for displaying a 1–5 star rating (filled ★ / empty ☆).
 */
function womgo_star_rating_markup(?int $rating, bool $compact = false): string
{
    if ($rating === null) {
        return '';
    }
    $rating = max(1, min(5, $rating));
    $cls = 'star-rating' . ($compact ? ' star-rating--compact' : '');
    $html = '<span class="' . $cls . '" role="img" aria-label="' . $rating . ' out of 5 stars">';
    for ($i = 1; $i <= 5; $i++) {
        $on = $i <= $rating;
        $html .= '<span class="star' . ($on ? ' star--on' : ' star--off') . '" aria-hidden="true">'
            . ($on ? '★' : '☆') . '</span>';
    }

    return $html . '</span>';
}
