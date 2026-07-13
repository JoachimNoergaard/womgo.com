<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/auth.php';

/**
 * @return list<array{id:string,name:string,destination:string,start_date:?string,end_date:?string,description:?string,image_path:?string,item_count:int,is_owner:bool}>
 */
function womgo_list_trips_for_user(PDO $pdo, string $userId): array
{
    $st = $pdo->prepare(
        'SELECT t.id, t.name, t.destination, t.start_date, t.end_date, t.description, t.image_path,
                t.owner_user_id,
                (SELECT COUNT(*) FROM trip_items i WHERE i.trip_id = t.id) AS item_count
         FROM trips t
         LEFT JOIN trip_members m ON m.trip_id = t.id AND m.user_id = ?
         WHERE t.owner_user_id = ? OR m.user_id IS NOT NULL
         ORDER BY
            CASE WHEN t.start_date IS NULL THEN 1 ELSE 0 END,
            t.start_date DESC,
            t.created_at DESC'
    );
    $st->execute([$userId, $userId]);
    $rows = $st->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'destination' => (string) $r['destination'],
            'start_date' => $r['start_date'] === null ? null : (string) $r['start_date'],
            'end_date' => $r['end_date'] === null ? null : (string) $r['end_date'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'image_path' => $r['image_path'] === null ? null : (string) $r['image_path'],
            'item_count' => (int) $r['item_count'],
            'is_owner' => (string) $r['owner_user_id'] === $userId,
        ];
    }

    return $out;
}

/**
 * @return array{id:string,owner_user_id:string,name:string,destination:string,start_date:?string,end_date:?string,description:?string}|null
 */
function womgo_get_trip(PDO $pdo, string $tripId): ?array
{
    $st = $pdo->prepare(
        'SELECT id, owner_user_id, name, destination, start_date, end_date, description, general_notes,
                custom_link_label, custom_link_url, custom_link_2_label, custom_link_2_url,
                image_path, image_name, image_mime, image_size, map_points
         FROM trips WHERE id = ? LIMIT 1'
    );
    $st->execute([$tripId]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }

    return [
        'id' => (string) $r['id'],
        'owner_user_id' => (string) $r['owner_user_id'],
        'name' => (string) $r['name'],
        'destination' => (string) $r['destination'],
        'start_date' => $r['start_date'] === null ? null : (string) $r['start_date'],
        'end_date' => $r['end_date'] === null ? null : (string) $r['end_date'],
        'description' => $r['description'] === null ? null : (string) $r['description'],
        'general_notes' => $r['general_notes'] === null ? null : (string) $r['general_notes'],
        'custom_link_label' => $r['custom_link_label'] === null ? null : (string) $r['custom_link_label'],
        'custom_link_url' => $r['custom_link_url'] === null ? null : (string) $r['custom_link_url'],
        'custom_link_2_label' => $r['custom_link_2_label'] === null ? null : (string) $r['custom_link_2_label'],
        'custom_link_2_url' => $r['custom_link_2_url'] === null ? null : (string) $r['custom_link_2_url'],
        'image_path' => $r['image_path'] === null ? null : (string) $r['image_path'],
        'image_name' => $r['image_name'] === null ? null : (string) $r['image_name'],
        'image_mime' => $r['image_mime'] === null ? null : (string) $r['image_mime'],
        'image_size' => $r['image_size'] === null ? null : (int) $r['image_size'],
        'map_points' => array_key_exists('map_points', $r) && $r['map_points'] !== null ? (string) $r['map_points'] : null,
    ];
}

/**
 * Fingerprint of trip content for offline cache invalidation (edits by any user).
 */
