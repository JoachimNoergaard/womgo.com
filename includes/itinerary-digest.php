<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/trips.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/auth.php';

function womgo_digest_timezone(): DateTimeZone
{
    $name = defined('WOMGO_DIGEST_TIMEZONE') ? trim((string) WOMGO_DIGEST_TIMEZONE) : 'Europe/Copenhagen';
    try {
        return new DateTimeZone($name !== '' ? $name : 'UTC');
    } catch (Throwable $e) {
        return new DateTimeZone('UTC');
    }
}

function womgo_digest_send_hour(): int
{
    if (!defined('WOMGO_DIGEST_SEND_HOUR')) {
        return 20;
    }

    return max(0, min(23, (int) WOMGO_DIGEST_SEND_HOUR));
}

function womgo_digest_tomorrow_ymd(?DateTimeZone $tz = null): string
{
    $tz = $tz ?? womgo_digest_timezone();

    return (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');
}

/**
 * @return list<array{id:string,name:string}>
 */
function womgo_digest_trips_with_items_on_date(PDO $pdo, string $itemDate): array
{
    $st = $pdo->prepare(
        'SELECT DISTINCT t.id, t.name
         FROM trips t
         INNER JOIN trip_items i ON i.trip_id = t.id
         WHERE i.item_date = ?
         ORDER BY t.name ASC'
    );
    $st->execute([$itemDate]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
        ];
    }

    return $out;
}

/**
 * Owner plus trip_members, keyed by user id.
 *
 * @return array<string, array{id:string,name:string,email:string,locale:?string}>
 */
function womgo_digest_trip_participants(PDO $pdo, string $tripId): array
{
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null) {
        return [];
    }
    $byId = [];
    $st = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? LIMIT 1');
    $st->execute([$trip['owner_user_id']]);
    $owner = $st->fetch();
    if ($owner !== false) {
        $byId[(string) $owner['id']] = [
            'id' => (string) $owner['id'],
            'name' => (string) $owner['name'],
            'email' => (string) $owner['email'],
            'locale' => null,
        ];
    }
    foreach (womgo_list_trip_members($pdo, $tripId) as $m) {
        $byId[$m['user_id']] = [
            'id' => $m['user_id'],
            'name' => $m['name'],
            'email' => $m['email'],
            'locale' => null,
        ];
    }

    // Attach each participant's saved interface language (best effort: the column
    // may not exist on older installs), so the email is sent in their language.
    if ($byId !== [] && womgo_db_has_column($pdo, 'users', 'locale')) {
        $ids = array_keys($byId);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $lst = $pdo->prepare('SELECT id, locale FROM users WHERE id IN (' . $placeholders . ')');
            $lst->execute(array_values($ids));
            foreach ($lst->fetchAll() as $r) {
                $uid = (string) $r['id'];
                $loc = $r['locale'] ?? null;
                if (isset($byId[$uid]) && is_string($loc) && $loc !== '') {
                    $byId[$uid]['locale'] = $loc;
                }
            }
        } catch (PDOException $e) {
            // Leave locales as null; messages fall back to the default language.
        }
    }

    return $byId;
}

/**
 * @return list<array{id:string,item_date:string,item_time:?string,item_type:string,transport_mode:?string,title:string,location:string,item_end_date:?string,duration_minutes:?int}>
 */
function womgo_digest_items_for_trip_date(PDO $pdo, string $tripId, string $itemDate): array
{
    $st = $pdo->prepare(
        'SELECT id, item_date, item_time, item_type, transport_mode, title, location, item_end_date, duration_minutes
         FROM trip_items
         WHERE trip_id = ? AND item_date = ?
         ORDER BY
            CASE WHEN item_time IS NULL THEN 1 ELSE 0 END,
            item_time ASC,
            sort_order ASC,
            created_at ASC'
    );
    $st->execute([$tripId, $itemDate]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'item_date' => (string) $r['item_date'],
            'item_time' => $r['item_time'] === null ? null : (string) $r['item_time'],
            'item_type' => (string) ($r['item_type'] ?? 'activity'),
            'transport_mode' => $r['transport_mode'] === null ? null : (string) $r['transport_mode'],
            'title' => (string) $r['title'],
            'location' => (string) $r['location'],
            'item_end_date' => $r['item_end_date'] === null ? null : (string) $r['item_end_date'],
            'duration_minutes' => $r['duration_minutes'] === null ? null : (int) $r['duration_minutes'],
        ];
    }

    return $out;
}

