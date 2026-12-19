<?php
declare(strict_types=1);

use Ktits\Core\Database;
use Ktits\Services\Sync\AdapterFactory;
use Ktits\Services\Sync\ImageStore;
use Ktits\Services\Sync\MySqlPublicationStore;
use Ktits\Services\Sync\PublicationSyncService;
use Ktits\Services\Sync\SourceRunner;
use Ktits\Services\Sync\TelegramBatchRunner;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Скрипт предназначен только для запуска из командной строки.');
}
require dirname(__DIR__, 2) . '/api/bootstrap.php';

$options = getopt('', ['source::', 'dry-run', 'limit::', 'force']);
$sourceFilter = isset($options['source']) ? trim((string)$options['source']) : '';
$dryRun = array_key_exists('dry-run', $options);
$force = array_key_exists('force', $options);
$limit = max(1, min(100, (int)($options['limit'] ?? 100)));
$config = require dirname(__DIR__, 2) . '/config/sync.php';
date_default_timezone_set($config['timezone']);

$lockPath = dirname(__DIR__, 2) . '/api/storage/sync.lock';
$lock = fopen($lockPath, 'c+b');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Другой процесс синхронизации уже выполняется.\n");
    exit(2);
}

function syncLog(string $level, string $message, array $context = []): void
{
    $line = json_encode(['time' => date(DATE_ATOM), 'level' => $level, 'message' => $message] + $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo $line . PHP_EOL;
    file_put_contents(dirname(__DIR__, 2) . '/api/storage/sync.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

$pdo = Database::pdo();
try {
    $pdo->query('SELECT 1 FROM sync_sources LIMIT 1');
} catch (Throwable $e) {
    fwrite(STDERR, "Служебные таблицы отсутствуют. Запустите tools/scripts/migrate_social_sync.php.\n");
    exit(1);
}

$store = new MySqlPublicationStore($pdo);
$service = new PublicationSyncService($store, null, new ImageStore(
    null,
    null,
    $config['http']['connect_timeout'],
    $config['http']['timeout']
));
$adapterFactory = new AdapterFactory();
$runner = new SourceRunner($adapterFactory, $service);
$telegramBatchRunner = new TelegramBatchRunner($adapterFactory, $service);
$failed = false;

$telegramCodes = [];
foreach ($config['sources'] as $source) {
    if ($source['platform'] === 'telegram') {
        $telegramCodes[] = $source['code'];
    }
}
$telegramSelected = $sourceFilter === ''
    || $sourceFilter === 'telegram'
    || in_array($sourceFilter, $telegramCodes, true);

if ($telegramSelected) {
    if ($sourceFilter !== '' && $sourceFilter !== 'telegram') {
        syncLog('info', 'Telegram-источники используют общую очередь getUpdates; обрабатываются все включённые каналы.', [
            'requested_source' => $sourceFilter,
        ]);
    }

    $telegramSources = [];
    foreach ($config['sources'] as $source) {
        if ($source['platform'] !== 'telegram') {
            continue;
        }
        $statement = $pdo->prepare('SELECT * FROM sync_sources WHERE code = ?');
        $statement->execute([$source['code']]);
        $state = $statement->fetch();
        if (!is_array($state) && $dryRun) {
            $state = [
                'id' => 0,
                'enabled' => 1,
                'channel_id' => '',
                'cursor' => null,
                'last_success_at' => null,
            ];
        }
        if (!is_array($state)) {
            $statement = $pdo->prepare('INSERT INTO sync_sources (code,platform,name,channel_url,channel_id) VALUES (?,?,?,?,?)');
            $statement->execute([$source['code'], $source['platform'], $source['name'], $source['channel_url'], $source['channel_id']]);
            $statement = $pdo->prepare('SELECT * FROM sync_sources WHERE code = ?');
            $statement->execute([$source['code']]);
            $state = $statement->fetch();
        }
        if (!(int)$state['enabled']) {
            syncLog('info', 'Источник отключён.', ['source' => $source['code']]);
            continue;
        }
        $source = array_merge($source, [
            'id' => (int)$state['id'],
            'channel_id' => $state['channel_id'] !== '' ? $state['channel_id'] : $source['channel_id'],
        ]);
        $telegramSources[] = ['source' => $source, 'state' => $state, 'runId' => null];
    }

    $lastSuccess = null;
    foreach ($telegramSources as $entry) {
        if (empty($entry['state']['last_success_at'])) {
            $lastSuccess = null;
            break;
        }
        $timestamp = strtotime((string)$entry['state']['last_success_at']);
        if ($timestamp === false) {
            $lastSuccess = null;
            break;
        }
        $lastSuccess = $lastSuccess === null ? $timestamp : min($lastSuccess, $timestamp);
    }
    if (!$force && !$dryRun && $lastSuccess !== null) {
        $elapsed = time() - $lastSuccess;
        if ($elapsed >= 0 && $elapsed < $config['interval_minutes'] * 60) {
            syncLog('info', 'Интервал обновления общей Telegram-очереди ещё не истёк.', [
                'sources' => array_map(static fn (array $entry): string => $entry['source']['code'], $telegramSources),
            ]);
            $telegramSources = [];
        }
    }

    if ($telegramSources !== []) {
        if (!$dryRun) {
            foreach ($telegramSources as &$entry) {
                $statement = $pdo->prepare("INSERT INTO sync_runs (source_id,status,dry_run) VALUES (?,'running',0)");
                $statement->execute([$entry['source']['id']]);
                $entry['runId'] = (int)$pdo->lastInsertId();
                $pdo->prepare('UPDATE sync_sources SET last_sync_at=NOW() WHERE id=?')->execute([$entry['source']['id']]);
            }
            unset($entry);
        }

        try {
            $cursor = TelegramBatchRunner::sharedCursor(array_map(
                static fn (array $entry) => $entry['state']['cursor'],
                $telegramSources
            ));
            $batch = $telegramBatchRunner->syncBatch(array_map(
                static fn (array $entry): array => $entry['source'],
                $telegramSources
            ), $cursor, $limit, $dryRun);
            $batchHasErrors = false;
            foreach ($telegramSources as &$entry) {
                $code = $entry['source']['code'];
                $entry['result'] = $batch['results'][$code] ?? [
                    'items' => [],
                    'stats' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'review' => 0, 'errors' => 0],
                    'error' => 'Telegram batch не вернул результат для источника.',
                ];
                $result = $entry['result'];
                if ($result['error'] !== null || $result['stats']['errors'] > 0) {
                    $batchHasErrors = true;
                }
            }
            unset($entry);

            foreach ($telegramSources as $entry) {
                $source = $entry['source'];
                $result = $entry['result'];
                $stats = $result['stats'];
                $hasErrors = $result['error'] !== null || $stats['errors'] > 0;
                if (!$dryRun) {
                    if ($result['error'] !== null) {
                        $error = $result['error'];
                        $pdo->prepare('UPDATE sync_sources SET last_error=? WHERE id=?')->execute([$error, $source['id']]);
                    } elseif ($stats['errors'] > 0) {
                        $error = 'Часть публикаций не обработана; общий курсор Telegram не продвинут, повторите запуск.';
                        $pdo->prepare('UPDATE sync_sources SET last_error=? WHERE id=?')->execute([$error, $source['id']]);
                    } elseif ($batchHasErrors) {
                        $pdo->prepare('UPDATE sync_sources SET last_success_at=NOW(),last_error=NULL WHERE id=?')->execute([$source['id']]);
                    } else {
                        $pdo->prepare('UPDATE sync_sources SET `cursor`=?,last_success_at=NOW(),last_error=NULL WHERE id=?')->execute([
                            $batch['nextCursor'], $source['id'],
                        ]);
                    }
                    $statement = $pdo->prepare(
                        'UPDATE sync_runs SET status=?,fetched_count=?,created_count=?,updated_count=?,skipped_count=?,review_count=?,error_count=?,error=?,finished_at=NOW() WHERE id=?'
                    );
                    $statement->execute([
                        $result['error'] !== null ? 'error' : ($stats['errors'] > 0 ? 'partial' : 'success'),
                        count($result['items']), $stats['created'], $stats['updated'], $stats['skipped'], $stats['review'],
                        $result['error'] !== null ? max(1, $stats['errors']) : $stats['errors'],
                        $result['error'] ?? ($stats['errors'] > 0 ? 'Есть ошибки обработки публикаций; общий курсор Telegram не продвинут.' : null),
                        $entry['runId'],
                    ]);
                }
                syncLog($hasErrors ? 'warning' : 'info', $dryRun ? 'Пробный запуск завершён.' : 'Источник синхронизирован.', [
                    'source' => $source['code'], 'fetched' => count($result['items']), 'stats' => $stats,
                    'dry_run' => $dryRun, 'shared_cursor_advanced' => !$dryRun && !$batchHasErrors,
                    'error' => $result['error'],
                ]);
                $failed = $failed || $hasErrors;
            }
        } catch (Throwable $e) {
            $failed = true;
            $message = 'Общий Telegram getUpdates не выполнен: ' . $e->getMessage();
            if (!$dryRun) {
                foreach ($telegramSources as $entry) {
                    $pdo->prepare('UPDATE sync_sources SET last_error=? WHERE id=?')->execute([
                        $message, $entry['source']['id'],
                    ]);
                    $pdo->prepare("UPDATE sync_runs SET status='error',error=?,error_count=1,finished_at=NOW() WHERE id=?")->execute([
                        $message, $entry['runId'],
                    ]);
                }
            }
            syncLog('error', 'Синхронизация общей Telegram-очереди не выполнена.', [
                'sources' => array_map(static fn (array $entry): string => $entry['source']['code'], $telegramSources),
                'error' => $message,
            ]);
        }
        if ($config['http']['request_delay_ms'] > 0) {
            usleep($config['http']['request_delay_ms'] * 1000);
        }
    }
}

foreach ($config['sources'] as $source) {
    if ($source['platform'] === 'telegram') {
        continue;
    }
    if ($sourceFilter !== '' && $sourceFilter !== $source['code'] && $sourceFilter !== $source['platform']) {
        continue;
    }
    $statement = $pdo->prepare('SELECT * FROM sync_sources WHERE code = ?');
    $statement->execute([$source['code']]);
    $state = $statement->fetch();
    if (!is_array($state) && $dryRun) {
        $state = [
            'id' => PHP_INT_MAX,
            'enabled' => 1,
            'channel_id' => '',
            'cursor' => null,
            'last_success_at' => null,
        ];
    }
    if (!is_array($state)) {
        $statement = $pdo->prepare('INSERT INTO sync_sources (code,platform,name,channel_url,channel_id) VALUES (?,?,?,?,?)');
        $statement->execute([$source['code'], $source['platform'], $source['name'], $source['channel_url'], $source['channel_id']]);
        $statement = $pdo->prepare('SELECT * FROM sync_sources WHERE code = ?');
        $statement->execute([$source['code']]);
        $state = $statement->fetch();
    }
    if (!(int)$state['enabled']) {
        syncLog('info', 'Источник отключён.', ['source' => $source['code']]);
        continue;
    }
    if ($source['platform'] === 'max' && getenv('MAX_WEBHOOK_URL')) {
        syncLog('info', 'MAX работает через webhook; polling пропущен.', ['source' => $source['code']]);
        continue;
    }
    if (!$force && !$dryRun && !empty($state['last_success_at'])) {
        $elapsed = time() - strtotime((string)$state['last_success_at']);
        if ($elapsed >= 0 && $elapsed < $config['interval_minutes'] * 60) {
            syncLog('info', 'Интервал обновления ещё не истёк.', ['source' => $source['code']]);
            continue;
        }
    }

    $source = array_merge($source, [
        'id' => (int)$state['id'],
        'channel_id' => $state['channel_id'] !== '' ? $state['channel_id'] : $source['channel_id'],
    ]);
    $runId = null;
    if (!$dryRun) {
        $statement = $pdo->prepare("INSERT INTO sync_runs (source_id,status,dry_run) VALUES (?,'running',0)");
        $statement->execute([$source['id']]);
        $runId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE sync_sources SET last_sync_at=NOW() WHERE id=?')->execute([$source['id']]);
    }
    try {
        $result = $runner->syncSource($source, $state['cursor'], $limit, $dryRun);
        $stats = $result['stats'];
        $hasErrors = $stats['errors'] > 0;
        if (!$dryRun) {
            if ($hasErrors) {
                $error = 'Часть публикаций не обработана; курсор не продвинут, повторите запуск.';
                $statement = $pdo->prepare("UPDATE sync_sources SET last_error=? WHERE id=?");
                $statement->execute([$error, $source['id']]);
            } else {
                $statement = $pdo->prepare('UPDATE sync_sources SET `cursor`=?,last_success_at=NOW(),last_error=NULL WHERE id=?');
                $statement->execute([$result['nextCursor'], $source['id']]);
            }
            $statement = $pdo->prepare(
                'UPDATE sync_runs SET status=?,fetched_count=?,created_count=?,updated_count=?,skipped_count=?,review_count=?,error_count=?,error=?,finished_at=NOW() WHERE id=?'
            );
            $statement->execute([
                $hasErrors ? 'partial' : 'success', count($result['items']), $stats['created'], $stats['updated'],
                $stats['skipped'], $stats['review'], $stats['errors'], $hasErrors ? 'Есть ошибки обработки публикаций.' : null, $runId,
            ]);
        }
        syncLog($hasErrors ? 'warning' : 'info', $dryRun ? 'Пробный запуск завершён.' : 'Источник синхронизирован.', [
            'source' => $source['code'], 'fetched' => count($result['items']), 'stats' => $stats, 'dry_run' => $dryRun,
        ]);
        $failed = $failed || $hasErrors;
    } catch (Throwable $e) {
        $failed = true;
        $message = $e->getMessage();
        if (!$dryRun) {
            $pdo->prepare('UPDATE sync_sources SET last_error=? WHERE id=?')->execute([$message, $source['id']]);
            $pdo->prepare("UPDATE sync_runs SET status='error',error=?,error_count=1,finished_at=NOW() WHERE id=?")->execute([$message, $runId]);
        }
        syncLog('error', 'Синхронизация источника не выполнена.', ['source' => $source['code'], 'error' => $message]);
    }
    if ($config['http']['request_delay_ms'] > 0) {
        usleep($config['http']['request_delay_ms'] * 1000);
    }
}

flock($lock, LOCK_UN);
fclose($lock);
exit($failed ? 1 : 0);
