<?php
declare(strict_types=1);

use Ktits\Core\Database;
use Ktits\Core\Http;
use Ktits\Services\Sync\AdapterFactory;
use Ktits\Services\Sync\ImageStore;
use Ktits\Services\Sync\MySqlPublicationStore;
use Ktits\Services\Sync\PublicationSyncService;

require __DIR__ . '/bootstrap.php';

if (Http::method() !== 'POST') {
    Http::error('Метод не поддерживается.', 405);
}
$platform = strtolower((string)($_GET['platform'] ?? ''));
if ($platform !== 'max') {
    Http::error('Неизвестная платформа webhook.', 404);
}
$expected = getenv('MAX_WEBHOOK_SECRET');
$provided = (string)($_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '');
if (!is_string($expected) || $expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
    Http::error('Webhook не авторизован.', 403);
}
$body = file_get_contents('php://input', false, null, 0, 5242881);
if ($body === false || strlen($body) > 5242880) {
    Http::error('Некорректный размер webhook.', 413);
}
$update = json_decode($body, true);
if (!is_array($update)) {
    Http::error('Некорректный JSON webhook.', 422);
}

$pdo = Database::pdo();
$sources = $pdo->query("SELECT * FROM sync_sources WHERE platform='max' AND enabled=1")->fetchAll();
if ($sources === []) {
    Http::error('MAX-источник не настроен.', 503);
}
$config = require dirname(__DIR__) . '/config/sync.php';
$configByCode = [];
foreach ($config['sources'] as $source) {
    $configByCode[$source['code']] = $source;
}
$service = new PublicationSyncService(new MySqlPublicationStore($pdo), null, new ImageStore());
$factory = new AdapterFactory();
$stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'review' => 0, 'errors' => 0];
try {
    foreach ($sources as $state) {
        $source = array_merge($configByCode[$state['code']] ?? [], $state);
        $source['id'] = (int)$state['id'];
        if ($state['channel_id'] === '' && !empty($configByCode[$state['code']]['channel_id'])) {
            $source['channel_id'] = $configByCode[$state['code']]['channel_id'];
        }
        $items = $factory->create($source)->normalizeUpdates([$update], $source);
        $result = $service->ingest((int)$state['id'], $source, $items, false, new DateTimeImmutable('now', new DateTimeZone($config['timezone'])));
        foreach ($stats as $key => $value) {
            $stats[$key] += $result[$key];
        }
        if ($result['errors'] > 0) {
            $message = 'Часть webhook-публикаций не обработана; требуется повторная доставка.';
            $pdo->prepare('UPDATE sync_sources SET last_sync_at=NOW(),last_error=? WHERE id=?')->execute([$message, $source['id']]);
            throw new RuntimeException($message);
        }
        $pdo->prepare('UPDATE sync_sources SET last_sync_at=NOW(),last_success_at=NOW(),last_error=NULL WHERE id=?')->execute([$source['id']]);
    }
} catch (Throwable $e) {
    error_log('[KTITS-SYNC-WEBHOOK] ' . $e->getMessage());
    Http::error('Не удалось обработать webhook. Повторная доставка разрешена.', 500);
}
Http::json(['ok' => true, 'stats' => $stats]);