function womgo_digest_was_sent(PDO $pdo, string $userId, string $tripId, string $digestDate): bool
{
    $st = $pdo->prepare(
        'SELECT 1 FROM itinerary_digest_log
         WHERE user_id = ? AND trip_id = ? AND digest_date = ?
         LIMIT 1'
    );
    $st->execute([$userId, $tripId, $digestDate]);

    return $st->fetch() !== false;
}

function womgo_digest_mark_sent(PDO $pdo, string $userId, string $tripId, string $digestDate): void
{
    $pdo->prepare(
        'INSERT INTO itinerary_digest_log (user_id, trip_id, digest_date) VALUES (?, ?, ?)'
    )->execute([$userId, $tripId, $digestDate]);
}

function womgo_trip_public_url(string $tripId, ?string $focusDateYmd = null): string
{
    $url = womgo_public_base_url() . '/trip.php?id=' . rawurlencode($tripId);
    if ($focusDateYmd !== null && $focusDateYmd !== ''
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $focusDateYmd) === 1) {
        $url .= '&date=' . rawurlencode($focusDateYmd)
            . '#itinerary-day-' . rawurlencode($focusDateYmd);
    }

    return $url;
}

function womgo_digest_unsubscribe_token(string $userId, string $tripId): string
{
    return hash_hmac('sha256', $userId . '|' . $tripId, womgo_signing_secret());
}

function womgo_digest_unsubscribe_token_valid(string $userId, string $tripId, string $token): bool
{
    if (!womgo_token_valid_format($token)) {
        return false;
    }
    $expected = womgo_digest_unsubscribe_token($userId, $tripId);

    return hash_equals($expected, $token);
}

function womgo_digest_unsubscribe_url(string $userId, string $tripId): string
{
    $token = womgo_digest_unsubscribe_token($userId, $tripId);

    return womgo_public_base_url() . '/digest-unsubscribe.php'
        . '?user=' . rawurlencode($userId)
        . '&trip=' . rawurlencode($tripId)
        . '&token=' . rawurlencode($token);
}

function womgo_digest_user_opted_out(PDO $pdo, string $userId, string $tripId): bool
{
    try {
        $st = $pdo->prepare(
            'SELECT 1 FROM trip_digest_opt_out WHERE user_id = ? AND trip_id = ? LIMIT 1'
        );
        $st->execute([$userId, $tripId]);
    } catch (PDOException $e) {
        return false;
    }

    return $st->fetch() !== false;
}

function womgo_digest_opt_out(PDO $pdo, string $userId, string $tripId): void
{
    $pdo->prepare(
        'INSERT IGNORE INTO trip_digest_opt_out (user_id, trip_id) VALUES (?, ?)'
    )->execute([$userId, $tripId]);
}

function womgo_digest_opt_in(PDO $pdo, string $userId, string $tripId): void
{
    $pdo->prepare(
        'DELETE FROM trip_digest_opt_out WHERE user_id = ? AND trip_id = ?'
    )->execute([$userId, $tripId]);
}

function womgo_digest_user_is_trip_participant(PDO $pdo, string $userId, string $tripId): bool
{
    $participants = womgo_digest_trip_participants($pdo, $tripId);

    return isset($participants[$userId]);
}

function womgo_digest_item_time_label(?string $itemTime): string
{
    if ($itemTime === null || $itemTime === '') {
        return '--:--';
    }
    $formatted = womgo_fmt_time($itemTime);

    return $formatted !== '' ? $formatted : '--:--';
}

function womgo_digest_item_type_emoji(string $type): string
{
    return match ($type) {
        'transport' => '🚗',
        'accommodation' => '🛏️',
        'restaurant' => '🍝',
        'activity' => '⚡',
        'other' => '⚪',
        default => '⚡',
    };
}

/**
 * @param array{item_time:?string,item_type:string,title:string} $item
 */
function womgo_digest_format_item_line(array $item): string
{
    $time = womgo_digest_item_time_label($item['item_time'] ?? null);
    $title = trim((string) ($item['title'] ?? ''));
    $emoji = womgo_digest_item_type_emoji((string) ($item['item_type'] ?? 'activity'));

    return $time . ' ' . $emoji . ' ' . $title;
}

/**
 * @param list<array{id:string,item_time:?string,item_type:string,transport_mode:?string,title:string,location:string,item_end_date:?string,duration_minutes:?int}> $items
 * @return array{subject:string,html:string,plain:string}
 */
