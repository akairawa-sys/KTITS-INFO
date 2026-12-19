<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

interface SourceAdapterInterface
{
    public function fetch(?string $cursor, int $limit = 100): array;

    public function normalizeUpdates(array $updates, array $source): array;
}
