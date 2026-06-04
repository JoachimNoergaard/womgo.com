<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/uuid.php';

/**
 * Create the packing-list tables if they do not exist yet. Idempotent and cheap;
 * runs at most once per request so the feature works without a manual migration.
 */
function womgo_ensure_packing_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS packing_lists (
            id          CHAR(36)        NOT NULL,
            user_id     CHAR(36)        NOT NULL,
            name        VARCHAR(160)    NOT NULL,
            share_token CHAR(32)        NULL DEFAULT NULL,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_packing_lists_user (user_id),
            UNIQUE KEY uniq_packing_lists_share (share_token),
            CONSTRAINT fk_packing_lists_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Older installs: add the share_token column if it is missing.
    try {
        $hasCol = $pdo->query("SHOW COLUMNS FROM packing_lists LIKE 'share_token'")->fetch();
        if ($hasCol === false) {
            $pdo->exec('ALTER TABLE packing_lists ADD COLUMN share_token CHAR(32) NULL DEFAULT NULL');
            $pdo->exec('CREATE UNIQUE INDEX uniq_packing_lists_share ON packing_lists (share_token)');
        }
    } catch (Throwable $e) {
        // Best effort; sharing will simply be unavailable if this fails.
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS packing_sections (
            id          CHAR(36)        NOT NULL,
            list_id     CHAR(36)        NOT NULL,
            name        VARCHAR(160)    NOT NULL,
            is_checked  TINYINT(1)      NOT NULL DEFAULT 0,
            sort_order  INT UNSIGNED    NOT NULL DEFAULT 0,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_packing_sections_list (list_id, sort_order),
            CONSTRAINT fk_packing_sections_list FOREIGN KEY (list_id) REFERENCES packing_lists (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS packing_items (
            id          CHAR(36)        NOT NULL,
            section_id  CHAR(36)        NOT NULL,
            name        VARCHAR(200)    NOT NULL,
            is_checked  TINYINT(1)      NOT NULL DEFAULT 0,
            sort_order  INT UNSIGNED    NOT NULL DEFAULT 0,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_packing_items_section (section_id, sort_order),
            CONSTRAINT fk_packing_items_section FOREIGN KEY (section_id) REFERENCES packing_sections (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/* ----------------------------------------------------------------------- Lists */

/**
 * @return list<array{id:string,name:string,section_count:int,item_count:int,checked_count:int}>
 */
function womgo_list_packing_lists(PDO $pdo, string $userId): array
{
    $st = $pdo->prepare(
        'SELECT l.id, l.name,
                (SELECT COUNT(*) FROM packing_sections s WHERE s.list_id = l.id) AS section_count,
                (SELECT COUNT(*) FROM packing_items i
                    JOIN packing_sections s ON s.id = i.section_id
                    WHERE s.list_id = l.id) AS item_count,
                (SELECT COUNT(*) FROM packing_items i
                    JOIN packing_sections s ON s.id = i.section_id
                    WHERE s.list_id = l.id AND i.is_checked = 1) AS checked_count
         FROM packing_lists l
         WHERE l.user_id = ?
         ORDER BY l.updated_at DESC, l.created_at DESC'
    );
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'section_count' => (int) $r['section_count'],
            'item_count' => (int) $r['item_count'],
            'checked_count' => (int) $r['checked_count'],
        ];
    }

    return $out;
}

/**
 * @return array{id:string,user_id:string,name:string,share_token:?string}|null
 */
function womgo_get_packing_list(PDO $pdo, string $listId): ?array
{
    $st = $pdo->prepare('SELECT id, user_id, name, share_token FROM packing_lists WHERE id = ? LIMIT 1');
    $st->execute([$listId]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }

    return [
        'id' => (string) $r['id'],
        'user_id' => (string) $r['user_id'],
        'name' => (string) $r['name'],
        'share_token' => array_key_exists('share_token', $r) && $r['share_token'] !== null
            ? (string) $r['share_token']
            : null,
    ];
}

function womgo_user_owns_packing_list(PDO $pdo, string $listId, string $userId): bool
{
    $st = $pdo->prepare('SELECT 1 FROM packing_lists WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$listId, $userId]);

    return $st->fetchColumn() !== false;
}

function womgo_create_packing_list(PDO $pdo, string $userId, string $name): ?string
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $id = womgo_uuid_v4();
    $pdo->prepare('INSERT INTO packing_lists (id, user_id, name) VALUES (?, ?, ?)')
        ->execute([$id, $userId, mb_substr($name, 0, 160)]);

    return $id;
}

function womgo_rename_packing_list(PDO $pdo, string $listId, string $userId, string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    $st = $pdo->prepare('UPDATE packing_lists SET name = ? WHERE id = ? AND user_id = ?');
    $st->execute([mb_substr($name, 0, 160), $listId, $userId]);

    return $st->rowCount() >= 0;
}

function womgo_delete_packing_list(PDO $pdo, string $listId, string $userId): bool
{
    $st = $pdo->prepare('DELETE FROM packing_lists WHERE id = ? AND user_id = ?');
    $st->execute([$listId, $userId]);

    return $st->rowCount() > 0;
}

/**
 * Duplicate a list (with all its sections and items) for the same user. The copy
 * starts fully unchecked. Returns the new list id, or null if not permitted.
 */
function womgo_copy_packing_list(PDO $pdo, string $listId, string $userId): ?string
{
    $list = womgo_get_packing_list($pdo, $listId);
    if ($list === null || $list['user_id'] !== $userId) {
        return null;
    }

    return womgo_copy_packing_list_into($pdo, $list, $userId);
}

/**
 * Copy a list (open by default — anyone with the URL can view it) into the
 * signed-in user's own lists.
 *
 * @return string|null the new list id, or null if the list is missing / copy failed
 */
function womgo_copy_shared_packing_list(PDO $pdo, string $listId, string $userId): ?string
{
    $list = womgo_get_packing_list($pdo, $listId);
    if ($list === null) {
        return null;
    }

    return womgo_copy_packing_list_into($pdo, $list, $userId);
}

/**
 * Internal: duplicate a list's sections and items into a target user's
 * account. Callers are responsible for permission/access checks.
 *
 * @param array{id:string,user_id:string,name:string,share_token:?string} $list
 */
function womgo_copy_packing_list_into(PDO $pdo, array $list, string $userId): ?string
{
    $listId = $list['id'];
    $copyName = mb_substr($list['name'] . ' (copy)', 0, 160);
    $newListId = womgo_uuid_v4();

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO packing_lists (id, user_id, name) VALUES (?, ?, ?)')
            ->execute([$newListId, $userId, $copyName]);

        $sectionSt = $pdo->prepare(
            'SELECT id, name, sort_order FROM packing_sections WHERE list_id = ? ORDER BY sort_order, created_at'
        );
        $sectionSt->execute([$listId]);
        $sections = $sectionSt->fetchAll();

        $insSection = $pdo->prepare(
            'INSERT INTO packing_sections (id, list_id, name, is_checked, sort_order) VALUES (?, ?, ?, 0, ?)'
        );
        $itemSt = $pdo->prepare(
            'SELECT name, sort_order FROM packing_items WHERE section_id = ? ORDER BY sort_order, created_at'
        );
        $insItem = $pdo->prepare(
            'INSERT INTO packing_items (id, section_id, name, is_checked, sort_order) VALUES (?, ?, ?, 0, ?)'
        );

        foreach ($sections as $sec) {
            $newSectionId = womgo_uuid_v4();
            $insSection->execute([$newSectionId, $newListId, (string) $sec['name'], (int) $sec['sort_order']]);

            $itemSt->execute([(string) $sec['id']]);
            foreach ($itemSt->fetchAll() as $item) {
                $insItem->execute([
                    womgo_uuid_v4(),
                    $newSectionId,
                    (string) $item['name'],
                    (int) $item['sort_order'],
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();

        return null;
    }

    return $newListId;
}

/**
 * Uncheck every section and item in a list (a "start packing over" reset).
 */
function womgo_reset_packing_list(PDO $pdo, string $listId, string $userId): bool
{
    if (!womgo_user_owns_packing_list($pdo, $listId, $userId)) {
        return false;
    }
    $pdo->prepare('UPDATE packing_sections SET is_checked = 0 WHERE list_id = ?')->execute([$listId]);
    $pdo->prepare(
        'UPDATE packing_items i
         JOIN packing_sections s ON s.id = i.section_id
         SET i.is_checked = 0
         WHERE s.list_id = ?'
    )->execute([$listId]);

    return true;
}

/* ------------------------------------------------------------------- Sections */

/**
 * Sections (with their items) for a list, in display order.
 *
 * @return list<array{id:string,name:string,is_checked:bool,items:list<array{id:string,name:string,is_checked:bool}>}>
 */
function womgo_list_packing_sections(PDO $pdo, string $listId): array
{
    $st = $pdo->prepare(
        'SELECT id, name, is_checked FROM packing_sections WHERE list_id = ? ORDER BY sort_order, created_at'
    );
    $st->execute([$listId]);
    $sections = [];
    $index = [];
    foreach ($st->fetchAll() as $r) {
        $sid = (string) $r['id'];
        $sections[] = [
            'id' => $sid,
            'name' => (string) $r['name'],
            'is_checked' => (bool) $r['is_checked'],
            'items' => [],
        ];
        $index[$sid] = count($sections) - 1;
    }
    if ($sections === []) {
        return [];
    }

    $itemSt = $pdo->prepare(
        'SELECT i.id, i.section_id, i.name, i.is_checked, i.updated_at
         FROM packing_items i
         JOIN packing_sections s ON s.id = i.section_id
         WHERE s.list_id = ?
         ORDER BY i.sort_order, i.created_at'
    );
    $itemSt->execute([$listId]);
    foreach ($itemSt->fetchAll() as $r) {
        $sid = (string) $r['section_id'];
        if (!isset($index[$sid])) {
            continue;
        }
        $sections[$index[$sid]]['items'][] = [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'is_checked' => (bool) $r['is_checked'],
            'updated_at' => (string) ($r['updated_at'] ?? ''),
        ];
    }

    return $sections;
}

function womgo_add_packing_section(PDO $pdo, string $listId, string $userId, string $name): ?string
{
    $name = trim($name);
    if ($name === '' || !womgo_user_owns_packing_list($pdo, $listId, $userId)) {
        return null;
    }
    $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM packing_sections WHERE list_id = ?');
    $next->execute([$listId]);
    $sortOrder = (int) $next->fetchColumn();

    $id = womgo_uuid_v4();
    $pdo->prepare('INSERT INTO packing_sections (id, list_id, name, sort_order) VALUES (?, ?, ?, ?)')
        ->execute([$id, $listId, mb_substr($name, 0, 160), $sortOrder]);

    return $id;
}

function womgo_rename_packing_section(PDO $pdo, string $sectionId, string $userId, string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    $st = $pdo->prepare(
        'UPDATE packing_sections s
         JOIN packing_lists l ON l.id = s.list_id
         SET s.name = ?
         WHERE s.id = ? AND l.user_id = ?'
    );
    $st->execute([mb_substr($name, 0, 160), $sectionId, $userId]);

    return true;
}

function womgo_delete_packing_section(PDO $pdo, string $sectionId, string $userId): bool
{
    $st = $pdo->prepare(
        'DELETE s FROM packing_sections s
         JOIN packing_lists l ON l.id = s.list_id
         WHERE s.id = ? AND l.user_id = ?'
    );
    $st->execute([$sectionId, $userId]);

    return $st->rowCount() > 0;
}

/**
 * Tick / untick a whole section: the section flag and every item in it follow.
 */
function womgo_set_packing_section_checked(PDO $pdo, string $sectionId, string $userId, bool $checked): bool
{
    if (!womgo_user_owns_packing_section($pdo, $sectionId, $userId)) {
        return false;
    }
    $val = $checked ? 1 : 0;
    $pdo->prepare('UPDATE packing_sections SET is_checked = ? WHERE id = ?')->execute([$val, $sectionId]);
    $pdo->prepare('UPDATE packing_items SET is_checked = ? WHERE section_id = ?')->execute([$val, $sectionId]);

    return true;
}

function womgo_user_owns_packing_section(PDO $pdo, string $sectionId, string $userId): bool
{
    $st = $pdo->prepare(
        'SELECT 1 FROM packing_sections s
         JOIN packing_lists l ON l.id = s.list_id
         WHERE s.id = ? AND l.user_id = ? LIMIT 1'
    );
    $st->execute([$sectionId, $userId]);

    return $st->fetchColumn() !== false;
}

/* ---------------------------------------------------------------------- Items */

function womgo_add_packing_item(PDO $pdo, string $sectionId, string $userId, string $name): ?string
{
    $name = trim($name);
    if ($name === '' || !womgo_user_owns_packing_section($pdo, $sectionId, $userId)) {
        return null;
    }
    $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM packing_items WHERE section_id = ?');
    $next->execute([$sectionId]);
    $sortOrder = (int) $next->fetchColumn();

    $id = womgo_uuid_v4();
    $pdo->prepare('INSERT INTO packing_items (id, section_id, name, sort_order) VALUES (?, ?, ?, ?)')
        ->execute([$id, $sectionId, mb_substr($name, 0, 200), $sortOrder]);

    // Adding an unchecked item means the section is no longer fully packed.
    $pdo->prepare('UPDATE packing_sections SET is_checked = 0 WHERE id = ?')->execute([$sectionId]);

    return $id;
}

/**
 * Persist a new order of items within a single section. Only ids that already
 * belong to the section are applied; unknown ids are ignored.
 *
 * @param list<string> $order item ids in the desired order
 */
function womgo_reorder_packing_items(PDO $pdo, string $sectionId, string $userId, array $order): bool
{
    if (!womgo_user_owns_packing_section($pdo, $sectionId, $userId)) {
        return false;
    }
    $valid = [];
    $st = $pdo->prepare('SELECT id FROM packing_items WHERE section_id = ?');
    $st->execute([$sectionId]);
    foreach ($st->fetchAll() as $r) {
        $valid[(string) $r['id']] = true;
    }

    $upd = $pdo->prepare('UPDATE packing_items SET sort_order = ? WHERE id = ? AND section_id = ?');
    $pdo->beginTransaction();
    try {
        $pos = 0;
        foreach ($order as $itemId) {
            $itemId = (string) $itemId;
            if (!isset($valid[$itemId])) {
                continue;
            }
            $upd->execute([$pos, $itemId, $sectionId]);
            $pos++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();

        return false;
    }

    return true;
}

/**
 * Persist a new order of sections within a list. Only ids that already belong
 * to the list are applied; unknown ids are ignored.
 *
 * @param list<string> $order section ids in the desired order
 */
function womgo_reorder_packing_sections(PDO $pdo, string $listId, string $userId, array $order): bool
{
    if (!womgo_user_owns_packing_list($pdo, $listId, $userId)) {
        return false;
    }
    $valid = [];
    $st = $pdo->prepare('SELECT id FROM packing_sections WHERE list_id = ?');
    $st->execute([$listId]);
    foreach ($st->fetchAll() as $r) {
        $valid[(string) $r['id']] = true;
    }

    $upd = $pdo->prepare('UPDATE packing_sections SET sort_order = ? WHERE id = ? AND list_id = ?');
    $pdo->beginTransaction();
    try {
        $pos = 0;
        foreach ($order as $sectionId) {
            $sectionId = (string) $sectionId;
            if (!isset($valid[$sectionId])) {
                continue;
            }
            $upd->execute([$pos, $sectionId, $listId]);
            $pos++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();

        return false;
    }

    return true;
}

function womgo_rename_packing_item(PDO $pdo, string $itemId, string $userId, string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    $st = $pdo->prepare(
        'UPDATE packing_items i
         JOIN packing_sections s ON s.id = i.section_id
         JOIN packing_lists l ON l.id = s.list_id
         SET i.name = ?
         WHERE i.id = ? AND l.user_id = ?'
    );
    $st->execute([mb_substr($name, 0, 200), $itemId, $userId]);

    return true;
}

function womgo_delete_packing_item(PDO $pdo, string $itemId, string $userId): bool
{
    $st = $pdo->prepare(
        'DELETE i FROM packing_items i
         JOIN packing_sections s ON s.id = i.section_id
         JOIN packing_lists l ON l.id = s.list_id
         WHERE i.id = ? AND l.user_id = ?'
    );
    $st->execute([$itemId, $userId]);

    return $st->rowCount() > 0;
}

/**
 * Tick / untick a single item, then keep the parent section flag in sync
 * (a section counts as checked only when all of its items are checked).
 *
 * @return array{ok:bool,section_id?:string,section_checked?:bool}
 */
function womgo_set_packing_item_checked(PDO $pdo, string $itemId, string $userId, bool $checked): array
{
    $st = $pdo->prepare(
        'SELECT i.section_id FROM packing_items i
         JOIN packing_sections s ON s.id = i.section_id
         JOIN packing_lists l ON l.id = s.list_id
         WHERE i.id = ? AND l.user_id = ? LIMIT 1'
    );
    $st->execute([$itemId, $userId]);
    $sectionId = $st->fetchColumn();
    if ($sectionId === false) {
        return ['ok' => false];
    }
    $sectionId = (string) $sectionId;

    $pdo->prepare('UPDATE packing_items SET is_checked = ? WHERE id = ?')
        ->execute([$checked ? 1 : 0, $itemId]);

    // Section is checked iff it has items and none remain unchecked.
    $remaining = $pdo->prepare(
        'SELECT COUNT(*) AS total, SUM(is_checked = 0) AS unchecked FROM packing_items WHERE section_id = ?'
    );
    $remaining->execute([$sectionId]);
    $row = $remaining->fetch();
    $total = (int) ($row['total'] ?? 0);
    $unchecked = (int) ($row['unchecked'] ?? 0);
    $sectionChecked = $total > 0 && $unchecked === 0;

    $pdo->prepare('UPDATE packing_sections SET is_checked = ? WHERE id = ?')
        ->execute([$sectionChecked ? 1 : 0, $sectionId]);

    return ['ok' => true, 'section_id' => $sectionId, 'section_checked' => $sectionChecked];
}
