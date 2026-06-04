<?php

declare(strict_types=1);

function womgo_uuid_v4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

    return sprintf(
        '%08s-%04s-%04s-%04s-%012s',
        bin2hex(substr($b, 0, 4)),
        bin2hex(substr($b, 4, 2)),
        bin2hex(substr($b, 6, 2)),
        bin2hex(substr($b, 8, 2)),
        bin2hex(substr($b, 10, 6))
    );
}

function womgo_parse_uuid(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $s = strtolower(trim($raw));
    if ($s === '') {
        return null;
    }
    if (preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        $s
    ) !== 1) {
        return null;
    }

    return $s;
}

function womgo_parse_uuid_param(mixed $raw): ?string
{
    return womgo_parse_uuid(trim((string) $raw));
}
