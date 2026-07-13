<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/trips.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/itinerary-digest.php';

function womgo_rating_reminder_timezone(): DateTimeZone
{
    return womgo_digest_timezone();
}

function womgo_rating_reminder_send_hour(): int
{
    if (!defined('WOMGO_RATING_REMINDER_SEND_HOUR')) {
        return 23;
    }

    return max(0, min(23, (int) WOMGO_RATING_REMINDER_SEND_HOUR));
}

function womgo_rating_reminder_today_ymd(?DateTimeZone $tz = null): string
{
    $tz = $tz ?? womgo_rating_reminder_timezone();

    return (new DateTimeImmutable('today', $tz))->format('Y-m-d');
}

/**
 * @return list<array{id:string,name:string}>
 */
function womgo_rating_reminder_trips_with_unrated_items_on_date(PDO $pdo, string $itemDate): array
{
    $st = $pdo->prepare(
        'SELECT DISTINCT t.id, t.name
         FROM trips t
         INNER JOIN trip_items i ON i.trip_id = t.id
         WHERE i.rating IS NULL
           AND i.item_type IN (\'activity\', \'restaurant\', \'accommodation\')
           AND (
                (i.item_type IN (\'activity\', \'restaurant\') AND i.item_date = ?)
                OR (
                    i.item_type = \'accommodation\'
                    AND (
                        (i.item_end_date IS NOT NULL AND i.item_end_date = ?)
                        OR (i.item_end_date IS NULL AND i.item_date = ?)
                    )
                )
           )
         ORDER BY t.name ASC'
    );
    $st->execute([$itemDate, $itemDate, $itemDate]);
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
 * Unrated rateable items for a trip on the given calendar day.
 *
 * Activities and restaurants match item_date. Accommodation is included on
 * checkout day (item_end_date), or on item_date when no checkout is set.
 *
 * @return list<array{id:string,item_date:string,item_time:?string,item_type:string,title:string}>
 */
function womgo_rating_reminder_unrated_items_for_trip_date(PDO $pdo, string $tripId, string $itemDate): array
{
    $st = $pdo->prepare(
        'SELECT id, item_date, item_time, item_type, title
         FROM trip_items
         WHERE trip_id = ?
           AND rating IS NULL
           AND item_type IN (\'activity\', \'restaurant\', \'accommodation\')
           AND (
                (item_type IN (\'activity\', \'restaurant\') AND item_date = ?)
                OR (
                    item_type = \'accommodation\'
                    AND (
                        (item_end_date IS NOT NULL AND item_end_date = ?)
                        OR (item_end_date IS NULL AND item_date = ?)
                    )
                )
           )
         ORDER BY
            CASE WHEN item_time IS NULL THEN 1 ELSE 0 END,
            item_time ASC,
            sort_order ASC,
            created_at ASC'
    );
    $st->execute([$tripId, $itemDate, $itemDate, $itemDate]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'item_date' => (string) $r['item_date'],
            'item_time' => $r['item_time'] === null ? null : (string) $r['item_time'],
            'item_type' => (string) ($r['item_type'] ?? 'activity'),
            'title' => (string) $r['title'],
        ];
    }

    return $out;
}

/**
 * Trip link date for rating reminder emails: earliest accommodation check-in
 * when the message includes accommodation, otherwise the reminder date.
 *
 * @param list<array{item_date:string,item_type:string}> $items
 */
function womgo_rating_reminder_link_date(string $reminderDateYmd, array $items): string
{
    $earliestAccommodationStart = null;
    foreach ($items as $it) {
        if (($it['item_type'] ?? '') !== 'accommodation') {
            continue;
        }
        $start = (string) ($it['item_date'] ?? '');
        if ($start === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1) {
            continue;
        }
        if ($earliestAccommodationStart === null || $start < $earliestAccommodationStart) {
            $earliestAccommodationStart = $start;
        }
    }

    return $earliestAccommodationStart ?? $reminderDateYmd;
}

function womgo_rating_reminder_was_sent(PDO $pdo, string $userId, string $tripId, string $reminderDate): bool
{
    $st = $pdo->prepare(
        'SELECT 1 FROM rating_reminder_log
         WHERE user_id = ? AND trip_id = ? AND reminder_date = ?
         LIMIT 1'
    );
    $st->execute([$userId, $tripId, $reminderDate]);

    return $st->fetch() !== false;
}

function womgo_rating_reminder_mark_sent(PDO $pdo, string $userId, string $tripId, string $reminderDate): void
{
    $pdo->prepare(
        'INSERT INTO rating_reminder_log (user_id, trip_id, reminder_date) VALUES (?, ?, ?)'
    )->execute([$userId, $tripId, $reminderDate]);
}

function womgo_rating_reminder_unsubscribe_token(string $userId, string $tripId): string
{
    return hash_hmac('sha256', 'rating|' . $userId . '|' . $tripId, womgo_signing_secret());
}

function womgo_rating_reminder_unsubscribe_token_valid(string $userId, string $tripId, string $token): bool
{
    if (!womgo_token_valid_format($token)) {
        return false;
    }
    $expected = womgo_rating_reminder_unsubscribe_token($userId, $tripId);

    return hash_equals($expected, $token);
}

function womgo_rating_reminder_unsubscribe_url(string $userId, string $tripId): string
{
    $token = womgo_rating_reminder_unsubscribe_token($userId, $tripId);

    return womgo_public_base_url() . '/rating-reminder-unsubscribe.php'
        . '?user=' . rawurlencode($userId)
        . '&trip=' . rawurlencode($tripId)
        . '&token=' . rawurlencode($token);
}

function womgo_rating_reminder_user_opted_out(PDO $pdo, string $userId, string $tripId): bool
{
    try {
        $st = $pdo->prepare(
            'SELECT 1 FROM trip_rating_reminder_opt_out WHERE user_id = ? AND trip_id = ? LIMIT 1'
        );
        $st->execute([$userId, $tripId]);
    } catch (PDOException $e) {
        return false;
    }

    return $st->fetch() !== false;
}

function womgo_rating_reminder_opt_out(PDO $pdo, string $userId, string $tripId): void
{
    $pdo->prepare(
        'INSERT IGNORE INTO trip_rating_reminder_opt_out (user_id, trip_id) VALUES (?, ?)'
    )->execute([$userId, $tripId]);
}

function womgo_rating_reminder_opt_in(PDO $pdo, string $userId, string $tripId): void
{
    $pdo->prepare(
        'DELETE FROM trip_rating_reminder_opt_out WHERE user_id = ? AND trip_id = ?'
    )->execute([$userId, $tripId]);
}

/**
 * @param array{item_time:?string,item_type:string,title:string} $item
 */
function womgo_rating_reminder_format_item_line(array $item): string
{
    return womgo_digest_format_item_line($item);
}

/**
 * @param list<array{id:string,item_time:?string,item_type:string,title:string}> $items
 * @return array{subject:string,html:string,plain:string}
 */
function womgo_rating_reminder_build_message(
    string $recipientName,
    string $tripName,
    string $reminderDateYmd,
    string $tripUrl,
    string $unsubscribeUrl,
    array $items,
    ?string $locale = null
): array {
    $locale = $locale ?? womgo_default_locale();
    $dateLabel = womgo_fmt_date($reminderDateYmd, $reminderDateYmd, $locale);
    $subject = womgo_t_locale($locale, 'rating_reminder.subject');

    $greetingText = $recipientName !== ''
        ? womgo_t_locale($locale, 'rating_reminder.greeting_named', ['name' => $recipientName])
        : womgo_t_locale($locale, 'rating_reminder.greeting');
    $introText = womgo_t_locale($locale, 'rating_reminder.intro');
    $ctaButtonText = womgo_t_locale($locale, 'rating_reminder.cta_button');
    $reasonText = womgo_t_locale($locale, 'rating_reminder.footer_reason');
    $unsubLabel = womgo_t_locale($locale, 'rating_reminder.unsubscribe');

    $greetingEsc = htmlspecialchars($greetingText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $introEsc = htmlspecialchars($introText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ctaButtonEsc = htmlspecialchars($ctaButtonText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $reasonEsc = htmlspecialchars($reasonText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubLabelEsc = htmlspecialchars($unsubLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $dateEsc = htmlspecialchars($dateLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $urlEsc = htmlspecialchars($tripUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubEsc = htmlspecialchars($unsubscribeUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $ctaButtonStyle = 'display:inline-block;background:#095c58;color:#ffffff;text-decoration:none;'
        . 'padding:0.75rem 1.35rem;border-radius:0.5rem;font-weight:600;font-size:15px;line-height:1.2;'
        . 'border:1px solid #095c58';

    $lines = [];
    foreach ($items as $it) {
        $lines[] = womgo_rating_reminder_format_item_line($it);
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
        . '<p style="margin:0 0 1.25rem;text-align:left">'
        . '<a href="' . $urlEsc . '" style="' . $ctaButtonStyle . '">' . $ctaButtonEsc . '</a>'
        . '</p>'
        . '<p style="margin:1rem 0 0;color:#64748b;font-size:12px">' . $reasonEsc . '</p>'
        . '<p style="margin:0.75rem 0 0;font-size:12px"><a href="' . $unsubEsc . '" style="color:#64748b">' . $unsubLabelEsc . '</a></p>'
        . '</div>';

    $plain = $greetingText . "\n\n"
        . womgo_t_locale($locale, 'rating_reminder.intro_plain', ['trip' => $tripName, 'date' => $dateLabel]) . "\n\n"
        . $dateLabel . "\n"
        . $listPlain . "\n\n"
        . $ctaButtonText . "\n"
        . womgo_t_locale($locale, 'rating_reminder.view_full_trip') . "\n{$tripUrl}\n\n"
        . $reasonText . "\n"
        . $unsubLabel . ":\n{$unsubscribeUrl}\n";

    return ['subject' => $subject, 'html' => $html, 'plain' => $plain];
}

/**
 * @return array{ok:bool,error:string,skipped:bool}
 */
function womgo_rating_reminder_send_to_user(
    PDO $pdo,
    array $user,
    array $trip,
    string $reminderDateYmd,
    array $items
): array {
    if ($items === []) {
        return ['ok' => true, 'error' => '', 'skipped' => true];
    }
    if (womgo_rating_reminder_was_sent($pdo, $user['id'], $trip['id'], $reminderDateYmd)) {
        return ['ok' => true, 'error' => '', 'skipped' => true];
    }
    if (womgo_rating_reminder_user_opted_out($pdo, $user['id'], $trip['id'])) {
        return ['ok' => true, 'error' => '', 'skipped' => true];
    }
    $unsubscribeUrl = womgo_rating_reminder_unsubscribe_url($user['id'], $trip['id']);
    $recipientLocale = isset($user['locale']) && is_string($user['locale']) && $user['locale'] !== ''
        ? $user['locale']
        : womgo_default_locale();
    $msg = womgo_rating_reminder_build_message(
        $user['name'],
        $trip['name'],
        $reminderDateYmd,
        womgo_trip_public_url($trip['id'], womgo_rating_reminder_link_date($reminderDateYmd, $items)),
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
    womgo_rating_reminder_mark_sent($pdo, $user['id'], $trip['id'], $reminderDateYmd);

    return ['ok' => true, 'error' => '', 'skipped' => false];
}

/**
 * @return array{reminder_date:string,trips:int,sent:int,skipped:int,failed:int,errors:list<string>}
 */
function womgo_run_daily_rating_reminders(PDO $pdo, ?string $reminderDateYmd = null): array
{
    $tz = womgo_rating_reminder_timezone();
    $reminderDate = $reminderDateYmd ?? womgo_rating_reminder_today_ymd($tz);
    $trips = womgo_rating_reminder_trips_with_unrated_items_on_date($pdo, $reminderDate);
    $sent = 0;
    $skipped = 0;
    $failed = 0;
    $errors = [];

    foreach ($trips as $trip) {
        $items = womgo_rating_reminder_unrated_items_for_trip_date($pdo, $trip['id'], $reminderDate);
        if ($items === []) {
            continue;
        }
        $participants = womgo_digest_trip_participants($pdo, $trip['id']);
        foreach ($participants as $user) {
            $result = womgo_rating_reminder_send_to_user($pdo, $user, $trip, $reminderDate, $items);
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
        'reminder_date' => $reminderDate,
        'trips' => count($trips),
        'sent' => $sent,
        'skipped' => $skipped,
        'failed' => $failed,
        'errors' => $errors,
    ];
}

/**
 * @return array{
 *   ran:bool,
 *   skipped:bool,
 *   skip_message:string,
 *   error:string,
 *   stats:array{reminder_date:string,trips:int,sent:int,skipped:int,failed:int,errors:list<string>}|null,
 *   now:DateTimeImmutable
 * }
 */
function womgo_run_rating_reminder_job(PDO $pdo, ?string $reminderDateYmd, bool $force): array
{
    $tz = womgo_rating_reminder_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $sendHour = womgo_rating_reminder_send_hour();

    if ($reminderDateYmd !== null && $reminderDateYmd !== ''
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $reminderDateYmd) !== 1) {
        return [
            'ran' => false,
            'skipped' => false,
            'skip_message' => '',
            'error' => 'Invalid reminder date.',
            'stats' => null,
            'now' => $now,
        ];
    }

    $dateForRun = ($reminderDateYmd !== null && $reminderDateYmd !== '') ? $reminderDateYmd : null;

    if (!$force && (int) $now->format('G') !== $sendHour) {
        return [
            'ran' => false,
            'skipped' => true,
            'skip_message' => 'Local time is ' . $now->format('H:i')
                . ' (' . $tz->getName() . '); rating reminders run at '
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
        $pdo->query('SELECT 1 FROM rating_reminder_log LIMIT 1');
    } catch (PDOException $e) {
        return [
            'ran' => false,
            'skipped' => false,
            'skip_message' => '',
            'error' => 'Missing rating_reminder_log table. Run sql/schema.sql migrations.',
            'stats' => null,
            'now' => $now,
        ];
    }

    $stats = womgo_run_daily_rating_reminders($pdo, $dateForRun);

    return [
        'ran' => true,
        'skipped' => false,
        'skip_message' => '',
        'error' => '',
        'stats' => $stats,
        'now' => $now,
    ];
}
