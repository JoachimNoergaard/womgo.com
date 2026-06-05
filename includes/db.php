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
