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
