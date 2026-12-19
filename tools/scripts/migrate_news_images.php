<?php
declare(strict_types=1);

use Ktits\Core\Database;
use Ktits\Core\NewsImages;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Скрипт предназначен только для запуска из командной строки.');
}

require dirname(__DIR__, 2) . '/api/bootstrap.php';

$pdo = Database::pdo();
if (NewsImages::hasColumn($pdo)) {
    echo "Колонка news.images_json уже существует — миграция пропущена." . PHP_EOL;
    exit(0);
}

$pdo->exec('ALTER TABLE `news` ADD COLUMN `images_json` JSON NULL AFTER `image_path`');
echo "Колонка news.images_json добавлена. Существующие обложки image_path используются автоматически." . PHP_EOL;
