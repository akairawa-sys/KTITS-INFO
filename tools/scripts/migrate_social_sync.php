<?php
declare(strict_types=1);

use Ktits\Core\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Скрипт предназначен только для запуска из командной строки.');
}

require dirname(__DIR__, 2) . '/api/bootstrap.php';

$sql = file_get_contents(dirname(__DIR__) . '/migrations/20261207_social_sync.sql');
if ($sql === false) {
    throw new RuntimeException('Не удалось прочитать миграцию синхронизации.');
}

$statements = array_filter(array_map('trim', explode(';', $sql)));
$pdo = Database::pdo();
foreach ($statements as $statement) {
    $pdo->exec($statement);
}

$count = (int)$pdo->query('SELECT COUNT(*) FROM sync_sources')->fetchColumn();
echo "Служебные таблицы синхронизации готовы. Источников: {$count}." . PHP_EOL;
