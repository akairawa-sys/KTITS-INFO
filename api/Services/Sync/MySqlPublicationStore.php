<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class MySqlPublicationStore implements PublicationStoreInterface
{
    private PDO $pdo;
    private ?bool $hasNewsImagesColumn = null;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function findByKey(int $sourceId, string $externalKey): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM external_posts WHERE source_id = ? AND external_key = ? LIMIT 1'
        );
        $statement->execute([$sourceId, $externalKey]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function findExactDuplicate(
        int $sourceId,
        string $externalKey,
        ?string $originalUrl,
        string $contentHash,
        ?string $normalizedHash
    ): ?array {
        $conditions = ['content_hash = ?'];
        $parameters = [$contentHash];
        if ($originalUrl !== null && $originalUrl !== '') {
            $conditions[] = 'original_url COLLATE utf8mb4_bin = ?';
            $parameters[] = $originalUrl;
        }
        if ($normalizedHash !== null) {
            $conditions[] = 'normalized_hash = ?';
            $parameters[] = $normalizedHash;
        }
        $parameters[] = $sourceId;

        $statement = $this->pdo->prepare(
            'SELECT * FROM external_posts
             WHERE deleted_at IS NULL AND (' . implode(' OR ', $conditions) . ')
               AND source_id <> ?
             ORDER BY id ASC LIMIT 1'
        );
        $statement->execute($parameters);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function findDuplicateCandidates(int $sourceId, string $externalKey): array
    {
        $statement = $this->pdo->prepare(
            "SELECT * FROM external_posts
             WHERE deleted_at IS NULL AND source_id <> ? AND title <> ''
               AND NOT (source_id = ? AND external_key = ?)
             ORDER BY id ASC"
        );
        $statement->execute([$sourceId, $sourceId, $externalKey]);
        return $statement->fetchAll();
    }

    public function findImportedEvents(int $sourceId, string $externalKey): array
    {
        $statement = $this->pdo->prepare(
            "SELECT * FROM external_posts
             WHERE deleted_at IS NULL AND material_type = 'event'
               AND local_type = 'events' AND local_id IS NOT NULL
               AND NOT (source_id = ? AND external_key = ?)
             ORDER BY id ASC"
        );
        $statement->execute([$sourceId, $externalKey]);
        return $statement->fetchAll();
    }

    public function save(array $record, bool $dryRun = false): array
    {
        $this->beginTransaction();
        try {
            $existing = $this->lockByKey((int)$record['source_id'], (string)$record['external_key']);
            $review = ($record['material_type'] ?? 'review_required') === 'review_required';
            $duplicate = !empty($record['duplicate_of_id']);
            $action = $existing === null ? 'created' : 'updated';
            if ($duplicate) {
                $action = 'skipped';
            }

            if (
                $existing !== null
                && $existing['deleted_at'] === null
                && hash_equals((string)$existing['content_hash'], (string)$record['content_hash'])
            ) {
                $this->pdo->commit();
                return $this->result('skipped', $review, $existing);
            }

            if ($dryRun) {
                $this->pdo->rollBack();
                return $this->result($action, $review, $existing);
            }

            if ($existing === null) {
                $this->insertExternal($record);
                $externalId = (int)$this->pdo->lastInsertId();
                $existing = $this->lockById($externalId);
            } else {
                $externalId = (int)$existing['id'];
                $this->updateExternal($externalId, $record);
            }

            $oldLocalType = $existing['local_type'] !== null ? (string)$existing['local_type'] : null;
            $oldLocalId = $existing['local_id'] !== null ? (int)$existing['local_id'] : null;
            $localType = null;
            $localId = null;

            $statusTarget = null;
            if (!$duplicate && !empty($record['status_target_id'])) {
                $statusTarget = $this->lockById((int)$record['status_target_id']);
                if (
                    $statusTarget !== null
                    && $statusTarget['material_type'] === 'event'
                    && $statusTarget['local_type'] === 'events'
                    && $statusTarget['local_id'] !== null
                ) {
                    $this->updateStatusTarget($statusTarget, $record);
                } else {
                    $statusTarget = null;
                }
            }

            $targetType = $duplicate ? null : ($record['target_type'] ?? null);
            if (!in_array($targetType, ['news', 'events', null], true)) {
                throw new RuntimeException('Неизвестный тип локальной публикации.');
            }

            if ($statusTarget !== null) {
                $targetType = 'events';
                $localType = 'events';
                $localId = (int)$statusTarget['local_id'];
                $localRecord = $record;
                $localRecord['event_date'] = $record['event_date'] ?? $statusTarget['event_date'];
                $localRecord['event_time'] = $record['event_time'] ?? $statusTarget['event_time'];
                $localRecord['place'] = $record['place'] ?? $statusTarget['place'];
                $this->updateLocal($targetType, $localId, $localRecord);
            } elseif ($targetType !== null) {
                if ($oldLocalType === $targetType && $oldLocalId !== null) {
                    $localType = $oldLocalType;
                    $localId = $oldLocalId;
                    $this->updateLocal($targetType, $localId, $record);
                } else {
                    $inheritedImage = $this->localImage($oldLocalType, $oldLocalId);
                    $localId = $this->createLocal($targetType, $record, $inheritedImage);
                    $localType = $targetType;
                }
            }

            $statement = $this->pdo->prepare(
                'UPDATE external_posts SET local_type = ?, local_id = ? WHERE id = ?'
            );
            $statement->execute([$localType, $localId, $externalId]);

            if (
                $oldLocalId !== null
                && $oldLocalType !== null
                && ($oldLocalType !== $localType || $oldLocalId !== $localId)
            ) {
                $this->deleteUnlinkedLocal($oldLocalType, $oldLocalId);
            }

            $saved = $this->lockById($externalId);
            $this->pdo->commit();
            return $this->result($action, $review, $saved);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function reconcileParts(
        int $sourceId,
        string $externalId,
        array $activeExternalKeys,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array {
        $this->beginTransaction();
        try {
            $activeExternalKeys = array_values(array_unique(array_map('strval', $activeExternalKeys)));
            $sql = 'SELECT * FROM external_posts
                    WHERE source_id = ? AND external_id = ? AND deleted_at IS NULL';
            $parameters = [$sourceId, $externalId];
            if ($activeExternalKeys !== []) {
                $sql .= ' AND external_key NOT IN ('
                    . implode(', ', array_fill(0, count($activeExternalKeys), '?')) . ')';
                $parameters = array_merge($parameters, $activeExternalKeys);
            }
            $sql .= ' ORDER BY id ASC FOR UPDATE';
            $statement = $this->pdo->prepare($sql);
            $statement->execute($parameters);
            $rows = $statement->fetchAll();
            if ($rows === []) {
                $this->pdo->commit();
                return ['action' => 'skipped', 'review' => false, 'post' => null];
            }
            if ($dryRun) {
                $this->pdo->rollBack();
                return ['action' => 'updated', 'review' => false, 'post' => $rows[0]];
            }

            $this->retireRows($rows, $now);
            $this->pdo->commit();
            return ['action' => 'updated', 'review' => false, 'post' => $rows[0]];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(
        int $sourceId,
        string $externalId,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array {
        $this->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'SELECT * FROM external_posts
                 WHERE source_id = ? AND external_id = ? AND deleted_at IS NULL
                 ORDER BY id ASC FOR UPDATE'
            );
            $statement->execute([$sourceId, $externalId]);
            $rows = $statement->fetchAll();
            if ($rows === []) {
                $this->pdo->commit();
                return ['action' => 'skipped', 'review' => false, 'post' => null];
            }
            if ($dryRun) {
                $this->pdo->rollBack();
                return ['action' => 'updated', 'review' => false, 'post' => $rows[0]];
            }

            $this->retireRows($rows, $now);
            $this->pdo->commit();
            return ['action' => 'updated', 'review' => false, 'post' => $rows[0]];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function retireRows(array $rows, DateTimeImmutable $now): void
    {
        $update = $this->pdo->prepare('UPDATE external_posts SET deleted_at = ? WHERE id = ?');
        $locals = [];
        foreach ($rows as $row) {
            $update->execute([$now->format('Y-m-d H:i:s'), (int)$row['id']]);
            if ($row['local_id'] !== null && in_array($row['local_type'], ['news', 'events'], true)) {
                $key = $row['local_type'] . ':' . $row['local_id'];
                $locals[$key] = [(string)$row['local_type'], (int)$row['local_id']];
            }
        }
        foreach ($locals as $local) {
            $this->draftLocalIfUnused($local[0], $local[1]);
        }
    }

    private function draftLocalIfUnused(string $type, int $id): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $type . " SET status = 'draft' WHERE id = ? AND NOT EXISTS (
                SELECT 1 FROM external_posts
                WHERE local_type = ? AND local_id = ? AND deleted_at IS NULL
             )"
        );
        $statement->execute([$id, $type, $id]);
    }

    private function beginTransaction(): void
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('PublicationStore требует собственную внешнюю транзакцию.');
        }
        $this->pdo->beginTransaction();
    }

    private function lockByKey(int $sourceId, string $externalKey): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM external_posts WHERE source_id = ? AND external_key = ? LIMIT 1 FOR UPDATE'
        );
        $statement->execute([$sourceId, $externalKey]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    private function lockById(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM external_posts WHERE id = ? LIMIT 1 FOR UPDATE');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    private function insertExternal(array $record): void
    {
        $columns = $this->externalColumns();
        $statement = $this->pdo->prepare(
            'INSERT INTO external_posts (' . implode(', ', $columns) . ')
             VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $statement->execute($this->externalParameters($record));
    }

    private function updateExternal(int $id, array $record): void
    {
        $columns = array_values(array_filter(
            $this->externalColumns(),
            static fn (string $column): bool => !in_array($column, ['source_id', 'external_key'], true)
        ));
        $assignments = array_map(
            static fn (string $column): string => $column . ' = ?',
            $columns
        );
        $statement = $this->pdo->prepare(
            'UPDATE external_posts SET ' . implode(', ', $assignments) . ' WHERE id = ?'
        );
        $parameters = [];
        foreach ($columns as $column) {
            $parameters[] = $this->externalValue($column, $record);
        }
        $parameters[] = $id;
        $statement->execute($parameters);
    }

    private function externalColumns(): array
    {
        return [
            'source_id', 'external_id', 'external_key', 'original_url', 'title', 'summary',
            'content', 'published_at', 'attachments_json', 'material_type', 'confidence',
            'classification_reason', 'event_date', 'event_end_date', 'event_time', 'place',
            'participation', 'cost', 'event_status', 'raw_json', 'content_hash',
            'normalized_hash', 'duplicate_of_id', 'last_error', 'deleted_at', 'processed_at',
        ];
    }

    private function externalParameters(array $record): array
    {
        $parameters = [];
        foreach ($this->externalColumns() as $column) {
            $parameters[] = $this->externalValue($column, $record);
        }
        return $parameters;
    }

    private function externalValue(string $column, array $record)
    {
        if ($column === 'attachments_json') {
            return json_encode(
                $record['attachments'] ?? [],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        if ($column === 'raw_json') {
            return json_encode(
                $record['raw'] ?? null,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        if ($column === 'deleted_at') {
            return null;
        }
        return $record[$column] ?? null;
    }

    private function createLocal(string $type, array $record, ?string $inheritedImage): int
    {
        $imagePath = $record['image_path'] ?? $inheritedImage;
        $publishedAt = $this->dateOnly($record['published_at'] ?? null, $record);
        if ($type === 'news') {
            $statement = $this->pdo->prepare(
                "INSERT INTO news (category, title, summary, content, published_at, image_path, status)
                 VALUES ('Внешние публикации', ?, ?, ?, ?, ?, 'published')"
            );
            $statement->execute([
                (string)$record['title'],
                (string)($record['summary'] ?? ''),
                $record['content'],
                $publishedAt,
                (string)($imagePath ?? ''),
            ]);
            return (int)$this->pdo->lastInsertId();
        }

        if (empty($record['event_date'])) {
            throw new RuntimeException('Нельзя создать событие без даты.');
        }
        $statement = $this->pdo->prepare(
            "INSERT INTO events (title, description, event_date, event_time, place, image_path, status)
             VALUES (?, ?, ?, ?, ?, ?, 'published')"
        );
        $statement->execute([
            (string)$record['title'],
            $record['content'],
            $record['event_date'],
            $record['event_time'],
            (string)($record['place'] ?? ''),
            (string)($imagePath ?? ''),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    private function updateLocal(string $type, int $id, array $record): void
    {
        $imagePath = $record['image_path'] ?? null;
        if ($type === 'news') {
            $sql = "UPDATE news
                    SET title = ?, summary = ?, content = ?, published_at = ?, status = 'published'";
            $parameters = [
                (string)$record['title'],
                (string)($record['summary'] ?? ''),
                $record['content'],
                $this->dateOnly($record['published_at'] ?? null, $record),
            ];
            if ($imagePath !== null) {
                $sql .= ', image_path = ?';
                $parameters[] = $imagePath;
                if ($this->hasNewsImagesColumn()) {
                    $sql .= ', images_json = NULL';
                }
            }
            $sql .= ' WHERE id = ?';
            $parameters[] = $id;
            $this->pdo->prepare($sql)->execute($parameters);
            return;
        }

        if (empty($record['event_date'])) {
            throw new RuntimeException('Нельзя обновить событие без даты.');
        }
        $sql = "UPDATE events
                SET title = ?, description = ?, event_date = ?, event_time = ?, place = ?, status = 'published'";
        $parameters = [
            (string)$record['title'],
            $record['content'],
            $record['event_date'],
            $record['event_time'],
            (string)($record['place'] ?? ''),
        ];
        if ($imagePath !== null) {
            $sql .= ', image_path = ?';
            $parameters[] = $imagePath;
        }
        $sql .= ' WHERE id = ?';
        $parameters[] = $id;
        $this->pdo->prepare($sql)->execute($parameters);
    }

    private function updateStatusTarget(array $target, array $record): void
    {
        $eventDate = $record['event_status'] === 'postponed' ? $record['event_date'] : null;
        $eventTime = $record['event_status'] === 'postponed' ? $record['event_time'] : null;
        $eventEndDate = null;
        if ($eventDate !== null && !empty($record['event_end_date'])) {
            $candidateEnd = (string)$record['event_end_date'];
            $eventEndDate = $candidateEnd >= $eventDate ? $candidateEnd : null;
        }
        $endDateSql = $eventDate !== null ? ', event_end_date = ?' : '';
        $statement = $this->pdo->prepare(
            'UPDATE external_posts
             SET event_status = ?, event_date = COALESCE(?, event_date),
                 event_time = COALESCE(?, event_time), processed_at = ?' . $endDateSql . '
             WHERE id = ?'
        );
        $parameters = [
            $record['event_status'],
            $eventDate,
            $eventTime,
            $record['processed_at'],
        ];
        if ($eventDate !== null) {
            $parameters[] = $eventEndDate;
        }
        $parameters[] = (int)$target['id'];
        $statement->execute($parameters);

        $statement = $this->pdo->prepare(
            'UPDATE events
             SET event_date = COALESCE(?, event_date), event_time = COALESCE(?, event_time)
             WHERE id = ?'
        );
        $statement->execute([$eventDate, $eventTime, (int)$target['local_id']]);
    }

    private function localImage(?string $type, ?int $id): ?string
    {
        if ($type === null || $id === null || !in_array($type, ['news', 'events'], true)) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT image_path FROM ' . $type . ' WHERE id = ? LIMIT 1'
        );
        $statement->execute([$id]);
        $value = $statement->fetchColumn();
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function hasNewsImagesColumn(): bool
    {
        if ($this->hasNewsImagesColumn !== null) {
            return $this->hasNewsImagesColumn;
        }
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $statement->execute(['news', 'images_json']);
        return $this->hasNewsImagesColumn = (bool)$statement->fetchColumn();
    }

    private function deleteUnlinkedLocal(string $type, int $id): void
    {
        if (!in_array($type, ['news', 'events'], true)) {
            return;
        }
        $statement = $this->pdo->prepare(
            'DELETE FROM ' . $type . ' WHERE id = ? AND NOT EXISTS (
                SELECT 1 FROM external_posts WHERE local_type = ? AND local_id = ?
             )'
        );
        $statement->execute([$id, $type, $id]);
    }

    private function dateOnly($value, array $record): string
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value, $match)) {
            return $match[0];
        }
        if (!empty($record['event_date']) && is_string($record['event_date'])) {
            return (string)$record['event_date'];
        }
        $processedAt = (string)($record['processed_at'] ?? 'now');
        return (new DateTimeImmutable($processedAt))->format('Y-m-d');
    }

    private function result(string $action, bool $review, ?array $post): array
    {
        return [
            'action' => $action,
            'review' => $review,
            'post' => $post,
            'local_type' => $post['local_type'] ?? null,
            'local_id' => isset($post['local_id']) ? (int)$post['local_id'] : null,
        ];
    }
}
