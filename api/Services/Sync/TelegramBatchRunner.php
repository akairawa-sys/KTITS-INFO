<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class TelegramBatchRunner
{
    private AdapterFactory $adapters;
    private PublicationSyncService $publications;

    public function __construct(AdapterFactory $adapters, PublicationSyncService $publications)
    {
        $this->adapters = $adapters;
        $this->publications = $publications;
    }

    public static function sharedCursor(array $cursors): ?string
    {
        $shared = null;
        foreach ($cursors as $cursor) {
            if ($cursor === null) {
                return null;
            }
            if (!is_scalar($cursor) || !preg_match('/^\d+$/', (string)$cursor)) {
                throw new RuntimeException('Cursor Telegram должен содержать update_id или null.');
            }
            $cursor = (string)(int)$cursor;
            if ($shared === null || (int)$cursor < (int)$shared) {
                $shared = $cursor;
            }
        }
        return $shared;
    }

    public function syncBatch(array $sources, ?string $cursor, int $limit, bool $dryRun): array
    {
        if ($sources === []) {
            throw new RuntimeException('Для Telegram batch нужен хотя бы один включённый источник.');
        }

        $codes = [];
        foreach ($sources as $source) {
            if (($source['platform'] ?? '') !== 'telegram') {
                throw new RuntimeException('Telegram batch принимает только Telegram-источники.');
            }
            $code = trim((string)($source['code'] ?? ''));
            if ($code === '' || isset($codes[$code])) {
                throw new RuntimeException('Каждый Telegram-источник должен иметь уникальный code.');
            }
            $codes[$code] = true;
        }

        $fetchAdapter = $this->adapters->create($sources[0]);
        $fetched = $fetchAdapter->fetch($cursor, max(1, min(100, $limit)));
        $rawUpdates = $fetched['raw_updates'] ?? null;
        if (!is_array($rawUpdates)) {
            throw new RuntimeException('Telegram-адаптер не вернул обязательный массив raw_updates.');
        }
        $nextCursor = $fetched['cursor'] ?? $fetched['nextCursor'] ?? $cursor;
        $now = new DateTimeImmutable('now');
        $results = [];

        foreach ($sources as $index => $source) {
            $code = $source['code'];
            try {
                $adapter = $index === 0 ? $fetchAdapter : $this->adapters->create($source);
                $items = $adapter->normalizeUpdates($rawUpdates, $source);
                $stats = $this->publications->ingest(
                    (int)$source['id'],
                    $source,
                    $items,
                    $dryRun,
                    $now
                );
                $results[$code] = [
                    'items' => $items,
                    'stats' => $stats,
                    'error' => null,
                ];
            } catch (Throwable $exception) {
                $results[$code] = [
                    'items' => [],
                    'stats' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'review' => 0, 'errors' => 0],
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return [
            'results' => $results,
            'nextCursor' => $nextCursor !== null ? (string)$nextCursor : null,
            'dryRun' => $dryRun,
        ];
    }
}
