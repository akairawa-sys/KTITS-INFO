<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;
use RuntimeException;

final class SourceRunner
{
    private AdapterFactory $adapters;
    private PublicationSyncService $publications;

    public function __construct(AdapterFactory $adapters, PublicationSyncService $publications)
    {
        $this->adapters = $adapters;
        $this->publications = $publications;
    }

    public function syncSource(array $source, ?string $cursor, int $limit, bool $dryRun): array
    {
        $sourceId = filter_var($source['id'] ?? null, FILTER_VALIDATE_INT);
        if ($sourceId === false || $sourceId < 1) {
            throw new RuntimeException('Для запуска синхронизации нужен положительный source.id.');
        }
        $adapter = $this->adapters->create($source);
        $fetched = $adapter->fetch($cursor, max(1, min(100, $limit)));
        $items = $fetched['items'] ?? null;
        if (!is_array($items)) {
            throw new RuntimeException('Адаптер не вернул массив items.');
        }
        $nextCursor = $fetched['cursor'] ?? $fetched['nextCursor'] ?? $cursor;
        $stats = $this->publications->ingest(
            (int)$sourceId,
            $source,
            $items,
            $dryRun,
            new DateTimeImmutable('now')
        );

        return [
            'items' => $items,
            'nextCursor' => $nextCursor !== null ? (string)$nextCursor : null,
            'stats' => $stats,
            'dryRun' => $dryRun,
        ];
    }
}
