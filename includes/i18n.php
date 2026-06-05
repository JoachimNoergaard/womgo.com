<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';

/**
 * Supported interface languages, keyed by locale code with their native label.
 *
 * @return array<string,string>
 */
function womgo_supported_locales(): array
{
    return [
        'en' => 'English',
        'da' => 'Dansk',
    ];
}

function womgo_default_locale(): string
{
    return 'en';
}

/** Flag emoji representing a locale (for the language selector). */
function womgo_locale_flag(string $code): string
{
    $flags = [
        'en' => '🇬🇧',
        'da' => '🇩🇰',
    ];

    return $flags[$code] ?? '';
}

function womgo_locale_cookie_name(): string
{
    return 'womgo_lang';
}

/**
 * Resolve the active locale once per request: an explicit ?lang= switch wins,
 * then a previously stored cookie, otherwise the Accept-Language header, and
 * finally the default. The result is cached for the rest of the request.
 */
function womgo_resolve_locale(): string
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $supported = womgo_supported_locales();

    // 1. Explicit ?lang= switch (init.php also persists it and redirects).
    $requested = $_GET['lang'] ?? null;
    if (is_string($requested) && isset($supported[$requested])) {
        womgo_set_locale_cookie($requested);
        $resolved = $requested;

        return $resolved;
    }

    // 2. A signed-in user's saved preference (authoritative across devices).
    $stored = womgo_user_stored_locale();
    if ($stored !== null && isset($supported[$stored])) {
        $resolved = $stored;

        return $resolved;
    }

    // 3. Cookie set on this device.
    $cookie = $_COOKIE[womgo_locale_cookie_name()] ?? null;
    if (is_string($cookie) && isset($supported[$cookie])) {
        $resolved = $cookie;

        return $resolved;
    }

    // 4. No choice made yet: English, unless the device's language is Danish.
    $resolved = womgo_locale_from_accept_language($supported);

    return $resolved;
}

/**
 * The interface language saved on the signed-in user's account, or null when
 * not signed in / not set / the column hasn't been migrated yet.
 */
