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
 * @return list<array{id:string,trip_id:string,item_date:?string,item_end_date:?string,item_time:?string,duration_minutes:?int,item_type:string,transport_mode:?string,flight_number:?string,title:string,location:string,website:?string,rating:?int,review_notes:?string,notes:?string,in_google_wallet:bool,sort_order:int}>
 */
function womgo_list_trip_items(PDO $pdo, string $tripId): array
{
    $reviewCol = womgo_trip_items_has_review_notes($pdo) ? 'review_notes' : 'NULL AS review_notes';
    $websiteCol = womgo_trip_items_has_website($pdo) ? 'website' : 'NULL AS website';
    $st = $pdo->prepare(
        'SELECT id, trip_id, item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, ' . $websiteCol . ', rating, ' . $reviewCol . ', notes, in_google_wallet, sort_order
         FROM trip_items
         WHERE trip_id = ?
         ORDER BY
            CASE WHEN item_date IS NULL THEN 1 ELSE 0 END,
            item_date ASC,
            CASE WHEN item_time IS NULL THEN 1 ELSE 0 END,
            item_time ASC,
            sort_order ASC,
            created_at ASC'
    );
    $st->execute([$tripId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'trip_id' => (string) $r['trip_id'],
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
            'in_google_wallet' => (int) ($r['in_google_wallet'] ?? 0) === 1,
            'sort_order' => (int) $r['sort_order'],
        ];
    }

    return $out;
}

/**
 * @return array{id:string,trip_id:string,item_date:?string,item_end_date:?string,item_time:?string,duration_minutes:?int,item_type:string,transport_mode:?string,flight_number:?string,title:string,location:string,website:?string,rating:?int,review_notes:?string,notes:?string,in_google_wallet:bool,sort_order:int}|null
 */
function womgo_get_trip_item(PDO $pdo, string $itemId): ?array
{
    $reviewCol = womgo_trip_items_has_review_notes($pdo) ? 'review_notes' : 'NULL AS review_notes';
    $websiteCol = womgo_trip_items_has_website($pdo) ? 'website' : 'NULL AS website';
    $st = $pdo->prepare(
        'SELECT id, trip_id, item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, ' . $websiteCol . ', rating, ' . $reviewCol . ', notes, in_google_wallet, sort_order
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
 * @return list<array{id:int,item_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,created_at:string}>
 */
function womgo_list_item_attachments(PDO $pdo, string $itemId): array
{
    $st = $pdo->prepare(
        'SELECT id, item_id, file_path, original_name, mime_type, file_size, created_at
         FROM item_attachments
         WHERE item_id = ?
         ORDER BY id ASC'
    );
    $st->execute([$itemId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (int) $r['id'],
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
 * @return array{id:int,item_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,trip_id:string,trip_name:string,owner_user_id:string,item_title:string}|null
 */
function womgo_get_attachment_with_owner(PDO $pdo, int $attachmentId): ?array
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
        'id' => (int) $r['id'],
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
 * @return list<array{id:int,trip_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,created_at:string}>
 */
function womgo_list_trip_attachments(PDO $pdo, string $tripId): array
{
    $out = [];
    try {
        $st = $pdo->prepare(
            'SELECT id, trip_id, file_path, original_name, mime_type, file_size, created_at
             FROM trip_attachments
             WHERE trip_id = ?
             ORDER BY id ASC'
        );
        $st->execute([$tripId]);
        foreach ($st->fetchAll() as $r) {
            $out[] = [
                'id' => (int) $r['id'],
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
 * @return array{id:int,trip_id:string,file_path:string,original_name:string,mime_type:?string,file_size:?int,trip_name:string,owner_user_id:string}|null
 */
function womgo_get_trip_attachment_with_owner(PDO $pdo, int $attachmentId): ?array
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
        'id' => (int) $r['id'],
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
                'INSERT INTO trip_attachments (trip_id, file_path, original_name, mime_type, file_size)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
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

/** Allowed itinerary item types. @return list<string> */
function womgo_item_types(): array
{
    return ['transport', 'accommodation', 'restaurant', 'activity', 'other'];
}

/** Allowed transport modes (only meaningful for the 'transport' type). @return list<string> */
function womgo_transport_modes(): array
{
    return ['own_car', 'flight', 'ferry', 'train', 'bicycle', 'rented_car', 'taxi', 'other'];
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
        return ['label' => null, 'url' => null, 'error' => $whichLabel . ' needs both a name and a URL, or leave both empty.'];
    }
    $urlNorm = womgo_normalize_external_url($url);
    if ($urlNorm === null) {
        return ['label' => null, 'url' => null, 'error' => $whichLabel . ' must be a valid http or https URL.'];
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
 * @return list<string>
 */
function womgo_trip_nights_missing_accommodation(array $trip, array $items, array $scheduledDates): array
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
 * @return list<array{
 *   first_id:string,
 *   second_id:string,
 *   first_title:string,
 *   second_title:string,
 *   overlap_start:DateTimeImmutable,
 *   overlap_end:DateTimeImmutable
 * }>
 */
function womgo_trip_schedule_timed_overlaps(array $items): array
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
function womgo_trip_schedule_overlap_description_html(array $overlap, bool $linkItems): string
{
    $duration = womgo_h(womgo_trip_schedule_overlap_duration_label($overlap));
    $firstTitle = womgo_h($overlap['first_title']);
    $secondTitle = womgo_h($overlap['second_title']);

    if ($linkItems) {
        $firstIdQ = rawurlencode($overlap['first_id']);
        $secondIdQ = rawurlencode($overlap['second_id']);
        $first = '<strong><a href="item-edit.php?id=' . womgo_h($firstIdQ) . '">' . $firstTitle . '</a></strong>';
        $second = '<strong><a href="item-edit.php?id=' . womgo_h($secondIdQ) . '">' . $secondTitle . '</a></strong>';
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

function womgo_trip_warning_key_is_valid(string $warningKey): bool
{
    if (preg_match('/^missing_accommodation:(\d{4}-\d{2}-\d{2})$/', $warningKey) === 1) {
        return true;
    }
    if (preg_match('/^schedule_overlap:([0-9a-f-]{36}):([0-9a-f-]{36})$/', $warningKey, $m) === 1) {
        return womgo_parse_uuid($m[1]) !== null && womgo_parse_uuid($m[2]) !== null;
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
 * @param list<array{date:?string,items:list<string>}> $sections
 */
function womgo_reorder_trip_items(PDO $pdo, string $tripId, string $userId, array $sections): void
{
    womgo_require_trip_edit($pdo, $tripId, $userId);

    $st = $pdo->prepare('SELECT id FROM trip_items WHERE trip_id = ?');
    $st->execute([$tripId]);
    $expectedIds = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $expectedIds[(string) $id] = true;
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
            $updates[] = ['id' => $itemId, 'date' => $itemDate, 'sort' => $sort++];
        }
    }

    if (count($seen) !== count($expectedIds)) {
        throw new InvalidArgumentException('All itinerary items must be included.');
    }

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare(
            'UPDATE trip_items SET item_date = ?, sort_order = ? WHERE id = ? AND trip_id = ?'
        );
        foreach ($updates as $u) {
            $upd->execute([$u['date'], $u['sort'], $u['id'], $tripId]);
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
