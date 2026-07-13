<?php

declare(strict_types=1);

/**
 * Bridge from the main Womgo app to the Settle expense-splitting app.
 *
 * Settle runs at its own host (WOMGO_SETTLE_BASE_URL) but shares this MySQL
 * server and the users table, so the main app can create a Settle group
 * mirroring a trip's participants and link to it via a custom trip link.
 *
 * All connection details come from the main config (WOMGO_SETTLE_*); the app
 * no longer depends on a nested settle/ folder on the same docroot.
 */

/**
 * Whether the Settle integration is configured (DB creds + base URL present).
 */
function womgo_settle_available(): bool
{
    return defined('WOMGO_SETTLE_DB_HOST')
        && defined('WOMGO_SETTLE_DB_NAME')
        && defined('WOMGO_SETTLE_DB_USER')
        && defined('WOMGO_SETTLE_BASE_URL')
        && (string) WOMGO_SETTLE_BASE_URL !== '';
}

/**
 * Public base URL of the Settle app (no trailing slash).
 */
function womgo_settle_base_url(): string
{
    $base = defined('WOMGO_SETTLE_BASE_URL') ? (string) WOMGO_SETTLE_BASE_URL : '';

    return rtrim($base, '/');
}

/**
 * PDO for the Settle group database, or null if Settle is not configured.
 */
function womgo_settle_pdo(): ?PDO
{
    static $pdo = null;
    static $tried = false;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if ($tried) {
        return null;
    }
    $tried = true;
    if (!womgo_settle_available()) {
        return null;
    }
    try {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=utf8mb4',
            WOMGO_SETTLE_DB_HOST,
            WOMGO_SETTLE_DB_NAME
        );
        $pdo = new PDO($dsn, WOMGO_SETTLE_DB_USER, defined('WOMGO_SETTLE_DB_PASS') ? (string) WOMGO_SETTLE_DB_PASS : '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (Throwable $e) {
        $pdo = null;

        return null;
    }

    return $pdo;
}

/**
 * Public URL of a Settle group.
 */
function womgo_settle_group_url(string $groupId): string
{
    $base = womgo_settle_base_url();
    if ($base === '') {
        $base = '/settle';
    }

    return $base . '/expenses.php?id=' . rawurlencode($groupId);
}

/**
 * URL-safe base64 (no padding) used for the SSO token.
 */
