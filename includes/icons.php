<?php

declare(strict_types=1);

/**
 * Inline SVG from self-hosted Lucide icons (ISC) in assets/icons/.
 *
 * @see https://lucide.dev
 * @see assets/icons/LICENSE
 */
function womgo_icon_svg(string $name, int $size = 14): string
{
    static $cache = [];
    $key = $name . ':' . $size;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $safe = preg_replace('/[^a-z0-9-]/', '', $name) ?? '';
    if ($safe === '' || $safe !== $name) {
        $cache[$key] = '';

        return '';
    }

    $path = dirname(__DIR__) . '/assets/icons/' . $safe . '.svg';
    if (!is_readable($path)) {
        $cache[$key] = '';

        return '';
    }

    $raw = (string) file_get_contents($path);
    $raw = preg_replace('/<!--.*?-->/s', '', $raw) ?? $raw;
    $raw = preg_replace('/\sclass="[^"]*"/', '', $raw) ?? $raw;
    $raw = preg_replace('/\s(width|height)="[^"]*"/', '', $raw) ?? $raw;
    $raw = trim($raw);

    if (!preg_match('/<svg\b/i', $raw)) {
        $cache[$key] = '';

        return '';
    }

    $svg = preg_replace('/<svg\b/i', '<svg width="' . $size . '" height="' . $size . '"', $raw, 1);
    $cache[$key] = is_string($svg) ? trim($svg) : $raw;

    return $cache[$key];
}

/**
 * Full womgo wordmark image (assets/icons/womgo.png).
 *
 * @param 'auth'|'header' $context
 */
function womgo_brand_logo_html(string $context = 'header'): string
{
    $class = $context === 'auth' ? 'auth-brand-logo-img' : 'site-brand-logo-img';
    $height = $context === 'auth' ? 44 : 32;
    $width = (int) round($height * 316 / 301);

    $src = function_exists('womgo_asset_href')
        ? womgo_asset_href('assets/icons/womgo.png')
        : (function_exists('womgo_web_href') ? womgo_web_href('assets/icons/womgo.png') : 'assets/icons/womgo.png');

    return '<img src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="womgo" class="' . $class . '"'
        . ' width="' . $width . '" height="' . $height . '" decoding="async">';
}

/**
 * “wom” + “go” wordmark with brand colors.
 *
 * @param 'auth'|'header' $context
 */
function womgo_brand_wordmark_html(string $context = 'header'): string
{
    $class = 'brand-wordmark brand-wordmark--' . ($context === 'auth' ? 'auth' : 'header');

    return '<span class="' . $class . '">'
        . '<span class="brand-wordmark-wom">wom</span>'
        . '<span class="brand-wordmark-go">go</span>'
        . '</span>';
}

/**
 * Logo image + colored “womgo” wordmark.
 *
 * @param 'auth'|'header' $context
 */
function womgo_brand_lockup_html(string $context = 'header'): string
{
    return womgo_brand_logo_html($context) . womgo_brand_wordmark_html($context);
}

/**
 * Browser tab favicons (assets/icons/).
 */
function womgo_render_favicon_links(): void
{
    $asset = function_exists('womgo_asset_href')
        ? static fn (string $p): string => womgo_asset_href($p)
        : (function_exists('womgo_web_href') ? static fn (string $p): string => womgo_web_href($p) : static fn (string $p): string => $p);
    echo '<link rel="icon" href="' . htmlspecialchars($asset('assets/icons/favicon.ico'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" sizes="any">' . "\n";
    echo '<link rel="icon" type="image/png" sizes="32x32" href="' . htmlspecialchars($asset('assets/icons/favicon-32x32.png'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . "\n";
    echo '<link rel="icon" type="image/png" sizes="16x16" href="' . htmlspecialchars($asset('assets/icons/favicon-16x16.png'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . "\n";
    womgo_render_home_screen_icon_links();
}

/**
 * Icons used when the site is added to a phone home screen (assets/icons/).
 */
function womgo_render_home_screen_icon_links(): void
{
    $asset = function_exists('womgo_asset_href')
        ? static fn (string $p): string => womgo_asset_href($p)
        : (function_exists('womgo_web_href') ? static fn (string $p): string => womgo_web_href($p) : static fn (string $p): string => $p);
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<link rel="apple-touch-icon" href="' . $h($asset('assets/icons/apple-touch-icon.png')) . '">' . "\n";
    echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
    echo '<meta name="apple-mobile-web-app-title" content="womgo">' . "\n";
    echo '<meta name="application-name" content="womgo">' . "\n";
    echo '<link rel="manifest" href="' . $h($asset('assets/icons/site.webmanifest.php')) . '">' . "\n";
}