function womgo_trip_offline_revision(PDO $pdo, string $tripId): string
{
    $st = $pdo->prepare(
        'SELECT
            t.updated_at AS trip_updated,
            COALESCE(t.image_path, \'\') AS trip_image,
            (SELECT COUNT(*) FROM trip_items WHERE trip_id = t.id) AS item_count,
            (SELECT COALESCE(MAX(updated_at), \'1970-01-01 00:00:00\') FROM trip_items WHERE trip_id = t.id) AS items_updated,
            (SELECT COALESCE(GROUP_CONCAT(CONCAT(ti.id, \':\', ti.updated_at, \':\', ti.sort_order) ORDER BY ti.id SEPARATOR \'|\'), \'\')
                FROM trip_items ti WHERE ti.trip_id = t.id) AS items_sig,
            (SELECT COUNT(*) FROM item_attachments ia INNER JOIN trip_items ti ON ti.id = ia.item_id WHERE ti.trip_id = t.id) AS item_att_count,
            (SELECT COALESCE(MAX(ia.created_at), \'1970-01-01 00:00:00\') FROM item_attachments ia INNER JOIN trip_items ti ON ti.id = ia.item_id WHERE ti.trip_id = t.id) AS item_att_created,
            (SELECT COALESCE(GROUP_CONCAT(CONCAT(ia.id, \':\', ia.original_name) ORDER BY ia.id SEPARATOR \'|\'), \'\')
                FROM item_attachments ia INNER JOIN trip_items ti ON ti.id = ia.item_id WHERE ti.trip_id = t.id) AS item_att_sig,
            (SELECT COUNT(*) FROM trip_attachments WHERE trip_id = t.id) AS trip_att_count,
            (SELECT COALESCE(MAX(created_at), \'1970-01-01 00:00:00\') FROM trip_attachments WHERE trip_id = t.id) AS trip_att_created,
            (SELECT COALESCE(GROUP_CONCAT(CONCAT(id, \':\', original_name) ORDER BY id SEPARATOR \'|\'), \'\')
                FROM trip_attachments WHERE trip_id = t.id) AS trip_att_sig
         FROM trips t
         WHERE t.id = ?
         LIMIT 1'
    );
    $st->execute([$tripId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return '';
    }

    $parts = [
        'tu:' . ($row['trip_updated'] ?? ''),
        'img:' . ($row['trip_image'] ?? ''),
        'ic:' . ($row['item_count'] ?? '0'),
        'iu:' . ($row['items_updated'] ?? ''),
        'is:' . ($row['items_sig'] ?? ''),
        'iac:' . ($row['item_att_count'] ?? '0'),
        'iat:' . ($row['item_att_created'] ?? ''),
        'ias:' . ($row['item_att_sig'] ?? ''),
        'tac:' . ($row['trip_att_count'] ?? '0'),
        'tat:' . ($row['trip_att_created'] ?? ''),
        'tas:' . ($row['trip_att_sig'] ?? ''),
    ];

    if (womgo_itinerary_sections_ready($pdo)) {
        $secSt = $pdo->prepare(
            'SELECT
                COUNT(*) AS section_count,
                COALESCE(MAX(updated_at), \'1970-01-01 00:00:00\') AS sections_updated,
                COALESCE(GROUP_CONCAT(CONCAT(id, \':\', updated_at, \':\', sort_order, \':\', title) ORDER BY id SEPARATOR \'|\'), \'\') AS sections_sig
             FROM itinerary_sections
             WHERE trip_id = ?'
        );
        $secSt->execute([$tripId]);
        $sec = $secSt->fetch(PDO::FETCH_ASSOC);
        if (is_array($sec)) {
            $parts[] = 'sc:' . ($sec['section_count'] ?? '0');
            $parts[] = 'su:' . ($sec['sections_updated'] ?? '');
            $parts[] = 'ss:' . ($sec['sections_sig'] ?? '');
        }
    }

    return hash('sha256', implode("\n", $parts));
}

function womgo_user_is_trip_owner(array $trip, string $userId): bool
{
    return ($trip['owner_user_id'] ?? '') === $userId;
}

function womgo_user_can_edit_trip(PDO $pdo, string $tripId, string $userId): bool
{
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null) {
        return false;
    }
    if (womgo_user_is_trip_owner($trip, $userId)) {
        return true;
    }
    $st = $pdo->prepare('SELECT 1 FROM trip_members WHERE trip_id = ? AND user_id = ? LIMIT 1');
    $st->execute([$tripId, $userId]);

    return $st->fetch() !== false;
}

/**
 * Trip must exist. Anyone with the link may view.
 *
 * @return array{id:string,owner_user_id:string,name:string,destination:string,start_date:?string,end_date:?string,description:?string}
 */
function womgo_require_trip_view(PDO $pdo, string $tripId): array
{
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Trip not found</title></head><body>';
        echo '<p>Trip not found.</p><p><a href="index.php">Back to trips</a></p></body></html>';
        exit;
    }

    return $trip;
}

/**
 * Trip must exist and $userId may edit (owner or participant).
 *
 * @return array{id:string,owner_user_id:string,name:string,destination:string,start_date:?string,end_date:?string,description:?string}
 */
function womgo_require_trip_edit(PDO $pdo, string $tripId, string $userId): array
{
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null || !womgo_user_can_edit_trip($pdo, $tripId, $userId)) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Trip not found</title></head><body>';
        echo '<p>Trip not found.</p><p><a href="index.php">Back to trips</a></p></body></html>';
        exit;
    }

    return $trip;
}

/**
 * @deprecated Use womgo_require_trip_edit()
 * @return array{id:string,owner_user_id:string,name:string,destination:string,start_date:?string,end_date:?string,description:?string}
 */
function womgo_require_trip_for_user(PDO $pdo, string $tripId, string $userId): array
{
    return womgo_require_trip_edit($pdo, $tripId, $userId);
}

/**
 * @return list<array{user_id:string,name:string,email:string,role:string,created_at:string}>
 */
function womgo_list_trip_members(PDO $pdo, string $tripId): array
{
    $st = $pdo->prepare(
        'SELECT m.user_id, m.role, m.created_at, u.name, u.email
         FROM trip_members m
         JOIN users u ON u.id = m.user_id
         WHERE m.trip_id = ?
         ORDER BY m.created_at ASC'
    );
    $st->execute([$tripId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'user_id' => (string) $r['user_id'],
            'name' => (string) $r['name'],
            'email' => (string) $r['email'],
            'role' => (string) $r['role'],
            'created_at' => (string) $r['created_at'],
        ];
    }

    return $out;
}

/**
 * Active members plus pending email invites for the trip edit UI.
 *
 * @return list<array{user_id:string,name:string,email:string,role:string,created_at:string,status:string,invite_id:?int}>
 */
function womgo_list_trip_participants(PDO $pdo, string $tripId): array
{
    $out = [];
    foreach (womgo_list_trip_members($pdo, $tripId) as $m) {
        $out[] = $m + ['status' => 'active', 'invite_id' => null];
    }

    try {
        $st = $pdo->prepare(
            'SELECT id, email, role, created_at
             FROM trip_member_invites
             WHERE trip_id = ?
             ORDER BY created_at ASC'
        );
        $st->execute([$tripId]);
        foreach ($st->fetchAll() as $r) {
            $out[] = [
                'user_id' => '',
                'name' => '',
                'email' => (string) $r['email'],
                'role' => (string) $r['role'],
                'created_at' => (string) $r['created_at'],
                'status' => 'pending',
                'invite_id' => (int) $r['id'],
            ];
        }
    } catch (PDOException $e) {
        // trip_member_invites not migrated yet.
    }

    return $out;
}

/**
 * Turn pending email invites into trip_members for a new or existing user.
 */
function womgo_claim_trip_member_invites_for_user(PDO $pdo, string $userId, string $emailRaw): void
{
    $email = womgo_normalize_email($emailRaw);
    if ($email === '') {
        return;
    }

    try {
        $st = $pdo->prepare('SELECT trip_id, role FROM trip_member_invites WHERE email = ?');
        $st->execute([$email]);
        $invites = $st->fetchAll();
    } catch (PDOException $e) {
        return;
    }

    if ($invites === []) {
        return;
    }

    foreach ($invites as $inv) {
        $tripId = (string) $inv['trip_id'];
        $role = (string) $inv['role'];
        $trip = womgo_get_trip($pdo, $tripId);
        if ($trip === null || $trip['owner_user_id'] === $userId) {
            continue;
        }
        $chk = $pdo->prepare('SELECT 1 FROM trip_members WHERE trip_id = ? AND user_id = ? LIMIT 1');
        $chk->execute([$tripId, $userId]);
        if ($chk->fetch() === false) {
            $pdo->prepare('INSERT INTO trip_members (trip_id, user_id, role) VALUES (?, ?, ?)')
                ->execute([$tripId, $userId, $role !== '' ? $role : 'editor']);
        }
    }

    $pdo->prepare('DELETE FROM trip_member_invites WHERE email = ?')->execute([$email]);
}

/**
 * Add a participant by email.
 *
 * @return array{error:?string,pending:bool}
 */
function womgo_add_trip_member_by_email(PDO $pdo, string $tripId, string $inviterUserId, string $emailRaw): array
{
    $email = womgo_normalize_email($emailRaw);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'Please enter a valid email address.', 'pending' => false];
    }
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null || !womgo_user_can_edit_trip($pdo, $tripId, $inviterUserId)) {
        return ['error' => 'You do not have permission to invite participants on this trip.', 'pending' => false];
    }

    $ownerSt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
    $ownerSt->execute([$trip['owner_user_id']]);
    $ownerRow = $ownerSt->fetch();
    if ($ownerRow !== false && womgo_normalize_email((string) $ownerRow['email']) === $email) {
        return ['error' => 'That person is already the owner of this trip.', 'pending' => false];
    }

    $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $row = $st->fetch();

    if ($row !== false) {
        $memberId = (string) $row['id'];
        $chk = $pdo->prepare('SELECT 1 FROM trip_members WHERE trip_id = ? AND user_id = ? LIMIT 1');
        $chk->execute([$tripId, $memberId]);
        if ($chk->fetch() !== false) {
            return ['error' => 'That person is already a participant on this trip.', 'pending' => false];
        }
        $pdo->prepare('INSERT INTO trip_members (trip_id, user_id, role) VALUES (?, ?, ?)')
            ->execute([$tripId, $memberId, 'editor']);
        try {
            $pdo->prepare('DELETE FROM trip_member_invites WHERE trip_id = ? AND email = ?')
                ->execute([$tripId, $email]);
        } catch (PDOException $e) {
            // ignore
        }

        return ['error' => null, 'pending' => false];
    }

    try {
        $pendingChk = $pdo->prepare('SELECT 1 FROM trip_member_invites WHERE trip_id = ? AND email = ? LIMIT 1');
        $pendingChk->execute([$tripId, $email]);
        if ($pendingChk->fetch() !== false) {
            return ['error' => 'That email has already been invited to this trip.', 'pending' => false];
        }
        $pdo->prepare(
            'INSERT INTO trip_member_invites (trip_id, email, role, invited_by_user_id) VALUES (?, ?, ?, ?)'
        )->execute([$tripId, $email, 'editor', $inviterUserId]);
    } catch (PDOException $e) {
        return [
            'error' => 'Pending invites are not available yet. Run the trip_member_invites migration in sql/schema.sql.',
            'pending' => false,
        ];
    }

    return ['error' => null, 'pending' => true];
}

function womgo_remove_trip_member_invite(PDO $pdo, string $tripId, string $actorUserId, int $inviteId): bool
{
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null || !womgo_user_can_edit_trip($pdo, $tripId, $actorUserId) || $inviteId <= 0) {
        return false;
    }
    try {
        $st = $pdo->prepare('DELETE FROM trip_member_invites WHERE id = ? AND trip_id = ?');
        $st->execute([$inviteId, $tripId]);
    } catch (PDOException $e) {
        return false;
    }

    return $st->rowCount() > 0;
}

function womgo_remove_trip_member(PDO $pdo, string $tripId, string $actorUserId, string $memberUserId): bool
{
    $trip = womgo_get_trip($pdo, $tripId);
    if ($trip === null || !womgo_user_can_edit_trip($pdo, $tripId, $actorUserId)) {
        return false;
    }
    // The trip owner can never be removed as a participant.
    if (womgo_user_is_trip_owner($trip, $memberUserId)) {
        return false;
    }
    $st = $pdo->prepare('DELETE FROM trip_members WHERE trip_id = ? AND user_id = ?');
    $st->execute([$tripId, $memberUserId]);

    return $st->rowCount() > 0;
}

/**
 * Whether the trip_items.review_notes column is available. Tries to add it once
 * per request on older installs, but degrades gracefully (returning false) when
 * the database user cannot run the migration, so pages never hard-fail.
 */
function womgo_trip_items_has_review_notes(PDO $pdo): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }

    try {
        $col = $pdo->query("SHOW COLUMNS FROM trip_items LIKE 'review_notes'")->fetch();
        if ($col === false) {
            $pdo->exec('ALTER TABLE trip_items ADD COLUMN review_notes TEXT NULL DEFAULT NULL AFTER rating');
            $col = $pdo->query("SHOW COLUMNS FROM trip_items LIKE 'review_notes'")->fetch();
        }
        $has = $col !== false;
    } catch (Throwable $e) {
        $has = false;
    }

    return $has;
}

/**
 * Whether the trip_items.website column is available. Tries to add it once per
 * request on older installs, degrading gracefully when it cannot be created.
 */
function womgo_trip_items_has_website(PDO $pdo): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }

    try {
        $col = $pdo->query("SHOW COLUMNS FROM trip_items LIKE 'website'")->fetch();
        if ($col === false) {
            $pdo->exec('ALTER TABLE trip_items ADD COLUMN website VARCHAR(500) NULL DEFAULT NULL AFTER location');
            $col = $pdo->query("SHOW COLUMNS FROM trip_items LIKE 'website'")->fetch();
        }
        $has = $col !== false;
    } catch (Throwable $e) {
        $has = false;
    }

    return $has;
}

/**
 * Whether trip_items.price_amount / price_currency are available.
 */
function womgo_trip_items_has_price(PDO $pdo): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }

    try {
        $col = $pdo->query("SHOW COLUMNS FROM trip_items LIKE 'price_amount'")->fetch();
        if ($col === false) {
            $pdo->exec('ALTER TABLE trip_items ADD COLUMN price_amount DECIMAL(12,2) NULL DEFAULT NULL AFTER notes');
            $pdo->exec('ALTER TABLE trip_items ADD COLUMN price_currency CHAR(3) NULL DEFAULT NULL AFTER price_amount');
            $col = $pdo->query("SHOW COLUMNS FROM trip_items LIKE 'price_amount'")->fetch();
        }
        $has = $col !== false;
    } catch (Throwable $e) {
        $has = false;
    }

    return $has;
}

/** Common ISO 4217 codes (suggested in import docs). @return list<string> */
function womgo_price_currencies(): array
{
    return ['EUR', 'DKK', 'SEK', 'NOK', 'GBP', 'USD', 'CHF', 'PLN', 'CZK', 'HUF', 'ISK', 'CAD', 'AUD', 'JPY'];
}

function womgo_normalize_price_currency(string $raw): ?string
{
    $code = strtoupper(trim($raw));
    if ($code === '') {
        return null;
    }
    if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
        return null;
    }

    return $code;
}

function womgo_normalize_price_amount(string $raw): ?string
{
    // Strip regular, no-break and narrow no-break spaces (fr grouping).
    $s = trim(str_replace(["\xc2\xa0", "\xe2\x80\xaf", ' '], '', $raw));
    if ($s === '') {
        return null;
    }

    $lastComma = strrpos($s, ',');
    $lastDot = strrpos($s, '.');

    if ($lastComma !== false && $lastDot !== false) {
        // Both separators: the right-most one is the decimal separator.
        if ($lastComma > $lastDot) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } else {
            $s = str_replace(',', '', $s);
        }
    } elseif ($lastComma !== false) {
        // Comma only: repeated 3-digit groups mean thousands (1,234,567), else decimal.
        if (preg_match('/^\d{1,3}(?:,\d{3})+$/', $s) === 1) {
            $s = str_replace(',', '', $s);
        } else {
            $s = str_replace(',', '.', $s);
        }
    } elseif ($lastDot !== false && preg_match('/^\d{1,3}(?:\.\d{3})+$/', $s) === 1) {
        // Dot only in repeated 3-digit groups means thousands (1.234.567).
        $s = str_replace('.', '', $s);
    }

    if (preg_match('/^\d+(?:\.\d{1,2})?$/', $s) !== 1) {
        return null;
    }
    $value = (float) $s;
    if ($value < 0 || $value > 9999999999.99) {
        return null;
    }

    return number_format($value, 2, '.', '');
}

/**
 * @return array{amount:?string,currency:?string,error:string}
 */
function womgo_parse_item_price_input(string $amountRaw, string $currencyRaw): array
{
    $amount = womgo_normalize_price_amount($amountRaw);
    if ($amount === null) {
        if (trim($amountRaw) !== '') {
            return ['amount' => null, 'currency' => null, 'error' => womgo_t('itemedit.err_price')];
        }
        if (trim($currencyRaw) !== '' && womgo_normalize_price_currency($currencyRaw) === null) {
            return ['amount' => null, 'currency' => null, 'error' => womgo_t('itemedit.err_price_currency_invalid')];
        }

        return ['amount' => null, 'currency' => null, 'error' => ''];
    }

    $currency = womgo_normalize_price_currency($currencyRaw);
    if ($currency === null) {
        return ['amount' => null, 'currency' => null, 'error' => womgo_t('itemedit.err_price_currency')];
    }

    return ['amount' => $amount, 'currency' => $currency, 'error' => ''];
}

function womgo_format_price_amount_for_input(?string $amount): string
{
    if ($amount === null || $amount === '') {
        return '';
    }
    $value = (float) $amount;
    if (class_exists(NumberFormatter::class)) {
        $fmt = new NumberFormatter(womgo_intl_locale(), NumberFormatter::DECIMAL);
        $fmt->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $fmt->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $fmt->setAttribute(NumberFormatter::GROUPING_USED, 1);
        $formatted = $fmt->format($value);
        if ($formatted !== false) {
            return $formatted;
        }
    }
    [$dec, $thousands] = match (womgo_locale()) {
        'da' => [',', '.'],
        'fr' => [',', ' '],
        default => ['.', ','],
    };

    return rtrim(rtrim(number_format($value, 2, $dec, $thousands), '0'), $dec);
}

function womgo_format_item_price(?string $amount, ?string $currency): ?string
{
    if ($amount === null || $currency === null || $amount === '' || $currency === '') {
        return null;
    }
    $num = (float) $amount;
    if (class_exists(NumberFormatter::class)) {
        $fmt = new NumberFormatter(womgo_intl_locale(), NumberFormatter::CURRENCY);
        $formatted = $fmt->formatCurrency($num, $currency);
        if ($formatted !== false) {
            return $formatted;
        }
    }
    $dec = match (womgo_locale()) {
        'da', 'fr' => ',',
        default => '.',
    };
    $thousands = match (womgo_locale()) {
        'da' => '.',
        'fr' => ' ',
        default => ',',
    };

    return $currency . ' ' . number_format($num, 2, $dec, $thousands);
}

/**
 * Persist the optional price for an item, no-op on installs that lack the columns.
 */
function womgo_set_trip_item_price(PDO $pdo, string $itemId, string $tripId, ?string $amount, ?string $currency): void
{
    if (!womgo_trip_items_has_price($pdo)) {
        return;
    }
    $pdo->prepare('UPDATE trip_items SET price_amount = ?, price_currency = ? WHERE id = ? AND trip_id = ?')
        ->execute([$amount, $currency, $itemId, $tripId]);
}

/** Most recently used price currency on a trip, or null when none is set yet. */
function womgo_trip_last_price_currency(PDO $pdo, string $tripId, ?string $excludeItemId = null): ?string
{
    if (!womgo_trip_items_has_price($pdo)) {
        return null;
    }
    $sql = 'SELECT price_currency FROM trip_items
        WHERE trip_id = ? AND price_currency IS NOT NULL AND price_currency != \'\'';
    $params = [$tripId];
    if ($excludeItemId !== null) {
        $sql .= ' AND id != ?';
        $params[] = $excludeItemId;
    }
    $sql .= ' ORDER BY updated_at DESC LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $code = $st->fetchColumn();

    return is_string($code) ? womgo_normalize_price_currency($code) : null;
}

/**
 * Sum priced items by type (converted to DKK where possible) and track unconverted amounts.
 *
 * @param list<array{item_type:string,price_amount:?string,price_currency:?string}> $items
 * @return array{
 *   total_dkk:string,
 *   by_type:array<string,string>,
 *   unconverted:array<string,string>,
 *   unconverted_by_type:array<string,array<string,string>>
 * }|null
 */
function womgo_trip_expense_breakdown(array $items): ?array
{
    require_once __DIR__ . '/exchange-rates.php';
    $eurRates = womgo_eur_base_exchange_rates();

    $byType = [];
    $unconvertedByType = [];
    foreach (womgo_item_types() as $type) {
        $byType[$type] = '0.00';
        $unconvertedByType[$type] = [];
    }
    $unconverted = [];
    $hasAny = false;

    foreach ($items as $it) {
        $amount = $it['price_amount'] ?? null;
        $currency = $it['price_currency'] ?? null;
        if ($amount === null || $currency === null || $amount === '' || $currency === '') {
            continue;
        }
        $code = womgo_normalize_price_currency((string) $currency);
        if ($code === null || !is_numeric($amount)) {
            continue;
        }
        $normalized = number_format((float) $amount, 2, '.', '');
        $type = womgo_normalize_item_type((string) ($it['item_type'] ?? 'activity')) ?? 'other';

        $dkkAmount = $eurRates !== null
            ? womgo_convert_amount_to_dkk($normalized, $code, $eurRates)
            : null;
        if ($dkkAmount !== null) {
            $byType[$type] = bcadd($byType[$type], $dkkAmount, 2);
        } else {
            $unconvertedByType[$type][$code] = isset($unconvertedByType[$type][$code])
                ? bcadd($unconvertedByType[$type][$code], $normalized, 2)
                : $normalized;
            $unconverted[$code] = isset($unconverted[$code])
                ? bcadd($unconverted[$code], $normalized, 2)
                : $normalized;
        }
        $hasAny = true;
    }

    if (!$hasAny) {
        return null;
    }

    $totalDkk = '0.00';
    $byTypeNonZero = [];
    foreach ($byType as $type => $amount) {
        if (bccomp($amount, '0', 2) === 1) {
            $byTypeNonZero[$type] = $amount;
            $totalDkk = bcadd($totalDkk, $amount, 2);
        }
    }

    $unconvertedByTypeNonZero = [];
    foreach ($unconvertedByType as $type => $currencies) {
        if ($currencies === []) {
            continue;
        }
        ksort($currencies);
        $unconvertedByTypeNonZero[$type] = $currencies;
    }

    ksort($unconverted);

    return [
        'total_dkk' => $totalDkk,
        'by_type' => $byTypeNonZero,
        'unconverted' => $unconverted,
        'unconverted_by_type' => $unconvertedByTypeNonZero,
    ];
}

/**
 * @param array{total_dkk:string,unconverted:array<string,string>} $breakdown
 */
function womgo_format_expense_summary_label(array $breakdown, string $displayCurrency = 'DKK'): string
{
    $parts = [];
    if (bccomp($breakdown['total_dkk'], '0', 2) === 1) {
        require_once __DIR__ . '/exchange-rates.php';
        $eurRates = womgo_eur_base_exchange_rates();
        $amount = $displayCurrency === 'DKK'
            ? $breakdown['total_dkk']
            : ($eurRates !== null
                ? womgo_convert_dkk_to_currency($breakdown['total_dkk'], $displayCurrency, $eurRates)
                : null);
        if ($amount !== null) {
            $formatted = womgo_format_item_price($amount, $displayCurrency);
            if ($formatted !== null) {
                $parts[] = $formatted;
            }
        }
    }
    foreach ($breakdown['unconverted'] as $code => $amount) {
        $label = womgo_format_item_price($amount, $code);
        if ($label !== null) {
            $parts[] = $label;
        }
    }

    return implode(' + ', $parts);
}

/**
 * Whether itinerary_sections and trip_items.section_id are available.
 */
function womgo_itinerary_sections_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        womgo_db_ensure_itinerary_sections($pdo);
        $pdo->query('SELECT 1 FROM itinerary_sections LIMIT 1');
        $ready = womgo_db_has_column($pdo, 'trip_items', 'section_id');
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * @return list<array{id:string,trip_id:string,title:string,sort_order:int}>
 */
function womgo_list_itinerary_sections(PDO $pdo, string $tripId): array
{
    if (!womgo_itinerary_sections_ready($pdo)) {
        return [];
    }
    $st = $pdo->prepare(
        'SELECT id, trip_id, title, sort_order
         FROM itinerary_sections
         WHERE trip_id = ?
         ORDER BY sort_order ASC, created_at ASC'
    );
    $st->execute([$tripId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'trip_id' => (string) $r['trip_id'],
            'title' => (string) $r['title'],
            'sort_order' => (int) $r['sort_order'],
        ];
    }

    return $out;
}

/**
 * @return array{id:string,trip_id:string,title:string,sort_order:int}|null
 */
function womgo_get_itinerary_section(PDO $pdo, string $sectionId): ?array
{
    if (!womgo_itinerary_sections_ready($pdo)) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, trip_id, title, sort_order
         FROM itinerary_sections
         WHERE id = ?
         LIMIT 1'
    );
    $st->execute([$sectionId]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }

    return [
        'id' => (string) $r['id'],
        'trip_id' => (string) $r['trip_id'],
        'title' => (string) $r['title'],
        'sort_order' => (int) $r['sort_order'],
    ];
}

function womgo_create_itinerary_section(PDO $pdo, string $tripId, string $userId, string $title): string
{
    womgo_require_trip_edit($pdo, $tripId, $userId);
    if (!womgo_itinerary_sections_ready($pdo)) {
        throw new RuntimeException('Sections are not available.');
    }
    $title = trim($title);
    if ($title === '') {
        throw new InvalidArgumentException('Section title is required.');
    }

    $maxSt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 AS next_sort FROM itinerary_sections WHERE trip_id = ?');
    $maxSt->execute([$tripId]);
    $nextSort = (int) ($maxSt->fetchColumn() ?: 0);
    $id = womgo_uuid_v4();
    $pdo->prepare(
        'INSERT INTO itinerary_sections (id, trip_id, title, sort_order) VALUES (?, ?, ?, ?)'
    )->execute([$id, $tripId, mb_substr($title, 0, 200), $nextSort]);

    return $id;
}

function womgo_rename_itinerary_section(PDO $pdo, string $sectionId, string $userId, string $title): void
{
    if (!womgo_itinerary_sections_ready($pdo)) {
        throw new RuntimeException('Sections are not available.');
    }
    $sec = womgo_get_itinerary_section($pdo, $sectionId);
    if ($sec === null) {
        throw new InvalidArgumentException('Section not found.');
    }
    womgo_require_trip_edit($pdo, $sec['trip_id'], $userId);
    $title = trim($title);
    if ($title === '') {
        throw new InvalidArgumentException('Section title is required.');
    }
    $pdo->prepare('UPDATE itinerary_sections SET title = ? WHERE id = ? AND trip_id = ?')
        ->execute([mb_substr($title, 0, 200), $sectionId, $sec['trip_id']]);
}

function womgo_delete_itinerary_section(PDO $pdo, string $sectionId, string $userId): void
{
    if (!womgo_itinerary_sections_ready($pdo)) {
        throw new RuntimeException('Sections are not available.');
    }
    $sec = womgo_get_itinerary_section($pdo, $sectionId);
    if ($sec === null) {
        throw new InvalidArgumentException('Section not found.');
    }
    womgo_require_trip_edit($pdo, $sec['trip_id'], $userId);
    $pdo->prepare('DELETE FROM itinerary_sections WHERE id = ? AND trip_id = ?')
        ->execute([$sectionId, $sec['trip_id']]);
}

/**
 * Persist named itinerary section order after drag-and-drop.
 *
 * @param list<string> $sectionIds
 */
function womgo_reorder_itinerary_sections(PDO $pdo, string $tripId, string $userId, array $sectionIds): void
{
    womgo_require_trip_edit($pdo, $tripId, $userId);
    if (!womgo_itinerary_sections_ready($pdo)) {
        throw new InvalidArgumentException('Sections are not available.');
    }

    $st = $pdo->prepare('SELECT id FROM itinerary_sections WHERE trip_id = ?');
    $st->execute([$tripId]);
    $expected = [];
    foreach ($st->fetchAll() as $row) {
        $expected[(string) $row['id']] = true;
    }

    $seen = [];
    $updates = [];
    $sort = 0;
    foreach ($sectionIds as $rawId) {
        if (!is_string($rawId)) {
            throw new InvalidArgumentException('Invalid section id.');
        }
        $sectionId = womgo_parse_uuid_param($rawId);
        if ($sectionId === null) {
            throw new InvalidArgumentException('Invalid section id.');
        }
        if (isset($seen[$sectionId])) {
            throw new InvalidArgumentException('Duplicate section id.');
        }
        if (!isset($expected[$sectionId])) {
            throw new InvalidArgumentException('Section does not belong to this trip.');
        }
        $seen[$sectionId] = true;
        $updates[] = ['id' => $sectionId, 'sort' => $sort++];
    }

    if (count($seen) !== count($expected)) {
        throw new InvalidArgumentException('All itinerary sections must be included.');
    }

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE itinerary_sections SET sort_order = ? WHERE id = ? AND trip_id = ?');
        foreach ($updates as $u) {
            $upd->execute([$u['sort'], $u['id'], $tripId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Shift sort_order up so a new item can be inserted at the top of a group.
 */
function womgo_bump_trip_item_sort_orders_for_top_insert(
    PDO $pdo,
    string $tripId,
    ?string $itemDate,
    ?string $sectionId,
): void {
    $sectionsReady = womgo_itinerary_sections_ready($pdo);
    if ($sectionId !== null && $sectionsReady) {
        if ($itemDate !== null) {
            $pdo->prepare(
                'UPDATE trip_items SET sort_order = sort_order + 1
                 WHERE trip_id = ? AND section_id = ? AND item_date = ?'
            )->execute([$tripId, $sectionId, $itemDate]);

            return;
        }
        $pdo->prepare(
            'UPDATE trip_items SET sort_order = sort_order + 1
             WHERE trip_id = ? AND section_id = ? AND item_date IS NULL'
        )->execute([$tripId, $sectionId]);

        return;
    }
    if ($itemDate !== null) {
        $sql = 'UPDATE trip_items SET sort_order = sort_order + 1 WHERE trip_id = ? AND item_date = ?';
        if ($sectionsReady) {
            $sql .= ' AND section_id IS NULL';
        }
        $pdo->prepare($sql)->execute([$tripId, $itemDate]);

        return;
    }
    $sql = 'UPDATE trip_items SET sort_order = sort_order + 1 WHERE trip_id = ? AND item_date IS NULL';
    if ($sectionsReady) {
        $sql .= ' AND section_id IS NULL';
    }
    $pdo->prepare($sql)->execute([$tripId]);
}

/**
 * Group itinerary items by date key ('' for undated). Undated first, then ascending dates.
 *
 * @param list<array{item_date:?string,item_time:?string,sort_order:int,id?:string}> $items
 * @return list<array{date:string,list:list<array>}>
 */
function womgo_group_itinerary_items_by_date(array $items): array
{
    $groups = [];
    foreach ($items as $it) {
        $key = $it['item_date'] ?? '';
        $key = is_string($key) ? $key : '';
        $groups[$key] = $groups[$key] ?? [];
        $groups[$key][] = $it;
    }
    $out = [];
    if (isset($groups[''])) {
        $out[] = ['date' => '', 'list' => womgo_sort_itinerary_group_items($groups[''])];
        unset($groups['']);
    }
    $dates = array_keys($groups);
    sort($dates);
    foreach ($dates as $dateKey) {
        $out[] = ['date' => $dateKey, 'list' => womgo_sort_itinerary_group_items($groups[$dateKey])];
    }

    return $out;
}

/**
 * Sort items within an itinerary group (date section, named section, or unscheduled).
 *
 * @param list<array{item_time:?string,sort_order:int,created_at?:string}> $items
 * @return list<array{item_time:?string,sort_order:int,created_at?:string}>
 */
function womgo_sort_itinerary_group_items(array $items): array
{
    usort($items, static function (array $a, array $b): int {
        $sortCmp = ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0);
        if ($sortCmp !== 0) {
            return $sortCmp;
        }
        $aTime = $a['item_time'] ?? null;
        $bTime = $b['item_time'] ?? null;
        $aHasTime = is_string($aTime) && $aTime !== '';
        $bHasTime = is_string($bTime) && $bTime !== '';
        if ($aHasTime && $bHasTime) {
            $timeCmp = strcmp($aTime, $bTime);
            if ($timeCmp !== 0) {
                return $timeCmp;
            }
        } elseif ($aHasTime !== $bHasTime) {
            return $aHasTime ? -1 : 1;
        }

        return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    });

    return $items;
}

/**
 * @return list<array{id:string,trip_id:string,item_date:?string,item_end_date:?string,item_time:?string,duration_minutes:?int,item_type:string,transport_mode:?string,flight_number:?string,title:string,location:string,website:?string,rating:?int,review_notes:?string,notes:?string,price_amount:?string,price_currency:?string,in_google_wallet:bool,sort_order:int,section_id:?string}>
 */
function womgo_list_trip_items(PDO $pdo, string $tripId): array
{
    $reviewCol = womgo_trip_items_has_review_notes($pdo) ? 'review_notes' : 'NULL AS review_notes';
    $websiteCol = womgo_trip_items_has_website($pdo) ? 'website' : 'NULL AS website';
    $priceCols = womgo_trip_items_has_price($pdo) ? 'price_amount, price_currency' : 'NULL AS price_amount, NULL AS price_currency';
    $sectionCol = womgo_itinerary_sections_ready($pdo) ? 'section_id' : 'NULL AS section_id';
    $st = $pdo->prepare(
        'SELECT id, trip_id, ' . $sectionCol . ', item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, ' . $websiteCol . ', rating, ' . $reviewCol . ', notes, ' . $priceCols . ', in_google_wallet, sort_order
         FROM trip_items
         WHERE trip_id = ?
         ORDER BY
            CASE WHEN item_date IS NULL THEN 1 ELSE 0 END,
            item_date ASC,
            sort_order ASC,
            CASE WHEN item_time IS NULL THEN 1 ELSE 0 END,
            item_time ASC,
            created_at ASC'
    );
    $st->execute([$tripId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'trip_id' => (string) $r['trip_id'],
            'section_id' => ($r['section_id'] ?? null) === null ? null : (string) $r['section_id'],
            'item_date' => $r['item_date'] === null ? null : (string) $r['item_date'],
            'item_end_date' => $r['item_end_date'] === null ? null : (string) $r['item_end_date'],
            'item_time' => $r['item_time'] === null ? null : (string) $r['item_time'],
            'duration_minutes' => $r['duration_minutes'] === null ? null : (int) $r['duration_minutes'],
            'item_type' => (string) ($r['item_type'] ?? 'activity'),
            'transport_mode' => $r['transport_mode'] === null ? null : (string) $r['transport_mode'],
            'flight_number' => $r['flight_number'] === null ? null : (string) $r['flight_number'],
            'title' => (string) $r['title'],
            'location' => (string) $r['location'],
            'website' => $r['website'] === null ? null : (string) $r['website'],
            'rating' => $r['rating'] === null ? null : (int) $r['rating'],
            'review_notes' => $r['review_notes'] === null ? null : (string) $r['review_notes'],
            'notes' => $r['notes'] === null ? null : (string) $r['notes'],
            'price_amount' => $r['price_amount'] === null ? null : (string) $r['price_amount'],
            'price_currency' => $r['price_currency'] === null ? null : (string) $r['price_currency'],
            'in_google_wallet' => (int) ($r['in_google_wallet'] ?? 0) === 1,
            'sort_order' => (int) $r['sort_order'],
        ];
    }

    return $out;
}

/**
 * @return array{id:string,trip_id:string,section_id:?string,item_date:?string,item_end_date:?string,item_time:?string,duration_minutes:?int,item_type:string,transport_mode:?string,flight_number:?string,title:string,location:string,website:?string,rating:?int,review_notes:?string,notes:?string,price_amount:?string,price_currency:?string,in_google_wallet:bool,sort_order:int}|null
 */
function womgo_get_trip_item(PDO $pdo, string $itemId): ?array
{
    $reviewCol = womgo_trip_items_has_review_notes($pdo) ? 'review_notes' : 'NULL AS review_notes';
    $websiteCol = womgo_trip_items_has_website($pdo) ? 'website' : 'NULL AS website';
    $priceCols = womgo_trip_items_has_price($pdo) ? 'price_amount, price_currency' : 'NULL AS price_amount, NULL AS price_currency';
    $sectionCol = womgo_itinerary_sections_ready($pdo) ? 'section_id' : 'NULL AS section_id';
    $st = $pdo->prepare(
        'SELECT id, trip_id, ' . $sectionCol . ', item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, ' . $websiteCol . ', rating, ' . $reviewCol . ', notes, ' . $priceCols . ', in_google_wallet, sort_order
         FROM trip_items WHERE id = ? LIMIT 1'
    );
    $st->execute([$itemId]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }

    return [
        'id' => (string) $r['id'],
        'trip_id' => (string) $r['trip_id'],
        'section_id' => ($r['section_id'] ?? null) === null ? null : (string) $r['section_id'],
        'item_date' => $r['item_date'] === null ? null : (string) $r['item_date'],
        'item_end_date' => $r['item_end_date'] === null ? null : (string) $r['item_end_date'],
        'item_time' => $r['item_time'] === null ? null : (string) $r['item_time'],
        'duration_minutes' => $r['duration_minutes'] === null ? null : (int) $r['duration_minutes'],
        'item_type' => (string) ($r['item_type'] ?? 'activity'),
        'transport_mode' => $r['transport_mode'] === null ? null : (string) $r['transport_mode'],
        'flight_number' => $r['flight_number'] === null ? null : (string) $r['flight_number'],
        'title' => (string) $r['title'],
        'location' => (string) $r['location'],
        'website' => $r['website'] === null ? null : (string) $r['website'],
        'rating' => $r['rating'] === null ? null : (int) $r['rating'],
        'review_notes' => $r['review_notes'] === null ? null : (string) $r['review_notes'],
        'notes' => $r['notes'] === null ? null : (string) $r['notes'],
        'price_amount' => $r['price_amount'] === null ? null : (string) $r['price_amount'],
        'price_currency' => $r['price_currency'] === null ? null : (string) $r['price_currency'],
        'in_google_wallet' => (int) ($r['in_google_wallet'] ?? 0) === 1,
        'sort_order' => (int) $r['sort_order'],
    ];
}

/**
 * Maximum length of a short "review notes" comment left when rating an item.
 */
const WOMGO_REVIEW_NOTES_MAX = 300;

/**
 * Update the rating, review notes and location for a single itinerary item.
 * Pass a null rating to clear the rating; review notes and location are trimmed
 * and capped to their column limits.
 */
function womgo_update_trip_item_rating(PDO $pdo, string $itemId, string $tripId, ?int $rating, string $reviewNotes, string $location): void
{
    $reviewNotes = mb_substr(trim($reviewNotes), 0, WOMGO_REVIEW_NOTES_MAX);
    $location = mb_substr(trim($location), 0, 200);
    if (womgo_trip_items_has_review_notes($pdo)) {
        $pdo->prepare('UPDATE trip_items SET rating = ?, review_notes = ?, location = ? WHERE id = ? AND trip_id = ?')
            ->execute([
                $rating,
                $reviewNotes === '' ? null : $reviewNotes,
                $location,
                $itemId,
                $tripId,
            ]);

        return;
    }

    $pdo->prepare('UPDATE trip_items SET rating = ?, location = ? WHERE id = ? AND trip_id = ?')
        ->execute([$rating, $location, $itemId, $tripId]);
}

/**
 * Persist the optional website link for an item, no-op on installs that lack the column.
 */
function womgo_set_trip_item_website(PDO $pdo, string $itemId, string $tripId, ?string $website): void
{
    if (!womgo_trip_items_has_website($pdo)) {
        return;
    }
    $pdo->prepare('UPDATE trip_items SET website = ? WHERE id = ? AND trip_id = ?')
        ->execute([$website, $itemId, $tripId]);
}

/**
 * @return list<array{id:string,item_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,created_at:string}>
 */
function womgo_list_item_attachments(PDO $pdo, string $itemId): array
{
    $st = $pdo->prepare(
        'SELECT id, item_id, file_path, original_name, mime_type, file_size, created_at
         FROM item_attachments
         WHERE item_id = ?
         ORDER BY created_at ASC'
    );
    $st->execute([$itemId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'item_id' => (string) $r['item_id'],
            'file_path' => (string) $r['file_path'],
            'original_name' => (string) $r['original_name'],
            'mime_type' => $r['mime_type'] === null ? null : (string) $r['mime_type'],
            'file_size' => $r['file_size'] === null ? null : (int) $r['file_size'],
            'created_at' => (string) $r['created_at'],
        ];
    }
    return $out;
}

/**
 * Get attachment row + ownership info by attachment id.
 *
 * @return array{id:string,item_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,trip_id:string,trip_name:string,owner_user_id:string,item_title:string}|null
 */
function womgo_get_attachment_with_owner(PDO $pdo, string $attachmentId): ?array
{
    $st = $pdo->prepare(
        'SELECT a.id, a.item_id, a.file_path, a.original_name, a.mime_type, a.file_size,
                i.trip_id, i.title AS item_title,
                t.name AS trip_name, t.owner_user_id
         FROM item_attachments a
         JOIN trip_items i ON i.id = a.item_id
         JOIN trips t ON t.id = i.trip_id
         WHERE a.id = ?
         LIMIT 1'
    );
    $st->execute([$attachmentId]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }
    return [
        'id' => (string) $r['id'],
        'item_id' => (string) $r['item_id'],
        'file_path' => (string) $r['file_path'],
        'original_name' => (string) $r['original_name'],
        'mime_type' => $r['mime_type'] === null ? null : (string) $r['mime_type'],
        'file_size' => $r['file_size'] === null ? null : (int) $r['file_size'],
        'trip_id' => (string) $r['trip_id'],
        'trip_name' => (string) $r['trip_name'],
        'owner_user_id' => (string) $r['owner_user_id'],
        'item_title' => (string) $r['item_title'],
    ];
}

/**
 * Files attached to a trip's overall notes & tips.
 *
 * @return list<array{id:string,trip_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,created_at:string}>
 */
function womgo_list_trip_attachments(PDO $pdo, string $tripId): array
{
    $out = [];
    try {
        $st = $pdo->prepare(
            'SELECT id, trip_id, file_path, original_name, mime_type, file_size, created_at
             FROM trip_attachments
             WHERE trip_id = ?
             ORDER BY created_at ASC'
        );
        $st->execute([$tripId]);
        foreach ($st->fetchAll() as $r) {
            $out[] = [
                'id' => (string) $r['id'],
                'trip_id' => (string) $r['trip_id'],
                'file_path' => (string) $r['file_path'],
                'original_name' => (string) $r['original_name'],
                'mime_type' => $r['mime_type'] === null ? null : (string) $r['mime_type'],
                'file_size' => $r['file_size'] === null ? null : (int) $r['file_size'],
                'created_at' => (string) $r['created_at'],
            ];
        }
    } catch (PDOException $e) {
        // trip_attachments not migrated yet.
    }

    return $out;
}

/**
 * Get a trip attachment row + owning trip info by attachment id.
 *
 * @return array{id:string,trip_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,trip_name:string,owner_user_id:string}|null
 */
function womgo_get_trip_attachment_with_owner(PDO $pdo, string $attachmentId): ?array
{
    try {
        $st = $pdo->prepare(
            'SELECT a.id, a.trip_id, a.file_path, a.original_name, a.mime_type, a.file_size,
                    t.name AS trip_name, t.owner_user_id
             FROM trip_attachments a
             JOIN trips t ON t.id = a.trip_id
             WHERE a.id = ?
             LIMIT 1'
        );
        $st->execute([$attachmentId]);
    } catch (PDOException $e) {
        return null;
    }
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }

    return [
        'id' => (string) $r['id'],
        'trip_id' => (string) $r['trip_id'],
        'file_path' => (string) $r['file_path'],
        'original_name' => (string) $r['original_name'],
        'mime_type' => $r['mime_type'] === null ? null : (string) $r['mime_type'],
        'file_size' => $r['file_size'] === null ? null : (int) $r['file_size'],
        'trip_name' => (string) $r['trip_name'],
        'owner_user_id' => (string) $r['owner_user_id'],
    ];
}

/**
 * Store uploaded note attachments (a PHP $_FILES["..."] multi-file array) for a trip.
 * Best-effort: individual file failures are skipped silently.
 */
function womgo_store_trip_note_attachments(PDO $pdo, string $tripId, mixed $files): void
{
    if (!is_array($files)) {
        return;
    }
    $names = $files['name'] ?? null;
    $tmpNames = $files['tmp_name'] ?? null;
    $errors = $files['error'] ?? null;
    $sizes = $files['size'] ?? null;
    if (!is_array($names) || !is_array($tmpNames) || !is_array($errors)) {
        return;
    }

    $n = count($names);
    for ($i = 0; $i < $n; $i++) {
        $err = (int) ($errors[$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $fileArr = [
            'name' => (string) ($names[$i] ?? 'file'),
            'tmp_name' => (string) ($tmpNames[$i] ?? ''),
            'error' => $err,
            'size' => is_array($sizes) ? ($sizes[$i] ?? null) : null,
        ];
        try {
            $stored = womgo_store_uploaded_file($fileArr, 'trip-attachments');
            $pdo->prepare(
                'INSERT INTO trip_attachments (id, trip_id, file_path, original_name, mime_type, file_size)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                womgo_uuid_v4(),
                $tripId,
                $stored['rel_path'],
                $stored['original_name'],
                $stored['mime'],
                $stored['size'],
            ]);
        } catch (Throwable $eUp) {
            // Best-effort: ignore single-file failures.
        }
    }
}

/**
 * Store uploaded attachments for a trip item.
 * Best-effort: individual file failures are skipped silently.
 *
 * @return list<array{id:string,item_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int}>
 */
function womgo_store_item_attachments(PDO $pdo, string $itemId, mixed $files): array
{
    if (!is_array($files)) {
        return [];
    }
    $names = $files['name'] ?? null;
    $tmpNames = $files['tmp_name'] ?? null;
    $errors = $files['error'] ?? null;
    $sizes = $files['size'] ?? null;
    if (!is_array($names) || !is_array($tmpNames) || !is_array($errors)) {
        return [];
    }

    $created = [];
    $n = count($names);
    for ($i = 0; $i < $n; $i++) {
        $err = (int) ($errors[$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $fileArr = [
            'name' => (string) ($names[$i] ?? 'file'),
            'tmp_name' => (string) ($tmpNames[$i] ?? ''),
            'error' => $err,
            'size' => is_array($sizes) ? ($sizes[$i] ?? null) : null,
        ];
        try {
            $stored = womgo_store_uploaded_file($fileArr, 'item-attachments');
            $attId = womgo_uuid_v4();
            $pdo->prepare(
                'INSERT INTO item_attachments (id, item_id, file_path, original_name, mime_type, file_size)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $attId,
                $itemId,
                $stored['rel_path'],
                $stored['original_name'],
                $stored['mime'],
                $stored['size'],
            ]);
            $created[] = [
                'id' => $attId,
                'item_id' => $itemId,
                'file_path' => $stored['rel_path'],
                'original_name' => $stored['original_name'],
                'mime_type' => $stored['mime'],
                'file_size' => $stored['size'],
            ];
        } catch (Throwable $eUp) {
            // Best-effort: ignore single-file failures.
        }
    }

    return $created;
}

/** Allowed itinerary item types. @return list<string> */
function womgo_item_types(): array
{
    return ['transport', 'accommodation', 'restaurant', 'activity', 'other'];
}

/** Allowed transport modes (only meaningful for the 'transport' type). @return list<string> */
function womgo_transport_modes(): array
{
    return ['own_car', 'flight', 'ferry', 'train', 'bus', 'bicycle', 'rented_car', 'taxi', 'other'];
}

function womgo_normalize_item_type(string $raw): ?string
{
    $t = trim($raw);

    return in_array($t, womgo_item_types(), true) ? $t : null;
}

function womgo_normalize_transport_mode(string $raw): ?string
{
    $t = trim($raw);
    if ($t === '') {
        return null;
    }

    return in_array($t, womgo_transport_modes(), true) ? $t : null;
}

function womgo_parse_date_input(string $raw): ?string
{
    $t = trim($raw);
    if ($t === '') {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $t);
    if ($dt === false) {
        return null;
    }
    if ($dt->format('Y-m-d') !== $t) {
        return null;
    }

    return $t;
}

/**
 * Normalize http(s) URL for storage, or null if empty / invalid.
 */
function womgo_normalize_external_url(string $raw): ?string
{
    $s = trim($raw);
    if ($s === '') {
        return null;
    }
    if (!preg_match('~^https?://~i', $s)) {
        $s = 'https://' . $s;
    }
    if (filter_var($s, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($s);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }

    return mb_strlen($s) > 500 ? mb_substr($s, 0, 500) : $s;
}

/**
 * @return array{label:?string,url:?string,error:?string}
 */
function womgo_normalize_trip_custom_link_pair(string $label, string $url, string $whichLabel): array
{
    $label = trim($label);
    $url = trim($url);
    if ($label === '' && $url === '') {
        return ['label' => null, 'url' => null, 'error' => null];
    }
    if ($label === '' || $url === '') {
        return ['label' => null, 'url' => null, 'error' => womgo_t('tripedit.link_err_both', ['which' => $whichLabel])];
    }
    $urlNorm = womgo_normalize_external_url($url);
    if ($urlNorm === null) {
        return ['label' => null, 'url' => null, 'error' => womgo_t('tripedit.link_err_url', ['which' => $whichLabel])];
    }

    return ['label' => mb_substr($label, 0, 80), 'url' => $urlNorm, 'error' => null];
}

/**
 * @param array{custom_link_label?:?string,custom_link_url?:?string,custom_link_2_label?:?string,custom_link_2_url?:?string} $trip
 * @return list<array{label:string,url:string}>
 */
function womgo_trip_custom_links_list(array $trip): array
{
    $out = [];
    foreach (
        [
            [$trip['custom_link_label'] ?? null, $trip['custom_link_url'] ?? null],
            [$trip['custom_link_2_label'] ?? null, $trip['custom_link_2_url'] ?? null],
        ] as [$label, $url]
    ) {
        if (is_string($label) && $label !== '' && is_string($url) && $url !== '') {
            $out[] = ['label' => $label, 'url' => $url];
        }
    }

    return $out;
}

/**
 * Decode a trip's stored map_points JSON into a clean list of geo pointers.
 *
 * @return list<array{lat:float,lng:float,label:string,item_id:string}>
 */
function womgo_trip_map_points(array $trip): array
{
    $raw = $trip['map_points'] ?? null;
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }

    $out = [];
    foreach ($decoded as $point) {
        if (!is_array($point) || !isset($point['lat'], $point['lng'])) {
            continue;
        }
        if (!is_numeric($point['lat']) || !is_numeric($point['lng'])) {
            continue;
        }
        $lat = (float) $point['lat'];
        $lng = (float) $point['lng'];
        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            continue;
        }
        $label = isset($point['label']) && is_string($point['label'])
            ? mb_substr(trim($point['label']), 0, 120)
            : '';
        $itemId = isset($point['item_id']) && is_string($point['item_id'])
            ? substr(trim($point['item_id']), 0, 36)
            : '';
        $out[] = ['lat' => $lat, 'lng' => $lng, 'label' => $label, 'item_id' => $itemId];
        if (count($out) >= 100) {
            break;
        }
    }

    return $out;
}

/**
 * Validate and normalize incoming map_points JSON (from the editor) for storage.
 * Returns a compact JSON string, or null when there are no valid points.
 */
function womgo_normalize_map_points_json(string $raw): ?string
{
    $points = womgo_trip_map_points(['map_points' => $raw]);
    if ($points === []) {
        return null;
    }

    $clean = array_map(static function (array $p): array {
        $out = [
            'lat' => round($p['lat'], 6),
            'lng' => round($p['lng'], 6),
        ];
        if ($p['label'] !== '') {
            $out['label'] = $p['label'];
        }
        if ($p['item_id'] !== '') {
            $out['item_id'] = $p['item_id'];
        }

        return $out;
    }, $points);

    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);

    return $json === false ? null : $json;
}

function womgo_date_add_days(string $ymd, int $days): ?string
{
    $parsed = womgo_parse_date_input($ymd);
    if ($parsed === null) {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($parsed);

        return $dt->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Whether an accommodation item covers the night of $nightYmd (check-out morning on end date).
 */
function womgo_accommodation_covers_night(array $item, string $nightYmd): bool
{
    if (($item['item_type'] ?? '') !== 'accommodation') {
        return false;
    }
    $checkIn = $item['item_date'] ?? null;
    if (!is_string($checkIn) || $checkIn === '' || $nightYmd < $checkIn) {
        return false;
    }
    $end = $item['item_end_date'] ?? null;
    if (!is_string($end) || $end === '') {
        return $nightYmd === $checkIn;
    }

    return $nightYmd < $end;
}

/**
 * Nights from first trip day through the day before the last that have no accommodation.
 *
 * @param list<array{item_type:string,item_date:?string,item_end_date:?string}> $items
 * @param list<string> $scheduledDates
 * @param string|null $minDateYmd When set, only nights on or after this date are included (excludes passed days).
 * @return list<string>
 */
function womgo_trip_nights_missing_accommodation(array $trip, array $items, array $scheduledDates, ?string $minDateYmd = null): array
{
    $start = womgo_trip_first_day_ymd($trip, $scheduledDates);
    $end = womgo_trip_last_day_ymd($trip, $scheduledDates);
    if ($start === null || $end === null || $start >= $end) {
        return [];
    }

    $accommodations = array_values(array_filter(
        $items,
        static fn (array $it): bool => ($it['item_type'] ?? '') === 'accommodation',
    ));

    try {
        $cursor = new DateTimeImmutable($start);
        $lastNight = (new DateTimeImmutable($end))->modify('-1 day');
        if ($cursor > $lastNight) {
            return [];
        }
        $missing = [];
        while ($cursor <= $lastNight) {
            $night = $cursor->format('Y-m-d');
            if ($minDateYmd !== null && $night < $minDateYmd) {
                $cursor = $cursor->modify('+1 day');
                continue;
            }
            $covered = false;
            foreach ($accommodations as $it) {
                if (womgo_accommodation_covers_night($it, $night)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $missing[] = $night;
            }
            $cursor = $cursor->modify('+1 day');
        }

        return $missing;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Transport/activity with a scheduled date and start time.
 */
function womgo_item_is_timed_transport_or_activity(array $item): bool
{
    $type = (string) ($item['item_type'] ?? '');
    if ($type !== 'transport' && $type !== 'activity' && $type !== 'other' && $type !== 'restaurant') {
        return false;
    }
    $date = $item['item_date'] ?? null;
    $time = $item['item_time'] ?? null;

    return is_string($date) && $date !== '' && is_string($time) && $time !== '';
}

/**
 * @return DateTimeImmutable|null
 */
function womgo_item_scheduled_start_datetime(array $item): ?DateTimeImmutable
{
    if (!womgo_item_is_timed_transport_or_activity($item)) {
        return null;
    }
    $time = (string) $item['item_time'];
    if (preg_match('/^\d{1,2}:\d{2}$/', $time) === 1) {
        $time .= ':00';
    }
    try {
        return new DateTimeImmutable((string) $item['item_date'] . ' ' . $time);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Timed transport/activity items whose duration runs past the next timed item's start.
 *
 * @param list<array{id:string,item_type:string,item_date:?string,item_time:?string,duration_minutes:?int,title:string,sort_order:int}> $items
 * @param string|null $minDateYmd When set, only overlaps on or after this date are included (excludes passed days).
 * @return list<array{
 *   first_id:string,
 *   second_id:string,
 *   first_title:string,
 *   second_title:string,
 *   overlap_start:DateTimeImmutable,
 *   overlap_end:DateTimeImmutable
 * }>
 */
function womgo_trip_schedule_timed_overlaps(array $items, ?string $minDateYmd = null): array
{
    $timed = [];
    foreach ($items as $it) {
        $start = womgo_item_scheduled_start_datetime($it);
        if ($start === null) {
            continue;
        }
        $timed[] = ['item' => $it, 'start' => $start];
    }

    usort(
        $timed,
        static function (array $a, array $b): int {
            $cmp = $a['start'] <=> $b['start'];
            if ($cmp !== 0) {
                return $cmp;
            }

            return ((int) ($a['item']['sort_order'] ?? 0)) <=> ((int) ($b['item']['sort_order'] ?? 0));
        },
    );

    $overlaps = [];
    $count = count($timed);
    for ($i = 0; $i < $count; $i++) {
        $first = $timed[$i]['item'];
        $duration = $first['duration_minutes'] ?? null;
        if (!is_int($duration) || $duration <= 0) {
            continue;
        }
        if ($i + 1 >= $count) {
            continue;
        }
        try {
            $firstEnd = $timed[$i]['start']->modify('+' . $duration . ' minutes');
        } catch (Throwable $e) {
            continue;
        }
        $second = $timed[$i + 1]['item'];
        $secondStart = $timed[$i + 1]['start'];
        if ($minDateYmd !== null && $secondStart->format('Y-m-d') < $minDateYmd) {
            continue;
        }
        if ($firstEnd > $secondStart) {
            $overlaps[] = [
                'first_id' => (string) $first['id'],
                'second_id' => (string) $second['id'],
                'first_title' => (string) $first['title'],
                'second_title' => (string) $second['title'],
                'overlap_start' => $secondStart,
                'overlap_end' => $firstEnd,
            ];
        }
    }

    return $overlaps;
}

/**
 * @param array{overlap_start:DateTimeImmutable,overlap_end:DateTimeImmutable} $overlap
 */
function womgo_trip_schedule_overlap_duration_label(array $overlap): string
{
    $seconds = $overlap['overlap_end']->getTimestamp() - $overlap['overlap_start']->getTimestamp();
    if ($seconds <= 0) {
        return '';
    }
    $totalMinutes = max(1, (int) round($seconds / 60));
    $h = intdiv($totalMinutes, 60);
    $m = $totalMinutes % 60;
    if ($h > 0 && $m > 0) {
        return $h . ' hr ' . $m . ' min';
    }
    if ($h > 0) {
        return $h . ' hr';
    }

    return $m . ' min';
}

/**
 * @param array{first_title:string,second_title:string,overlap_start:DateTimeImmutable,overlap_end:DateTimeImmutable} $overlap
 */
function womgo_trip_schedule_overlap_description(array $overlap): string
{
    return sprintf(
        '%s overlaps %s with %s',
        $overlap['first_title'],
        $overlap['second_title'],
        womgo_trip_schedule_overlap_duration_label($overlap),
    );
}

/**
 * @param array{first_id:string,second_id:string,first_title:string,second_title:string,overlap_start:DateTimeImmutable,overlap_end:DateTimeImmutable} $overlap
 */
function womgo_trip_schedule_overlap_description_html(array $overlap, bool $linkItems, string $tripId = ''): string
{
    $duration = womgo_h(womgo_trip_schedule_overlap_duration_label($overlap));
    $firstTitle = womgo_h($overlap['first_title']);
    $secondTitle = womgo_h($overlap['second_title']);

    if ($linkItems && $tripId !== '') {
        $focusDate = $overlap['overlap_start']->format('Y-m-d');
        $first = '<strong><a href="' . womgo_h(womgo_trip_item_itinerary_href($tripId, $overlap['first_id'], $focusDate)) . '">' . $firstTitle . '</a></strong>';
        $second = '<strong><a href="' . womgo_h(womgo_trip_item_itinerary_href($tripId, $overlap['second_id'], $focusDate)) . '">' . $secondTitle . '</a></strong>';
    } else {
        $first = '<strong>' . $firstTitle . '</strong>';
        $second = '<strong>' . $secondTitle . '</strong>';
    }

    return $first . ' overlaps ' . $second . ' with ' . $duration;
}

function womgo_trip_warning_key_missing_accommodation(string $nightYmd): string
{
    return 'missing_accommodation:' . $nightYmd;
}

function womgo_trip_warning_key_schedule_overlap(string $firstId, string $secondId): string
{
    return 'schedule_overlap:' . $firstId . ':' . $secondId;
}

function womgo_trip_warning_key_missing_rating(string $itemId): string
{
    return 'missing_rating:' . $itemId;
}

function womgo_trip_warning_key_is_valid(string $warningKey): bool
{
    if (preg_match('/^missing_accommodation:(\d{4}-\d{2}-\d{2})$/', $warningKey) === 1) {
        return true;
    }
    if (preg_match('/^schedule_overlap:([0-9a-f-]{36}):([0-9a-f-]{36})$/', $warningKey, $m) === 1) {
        return womgo_parse_uuid($m[1]) !== null && womgo_parse_uuid($m[2]) !== null;
    }
    if (preg_match('/^missing_rating:([0-9a-f-]{36})$/', $warningKey, $m) === 1) {
        return womgo_parse_uuid($m[1]) !== null;
    }

    return false;
}

/**
 * @return array<string, true>
 */
function womgo_list_trip_ignored_warning_keys(PDO $pdo, string $tripId): array
{
    try {
        $st = $pdo->prepare('SELECT warning_key FROM trip_warning_ignores WHERE trip_id = ?');
        $st->execute([$tripId]);
    } catch (PDOException $e) {
        return [];
    }

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $key = (string) ($r['warning_key'] ?? '');
        if ($key !== '') {
            $out[$key] = true;
        }
    }

    return $out;
}

function womgo_ignore_trip_warning(PDO $pdo, string $tripId, string $userId, string $warningKey): void
{
    if (!womgo_trip_warning_key_is_valid($warningKey)) {
        throw new InvalidArgumentException('Invalid warning key.');
    }

    $pdo->prepare(
        'INSERT IGNORE INTO trip_warning_ignores (trip_id, warning_key, ignored_by_user_id) VALUES (?, ?, ?)'
    )->execute([$tripId, $warningKey, $userId]);
}

/**
 * @param list<string> $nights
 * @param array<string, true> $ignoredKeys
 * @return list<string>
 */
function womgo_trip_filter_ignored_missing_accommodation_nights(array $nights, array $ignoredKeys): array
{
    return array_values(array_filter(
        $nights,
        static fn (string $night): bool => !isset($ignoredKeys[womgo_trip_warning_key_missing_accommodation($night)]),
    ));
}

/**
 * @param list<array{first_id:string,second_id:string,first_title:string,second_title:string,overlap_start:DateTimeImmutable,overlap_end:DateTimeImmutable}> $overlaps
 * @param array<string, true> $ignoredKeys
 * @return list<array{first_id:string,second_id:string,first_title:string,second_title:string,overlap_start:DateTimeImmutable,overlap_end:DateTimeImmutable}>
 */
function womgo_trip_filter_ignored_schedule_overlaps(array $overlaps, array $ignoredKeys): array
{
    return array_values(array_filter(
        $overlaps,
        static fn (array $overlap): bool => !isset($ignoredKeys[womgo_trip_warning_key_schedule_overlap(
            (string) $overlap['first_id'],
            (string) $overlap['second_id'],
        )]),
    ));
}

/**
 * Whether a rateable item is past due for a rating (unrated and the day has passed).
 *
 * @param array{item_type:string,item_date:?string,item_end_date:?string,rating:?int} $item
 */
function womgo_trip_item_is_unrated_past_due(array $item, string $todayYmd): bool
{
    $type = (string) ($item['item_type'] ?? '');
    if (!in_array($type, ['activity', 'restaurant', 'accommodation'], true)) {
        return false;
    }
    if (($item['rating'] ?? null) !== null) {
        return false;
    }
    if ($type === 'accommodation') {
        $end = $item['item_end_date'] ?? null;
        if (is_string($end) && $end !== '') {
            return $end < $todayYmd;
        }
        $start = $item['item_date'] ?? null;

        return is_string($start) && $start !== '' && $start < $todayYmd;
    }
    $date = $item['item_date'] ?? null;

    return is_string($date) && $date !== '' && $date < $todayYmd;
}

/**
 * @param list<array{id:string,item_type:string,item_date:?string,item_end_date:?string,item_time:?string,title:string,rating:?int,sort_order:int}> $items
 * @return list<array{id:string,item_type:string,item_date:?string,item_end_date:?string,item_time:?string,title:string,rating:?int,sort_order:int}>
 */
function womgo_trip_unrated_past_due_items(array $items, string $todayYmd): array
{
    $out = [];
    foreach ($items as $it) {
        if (womgo_trip_item_is_unrated_past_due($it, $todayYmd)) {
            $out[] = $it;
        }
    }
    usort($out, static function (array $a, array $b): int {
        $da = (string) ($a['item_date'] ?? '');
        $db = (string) ($b['item_date'] ?? '');
        if ($da !== $db) {
            return $da <=> $db;
        }

        return ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0));
    });

    return $out;
}

/**
 * @param list<array{id:string}> $items
 * @param array<string, true> $ignoredKeys
 * @return list<array{id:string,item_type:string,item_date:?string,item_end_date:?string,item_time:?string,title:string,rating:?int,sort_order:int}>
 */
function womgo_trip_filter_ignored_missing_ratings(array $items, array $ignoredKeys): array
{
    return array_values(array_filter(
        $items,
        static fn (array $item): bool => !isset($ignoredKeys[womgo_trip_warning_key_missing_rating((string) $item['id'])]),
    ));
}

/**
 * Trip page link date when focusing an unrated item (accommodation uses check-in day).
 *
 * @param array{item_type:string,item_date:?string,item_end_date:?string} $item
 */
function womgo_trip_missing_rating_focus_date(array $item, string $fallbackYmd): string
{
    $start = (string) ($item['item_date'] ?? '');
    if ($start !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) === 1) {
        return $start;
    }

    return $fallbackYmd;
}

/**
 * Ordered Y-m-d keys for itinerary day sections, including every day in the trip date range.
 *
 * @param array{start_date:?string,end_date:?string} $trip
 * @param list<array{item_date:?string}> $items
 * @return list<string>
 */
function womgo_itinerary_scheduled_dates(array $trip, array $items): array
{
    $keys = [];
    foreach ($items as $it) {
        if (is_string($it['section_id'] ?? null) && ($it['section_id'] ?? '') !== '') {
            continue;
        }
        $d = $it['item_date'] ?? null;
        if (is_string($d) && $d !== '') {
            $keys[$d] = true;
        }
    }
    $start = $trip['start_date'] ?? null;
    $end = $trip['end_date'] ?? null;
    if (is_string($start) && $start !== '' && is_string($end) && $end !== '') {
        try {
            $cursor = new DateTimeImmutable($start);
            $endD = new DateTimeImmutable($end);
            if ($cursor <= $endD) {
                while ($cursor <= $endD) {
                    $keys[$cursor->format('Y-m-d')] = true;
                    $cursor = $cursor->modify('+1 day');
                }
            }
        } catch (Throwable $e) {
            // ignore invalid trip dates
        }
    }
    $dated = array_keys($keys);
    sort($dated);

    return $dated;
}

/**
 * Persist itinerary order after drag-and-drop.
 *
 * @param list<array{date:?string,section_id:?string,items:list<string>}> $sections
 */
function womgo_reorder_trip_items(PDO $pdo, string $tripId, string $userId, array $sections): void
{
    womgo_require_trip_edit($pdo, $tripId, $userId);
    $sectionsReady = womgo_itinerary_sections_ready($pdo);

    $st = $pdo->prepare('SELECT id, item_date FROM trip_items WHERE trip_id = ?');
    $st->execute([$tripId]);
    $expectedIds = [];
    $existingDates = [];
    foreach ($st->fetchAll() as $row) {
        $id = (string) $row['id'];
        $expectedIds[$id] = true;
        $existingDates[$id] = $row['item_date'] === null ? null : (string) $row['item_date'];
    }

    $seen = [];
    $updates = [];

    foreach ($sections as $section) {
        if (!is_array($section)) {
            throw new InvalidArgumentException('Invalid section.');
        }
        $rawDate = $section['date'] ?? null;
        $itemDate = null;
        if ($rawDate !== null && $rawDate !== '') {
            if (!is_string($rawDate)) {
                throw new InvalidArgumentException('Invalid date.');
            }
            $itemDate = womgo_parse_date_input($rawDate);
            if ($itemDate === null) {
                throw new InvalidArgumentException('Invalid date.');
            }
        }

        $sectionId = null;
        $rawSectionId = $section['section_id'] ?? null;
        if ($rawSectionId !== null && $rawSectionId !== '') {
            if (!$sectionsReady) {
                throw new InvalidArgumentException('Sections are not available.');
            }
            if (!is_string($rawSectionId)) {
                throw new InvalidArgumentException('Invalid section id.');
            }
            $sectionId = womgo_parse_uuid_param($rawSectionId);
            if ($sectionId === null) {
                throw new InvalidArgumentException('Invalid section id.');
            }
            $sec = womgo_get_itinerary_section($pdo, $sectionId);
            if ($sec === null || $sec['trip_id'] !== $tripId) {
                throw new InvalidArgumentException('Section does not belong to this trip.');
            }
        }

        $itemIds = $section['items'] ?? null;
        if (!is_array($itemIds)) {
            throw new InvalidArgumentException('Invalid items list.');
        }

        $sort = 0;
        foreach ($itemIds as $itemId) {
            if (!is_string($itemId) || womgo_parse_uuid_param($itemId) === null) {
                throw new InvalidArgumentException('Invalid item id.');
            }
            if (isset($seen[$itemId])) {
                throw new InvalidArgumentException('Duplicate item id.');
            }
            if (!isset($expectedIds[$itemId])) {
                throw new InvalidArgumentException('Item does not belong to this trip.');
            }
            $seen[$itemId] = true;
            $resolvedDate = $itemDate;
            if ($resolvedDate === null && $sectionId !== null) {
                $prevDate = $existingDates[$itemId] ?? null;
                if (is_string($prevDate) && $prevDate !== '') {
                    $resolvedDate = $prevDate;
                }
            }
            $updates[] = [
                'id' => $itemId,
                'date' => $resolvedDate,
                'section_id' => $sectionId,
                'sort' => $sort++,
            ];
        }
    }

    if (count($seen) !== count($expectedIds)) {
        throw new InvalidArgumentException('All itinerary items must be included.');
    }

    $pdo->beginTransaction();
    try {
        if ($sectionsReady) {
            $upd = $pdo->prepare(
                'UPDATE trip_items SET item_date = ?, section_id = ?, sort_order = ? WHERE id = ? AND trip_id = ?'
            );
            foreach ($updates as $u) {
                $upd->execute([$u['date'], $u['section_id'], $u['sort'], $u['id'], $tripId]);
            }
        } else {
            $upd = $pdo->prepare(
                'UPDATE trip_items SET item_date = ?, sort_order = ? WHERE id = ? AND trip_id = ?'
            );
            foreach ($updates as $u) {
                $upd->execute([$u['date'], $u['sort'], $u['id'], $tripId]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Parse optional hours + minutes fields into total minutes, or null if empty.
 *
 * @throws InvalidArgumentException when values are present but invalid
 */
function womgo_parse_duration_minutes(string $hoursRaw, string $minutesRaw): ?int
{
    $h = trim($hoursRaw);
    $m = trim($minutesRaw);
    if ($h === '' && $m === '') {
        return null;
    }
    if ($h !== '' && !ctype_digit($h)) {
        throw new InvalidArgumentException('Invalid duration hours.');
    }
    if ($m !== '' && !ctype_digit($m)) {
        throw new InvalidArgumentException('Invalid duration minutes.');
    }
    $hours = $h === '' ? 0 : (int) $h;
    $mins = $m === '' ? 0 : (int) $m;
    if ($hours < 0 || $mins < 0 || $mins > 59) {
        throw new InvalidArgumentException('Invalid duration.');
    }
    $total = $hours * 60 + $mins;
    if ($total <= 0 || $total > 43200) {
        throw new InvalidArgumentException('Invalid duration.');
    }

    return $total;
}

/**
 * @return array{hours:string,minutes:string}
 */
function womgo_duration_form_parts(?int $totalMinutes): array
{
    if ($totalMinutes === null || $totalMinutes <= 0) {
        return ['hours' => '', 'minutes' => ''];
    }
    $hours = intdiv($totalMinutes, 60);
    $mins = $totalMinutes % 60;

    return [
        'hours' => $hours > 0 ? (string) $hours : '',
        'minutes' => $mins > 0 ? (string) $mins : ($hours > 0 ? '' : (string) $totalMinutes),
    ];
}

function womgo_parse_time_input(string $raw): ?string
{
    $t = trim($raw);
    if ($t === '') {
        return null;
    }
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $t, $m) !== 1) {
        return null;
    }
    $h = (int) $m[1];
    $i = (int) $m[2];
    $s = isset($m[3]) ? (int) $m[3] : 0;
    if ($h < 0 || $h > 23 || $i < 0 || $i > 59 || $s < 0 || $s > 59) {
        return null;
    }

    return sprintf('%02d:%02d:%02d', $h, $i, $s);
}
