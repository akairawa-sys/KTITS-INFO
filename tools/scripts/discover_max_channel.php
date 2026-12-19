<?php
declare(strict_types=1);

use Ktits\Services\Sync\HttpClient;

if (PHP_SAPI !== 'cli') {
    exit('Скрипт предназначен только для запуска из командной строки.');
}
require dirname(__DIR__, 2) . '/api/bootstrap.php';
$token = getenv('MAX_BOT_TOKEN');
if (!$token) {
    fwrite(STDERR, "Задайте MAX_BOT_TOKEN. Сначала добавьте бота в канал и выдайте read_all_messages.\n");
    exit(1);
}
try {
    $http = new HttpClient(['platform-api2.max.ru']);
    $response = $http->get('https://platform-api2.max.ru/updates', [
        'limit' => 100,
        'timeout' => 0,
        'types' => 'message_created,message_edited,message_removed',
    ], ['Authorization: ' . $token]);
    $found = [];
    foreach ($response['updates'] ?? [] as $update) {
        if (!is_array($update)) {
            continue;
        }
        $chatId = $update['message']['recipient']['chat_id'] ?? $update['chat_id'] ?? null;
        if ($chatId !== null) {
            $found[(string)$chatId] = true;
        }
    }
    if ($found === []) {
        echo "Updates с chat_id не найдены. Опубликуйте новую запись после добавления бота; старая история может быть недоступна. Marker не подтверждён.\n";
        exit(2);
    }
    foreach (array_keys($found) as $chatId) {
        echo "MAX_CHANNEL_ID={$chatId}" . PHP_EOL;
    }
    echo "Это только диагностика: публикации не импортированы, marker не подтверждён." . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL . "Проверьте токен, модерацию бота и право read_all_messages.\n");
    exit(1);
}