function womgo_settle_b64url_encode(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/**
 * Build a signed SSO token identifying a user by email to the Settle app.
 * Format: base64url(payload_json).base64url(hmac_sha256(payload_json)).
 * Returns '' when no shared secret / email is available.
 */
function womgo_settle_sso_token(string $email, int $now): string
{
    $email = strtolower(trim($email));
    if ($email === '' || !defined('WOMGO_SETTLE_SSO_SECRET') || (string) WOMGO_SETTLE_SSO_SECRET === '') {
        return '';
    }
    $payload = json_encode(['email' => $email, 'exp' => $now + 3600], JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) {
        return '';
    }
    $sig = hash_hmac('sha256', $payload, (string) WOMGO_SETTLE_SSO_SECRET, true);

    return womgo_settle_b64url_encode($payload) . '.' . womgo_settle_b64url_encode($sig);
}

/**
 * Wrap a stored Settle group URL so it routes through Settle's SSO endpoint. A
 * signed token (identifying $email) lets Settle sign the visitor in before
 * landing on the group, so an external browser doesn't hit a sign-in wall.
 *
 * @param ?string $email Currently signed-in Womgo user's email, if any.
 * @param ?int    $now   Unix timestamp for the token (scripts can't call time()).
 */
function womgo_settle_signed_in_url(string $groupUrl, ?string $email = null, ?int $now = null): string
{
    $base = womgo_settle_base_url();
    if ($base === '') {
        $base = '/settle';
    }

    $path = (string) (parse_url($groupUrl, PHP_URL_PATH) ?? '');
    $query = (string) (parse_url($groupUrl, PHP_URL_QUERY) ?? '');
    $target = $path === '' ? 'expenses.php' : basename($path);
    if ($target === '' || !str_ends_with($target, '.php')) {
        $target = 'expenses.php';
    }
    if ($query !== '') {
        $target .= '?' . $query;
    }

    $url = $base . '/womgo-sso.php?return=' . rawurlencode($target);
    $token = $email !== null ? womgo_settle_sso_token($email, $now ?? time()) : '';
    if ($token !== '') {
        $url .= '&token=' . rawurlencode($token);
    }

    return $url;
}

/**
 * Does a stored trip link point at a Settle group? Matches the configured base
 * URL as well as legacy links from when Settle was nested at womgo.com/settle.
 */
function womgo_settle_url_is_group(string $url): bool
{
    $url = trim($url);
    if ($url === '') {
        return false;
    }
    $base = womgo_settle_base_url();
    if ($base !== '' && (stripos($url, $base . '/expenses.php') === 0 || stripos($url, $base . '/group.php') === 0)) {
        return true;
    }

    // Legacy nested path (womgo.com/settle/…) and bare subdomain forms.
    foreach (['/settle/expenses.php', '/settle/group.php', 'settle.womgo.com/expenses.php', 'settle.womgo.com/group.php'] as $needle) {
        if (stripos($url, $needle) !== false) {
            return true;
        }
    }

    return false;
}

/**
 * Extract the Settle group id from a trip's linked custom link, if any.
 */
function womgo_settle_group_id_from_trip(array $trip): ?string
{
    foreach ([$trip['custom_link_url'] ?? null, $trip['custom_link_2_url'] ?? null] as $url) {
        if (!is_string($url) || !womgo_settle_url_is_group($url)) {
            continue;
        }
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
        if ($query === '') {
            continue;
        }
        parse_str($query, $params);
        $id = trim((string) ($params['id'] ?? ''));
        if ($id !== '') {
            return $id;
        }
    }

    return null;
}

/**
 * Resolve the Settle user id to link a participant to. Settle owns its own
 * accounts (settlement_users), keyed by email — so match by email. Falls back
 * to the shared Womgo user id only when settlement_users isn't present (older
 * unified deployments where the two ids are the same).
 */
function womgo_settle_resolve_user_id(PDO $settlePdo, ?string $email, ?string $womgoUserId): ?string
{
    $email = $email !== null ? strtolower(trim($email)) : '';
    if ($email === '') {
        return null;
    }
    try {
        $st = $settlePdo->prepare('SELECT id FROM settlement_users WHERE LOWER(email) = ? LIMIT 1');
        $st->execute([$email]);
        $row = $st->fetch();

        // Table exists: use the matched account, or none yet (email-only member).
        return $row !== false ? (string) $row['id'] : null;
    } catch (PDOException $e) {
        // No settlement_users table (unified schema): the womgo id is the id.
        return $womgoUserId;
    }
}

/**
 * Insert a single participant into a Settle group, linking to the Settle user
 * account (matched by email) when one exists, and degrading gracefully on
 * older schemas / stale FKs.
 *
 * @param array{name:string,email:?string,user_id:?string} $participant
 */
function womgo_settle_insert_participant(PDO $settlePdo, string $groupId, array $participant): void
{
    $pid = womgo_uuid_v4();
    $name = mb_substr((string) ($participant['name'] ?? ''), 0, 255);
    $email = $participant['email'] ?? null;
    $uid = womgo_settle_resolve_user_id($settlePdo, $email, $participant['user_id'] ?? null);

    if ($uid !== null) {
        try {
            $settlePdo->prepare(
                'INSERT INTO settlement_participants (id, group_id, name, email, phone, weight, settlement_user_id) VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$pid, $groupId, $name, $email, null, '1', $uid]);

            return;
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            $recoverable = str_contains($msg, 'settlement_user_id')
                || str_contains($msg, 'Unknown column')
                || str_contains($msg, 'foreign key')
                || str_contains($msg, 'a foreign key constraint fails')
                || ($e->getCode() === '23000');
            if (!$recoverable) {
                throw $e;
            }
            // Older schema (no settlement_user_id column) or a lingering FK to
            // settlement_users: fall through and add by email only.
        }
    }

    $settlePdo->prepare(
        'INSERT INTO settlement_participants (id, group_id, name, email, phone, weight) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$pid, $groupId, $name, $email, null, '1']);
}

/**
 * Add any trip participants missing from the trip's linked Settle group.
 *
 * Best effort and idempotent: safe to call after every membership change. Does
 * nothing when the trip has no Settle group link or Settle is unavailable.
 */
function womgo_settle_sync_trip_participants(PDO $mainPdo, array $trip): void
{
    try {
        $groupId = womgo_settle_group_id_from_trip($trip);
        if ($groupId === null) {
            return;
        }
        $settlePdo = womgo_settle_pdo();
        if ($settlePdo === null) {
            return;
        }

        $chk = $settlePdo->prepare('SELECT 1 FROM settlement_groups WHERE id = ? LIMIT 1');
        $chk->execute([$groupId]);
        if ($chk->fetch() === false) {
            return;
        }

        $seenUsers = [];
        $seenEmails = [];
        $ex = $settlePdo->prepare('SELECT settlement_user_id, email FROM settlement_participants WHERE group_id = ?');
        $ex->execute([$groupId]);
        foreach ($ex->fetchAll() as $r) {
            $uid = trim((string) ($r['settlement_user_id'] ?? ''));
            if ($uid !== '') {
                $seenUsers[$uid] = true;
            }
            $em = strtolower(trim((string) ($r['email'] ?? '')));
            if ($em !== '') {
                $seenEmails[$em] = true;
            }
        }

        foreach (womgo_settle_trip_participant_set($mainPdo, $trip) as $p) {
            $uid = $p['user_id'];
            $emailKey = $p['email'] !== null ? strtolower($p['email']) : '';
            if ($uid !== null && isset($seenUsers[$uid])) {
                continue;
            }
            if ($emailKey !== '' && isset($seenEmails[$emailKey])) {
                continue;
            }
            womgo_settle_insert_participant($settlePdo, $groupId, $p);
            if ($uid !== null) {
                $seenUsers[$uid] = true;
            }
            if ($emailKey !== '') {
                $seenEmails[$emailKey] = true;
            }
        }
    } catch (Throwable $e) {
        // Never let group sync break the trip membership flow.
    }
}

/**
 * Copy a trip's cover image into Settle's uploads/groups dir, when its
 * filesystem path is configured (WOMGO_SETTLE_UPLOADS_DIR). The trip cover is
 * already resized/normalised, so a plain file copy is enough.
 *
 * @return string|null Settle-relative image path (uploads/groups/…), or null.
 */
function womgo_settle_copy_trip_image_to_group(array $trip, string $groupId): ?string
{
    if (!defined('WOMGO_SETTLE_UPLOADS_DIR')) {
        return null;
    }
    $destDir = rtrim((string) WOMGO_SETTLE_UPLOADS_DIR, '/');
    if ($destDir === '') {
        return null;
    }

    $rel = trim((string) ($trip['image_path'] ?? ''));
    if ($rel === '') {
        return null;
    }
    $srcAbs = dirname(__DIR__) . '/' . ltrim($rel, '/');
    if (!is_file($srcAbs)) {
        return null;
    }
    $info = @getimagesize($srcAbs);
    if ($info === false) {
        return null;
    }
    $ext = match ((int) ($info[2] ?? 0)) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF => 'gif',
        default => null,
    };
    if ($ext === null) {
        return null;
    }
    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
        return null;
    }
    $destName = $groupId . '.' . $ext;
    if (!@copy($srcAbs, $destDir . '/' . $destName)) {
        return null;
    }

    return 'uploads/groups/' . $destName;
}

/**
 * Build the participant set for a trip: owner, active members, and pending
 * email invitees. Members carry their shared user id so they gain access to
 * the Settle group; pending invitees are added by email only.
 *
 * @return list<array{name:string,email:?string,user_id:?string}>
 */
function womgo_settle_trip_participant_set(PDO $pdo, array $trip): array
{
    $out = [];
    $seenUsers = [];
    $seenEmails = [];

    $add = static function (string $userId, string $name, string $email) use (&$out, &$seenUsers, &$seenEmails): void {
        $userId = trim($userId);
        $email = trim($email);
        if ($userId !== '' && isset($seenUsers[$userId])) {
            return;
        }
        $emailKey = strtolower($email);
        if ($userId === '' && $emailKey !== '' && isset($seenEmails[$emailKey])) {
            return;
        }
        $displayName = $name !== '' ? $name : ($email !== '' ? $email : 'Guest');
        $out[] = [
            'name' => $displayName,
            'email' => $email !== '' ? $email : null,
            'user_id' => $userId !== '' ? $userId : null,
        ];
        if ($userId !== '') {
            $seenUsers[$userId] = true;
        }
        if ($emailKey !== '') {
            $seenEmails[$emailKey] = true;
        }
    };

    // Owner first.
    $ownerId = (string) ($trip['owner_user_id'] ?? '');
    if ($ownerId !== '') {
        $ost = $pdo->prepare('SELECT name, email FROM users WHERE id = ? LIMIT 1');
        $ost->execute([$ownerId]);
        $ownerRow = $ost->fetch();
        if ($ownerRow !== false) {
            $add($ownerId, (string) ($ownerRow['name'] ?? ''), (string) ($ownerRow['email'] ?? ''));
        }
    }

    foreach (womgo_list_trip_participants($pdo, (string) $trip['id']) as $p) {
        $add((string) ($p['user_id'] ?? ''), (string) ($p['name'] ?? ''), (string) ($p['email'] ?? ''));
    }

    return $out;
}

/**
 * Create a Settle group mirroring a trip's participants.
 *
 * @param PDO $mainPdo Main Womgo database (for reading participants).
 * @return string|null The new group id, or null on failure.
 */
function womgo_settle_create_group_for_trip(PDO $mainPdo, array $trip): ?string
{
    $settlePdo = womgo_settle_pdo();
    if ($settlePdo === null) {
        return null;
    }

    $participants = womgo_settle_trip_participant_set($mainPdo, $trip);

    $groupName = trim((string) ($trip['name'] ?? ''));
    if ($groupName === '') {
        $groupName = 'Trip';
    }
    $groupName = mb_substr($groupName, 0, 255);

    $groupId = womgo_uuid_v4();
    $inTx = false;
    try {
        $settlePdo->beginTransaction();
        $inTx = true;

        try {
            $settlePdo->prepare('INSERT INTO settlement_groups (id, name, base_currency) VALUES (?, ?, ?)')
                ->execute([$groupId, $groupName, 'DKK']);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'base_currency') || str_contains($e->getMessage(), 'Unknown column')) {
                $settlePdo->prepare('INSERT INTO settlement_groups (id, name) VALUES (?, ?)')
                    ->execute([$groupId, $groupName]);
            } else {
                throw $e;
            }
        }

        foreach ($participants as $p) {
            womgo_settle_insert_participant($settlePdo, $groupId, $p);
        }

        $settlePdo->commit();
    } catch (Throwable $e) {
        if ($inTx && $settlePdo->inTransaction()) {
            $settlePdo->rollBack();
        }

        return null;
    }

    // Reuse the trip cover as the group image (best effort, outside the tx so a
    // copy failure never discards the created group).
    $groupImageRel = womgo_settle_copy_trip_image_to_group($trip, $groupId);
    if ($groupImageRel !== null) {
        try {
            $settlePdo->prepare('UPDATE settlement_groups SET image_path = ? WHERE id = ?')
                ->execute([$groupImageRel, $groupId]);
        } catch (PDOException $e) {
            // image_path column missing / update failed; group is still usable.
        }
    }

    return $groupId;
}