function womgo_digest_build_message(
    string $recipientName,
    string $tripName,
    string $digestDateYmd,
    string $tripUrl,
    string $unsubscribeUrl,
    array $items,
    ?string $locale = null
): array {
    $locale = $locale ?? womgo_default_locale();
    $dateLabel = womgo_fmt_date($digestDateYmd, $digestDateYmd, $locale);
    $subject = womgo_t_locale($locale, 'digest.subject', ['trip' => $tripName, 'date' => $dateLabel]);

    $greetingText = $recipientName !== ''
        ? womgo_t_locale($locale, 'digest.greeting_named', ['name' => $recipientName])
        : womgo_t_locale($locale, 'digest.greeting');
    $introText = womgo_t_locale($locale, 'digest.intro');
    $reasonText = womgo_t_locale($locale, 'digest.footer_reason');
    $unsubLabel = womgo_t_locale($locale, 'digest.unsubscribe');

    $greetingEsc = htmlspecialchars($greetingText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $introEsc = htmlspecialchars($introText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $reasonEsc = htmlspecialchars($reasonText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubLabelEsc = htmlspecialchars($unsubLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $dateEsc = htmlspecialchars($dateLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $urlEsc = htmlspecialchars($tripUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubEsc = htmlspecialchars($unsubscribeUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $lines = [];
    foreach ($items as $it) {
        $lines[] = womgo_digest_format_item_line($it);
    }
    $listPlain = implode("\n", $lines);
    $listEsc = htmlspecialchars($listPlain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '<div style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#1e293b;max-width:520px">'
        . '<p style="margin:0 0 1rem">' . $greetingEsc . '</p>'
        . '<p style="margin:0 0 0.75rem">' . $introEsc . '</p>'
        . '<div style="margin:0 0 1.25rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:0.5rem;overflow:hidden">'
        . '<div style="padding:0.65rem 1rem;background:#eef5f5;border-bottom:1px solid #e2e8f0;'
        . 'font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-weight:700;font-size:15px;color:#0f172a">' . $dateEsc . '</div>'
        . '<pre style="margin:0;padding:0.85rem 1rem;background:transparent;border:0;'
        . 'font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:14px;line-height:1.6;'
        . 'white-space:pre-wrap;word-break:break-word">' . $listEsc . '</pre>'
        . '</div>'
        . '<p style="margin:1.25rem 0"><a href="' . $urlEsc . '" style="color:#095c58">' . $urlEsc . '</a></p>'
        . '<p style="margin:1rem 0 0;color:#64748b;font-size:12px">' . $reasonEsc . '</p>'
        . '<p style="margin:0.75rem 0 0;font-size:12px"><a href="' . $unsubEsc . '" style="color:#64748b">' . $unsubLabelEsc . '</a></p>'
        . '</div>';

    $plain = $greetingText . "\n\n"
        . womgo_t_locale($locale, 'digest.intro_plain', ['trip' => $tripName]) . "\n\n"
        . $dateLabel . "\n"
        . $listPlain . "\n\n"
        . womgo_t_locale($locale, 'digest.view_full_trip') . "\n{$tripUrl}\n\n"
        . $reasonText . "\n"
        . $unsubLabel . ":\n{$unsubscribeUrl}\n";

    return ['subject' => $subject, 'html' => $html, 'plain' => $plain];
}

/**
 * @return array{ok:bool,error:string,skipped:bool}
 */
function womgo_digest_send_to_user(
    PDO $pdo,
    array $user,
    array $trip,
    string $digestDateYmd,
    array $items
): array {
    if (womgo_digest_was_sent($pdo, $user['id'], $trip['id'], $digestDateYmd)) {
        return ['ok' => true, 'error' => '', 'skipped' => true];
    }
    if (womgo_digest_user_opted_out($pdo, $user['id'], $trip['id'])) {
        return ['ok' => true, 'error' => '', 'skipped' => true];
    }
    $unsubscribeUrl = womgo_digest_unsubscribe_url($user['id'], $trip['id']);
    $recipientLocale = isset($user['locale']) && is_string($user['locale']) && $user['locale'] !== ''
        ? $user['locale']
        : womgo_default_locale();
    $msg = womgo_digest_build_message(
        $user['name'],
        $trip['name'],
        $digestDateYmd,
        womgo_trip_public_url($trip['id']),
        $unsubscribeUrl,
        $items,
        $recipientLocale
    );
    $send = womgo_send_mail(
        $user['email'],
        $user['name'] !== '' ? $user['name'] : $user['email'],
        $msg['subject'],
        $msg['html'],
        $msg['plain']
    );
    if (!$send['ok']) {
        return ['ok' => false, 'error' => $send['error'], 'skipped' => false];
    }
    womgo_digest_mark_sent($pdo, $user['id'], $trip['id'], $digestDateYmd);

    return ['ok' => true, 'error' => '', 'skipped' => false];
}

/**
 * Run digest sends for tomorrow. Returns counts for logging.
 *
 * @return array{tomorrow:string,trips:int,sent:int,skipped:int,failed:int,errors:list<string>}
 */
function womgo_run_daily_itinerary_digests(PDO $pdo, ?string $digestDateYmd = null): array
{
    $tz = womgo_digest_timezone();
    $tomorrow = $digestDateYmd ?? womgo_digest_tomorrow_ymd($tz);
    $trips = womgo_digest_trips_with_items_on_date($pdo, $tomorrow);
    $sent = 0;
    $skipped = 0;
    $failed = 0;
    $errors = [];

    foreach ($trips as $trip) {
        $items = womgo_digest_items_for_trip_date($pdo, $trip['id'], $tomorrow);
        if ($items === []) {
            continue;
        }
        $participants = womgo_digest_trip_participants($pdo, $trip['id']);
        foreach ($participants as $user) {
            $result = womgo_digest_send_to_user($pdo, $user, $trip, $tomorrow, $items);
            if ($result['skipped']) {
                $skipped++;
                continue;
            }
            if ($result['ok']) {
                $sent++;
                continue;
            }
            $failed++;
            $errors[] = $user['email'] . ' / ' . $trip['name'] . ': ' . $result['error'];
        }
    }

    return [
        'tomorrow' => $tomorrow,
        'trips' => count($trips),
        'sent' => $sent,
        'skipped' => $skipped,
        'failed' => $failed,
        'errors' => $errors,
    ];
}

/**
 * Shared entry for CLI cron and the browser runner (hour check, schema, run).
 *
 * @return array{
 *   ran:bool,
 *   skipped:bool,
 *   skip_message:string,
 *   error:string,
 *   stats:array{tomorrow:string,trips:int,sent:int,skipped:int,failed:int,errors:list<string>}|null,
 *   now:DateTimeImmutable
 * }
 */
function womgo_run_digest_job(PDO $pdo, ?string $digestDateYmd, bool $force): array
{
    $tz = womgo_digest_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $sendHour = womgo_digest_send_hour();

    if ($digestDateYmd !== null && $digestDateYmd !== ''
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $digestDateYmd) !== 1) {
        return [
            'ran' => false,
            'skipped' => false,
            'skip_message' => '',
            'error' => 'Invalid digest date.',
            'stats' => null,
            'now' => $now,
        ];
    }

    $dateForRun = ($digestDateYmd !== null && $digestDateYmd !== '') ? $digestDateYmd : null;

    if (!$force && (int) $now->format('G') !== $sendHour) {
        return [
            'ran' => false,
            'skipped' => true,
            'skip_message' => 'Local time is ' . $now->format('H:i')
                . ' (' . $tz->getName() . '); digests run at '
                . sprintf('%02d:00', $sendHour) . '. Use force to override.',
            'error' => '',
            'stats' => null,
            'now' => $now,
        ];
    }

    if (!womgo_db_schema_ready($pdo)) {
        return [
            'ran' => false,
            'skipped' => false,
            'skip_message' => '',
            'error' => 'Database schema not ready.',
            'stats' => null,
            'now' => $now,
        ];
    }

    try {
        $pdo->query('SELECT 1 FROM itinerary_digest_log LIMIT 1');
    } catch (PDOException $e) {
        return [
            'ran' => false,
            'skipped' => false,
            'skip_message' => '',
            'error' => 'Missing itinerary_digest_log table. Run sql/schema.sql migrations.',
            'stats' => null,
            'now' => $now,
        ];
    }

    $stats = womgo_run_daily_itinerary_digests($pdo, $dateForRun);

    return [
        'ran' => true,
        'skipped' => false,
        'skip_message' => '',
        'error' => '',
        'stats' => $stats,
        'now' => $now,
    ];
}
