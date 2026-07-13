<?php

declare(strict_types=1);

$query = (string) ($_SERVER['QUERY_STRING'] ?? '');
$target = 'landing.php' . ($query !== '' ? '?' . $query : '');
header('Location: ' . $target, true, 301);
exit;
