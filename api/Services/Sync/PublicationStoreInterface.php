<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;

interface PublicationStoreInterface
{
    public function findByKey(int $sourceId, string $externalKey): ?array;

    public function findExactDuplicate(
        int $sourceId,
        string $externalKey,
        ?string $originalUrl,
        string $contentHash,
        ?string $normalizedHash
    ): ?array;

    public function findDuplicateCandidates(int $sourceId, string $externalKey): array;

    public function findImportedEvents(int $sourceId, string $externalKey): array;

    public function save(array $record, bool $dryRun = false): array;

    public function reconcileParts(
        int $sourceId,
        string $externalId,
        array $activeExternalKeys,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array;

    public function delete(
        int $sourceId,
        string $externalId,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array;
}
