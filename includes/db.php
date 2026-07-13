<?php

declare(strict_types=1);

function womgo_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        WOMGO_DB_HOST,
        WOMGO_DB_NAME
    );

    $pdo = new PDO($dsn, WOMGO_DB_USER, WOMGO_DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

/**
 * Whether a column exists on a table (cached per request). Lets the app keep
 * working before an optional migration (e.g. users.locale) has been run.
 */
function womgo_db_has_column(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        // Note: do NOT bind a placeholder into "SHOW COLUMNS ... LIKE ?" — with
        // PDO::ATTR_EMULATE_PREPARES = false, MySQL's native prepared-statement
        // protocol rejects that and throws, which would make us wrongly report
        // the column as missing. List the columns and compare in PHP instead.
        $safeTable = str_replace('`', '', $table);
        $found = false;
        $st = $pdo->query('SHOW COLUMNS FROM `' . $safeTable . '`');
        if ($st !== false) {
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (strcasecmp((string) ($row['Field'] ?? ''), $column) === 0) {
                    $found = true;
                    break;
                }
            }
        }
        $cache[$key] = $found;
    } catch (PDOException $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

/**
 * Add a column to a table if it isn't there yet (lightweight, best-effort
 * migration for databases created before the column existed). Returns whether
 * the column exists afterwards. Bypasses the womgo_db_has_column() cache so the
 * result is accurate within the same request after an ALTER.
 */
function womgo_db_add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): bool
{
    $safeTable = str_replace('`', '', $table);
    $safeColumn = str_replace('`', '', $column);
    try {
        if (womgo_db_has_column($pdo, $table, $column)) {
            return true;
        }
        $pdo->exec('ALTER TABLE `' . $safeTable . '` ADD COLUMN `' . $safeColumn . '` ' . $definition);

        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Phone number for Settle expense sharing (E.164); shared with settle/. */
function womgo_db_ensure_users_phone(PDO $pdo): void
{
    womgo_db_add_column_if_missing($pdo, 'users', 'phone', 'VARCHAR(32) NULL DEFAULT NULL AFTER email');
}

/** Pending email address changes (verified via link sent to the new address). */
function womgo_db_ensure_email_change_tokens(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->query('SELECT 1 FROM email_change_tokens LIMIT 1');
        $done = true;

        return;
    } catch (PDOException $e) {
        // create below
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS email_change_tokens (
                id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id         CHAR(36)        NOT NULL,
                new_email       VARCHAR(255)    NOT NULL,
                token_hash      CHAR(64)        NOT NULL,
                expires_at      DATETIME        NOT NULL,
                consumed_at     DATETIME        NULL DEFAULT NULL,
                requested_ip    VARCHAR(45)     NULL DEFAULT NULL,
                created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_email_change_hash (token_hash),
                KEY idx_email_change_user (user_id),
                KEY idx_email_change_expires (expires_at),
                CONSTRAINT fk_email_change_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $done = true;
    } catch (PDOException $e) {
        // Best-effort; email change unavailable until migrated.
    }
}

function womgo_db_schema_ready(PDO $pdo): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $pdo->query('SELECT 1 FROM users LIMIT 1');
        $pdo->query('SELECT 1 FROM login_tokens LIMIT 1');
        $pdo->query('SELECT 1 FROM pending_registrations LIMIT 1');
        $pdo->query('SELECT 1 FROM trips LIMIT 1');
        $pdo->query('SELECT 1 FROM trip_members LIMIT 1');
        $pdo->query('SELECT 1 FROM trip_items LIMIT 1');
        $pdo->query('SELECT 1 FROM item_attachments LIMIT 1');
        $cache = true;
    } catch (PDOException $e) {
        $cache = false;
    }

    return $cache;
}

/**
 * One-time migration: replace auto-increment attachment ids with UUIDs.
 */
function womgo_db_migrate_attachment_table_to_uuid(PDO $pdo, string $table): void
{
    static $done = [];
    if (isset($done[$table])) {
        return;
    }
    $done[$table] = true;

    $safeTable = str_replace('`', '', $table);
    if ($safeTable !== 'item_attachments' && $safeTable !== 'trip_attachments') {
        return;
    }

    try {
        $st = $pdo->query('SHOW COLUMNS FROM `' . $safeTable . '` LIKE \'id\'');
        $col = $st !== false ? $st->fetch(PDO::FETCH_ASSOC) : false;
        if ($col === false) {
            return;
        }
        $type = strtolower((string) ($col['Type'] ?? ''));
        if (str_contains($type, 'char')) {
            return;
        }

        $pdo->exec('ALTER TABLE `' . $safeTable . '` ADD COLUMN uuid_id CHAR(36) NULL AFTER id');
        $rows = $pdo->query('SELECT id FROM `' . $safeTable . '`')->fetchAll(PDO::FETCH_ASSOC);
        $upd = $pdo->prepare('UPDATE `' . $safeTable . '` SET uuid_id = ? WHERE id = ?');
        foreach ($rows as $row) {
            $upd->execute([womgo_uuid_v4(), $row['id']]);
        }
        $pdo->exec('ALTER TABLE `' . $safeTable . '` DROP PRIMARY KEY, DROP COLUMN id');
        $pdo->exec('ALTER TABLE `' . $safeTable . '` CHANGE uuid_id id CHAR(36) NOT NULL, ADD PRIMARY KEY (id)');
    } catch (PDOException $e) {
        // Best-effort; attachment features may be unavailable until migrated manually.
    }
}

function womgo_db_ensure_attachment_uuid_ids(PDO $pdo): void
{
    womgo_db_migrate_attachment_table_to_uuid($pdo, 'item_attachments');
    womgo_db_migrate_attachment_table_to_uuid($pdo, 'trip_attachments');
}

/**
 * Ensure itinerary_sections table and trip_items.section_id exist (best-effort).
 */
function womgo_db_ensure_itinerary_sections(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS itinerary_sections (
                id CHAR(36) NOT NULL,
                trip_id CHAR(36) NOT NULL,
                title VARCHAR(200) NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_itinerary_sections_trip (trip_id, sort_order),
                CONSTRAINT fk_itinerary_sections_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } catch (PDOException $e) {
        // Table may already exist with a different definition; continue to column migration.
    }

    womgo_db_add_column_if_missing(
        $pdo,
        'trip_items',
        'section_id',
        'CHAR(36) NULL DEFAULT NULL AFTER trip_id'
    );
}