function womgo_user_stored_locale(): ?string
{
    if (PHP_SAPI === 'cli' || womgo_current_user_id() === null) {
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
    $loc = $row['locale'] ?? null;

    return is_string($loc) && $loc !== '' ? $loc : null;
}

/**
 * The saved interface language for any user id (not just the current one), or
 * null if not set / unavailable. Used to localise transactional emails sent to
 * a specific account (e.g. sign-in links) regardless of the request locale.
 */
function womgo_user_locale_for_id(PDO $pdo, string $userId): ?string
{
    try {
        if (!womgo_db_has_column($pdo, 'users', 'locale')) {
            return null;
        }
        $st = $pdo->prepare('SELECT locale FROM users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $loc = $st->fetchColumn();

        return is_string($loc) && isset(womgo_supported_locales()[$loc]) ? $loc : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Save the chosen language to the signed-in user's account (best effort).
 */
function womgo_persist_user_locale(string $locale): void
{
    if (PHP_SAPI === 'cli' || womgo_current_user_id() === null) {
        return;
    }
    if (!isset(womgo_supported_locales()[$locale])) {
        return;
    }
    try {
        $pdo = womgo_pdo();
        // Auto-add the column on databases created before it existed, so the
        // preference can actually be saved instead of silently dropped.
        if (!womgo_db_add_column_if_missing($pdo, 'users', 'locale', 'VARCHAR(8) NULL DEFAULT NULL AFTER email')) {
            return;
        }
        $st = $pdo->prepare('UPDATE users SET locale = ? WHERE id = ?');
        $st->execute([$locale, womgo_current_user_id()]);
        if (isset($GLOBALS['womgo_cached_user_row']) && is_array($GLOBALS['womgo_cached_user_row'])) {
            $GLOBALS['womgo_cached_user_row']['locale'] = $locale;
        }
    } catch (PDOException $e) {
        // DB unavailable or no ALTER privilege; the cookie still carries the choice.
    }
}

/**
 * @param array<string,string> $supported
 */
/**
 * Default language for a visitor who hasn't chosen one: English, unless the
 * device's most-preferred language (from Accept-Language) is Danish.
 */
function womgo_locale_from_accept_language(array $supported): string
{
    $header = (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    if ($header === '') {
        return womgo_default_locale();
    }

    // Find the highest-priority language the device asks for (top q-value, ties
    // broken by the order they appear). Only its primary subtag matters.
    $bestCode = null;
    $bestQ = -1.0;
    foreach (explode(',', $header) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $bits = explode(';', $part);
        $code = strtolower(trim($bits[0]));
        if ($code === '') {
            continue;
        }
        $q = 1.0;
        foreach (array_slice($bits, 1) as $bit) {
            $bit = trim($bit);
            if (stripos($bit, 'q=') === 0) {
                $q = (float) substr($bit, 2);
            }
        }
        if ($q > $bestQ) {
            $bestQ = $q;
            $bestCode = $code;
        }
    }

    if ($bestCode !== null && substr($bestCode, 0, 2) === 'da' && isset($supported['da'])) {
        return 'da';
    }

    return womgo_default_locale();
}

function womgo_set_locale_cookie(string $locale): void
{
    $_COOKIE[womgo_locale_cookie_name()] = $locale;
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(womgo_locale_cookie_name(), $locale, [
        'expires' => time() + 86400 * 365,
        'path' => '/',
        'secure' => womgo_session_https_only_cookie(),
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}

function womgo_locale(): string
{
    return womgo_resolve_locale();
}

/**
 * BCP-47 language tag to put on native <input type="date"> elements so the
 * browser renders its placeholder (e.g. dd/mm/yyyy) in the right language.
 * Danish renders the year segment as "åååå"; we pin English to en-GB so it
 * stays day/month/year regardless of the visitor's browser locale.
 */
function womgo_date_input_lang(?string $locale = null): string
{
    $locale = $locale ?? womgo_locale();
    return $locale === 'da' ? 'da' : 'en-GB';
}

/**
 * Short weekday (index 0=Sunday..6=Saturday) and month (index 0=Jan..11=Dec)
 * names for a locale, used to format dates without relying on the intl ext.
 *
 * @return array{days: array<int,string>, months: array<int,string>}
 */
function womgo_date_short_names(string $locale): array
{
    $data = [
        'da' => [
            'days' => ['søn', 'man', 'tir', 'ons', 'tor', 'fre', 'lør'],
            'months' => ['jan.', 'feb.', 'mar.', 'apr.', 'maj', 'jun.', 'jul.', 'aug.', 'sep.', 'okt.', 'nov.', 'dec.'],
        ],
    ];

    return $data[$locale] ?? [
        'days' => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
        'months' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    ];
}

/**
 * Build a URL that switches to the given locale, preserving the current page
 * and query string.
 */
function womgo_locale_switch_url(string $locale): string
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
    $query['lang'] = $locale;

    return $path . '?' . http_build_query($query);
}

/**
 * Translate a key for the active locale. Missing keys fall back to the default
 * locale, then to the key itself. Optional {placeholder} tokens are replaced.
 *
 * @param array<string,string|int> $params
 */
function womgo_t(string $key, array $params = []): string
{
    $all = womgo_translations();
    $locale = womgo_locale();
    $str = $all[$locale][$key]
        ?? $all[womgo_default_locale()][$key]
        ?? $key;

    if ($params !== []) {
        foreach ($params as $name => $value) {
            $str = str_replace('{' . $name . '}', (string) $value, $str);
        }
    }

    return $str;
}

/** Escaped translation, convenience for direct HTML output. */
function womgo_te(string $key, array $params = []): string
{
    return womgo_h(womgo_t($key, $params));
}

/**
 * Translate a key for an explicit locale (e.g. the recipient's saved language
 * in a CLI/cron context where there is no request locale). Falls back to the
 * default locale, then the key itself.
 *
 * @param array<string,string|int> $params
 */
function womgo_t_locale(string $locale, string $key, array $params = []): string
{
    $all = womgo_translations();
    if (!isset($all[$locale])) {
        $locale = womgo_default_locale();
    }
    $str = $all[$locale][$key]
        ?? $all[womgo_default_locale()][$key]
        ?? $key;

    if ($params !== []) {
        foreach ($params as $name => $value) {
            $str = str_replace('{' . $name . '}', (string) $value, $str);
        }
    }

    return $str;
}

/**
 * All translation strings, keyed by locale then by message key.
 *
 * @return array<string,array<string,string>>
 */
function womgo_translations(): array
{
    static $t = null;
    if ($t !== null) {
        return $t;
    }

    $t = [
        'en' => [
            // Header / navigation
            'nav.packing_lists' => 'Packing lists',
            'nav.about' => 'About',
            'nav.sign_in' => 'Sign in',
            'nav.create_account' => 'Create account',
            'nav.account' => 'Account',
            'nav.menu' => 'Menu',
            'nav.language' => 'Language',
            'account.sign_out' => 'Sign out',
            'common.close' => 'Close',
            'common.add' => '+ Add',
            'common.save' => 'Save',
            'common.cancel' => 'Cancel',
            'common.edit' => 'Edit',
            'common.done' => 'Done',
            'common.remove' => 'Remove',
            'common.rename' => 'Rename',
            'common.search' => 'Search',
            'common.back' => 'Back',
            'footer.tagline' => 'womgo · plan and share your trips with others',

            // Login page
            'login.title' => 'Sign in — womgo',
            'login.cancelled' => 'Sign-in cancelled — you can try again with a different email.',
            'login.err_email' => 'Please enter a valid email address.',
            'login.err_no_account' => 'We don\'t have an account for that email yet.',
            'login.err_send' => 'Could not send the email: {error}',
            'login.err_token' => 'Could not save the sign-in token — please try again.',
            'login.err_link_expired' => 'That sign-in link has expired — please request a new one below.',
            'login.err_link_used' => 'That sign-in link has already been used.',
            'login.err_link_invalid' => 'That sign-in link is not valid.',
            'login.err_link_conflict' => 'That email is already linked to another account.',
            'login.check_email' => 'Check your email',
            'login.sent_to' => 'We sent a sign-in link to {email}. Open it on your phone or any device — keep this page open on your computer and we\'ll sign you in here automatically.',
            'login.waiting' => 'Waiting for you to open the link…',
            'login.clicked' => 'I\'ve clicked the link',
            'login.not_seen' => 'We haven\'t seen the link being opened yet. Open the email and click the button, then try again.',
            'login.expires' => 'The link expires after {minutes} minutes. Didn\'t get the email? Check spam, or {link}.',
            'login.try_again' => 'try again',
            'login.use_different' => 'Use a different email',
            'login.heading' => 'Sign in to plan your next trip',
            'login.subtitle' => 'Enter your email and we\'ll send you a sign-in link.',
            'login.email_label' => 'Email address',
            'login.keep_signed_in' => 'Keep me signed in on this device',
            'login.no_account_for' => 'No account for {email} yet.',
            'login.create_with_email' => 'Create account with this email',
            'login.send_link' => 'Send me a sign-in link',
            'login.new_here' => 'New to womgo? {link}.',
            'login.create_account' => 'Create an account',

            // Transactional emails (sign-in link + account confirmation)
            'email.signin_subject' => 'Sign in to womgo',
            'email.confirm_subject' => 'Welcome to womgo — confirm your email',
            'email.greeting_named' => 'Hi {name},',
            'email.greeting' => 'Hi,',
            'email.signin_body' => 'Click the button below to sign in to {app} and pick up where you left off.',
            'email.signin_button' => 'Sign in to womgo',
            'email.signin_plain_intro' => 'Click the link below to sign in to womgo:',
            'email.confirm_body' => 'Welcome to {app}! Confirm your email below to finish setting up your account and start planning trips.',
            'email.confirm_button' => 'Confirm my email',
            'email.confirm_plain_intro' => 'Welcome to womgo. Confirm your email by opening this link:',
            'email.copy_link' => 'Or copy this link into your browser:',
            'email.expires_line' => 'This link expires in {minutes} minutes.',
            'email.ignore_line' => 'If you did not request it, you can safely ignore this email.',

            // Trips landing page
            'trips.heading' => 'Your trips',
            'trips.welcome' => 'Welcome back{name}. Pick up where you left off or start something new.',
            'trips.new_trip' => '+ New trip',
            'trips.empty_title' => 'No trips yet',
            'trips.empty_body' => 'Start planning your next adventure — a weekend break, a long road trip, a city escape.',
            'trips.empty_cta' => 'Plan my first trip',
            'trips.destination_tbd' => 'Destination to be decided',
            'trips.shared' => 'Shared',
            'trips.dreams_title' => 'Just dreaming',
            'trips.section_trips' => 'Trips',
            'trips.new_trip_title' => 'Start a new trip',
            'trips.new_trip_manual' => 'Plan it myself',
            'trips.new_trip_manual_desc' => 'Set up the trip and add everything by hand.',
            'trips.new_trip_ai' => 'Get help from my own AI assistant',
            'trips.new_trip_ai_desc' => 'Answer a few questions and get a ready-made prompt for ChatGPT, Claude or Gemini.',
            'dur.h_m' => '{h} h {m} min',
            'dur.hour_one' => '1 hour',
            'dur.hour_many' => '{h} hours',
            'dur.min_one' => '1 min',
            'dur.min_many' => '{m} min',
            'stay.one_night' => 'for 1 night',
            'stay.many_nights' => 'for {n} nights until {date}',
            'stay.until' => 'until {date}',
            'date.tbd' => 'Dates to be decided',
            'date.from' => 'From {date}',
            'date.until' => 'Until {date}',

            // Item type labels
            'type.transport' => 'Transport',
            'type.accommodation' => 'Accommodation',
            'type.restaurant' => 'Eat and drink',
            'type.activity' => 'Activity',
            'type.other' => 'Other',

            // Trip page
            'trip.not_found' => 'Trip not found.',
            'trip.image_alt' => 'Trip image',
            'trip.issues_show' => 'Trip issues — show details',
            'trip.map_show_edit' => 'Show or edit map',
            'trip.map_show' => 'Show map',
            'trip.edit_trip' => 'Edit trip',
            'trip.issues_title' => 'Trip issues',
            'trip.missing_accommodation' => 'Missing accommodation',
            'trip.ignore' => 'Ignore',
            'trip.schedule_overlaps' => 'Schedule overlaps',
            'trip.empty_title' => 'Nothing planned yet',
            'trip.empty_body' => "Add the first thing you'd like to do — a flight, a restaurant, a museum, anything.",
            'trip.drag_reorder' => 'Drag to reorder',
            'trip.show_on_map' => 'Show on map',
            'trip.edit_item' => 'Edit item',
            'trip.open_link' => 'Open link',
            'trip.open_in_maps' => 'Open in Google Maps',
            'trip.open_website' => 'Open website',
            'trip.attachments' => 'Attachments:',
            'trip.open_in_wallet' => 'Open in Google Wallet',
            'trip.open_attachment' => 'Open attachment: {name}',
            'trip.rate_this_item' => 'Rate this — {title}',
            'trip.rate_one_star' => 'Rate 1 star',
            'trip.rate_n_stars' => 'Rate {n} stars',
            'trip.filter_by_type' => 'Filter by item type',
            'trip.filter_empty' => 'No items match the selected types.',
            'trip.show_past_one' => 'Show 1 past day',
            'trip.show_past_many' => 'Show {n} past days',
            'trip.unscheduled' => 'Unscheduled',
            'trip.plan_with_ai' => 'Let AI help you plan the trip',
            'trip.notes_tips' => 'Notes & tips',
            'trip.notes_empty' => 'Add practical tips and reminders for everyone on this trip.',
            'trip.notes_placeholder' => 'Packing lists, local tips, emergency contacts, things to remember…',
            'trip.remove_file_confirm' => 'Remove this file?',
            'trip.attach_files' => 'Attach files',
            'trip.attach_hint' => 'Add any file type (PDFs, maps, tickets, images, etc.) to share with everyone on the trip.',
            'trip.file_selected_one' => '1 file selected',
            'trip.file_selected_many' => '{n} files selected',
            'trip.choose_files' => 'Choose files',
            'trip.no_files' => 'No files chosen',
            'trip.rename_file' => 'Rename file',
            'trip.rate_this' => 'Rate this',
            'trip.star_rating' => 'Star rating',
            'trip.star_one' => '1 star',
            'trip.star_many' => '{n} stars',
            'trip.review_notes' => 'Review notes',
            'trip.review_placeholder' => 'Short and sweet — what stood out?',
            'trip.review_counter_suffix' => 'keep it short and sweet',
            'trip.address_location' => 'Address / location',
            'trip.address_placeholder' => 'Address, neighborhood, or a place name',
            'trip.address_hint' => 'Adding the address makes it easier for others to find the best (and avoid the worst) spots.',
            'trip.remove_rating' => 'Remove rating',
            'trip.could_not_save' => 'Could not save. Please try again.',
            'trip.pick_rating' => 'Pick a star rating first.',
            'trip.map_title' => 'Trip map',
            'trip.map_edit' => 'Edit map',
            'trip.map_done_editing' => 'Done editing map',
            'trip.map_search_placeholder' => 'Search for a place or address…',
            'trip.map_edit_hint' => 'Search, or press and hold the map to drop a pointer. Drag a pointer to move it, or click it to add a label, link an itinerary item, or remove it.',
            'trip.map_no_pointers' => 'No pointers yet',
            'trip.map_one_pointer' => '1 pointer',
            'trip.map_many_pointers' => '{n} pointers',
            'trip.map_saved_suffix' => 'Saved',
            'trip.map_error_suffix' => 'Could not save',
            'trip.map_open_in_itinerary' => 'Open in itinerary',
            'trip.map_link_item_option' => '— Link to an itinerary item —',
            'trip.map_add_items_first' => 'Add itinerary items first to link them here.',
            'trip.map_label_placeholder' => 'Label (optional)',
            'trip.map_no_places' => 'No places found.',

            // Trip edit page
            'tripedit.page_title_edit' => 'Edit trip — womgo',
            'tripedit.page_title_new' => 'New trip — womgo',
            'tripedit.back' => 'Back',
            'tripedit.heading_edit' => 'Edit trip',
            'tripedit.heading_new' => 'New trip',
            'tripedit.name' => 'Trip name',
            'tripedit.name_ph' => 'e.g. Lisbon weekend, Tokyo 2026',
            'tripedit.image' => 'Trip image',
            'tripedit.change_image' => 'Change image',
            'tripedit.remove_image' => 'Remove image',
            'tripedit.choose_image' => 'Choose image',
            'tripedit.no_file' => 'No file chosen',
            'tripedit.image_hint' => 'JPG, PNG, WebP, etc. Images wider than 1024px are scaled down automatically.',
            'tripedit.destination' => 'Destination',
            'tripedit.destination_ph' => 'City, country, or anywhere',
            'tripedit.start_date' => 'Start date',
            'tripedit.end_date' => 'End date',
            'tripedit.no_dates' => 'No dates yet, just dreaming',
            'tripedit.description' => 'Description',
            'tripedit.description_ph' => 'Travel partners, packing reminders, anything you want to remember',
            'tripedit.custom_links' => 'Custom links',
            'tripedit.custom_links_hint' => 'Add up to two optional buttons in the trip header.',
            'tripedit.link1_name' => 'Link 1: Name',
            'tripedit.link1_name_ph' => 'e.g. Photo album',
            'tripedit.url' => 'URL',
            'tripedit.link2_name' => 'Link 2: Name',
            'tripedit.link2_name_ph' => 'e.g. Expense sharing',
            'tripedit.add_another_link' => 'Add another custom link',
            'tripedit.add_link' => 'Add custom link',
            'tripedit.save_changes' => 'Save changes',
            'tripedit.create_trip' => 'Create trip',
            'tripedit.share_title' => 'Share this trip',
            'tripedit.share_hint' => 'Anyone with this link can view the itinerary. Participants can edit and invite others.',
            'tripedit.share_link_label' => 'Trip share link',
            'tripedit.copy_link' => 'Copy link',
            'tripedit.copied' => 'Copied',
            'tripedit.participants' => 'Participants',
            'tripedit.participants_hint1' => 'Invite someone by email. If they do not have a womgo account yet, the trip will show up for them when they sign up.',
            'tripedit.participants_hint2' => 'Participants will receive an email the day before each day with items on the itinerary to be reminded of what to do the next day.',
            'tripedit.pending' => 'Pending',
            'tripedit.no_participants' => 'No participants yet.',
            'tripedit.add_participant' => 'Add participant',
            'tripedit.email' => 'Email address',
            'tripedit.invite' => 'Invite',
            'tripedit.participant' => 'Participant',
            'tripedit.notif_choose' => 'Choose whether {who} receives the daily reminder email the evening before each day that has planned items.',
            'tripedit.this_participant' => 'this participant',
            'tripedit.notif_in_title' => 'Receive tomorrow’s plan emails',
            'tripedit.notif_in_desc' => 'A reminder the evening before each day with items.',
            'tripedit.notif_out_title' => 'Don’t send these emails',
            'tripedit.notif_out_desc' => 'Can be turned back on here at any time.',
            'tripedit.save_notifications' => 'Save notifications',
            'tripedit.remove_participant' => 'Remove participant',
            'tripedit.trip_owner' => 'Trip owner',
            'tripedit.invitation_pending' => 'Invitation pending',
            'tripedit.confirm_remove_invite' => 'Remove {name} invitation?',
            'tripedit.confirm_remove_member' => 'Remove {name} as a participant?',
            'tripedit.danger_zone' => 'Danger zone',
            'tripedit.danger_hint' => "Deleting a trip also removes all its planned items. This can't be undone.",
            'tripedit.confirm_delete' => 'Delete “{name}” and all its plans?',
            'tripedit.delete_trip' => 'Delete this trip',
            'tripedit.invite_saved' => 'Invitation saved. The trip will appear in their list when they sign up for womgo.',
            'tripedit.member_added' => 'Participant added. They will see this trip in their trip list.',
            'tripedit.member_removed' => 'Participant removed.',
            'tripedit.invite_removed' => 'Invitation removed.',
            'tripedit.err_name' => 'Please give the trip a name.',
            'tripedit.err_start' => 'Start date is not a valid date.',
            'tripedit.err_end' => 'End date is not a valid date.',
            'tripedit.err_end_before' => "End date can't be before the start date.",
            'tripedit.err_image' => 'Could not upload the image.',
            'tripedit.custom_link_1' => 'Custom link 1',
            'tripedit.custom_link_2' => 'Custom link 2',
            'tripedit.link_err_both' => '{which} needs both a name and a URL, or leave both empty.',
            'tripedit.link_err_url' => '{which} must be a valid http or https URL.',

            // About page
            'about.title' => 'About — womgo',
            'about.point1' => '<strong>wom</strong>go means <em>word of mouth</em> — and then <em>go</em>.',
            'about.point2' => 'With the help from people you trust, we make it easy to plan a trip and find the best and right things to do.',
            'about.point3' => 'Later we will connect you with ratings from your friends and their recommendations — information you can trust, and which cannot be tampered with.',
            'about.point4' => 'Womgo is your friend all the way from planning, while traveling and to keep your memories alive.',
            'about.point5' => 'Independent always and free for now.',

            // Packing lists
            'packing.title_lists' => 'Packing lists — womgo',
            'packing.subtitle' => 'Build reusable checklists with sections and items, and tick things off as you pack.',
            'packing.new_list' => '+ New list',
            'packing.empty_title' => 'No packing lists yet',
            'packing.empty_body' => 'Create a list for your next trip — group items into sections like “Clothes”, “Toiletries” or “Documents”.',
            'packing.empty_cta' => 'Create my first list',
            'packing.sections_one' => '{n} section',
            'packing.sections_many' => '{n} sections',
            'packing.packed' => '{done}/{total} packed',
            'packing.copy_list' => 'Copy list',
            'packing.delete_list' => 'Delete list',
            'packing.confirm_delete_list' => 'Delete the list “{name}” and all its items?',
            'packing.new_list_title' => 'New packing list',
            'packing.list_name' => 'List name',
            'packing.list_name_ph' => 'e.g. Summer holiday',
            'packing.create_list' => 'Create list',
            'packing.err_name' => 'Give your packing list a name.',
            'packing.err_create' => 'Could not create the list. Please try again.',
            'packing.title_detail' => '{name} — Packing list — womgo',
            'packing.rename_list' => 'Rename list',
            'packing.readonly_note' => 'Shared list — view only',
            'packing.copy_link' => 'Copy link',
            'packing.copy_link_title' => 'Copy link to this list',
            'packing.copy_to_my_lists' => 'Copy to my lists',
            'packing.collapse_section' => 'Collapse section',
            'packing.expand_section' => 'Expand section',
            'packing.edit_section' => 'Edit section',
            'packing.drag_section' => 'Drag to reorder section',
            'packing.edit_item' => 'Edit item',
            'packing.delete_item' => 'Delete item',
            'packing.add_item_ph' => 'Add an item…',
            'packing.add' => 'Add',
            'packing.empty_sections' => 'No sections yet. Add your first one below — for example “Clothes” or “Documents”.',
            'packing.empty_list' => 'This list is empty.',
            'packing.add_section_ph' => 'Add a section…',
            'packing.add_section' => 'Add section',
            'packing.checked_off' => 'Checked off',
            'packing.confirm_reset' => 'Uncheck all items in this list?',
            'packing.reset_all' => 'Reset all',
            'packing.rename' => 'Rename',
            'packing.name' => 'Name',
            'packing.delete_section' => 'Delete section',
            'packing.confirm_delete_section' => 'Delete section “{name}” and its items?',
            'packing.copied' => 'Copied',
            'packing.copy_this_link' => 'Copy this link',

            // Tomorrow's plan digest email
            'digest.subject' => 'Tomorrow: {trip} — {date}',
            'digest.greeting_named' => 'Hi {name},',
            'digest.greeting' => 'Hi,',
            'digest.intro' => 'Here is what is planned for tomorrow:',
            'digest.intro_plain' => 'Here is what is planned on {trip}:',
            'digest.view_full_trip' => 'View the full trip:',
            'digest.footer_reason' => 'You receive this because you are a participant on this trip.',
            'digest.unsubscribe' => 'Unsubscribe from tomorrow’s plan emails for this trip',

            // Register page
            'register.title' => 'Create your womgo account',
            'register.err_name' => 'Please enter your name.',
            'register.err_email' => 'Please enter a valid email address.',
            'register.err_send' => 'Could not send the email: {error}',
            'register.err_save_account' => 'Could not save your account — please try again.',
            'register.err_save_registration' => 'Could not save your registration — please try again.',
            'register.email_prefilled' => 'Create your account below — we’ve filled in your email.',
            'register.check_email_title' => 'Check your email',
            'register.check_email_body' => 'We sent a confirmation link to {email}. Open it on your phone or any device — keep this page open on your computer and we’ll finish signing you in here automatically.',
            'register.waiting' => 'Waiting for you to open the link…',
            'register.clicked_link' => 'I’ve clicked the link',
            'register.not_seen_yet' => 'We haven’t seen the link being opened yet. Open the email and click the button, then try again.',
            'register.link_expires' => 'The link expires after {minutes} minutes. Didn’t get the email? Check spam, or {link}.',
            'register.try_again' => 'try again',
            'register.use_different' => 'Use different details',
            'register.intro' => 'Tell us your name and email — we’ll send a link to confirm.',
            'register.your_name' => 'Your name',
            'register.name_ph' => 'e.g. Alex Traveler',
            'register.email' => 'Email address',
            'register.keep_signed_in' => 'Keep me signed in on this device',
            'register.send_link' => 'Send me a confirmation link',
            'register.have_account' => 'Already have an account? {link}.',

            // Plan with AI page
            'planai.title' => 'Let AI help you plan the trip — womgo',
            'planai.subtitle' => 'Ask your favourite AI assistant (ChatGPT, Claude, Gemini, …) <br/>to suggest things to do and places to sleep and eat, then import its answer into your trip.',
            'planai.step1' => 'Copy the prompt below — tweak it first if you like.',
            'planai.step2' => 'Paste it into your favourite AI assistant and let it reply.',
            'planai.step3' => 'Copy the JSON it returns and {link}.',
            'planai.step3_link' => 'import it into your trip',
            'planai.suggested_prompt' => 'Suggested prompt',
            'planai.copy_prompt' => 'Copy prompt',
            'planai.go_to_import' => 'Go to import',
            'planai.hint' => 'The prompt points the AI at a plain-text {link} that tells it exactly how to structure its answer for importing.',
            'planai.hint_link' => 'data format file',
            'planai.copied' => 'Copied!',
            'planai.prompt_intro' => "I'm planning a trip and I'd like your help putting together an itinerary.",
            'planai.prompt_trip' => 'Trip: {name}',
            'planai.prompt_dates' => 'Dates: {dates}',
            'planai.prompt_dates_to' => 'to',
            'planai.prompt_trip_page' => 'Trip page (open it for more details): {url}',
            'planai.prompt_please_suggest' => 'Please suggest:',
            'planai.prompt_things' => '- Things to do (sightseeing, activities, day trips)',
            'planai.prompt_sleep' => '- Places to sleep (accommodation)',
            'planai.prompt_eat' => '- Places to eat and drink (restaurants, cafes, bars)',
            'planai.prompt_json' => 'Return your suggestions as JSON that exactly follows the import format described in this file:',
            'planai.prompt_only_json' => 'Return only the JSON (no extra commentary) so I can paste it straight into womgo.',
            'planai.prompt_language' => 'Write all text in your response (titles, locations, notes) in English.',
            'planai.prompt_destination' => 'Where I want to go: {dest}',
            'planai.prompt_duration' => 'Trip length: {duration}',
            'planai.prompt_desc' => 'About the trip: {desc}',
            // Questionnaire (new trip → AI)
            'planai.q_title' => 'Plan a trip with AI — womgo',
            'planai.q_heading' => 'Plan a trip with AI',
            'planai.q_subtitle' => 'Tell us a little about the trip and we’ll build a prompt you can hand to your favourite AI assistant.',
            'planai.q_dest' => 'Where would you like to go?',
            'planai.q_dest_ph' => 'e.g. Lisbon, the Amalfi Coast, a road trip through Scotland',
            'planai.q_dates' => 'Possible dates',
            'planai.q_dates_hint' => 'Add dates if you know them — otherwise give a rough length below.',
            'planai.q_start' => 'From',
            'planai.q_end' => 'To',
            'planai.q_or' => 'or',
            'planai.q_duration' => 'How long is the trip?',
            'planai.q_duration_ph' => 'e.g. a long weekend, 5 days, two weeks',
            'planai.q_desc' => 'Describe the trip',
            'planai.q_desc_ph' => 'Who’s travelling, what you’re into (food, hiking, museums, nightlife), budget, pace…',
            'planai.q_submit' => 'Build my prompt',
            'planai.q_err_dest' => 'Please tell us where you’d like to go.',

            // Import itinerary page
            'import.title' => 'Import itinerary items — womgo',
            'import.heading' => 'Import itinerary items',
            'import.subtitle_trip' => 'Add items to {name} from a structured list. <br/> Ask your AI assistant to use the data format described on this page.',
            'import.subtitle_notrip' => 'The format below lets you (or an AI assistant) prepare a list of itinerary items to import into a trip.',
            'import.data_label' => 'Itinerary data (JSON)',
            'import.payload_ph' => 'Paste a JSON array of items here…',
            'import.preview_btn' => 'Preview',
            'import.preview_title' => 'Preview',
            'import.ready_summary' => '{valid} of {total} item(s) ready to import. Add them all, or pick individual suggestions.',
            'import.add' => 'Add',
            'import.adding' => 'Adding…',
            'import.added' => 'Added',
            'import.item_skipped' => 'Item {n} skipped',
            'import.import_all' => 'Import all {n} item(s)',
            'import.signin_needed' => 'Sign in as a participant of this trip to import items.',
            'import.edit_needed' => 'You need edit access to this trip to import items. Ask the trip owner to add you as a participant.',
            'import.could_not_add' => 'Could not add that item.',
            'import.data_format' => 'Data format',
            'import.format_intro' => 'The import accepts a <strong>JSON array</strong> of itinerary items (or an object with an <code>items</code> array). Each item is an object with these fields:',
            'import.th_field' => 'Field',
            'import.th_required' => 'Required',
            'import.th_desc' => 'Description',
            'import.req_yes' => 'Yes',
            'import.req_no' => 'No',
            'import.req_transport' => 'Transport only',
            'import.desc_title' => 'Short name of the item.',
            'import.desc_type' => 'One of {list}. Defaults to <code>activity</code>.',
            'import.desc_date' => 'Day of the item as <code>YYYY-MM-DD</code>.',
            'import.desc_time' => 'Start time as <code>HH:MM</code> (24-hour).',
            'import.desc_end_date' => 'Check-out date for <code>accommodation</code> (<code>YYYY-MM-DD</code>).',
            'import.desc_duration' => 'Length in minutes (ignored for accommodation).',
            'import.desc_transport_mode' => 'One of {list}.',
            'import.desc_flight_number' => 'For flights, e.g. <code>DE6632</code>.',
            'import.desc_location' => 'Address or place name.',
            'import.desc_notes' => 'Free-text notes.',
            'import.example' => 'Example',
            'import.tip' => 'Tip for AI assistants: produce a JSON array that matches the fields above, using only the allowed <code>type</code> and <code>transport_mode</code> values, ISO dates (<code>YYYY-MM-DD</code>) and 24-hour times (<code>HH:MM</code>). Return only the JSON so it can be pasted directly into the import box.',
            'import.err_empty' => 'Paste some itinerary data first.',
            'import.err_json' => 'That is not valid JSON: {error}',
            'import.err_expected_array' => 'Expected a JSON array of items (or an object with an "items" array).',
            'import.err_too_many' => 'Too many items in one import (max 200).',
            'import.err_each_object' => 'Each item must be a JSON object.',
            'import.err_missing_title' => 'Missing "title".',
            'import.err_invalid_type' => 'Invalid "type" (allowed: {allowed}).',
            'import.err_invalid_date' => 'Invalid "date" (use YYYY-MM-DD).',
            'import.err_invalid_time' => 'Invalid "time" (use HH:MM, 24-hour).',
            'import.err_invalid_end_date' => 'Invalid "end_date" (use YYYY-MM-DD).',
            'import.err_end_before' => '"end_date" can\'t be before "date".',
            'import.err_transport_mode' => 'Transport items need a valid "transport_mode" (allowed: {allowed}).',
            'import.err_flight_number' => 'Invalid "flight_number" (e.g. DE6632).',
            'import.err_duration_number' => '"duration_minutes" must be a number.',
            'import.err_duration_range' => '"duration_minutes" is out of range.',
            'import.err_item_unavailable' => 'That item is no longer available.',

            // Digest unsubscribe page
            'unsub.title' => 'Unsubscribe — womgo',
            'unsub.err_save' => 'Could not save your preference. Please try again later.',
            'unsub.invalid_title' => 'Link not valid',
            'unsub.invalid_body' => 'This unsubscribe link is invalid or has expired.',
            'unsub.done_title' => 'Unsubscribed',
            'unsub.done_body' => 'You will no longer receive tomorrow’s plan emails for {name}.',
            'unsub.confirm_title' => 'Tomorrow’s plan emails',
            'unsub.confirm_body' => 'Stop receiving daily reminders about what is planned tomorrow on {name}?',
            'unsub.button' => 'Unsubscribe',

            // Itinerary item edit page
            'itemedit.not_found' => 'Itinerary item not found.',
            'itemedit.missing_id' => 'Missing trip or item id.',
            'itemedit.err_title' => 'Please give the itinerary item a title.',
            'itemedit.err_type' => 'Please choose a valid type.',
            'itemedit.err_date' => 'That date is not valid.',
            'itemedit.err_time' => 'That time is not valid.',
            'itemedit.err_mode' => 'Please choose a transport mode.',
            'itemedit.err_flight' => 'Flight number is not valid (e.g. DE6632).',
            'itemedit.err_website' => 'Website link is not valid (e.g. https://example.com).',
            'itemedit.err_end_date' => 'End date is not valid.',
            'itemedit.err_end_before' => "End date can't be before the check-in date.",
            'itemedit.err_duration' => 'Duration is not valid (use hours 0–999 and minutes 0–59).',
            'itemedit.title_edit' => 'Edit itinerary item',
            'itemedit.title_add' => 'Add to itinerary',
            'itemedit.for' => 'For {link}',
            'itemedit.field_title' => 'Title',
            'itemedit.title_ph' => 'e.g. Flight to Lisbon, Dinner at Belcanto',
            'itemedit.type' => 'Type',
            'itemedit.transport_mode' => 'Transport mode',
            'itemedit.choose' => 'Choose…',
            'itemedit.mode_own_car' => 'Own car',
            'itemedit.mode_flight' => 'Flight',
            'itemedit.mode_ferry' => 'Ferry',
            'itemedit.mode_train' => 'Train',
            'itemedit.mode_bicycle' => 'Bicycle',
            'itemedit.mode_rented_car' => 'Rented car',
            'itemedit.mode_taxi' => 'Taxi',
            'itemedit.mode_other' => 'Other',
            'itemedit.mode_hint' => 'Only required for transport items.',
            'itemedit.flight_number' => 'Flight number',
            'itemedit.flight_ph' => 'e.g. DE6632',
            'itemedit.flight_hint' => 'Optional. Shown as a link to flight status on the trip page.',
            'itemedit.date' => 'Date',
            'itemedit.checkin' => 'Check-in',
            'itemedit.time' => 'Time',
            'itemedit.end_date' => 'End date',
            'itemedit.duration' => 'Duration',
            'itemedit.optional' => '(optional)',
            'itemedit.hours' => 'Hours',
            'itemedit.minutes' => 'Minutes',
            'itemedit.duration_hint' => 'How long this takes — leave blank if not relevant.',
            'itemedit.location' => 'Location',
            'itemedit.location_ph' => 'Address, neighborhood, or simply a name',
            'itemedit.website' => 'Website',
            'itemedit.website_hint' => 'Optional — link to the place, booking page, or menu.',
            'itemedit.notes' => 'Your notes',
            'itemedit.notes_ph' => 'Booking reference, links, reminders...',
            'itemedit.attachments' => 'Attachments',
            'itemedit.in_wallet' => 'Ticket or voucher is in Google Wallet',
            'itemedit.confirm_remove_attachment' => 'Remove this attachment?',
            'itemedit.add_attachments' => 'Add attachments',
            'itemedit.upload_files' => 'Upload files',
            'itemedit.choose_files' => 'Choose files',
            'itemedit.no_files' => 'No files chosen',
            'itemedit.files_count' => '{n} files selected',
            'itemedit.attach_hint' => 'You can attach any file type (PDFs, tickets, images, etc.).',
            'itemedit.add_to_itinerary' => 'Add to itinerary',
            'itemedit.danger_title' => 'Remove from itinerary',
            'itemedit.danger_hint' => "Delete it from the trip's itinerary. This can't be undone.",
            'itemedit.confirm_delete' => 'Remove this item from the itinerary?',
            'itemedit.delete_btn' => 'Delete from itinerary',

            'setup.title' => 'Database setup needed',
            'setup.subtitle' => "It looks like the womgo tables haven't been created yet.",
        ],
        'da' => [
            // Header / navigation
            'nav.packing_lists' => 'Pakkelister',
            'nav.about' => 'Om',
            'nav.sign_in' => 'Log ind',
            'nav.create_account' => 'Opret konto',
            'nav.account' => 'Konto',
            'nav.menu' => 'Menu',
            'nav.language' => 'Sprog',
            'account.sign_out' => 'Log ud',
            'common.close' => 'Luk',
            'common.add' => '+ Tilføj',
            'common.save' => 'Gem',
            'common.cancel' => 'Annuller',
            'common.edit' => 'Rediger',
            'common.done' => 'Færdig',
            'common.remove' => 'Fjern',
            'common.rename' => 'Omdøb',
            'common.search' => 'Søg',
            'common.back' => 'Tilbage',
            'footer.tagline' => 'womgo · planlæg og del dine rejser med andre',

            // Login page
            'login.title' => 'Log ind — womgo',
            'login.cancelled' => 'Login annulleret — du kan prøve igen med en anden e-mail.',
            'login.err_email' => 'Indtast en gyldig e-mailadresse.',
            'login.err_no_account' => 'Vi har endnu ikke en konto for den e-mail.',
            'login.err_send' => 'Kunne ikke sende e-mailen: {error}',
            'login.err_token' => 'Kunne ikke gemme login-token — prøv igen.',
            'login.err_link_expired' => 'Det login-link er udløbet — anmod om et nyt nedenfor.',
            'login.err_link_used' => 'Det login-link er allerede blevet brugt.',
            'login.err_link_invalid' => 'Det login-link er ikke gyldigt.',
            'login.err_link_conflict' => 'Den e-mail er allerede knyttet til en anden konto.',
            'login.check_email' => 'Tjek din e-mail',
            'login.sent_to' => 'Vi har sendt et login-link til {email}. Åbn det på din telefon eller en anden enhed — hold denne side åben på din computer, så logger vi dig automatisk ind her.',
            'login.waiting' => 'Venter på, at du åbner linket…',
            'login.clicked' => 'Jeg har klikket på linket',
            'login.not_seen' => 'Vi har endnu ikke set linket blive åbnet. Åbn e-mailen, klik på knappen, og prøv så igen.',
            'login.expires' => 'Linket udløber efter {minutes} minutter. Fik du ikke e-mailen? Tjek spam, eller {link}.',
            'login.try_again' => 'prøv igen',
            'login.use_different' => 'Brug en anden e-mail',
            'login.heading' => 'Log ind for at planlægge din næste rejse',
            'login.subtitle' => 'Indtast din e-mail, så sender vi dig et login-link.',
            'login.email_label' => 'E-mailadresse',
            'login.keep_signed_in' => 'Hold mig logget ind på denne enhed',
            'login.no_account_for' => 'Ingen konto for {email} endnu.',
            'login.create_with_email' => 'Opret konto med denne e-mail',
            'login.send_link' => 'Send mig et login-link',
            'login.new_here' => 'Ny hos womgo? {link}.',
            'login.create_account' => 'Opret en konto',

            // Transactional emails (sign-in link + account confirmation)
            'email.signin_subject' => 'Log ind på womgo',
            'email.confirm_subject' => 'Velkommen til womgo — bekræft din e-mail',
            'email.greeting_named' => 'Hej {name},',
            'email.greeting' => 'Hej,',
            'email.signin_body' => 'Klik på knappen nedenfor for at logge ind på {app} og fortsætte, hvor du slap.',
            'email.signin_button' => 'Log ind på womgo',
            'email.signin_plain_intro' => 'Klik på linket nedenfor for at logge ind på womgo:',
            'email.confirm_body' => 'Velkommen til {app}! Bekræft din e-mail nedenfor for at færdiggøre din konto og begynde at planlægge rejser.',
            'email.confirm_button' => 'Bekræft min e-mail',
            'email.confirm_plain_intro' => 'Velkommen til womgo. Bekræft din e-mail ved at åbne dette link:',
            'email.copy_link' => 'Eller kopiér dette link ind i din browser:',
            'email.expires_line' => 'Dette link udløber om {minutes} minutter.',
            'email.ignore_line' => 'Hvis du ikke har anmodet om det, kan du roligt ignorere denne e-mail.',

            // Trips landing page
            'trips.heading' => 'Dine rejser',
            'trips.welcome' => 'Velkommen tilbage{name}. Fortsæt hvor du slap, eller start noget nyt.',
            'trips.new_trip' => '+ Ny rejse',
            'trips.empty_title' => 'Ingen rejser endnu',
            'trips.empty_body' => 'Begynd at planlægge dit næste eventyr — en weekendtur, en lang biltur eller en byferie.',
            'trips.empty_cta' => 'Planlæg min første rejse',
            'trips.destination_tbd' => 'Destination ikke besluttet',
            'trips.shared' => 'Delt',
            'trips.dreams_title' => 'Drømmerier',
            'trips.section_trips' => 'Rejser',
            'trips.new_trip_title' => 'Start en ny rejse',
            'trips.new_trip_manual' => 'Planlæg den selv',
            'trips.new_trip_manual_desc' => 'Opret rejsen, og tilføj det hele i hånden.',
            'trips.new_trip_ai' => 'Få hjælp af min egen AI-assistent',
            'trips.new_trip_ai_desc' => 'Besvar et par spørgsmål, og få en færdig prompt til ChatGPT, Claude eller Gemini.',
            'dur.h_m' => '{h} t {m} min',
            'dur.hour_one' => '1 time',
            'dur.hour_many' => '{h} timer',
            'dur.min_one' => '1 min',
            'dur.min_many' => '{m} min',
            'stay.one_night' => 'i 1 nat',
            'stay.many_nights' => 'i {n} nætter indtil {date}',
            'stay.until' => 'indtil {date}',
            'date.tbd' => 'Datoer ikke fastlagt',
            'date.from' => 'Fra {date}',
            'date.until' => 'Indtil {date}',

            // Item type labels
            'type.transport' => 'Transport',
            'type.accommodation' => 'Overnatning',
            'type.restaurant' => 'Spis og drik',
            'type.activity' => 'Aktivitet',
            'type.other' => 'Andet',

            // Trip page
            'trip.not_found' => 'Rejsen blev ikke fundet.',
            'trip.image_alt' => 'Rejsebillede',
            'trip.issues_show' => 'Problemer med rejsen — vis detaljer',
            'trip.map_show_edit' => 'Vis eller rediger kort',
            'trip.map_show' => 'Vis kort',
            'trip.edit_trip' => 'Rediger rejse',
            'trip.issues_title' => 'Problemer med rejsen',
            'trip.missing_accommodation' => 'Manglende overnatning',
            'trip.ignore' => 'Ignorer',
            'trip.schedule_overlaps' => 'Overlappende tidspunkter',
            'trip.empty_title' => 'Intet planlagt endnu',
            'trip.empty_body' => 'Tilføj det første, du gerne vil opleve — en flyrejse, en restaurant, et museum, hvad som helst.',
            'trip.drag_reorder' => 'Træk for at ændre rækkefølge',
            'trip.show_on_map' => 'Vis på kort',
            'trip.edit_item' => 'Rediger punkt',
            'trip.open_link' => 'Åbn link',
            'trip.open_in_maps' => 'Åbn i Google Maps',
            'trip.open_website' => 'Åbn websted',
            'trip.attachments' => 'Vedhæftninger:',
            'trip.open_in_wallet' => 'Åbn i Google Wallet',
            'trip.open_attachment' => 'Åbn vedhæftning: {name}',
            'trip.rate_this_item' => 'Bedøm — {title}',
            'trip.rate_one_star' => 'Giv 1 stjerne',
            'trip.rate_n_stars' => 'Giv {n} stjerner',
            'trip.filter_by_type' => 'Filtrér efter type',
            'trip.filter_empty' => 'Ingen punkter matcher de valgte typer.',
            'trip.show_past_one' => 'Vis 1 tidligere dag',
            'trip.show_past_many' => 'Vis {n} tidligere dage',
            'trip.unscheduled' => 'Ikke planlagt',
            'trip.plan_with_ai' => 'Lad AI hjælpe dig med at planlægge rejsen',
            'trip.notes_tips' => 'Noter og tips',
            'trip.notes_empty' => 'Tilføj praktiske tips og påmindelser til alle på denne rejse.',
            'trip.notes_placeholder' => 'Pakkelister, lokale tips, nødkontakter, ting at huske…',
            'trip.remove_file_confirm' => 'Fjern denne fil?',
            'trip.attach_files' => 'Vedhæft filer',
            'trip.attach_hint' => 'Tilføj enhver filtype (PDF\'er, kort, billetter, billeder osv.) for at dele med alle på rejsen.',
            'trip.file_selected_one' => '1 fil valgt',
            'trip.file_selected_many' => '{n} filer valgt',
            'trip.choose_files' => 'Vælg filer',
            'trip.no_files' => 'Ingen filer valgt',
            'trip.rename_file' => 'Omdøb fil',
            'trip.rate_this' => 'Bedøm',
            'trip.star_rating' => 'Stjernebedømmelse',
            'trip.star_one' => '1 stjerne',
            'trip.star_many' => '{n} stjerner',
            'trip.review_notes' => 'Anmeldelse',
            'trip.review_placeholder' => 'Kort og godt — hvad var bemærkelsesværdigt?',
            'trip.review_counter_suffix' => 'hold det kort og godt',
            'trip.address_location' => 'Adresse / lokation',
            'trip.address_placeholder' => 'Adresse, kvarter eller et stednavn',
            'trip.address_hint' => 'At tilføje adressen gør det nemmere for andre at finde de bedste (og undgå de værste) steder.',
            'trip.remove_rating' => 'Fjern bedømmelse',
            'trip.could_not_save' => 'Kunne ikke gemme. Prøv igen.',
            'trip.pick_rating' => 'Vælg en stjernebedømmelse først.',
            'trip.map_title' => 'Rejsekort',
            'trip.map_edit' => 'Rediger kort',
            'trip.map_done_editing' => 'Færdig med at redigere kort',
            'trip.map_search_placeholder' => 'Søg efter et sted eller en adresse…',
            'trip.map_edit_hint' => 'Søg, eller hold fingeren nede på kortet for at placere en markør. Træk en markør for at flytte den, eller klik på den for at tilføje en etiket, knytte et punkt fra rejseplanen eller fjerne den.',
            'trip.map_no_pointers' => 'Ingen markører endnu',
            'trip.map_one_pointer' => '1 markør',
            'trip.map_many_pointers' => '{n} markører',
            'trip.map_saved_suffix' => 'Gemt',
            'trip.map_error_suffix' => 'Kunne ikke gemme',
            'trip.map_open_in_itinerary' => 'Åbn i rejseplan',
            'trip.map_link_item_option' => '— Knyt til et punkt i rejseplanen —',
            'trip.map_add_items_first' => 'Tilføj punkter til rejseplanen først for at kunne knytte dem her.',
            'trip.map_label_placeholder' => 'Etiket (valgfri)',
            'trip.map_no_places' => 'Ingen steder fundet.',

            // Trip edit page
            'tripedit.page_title_edit' => 'Rediger rejse — womgo',
            'tripedit.page_title_new' => 'Ny rejse — womgo',
            'tripedit.back' => 'Tilbage',
            'tripedit.heading_edit' => 'Rediger rejse',
            'tripedit.heading_new' => 'Ny rejse',
            'tripedit.name' => 'Rejsenavn',
            'tripedit.name_ph' => 'f.eks. Lissabon-weekend, Tokyo 2026',
            'tripedit.image' => 'Rejsebillede',
            'tripedit.change_image' => 'Skift billede',
            'tripedit.remove_image' => 'Fjern billede',
            'tripedit.choose_image' => 'Vælg billede',
            'tripedit.no_file' => 'Ingen fil valgt',
            'tripedit.image_hint' => 'JPG, PNG, WebP osv. Billeder bredere end 1024px skaleres automatisk ned.',
            'tripedit.destination' => 'Destination',
            'tripedit.destination_ph' => 'By, land eller hvor som helst',
            'tripedit.start_date' => 'Startdato',
            'tripedit.end_date' => 'Slutdato',
            'tripedit.no_dates' => 'Ingen datoer endnu, bare drømmerier',
            'tripedit.description' => 'Beskrivelse',
            'tripedit.description_ph' => 'Rejsekammerater, pakkepåmindelser, alt hvad du vil huske',
            'tripedit.custom_links' => 'Egne links',
            'tripedit.custom_links_hint' => 'Tilføj op til to valgfrie knapper i rejsens header.',
            'tripedit.link1_name' => 'Link 1: Navn',
            'tripedit.link1_name_ph' => 'f.eks. Fotoalbum',
            'tripedit.url' => 'URL',
            'tripedit.link2_name' => 'Link 2: Navn',
            'tripedit.link2_name_ph' => 'f.eks. Udgiftsdeling',
            'tripedit.add_another_link' => 'Tilføj endnu et link',
            'tripedit.add_link' => 'Tilføj link',
            'tripedit.save_changes' => 'Gem ændringer',
            'tripedit.create_trip' => 'Opret rejse',
            'tripedit.share_title' => 'Del denne rejse',
            'tripedit.share_hint' => 'Alle med dette link kan se rejseplanen. Deltagere kan redigere og invitere andre.',
            'tripedit.share_link_label' => 'Delelink til rejsen',
            'tripedit.copy_link' => 'Kopiér link',
            'tripedit.copied' => 'Kopieret',
            'tripedit.participants' => 'Deltagere',
            'tripedit.participants_hint1' => 'Inviter nogen via e-mail. Hvis de endnu ikke har en womgo-konto, dukker rejsen op for dem, når de tilmelder sig.',
            'tripedit.participants_hint2' => 'Deltagere får en e-mail dagen før hver dag med punkter i rejseplanen for at blive mindet om, hvad der skal ske næste dag.',
            'tripedit.pending' => 'Afventer',
            'tripedit.no_participants' => 'Ingen deltagere endnu.',
            'tripedit.add_participant' => 'Tilføj deltager',
            'tripedit.email' => 'E-mailadresse',
            'tripedit.invite' => 'Inviter',
            'tripedit.participant' => 'Deltager',
            'tripedit.notif_choose' => 'Vælg, om {who} modtager den daglige påmindelses-e-mail aftenen før hver dag med planlagte punkter.',
            'tripedit.this_participant' => 'denne deltager',
            'tripedit.notif_in_title' => 'Modtag e-mails med morgendagens plan',
            'tripedit.notif_in_desc' => 'En påmindelse aftenen før hver dag med punkter.',
            'tripedit.notif_out_title' => 'Send ikke disse e-mails',
            'tripedit.notif_out_desc' => 'Kan slås til igen her når som helst.',
            'tripedit.save_notifications' => 'Gem notifikationer',
            'tripedit.remove_participant' => 'Fjern deltager',
            'tripedit.trip_owner' => 'Rejseejer',
            'tripedit.invitation_pending' => 'Invitation afventer',
            'tripedit.confirm_remove_invite' => 'Fjern invitation til {name}?',
            'tripedit.confirm_remove_member' => 'Fjern {name} som deltager?',
            'tripedit.danger_zone' => 'Farezone',
            'tripedit.danger_hint' => 'Når du sletter en rejse, fjernes også alle dens planlagte punkter. Dette kan ikke fortrydes.',
            'tripedit.confirm_delete' => 'Slet “{name}” og alle dens planer?',
            'tripedit.delete_trip' => 'Slet denne rejse',
            'tripedit.invite_saved' => 'Invitationen er gemt. Rejsen vises på deres liste, når de tilmelder sig womgo.',
            'tripedit.member_added' => 'Deltager tilføjet. De vil se denne rejse på deres rejseliste.',
            'tripedit.member_removed' => 'Deltager fjernet.',
            'tripedit.invite_removed' => 'Invitation fjernet.',
            'tripedit.err_name' => 'Giv venligst rejsen et navn.',
            'tripedit.err_start' => 'Startdatoen er ikke en gyldig dato.',
            'tripedit.err_end' => 'Slutdatoen er ikke en gyldig dato.',
            'tripedit.err_end_before' => 'Slutdatoen kan ikke være før startdatoen.',
            'tripedit.err_image' => 'Billedet kunne ikke uploades.',
            'tripedit.custom_link_1' => 'Eget link 1',
            'tripedit.custom_link_2' => 'Eget link 2',
            'tripedit.link_err_both' => '{which} skal have både et navn og en URL, ellers lad begge være tomme.',
            'tripedit.link_err_url' => '{which} skal være en gyldig http- eller https-URL.',

            // About page
            'about.title' => 'Om — womgo',
            'about.point1' => '<strong>wom</strong>go betyder <em>word of mouth</em> — og så <em>go</em>.',
            'about.point2' => 'Med hjælp fra folk, du stoler på, gør vi det nemt at planlægge en rejse og finde de bedste og rigtige ting at lave.',
            'about.point3' => 'Senere kobler vi dig sammen med bedømmelser fra dine venner og deres anbefalinger — information, du kan stole på, og som ikke kan manipuleres.',
            'about.point4' => 'Womgo er din ven hele vejen fra planlægningen, mens du rejser, og til at holde dine minder i live.',
            'about.point5' => 'Altid uafhængig og gratis indtil videre.',

            // Packing lists
            'packing.title_lists' => 'Pakkelister — womgo',
            'packing.subtitle' => 'Byg genbrugelige tjeklister med afsnit og ting, og kryds af, efterhånden som du pakker.',
            'packing.new_list' => '+ Ny liste',
            'packing.empty_title' => 'Ingen pakkelister endnu',
            'packing.empty_body' => 'Opret en liste til din næste rejse — gruppér ting i afsnit som “Tøj”, “Toiletsager” eller “Dokumenter”.',
            'packing.empty_cta' => 'Opret min første liste',
            'packing.sections_one' => '{n} afsnit',
            'packing.sections_many' => '{n} afsnit',
            'packing.packed' => '{done}/{total} pakket',
            'packing.copy_list' => 'Kopiér liste',
            'packing.delete_list' => 'Slet liste',
            'packing.confirm_delete_list' => 'Slet listen “{name}” og alle dens ting?',
            'packing.new_list_title' => 'Ny pakkeliste',
            'packing.list_name' => 'Listenavn',
            'packing.list_name_ph' => 'f.eks. Sommerferie',
            'packing.create_list' => 'Opret liste',
            'packing.err_name' => 'Giv din pakkeliste et navn.',
            'packing.err_create' => 'Listen kunne ikke oprettes. Prøv igen.',
            'packing.title_detail' => '{name} — Pakkeliste — womgo',
            'packing.rename_list' => 'Omdøb liste',
            'packing.readonly_note' => 'Delt liste — kun visning',
            'packing.copy_link' => 'Kopiér link',
            'packing.copy_link_title' => 'Kopiér link til denne liste',
            'packing.copy_to_my_lists' => 'Kopiér til mine lister',
            'packing.collapse_section' => 'Skjul afsnit',
            'packing.expand_section' => 'Vis afsnit',
            'packing.edit_section' => 'Rediger afsnit',
            'packing.drag_section' => 'Træk for at ændre rækkefølge på afsnit',
            'packing.edit_item' => 'Rediger ting',
            'packing.delete_item' => 'Slet ting',
            'packing.add_item_ph' => 'Tilføj en ting…',
            'packing.add' => 'Tilføj',
            'packing.empty_sections' => 'Ingen afsnit endnu. Tilføj dit første nedenfor — for eksempel “Tøj” eller “Dokumenter”.',
            'packing.empty_list' => 'Denne liste er tom.',
            'packing.add_section_ph' => 'Tilføj et afsnit…',
            'packing.add_section' => 'Tilføj afsnit',
            'packing.checked_off' => 'Krydset af',
            'packing.confirm_reset' => 'Fjern alle krydser i denne liste?',
            'packing.reset_all' => 'Nulstil alle',
            'packing.rename' => 'Omdøb',
            'packing.name' => 'Navn',
            'packing.delete_section' => 'Slet afsnit',
            'packing.confirm_delete_section' => 'Slet afsnittet “{name}” og dets ting?',
            'packing.copied' => 'Kopieret',
            'packing.copy_this_link' => 'Kopiér dette link',

            // Tomorrow's plan digest email
            'digest.subject' => 'I morgen: {trip} — {date}',
            'digest.greeting_named' => 'Hej {name},',
            'digest.greeting' => 'Hej,',
            'digest.intro' => 'Her er, hvad der er planlagt i morgen:',
            'digest.intro_plain' => 'Her er, hvad der er planlagt på {trip}:',
            'digest.view_full_trip' => 'Se hele rejsen:',
            'digest.footer_reason' => 'Du modtager denne e-mail, fordi du er deltager på denne rejse.',
            'digest.unsubscribe' => 'Afmeld e-mails med morgendagens plan for denne rejse',

            // Register page
            'register.title' => 'Opret din womgo-konto',
            'register.err_name' => 'Indtast dit navn.',
            'register.err_email' => 'Indtast en gyldig e-mailadresse.',
            'register.err_send' => 'E-mailen kunne ikke sendes: {error}',
            'register.err_save_account' => 'Din konto kunne ikke gemmes — prøv igen.',
            'register.err_save_registration' => 'Din registrering kunne ikke gemmes — prøv igen.',
            'register.email_prefilled' => 'Opret din konto nedenfor — vi har udfyldt din e-mail.',
            'register.check_email_title' => 'Tjek din e-mail',
            'register.check_email_body' => 'Vi har sendt et bekræftelseslink til {email}. Åbn det på din telefon eller en anden enhed — hold denne side åben på din computer, så logger vi dig automatisk ind her.',
            'register.waiting' => 'Venter på, at du åbner linket…',
            'register.clicked_link' => 'Jeg har klikket på linket',
            'register.not_seen_yet' => 'Vi har endnu ikke set linket blive åbnet. Åbn e-mailen, klik på knappen, og prøv igen.',
            'register.link_expires' => 'Linket udløber efter {minutes} minutter. Fik du ikke e-mailen? Tjek spam, eller {link}.',
            'register.try_again' => 'prøv igen',
            'register.use_different' => 'Brug andre oplysninger',
            'register.intro' => 'Fortæl os dit navn og din e-mail — så sender vi et link til bekræftelse.',
            'register.your_name' => 'Dit navn',
            'register.name_ph' => 'f.eks. Alex Rejsende',
            'register.email' => 'E-mailadresse',
            'register.keep_signed_in' => 'Hold mig logget ind på denne enhed',
            'register.send_link' => 'Send mig et bekræftelseslink',
            'register.have_account' => 'Har du allerede en konto? {link}.',

            // Plan with AI page
            'planai.title' => 'Lad AI hjælpe dig med at planlægge rejsen — womgo',
            'planai.subtitle' => 'Bed din foretrukne AI-assistent (ChatGPT, Claude, Gemini, …) <br/>om at foreslå ting at lave og steder at sove og spise, og importér derefter dens svar til din rejse.',
            'planai.step1' => 'Kopiér prompten nedenfor — tilpas den først, hvis du vil.',
            'planai.step2' => 'Indsæt den i din foretrukne AI-assistent, og lad den svare.',
            'planai.step3' => 'Kopiér den JSON, den returnerer, og {link}.',
            'planai.step3_link' => 'importér den til din rejse',
            'planai.suggested_prompt' => 'Forslag til prompt',
            'planai.copy_prompt' => 'Kopiér prompt',
            'planai.go_to_import' => 'Gå til import',
            'planai.hint' => 'Prompten henviser AI’en til en {link} i ren tekst, der fortæller den præcis, hvordan svaret skal struktureres til import.',
            'planai.hint_link' => 'dataformat-fil',
            'planai.copied' => 'Kopieret!',
            'planai.prompt_intro' => 'Jeg er ved at planlægge en rejse, og jeg vil gerne have din hjælp til at sammensætte en rejseplan.',
            'planai.prompt_trip' => 'Rejse: {name}',
            'planai.prompt_dates' => 'Datoer: {dates}',
            'planai.prompt_dates_to' => 'til',
            'planai.prompt_trip_page' => 'Rejseside (åbn den for flere detaljer): {url}',
            'planai.prompt_please_suggest' => 'Foreslå venligst:',
            'planai.prompt_things' => '- Ting at lave (seværdigheder, aktiviteter, dagsture)',
            'planai.prompt_sleep' => '- Steder at sove (overnatning)',
            'planai.prompt_eat' => '- Steder at spise og drikke (restauranter, caféer, barer)',
            'planai.prompt_json' => 'Returnér dine forslag som JSON, der nøjagtigt følger importformatet beskrevet i denne fil:',
            'planai.prompt_only_json' => 'Returnér kun JSON (ingen ekstra kommentarer), så jeg kan indsætte det direkte i womgo.',
            'planai.prompt_language' => 'Skriv al tekst i dit svar (titler, lokationer, noter) på dansk.',
            'planai.prompt_destination' => 'Hvor jeg gerne vil hen: {dest}',
            'planai.prompt_duration' => 'Rejsens længde: {duration}',
            'planai.prompt_desc' => 'Om rejsen: {desc}',
            // Questionnaire (new trip → AI)
            'planai.q_title' => 'Planlæg en rejse med AI — womgo',
            'planai.q_heading' => 'Planlæg en rejse med AI',
            'planai.q_subtitle' => 'Fortæl os lidt om rejsen, så bygger vi en prompt, du kan give til din foretrukne AI-assistent.',
            'planai.q_dest' => 'Hvor vil du gerne hen?',
            'planai.q_dest_ph' => 'f.eks. Lissabon, Amalfikysten, en biltur gennem Skotland',
            'planai.q_dates' => 'Mulige datoer',
            'planai.q_dates_hint' => 'Tilføj datoer, hvis du kender dem — ellers angiv en omtrentlig længde nedenfor.',
            'planai.q_start' => 'Fra',
            'planai.q_end' => 'Til',
            'planai.q_or' => 'eller',
            'planai.q_duration' => 'Hvor lang er rejsen?',
            'planai.q_duration_ph' => 'f.eks. en lang weekend, 5 dage, to uger',
            'planai.q_desc' => 'Beskriv rejsen',
            'planai.q_desc_ph' => 'Hvem rejser, hvad I er til (mad, vandring, museer, natteliv), budget, tempo…',
            'planai.q_submit' => 'Byg min prompt',
            'planai.q_err_dest' => 'Fortæl os, hvor du gerne vil hen.',

            // Import itinerary page
            'import.title' => 'Importér punkter til rejseplan — womgo',
            'import.heading' => 'Importér punkter til rejseplan',
            'import.subtitle_trip' => 'Tilføj punkter til {name} fra en struktureret liste. <br/> Bed din AI-assistent om at bruge det dataformat, der er beskrevet på denne side.',
            'import.subtitle_notrip' => 'Formatet nedenfor lader dig (eller en AI-assistent) forberede en liste over punkter til rejseplanen, der kan importeres til en rejse.',
            'import.data_label' => 'Rejseplandata (JSON)',
            'import.payload_ph' => 'Indsæt en JSON-liste med punkter her…',
            'import.preview_btn' => 'Forhåndsvis',
            'import.preview_title' => 'Forhåndsvisning',
            'import.ready_summary' => '{valid} af {total} punkter klar til import. Tilføj dem alle, eller vælg enkelte forslag.',
            'import.add' => 'Tilføj',
            'import.adding' => 'Tilføjer…',
            'import.added' => 'Tilføjet',
            'import.item_skipped' => 'Punkt {n} sprunget over',
            'import.import_all' => 'Importér alle {n} punkter',
            'import.signin_needed' => 'Log ind som deltager på denne rejse for at importere punkter.',
            'import.edit_needed' => 'Du skal have redigeringsadgang til denne rejse for at importere punkter. Bed rejseejeren om at tilføje dig som deltager.',
            'import.could_not_add' => 'Punktet kunne ikke tilføjes.',
            'import.data_format' => 'Dataformat',
            'import.format_intro' => 'Importen accepterer en <strong>JSON-liste</strong> med punkter til rejseplanen (eller et objekt med en <code>items</code>-liste). Hvert punkt er et objekt med disse felter:',
            'import.th_field' => 'Felt',
            'import.th_required' => 'Påkrævet',
            'import.th_desc' => 'Beskrivelse',
            'import.req_yes' => 'Ja',
            'import.req_no' => 'Nej',
            'import.req_transport' => 'Kun transport',
            'import.desc_title' => 'Kort navn på punktet.',
            'import.desc_type' => 'En af {list}. Som standard <code>activity</code>.',
            'import.desc_date' => 'Punktets dag som <code>YYYY-MM-DD</code>.',
            'import.desc_time' => 'Starttidspunkt som <code>HH:MM</code> (24-timers).',
            'import.desc_end_date' => 'Udtjekningsdato for <code>accommodation</code> (<code>YYYY-MM-DD</code>).',
            'import.desc_duration' => 'Varighed i minutter (ignoreres for overnatning).',
            'import.desc_transport_mode' => 'En af {list}.',
            'import.desc_flight_number' => 'For fly, f.eks. <code>DE6632</code>.',
            'import.desc_location' => 'Adresse eller stednavn.',
            'import.desc_notes' => 'Fritekstnoter.',
            'import.example' => 'Eksempel',
            'import.tip' => 'Tip til AI-assistenter: lav en JSON-liste, der matcher felterne ovenfor, og brug kun de tilladte <code>type</code>- og <code>transport_mode</code>-værdier, ISO-datoer (<code>YYYY-MM-DD</code>) og 24-timers tidspunkter (<code>HH:MM</code>). Returnér kun JSON, så det kan indsættes direkte i importfeltet.',
            'import.err_empty' => 'Indsæt nogle rejseplandata først.',
            'import.err_json' => 'Det er ikke gyldig JSON: {error}',
            'import.err_expected_array' => 'Forventede en JSON-liste med punkter (eller et objekt med en "items"-liste).',
            'import.err_too_many' => 'For mange punkter i én import (maks. 200).',
            'import.err_each_object' => 'Hvert punkt skal være et JSON-objekt.',
            'import.err_missing_title' => 'Mangler "title".',
            'import.err_invalid_type' => 'Ugyldig "type" (tilladt: {allowed}).',
            'import.err_invalid_date' => 'Ugyldig "date" (brug YYYY-MM-DD).',
            'import.err_invalid_time' => 'Ugyldig "time" (brug HH:MM, 24-timers).',
            'import.err_invalid_end_date' => 'Ugyldig "end_date" (brug YYYY-MM-DD).',
            'import.err_end_before' => '"end_date" kan ikke være før "date".',
            'import.err_transport_mode' => 'Transportpunkter kræver en gyldig "transport_mode" (tilladt: {allowed}).',
            'import.err_flight_number' => 'Ugyldig "flight_number" (f.eks. DE6632).',
            'import.err_duration_number' => '"duration_minutes" skal være et tal.',
            'import.err_duration_range' => '"duration_minutes" er uden for området.',
            'import.err_item_unavailable' => 'Punktet er ikke længere tilgængeligt.',

            // Digest unsubscribe page
            'unsub.title' => 'Afmeld — womgo',
            'unsub.err_save' => 'Din indstilling kunne ikke gemmes. Prøv igen senere.',
            'unsub.invalid_title' => 'Ugyldigt link',
            'unsub.invalid_body' => 'Dette afmeldingslink er ugyldigt eller udløbet.',
            'unsub.done_title' => 'Afmeldt',
            'unsub.done_body' => 'Du modtager ikke længere e-mails med morgendagens plan for {name}.',
            'unsub.confirm_title' => 'E-mails med morgendagens plan',
            'unsub.confirm_body' => 'Vil du stoppe med at modtage daglige påmindelser om, hvad der er planlagt i morgen på {name}?',
            'unsub.button' => 'Afmeld',

            // Itinerary item edit page
            'itemedit.not_found' => 'Punktet i rejseplanen blev ikke fundet.',
            'itemedit.missing_id' => 'Mangler rejse- eller punkt-id.',
            'itemedit.err_title' => 'Giv punktet i rejseplanen en titel.',
            'itemedit.err_type' => 'Vælg en gyldig type.',
            'itemedit.err_date' => 'Datoen er ikke gyldig.',
            'itemedit.err_time' => 'Tidspunktet er ikke gyldigt.',
            'itemedit.err_mode' => 'Vælg en transportform.',
            'itemedit.err_flight' => 'Flynummeret er ikke gyldigt (f.eks. DE6632).',
            'itemedit.err_website' => 'Webstedslinket er ikke gyldigt (f.eks. https://example.com).',
            'itemedit.err_end_date' => 'Slutdatoen er ikke gyldig.',
            'itemedit.err_end_before' => 'Slutdatoen kan ikke være før indtjekningsdatoen.',
            'itemedit.err_duration' => 'Varigheden er ikke gyldig (brug timer 0–999 og minutter 0–59).',
            'itemedit.title_edit' => 'Rediger punkt i rejseplan',
            'itemedit.title_add' => 'Tilføj til rejseplan',
            'itemedit.for' => 'For {link}',
            'itemedit.field_title' => 'Titel',
            'itemedit.title_ph' => 'f.eks. Flyrejse til Lissabon, Middag på Belcanto',
            'itemedit.type' => 'Type',
            'itemedit.transport_mode' => 'Transportform',
            'itemedit.choose' => 'Vælg…',
            'itemedit.mode_own_car' => 'Egen bil',
            'itemedit.mode_flight' => 'Fly',
            'itemedit.mode_ferry' => 'Færge',
            'itemedit.mode_train' => 'Tog',
            'itemedit.mode_bicycle' => 'Cykel',
            'itemedit.mode_rented_car' => 'Lejet bil',
            'itemedit.mode_taxi' => 'Taxi',
            'itemedit.mode_other' => 'Andet',
            'itemedit.mode_hint' => 'Kun nødvendig for transportpunkter.',
            'itemedit.flight_number' => 'Flynummer',
            'itemedit.flight_ph' => 'f.eks. DE6632',
            'itemedit.flight_hint' => 'Valgfri. Vises som et link til flystatus på rejsesiden.',
            'itemedit.date' => 'Dato',
            'itemedit.checkin' => 'Indtjekning',
            'itemedit.time' => 'Tidspunkt',
            'itemedit.end_date' => 'Slutdato',
            'itemedit.duration' => 'Varighed',
            'itemedit.optional' => '(valgfri)',
            'itemedit.hours' => 'Timer',
            'itemedit.minutes' => 'Minutter',
            'itemedit.duration_hint' => 'Hvor lang tid det tager — lad stå tomt, hvis det ikke er relevant.',
            'itemedit.location' => 'Lokation',
            'itemedit.location_ph' => 'Adresse, kvarter eller bare et navn',
            'itemedit.website' => 'Websted',
            'itemedit.website_hint' => 'Valgfri — link til stedet, bookingsiden eller menuen.',
            'itemedit.notes' => 'Dine noter',
            'itemedit.notes_ph' => 'Bookingreference, links, påmindelser...',
            'itemedit.attachments' => 'Vedhæftninger',
            'itemedit.in_wallet' => 'Billet eller voucher er i Google Wallet',
            'itemedit.confirm_remove_attachment' => 'Fjern denne vedhæftning?',
            'itemedit.add_attachments' => 'Tilføj vedhæftninger',
            'itemedit.upload_files' => 'Upload filer',
            'itemedit.choose_files' => 'Vælg filer',
            'itemedit.no_files' => 'Ingen filer valgt',
            'itemedit.files_count' => '{n} filer valgt',
            'itemedit.attach_hint' => 'Du kan vedhæfte enhver filtype (PDF\'er, billetter, billeder osv.).',
            'itemedit.add_to_itinerary' => 'Tilføj til rejseplan',
            'itemedit.danger_title' => 'Fjern fra rejseplan',
            'itemedit.danger_hint' => 'Slet det fra rejsens plan. Dette kan ikke fortrydes.',
            'itemedit.confirm_delete' => 'Fjern dette punkt fra rejseplanen?',
            'itemedit.delete_btn' => 'Slet fra rejseplan',

            'setup.title' => 'Databaseopsætning mangler',
            'setup.subtitle' => 'Det ser ud til, at womgo-tabellerne endnu ikke er oprettet.',
        ],
    ];

    return $t;
}
