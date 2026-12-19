<?php
declare(strict_types=1);

use Ktits\Services\Sync\AdapterFactory;
use Ktits\Services\Sync\Classifier;
use Ktits\Services\Sync\ImageStore;
use Ktits\Services\Sync\PublicationStoreInterface;
use Ktits\Services\Sync\PublicationSyncService;
use Ktits\Services\Sync\SourceAdapterInterface;
use Ktits\Services\Sync\SourceRunner;

error_reporting(E_ALL);
ini_set('display_errors', '1');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ktits\\Services\\Sync\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = dirname(__DIR__, 2) . '/api/Services/Sync/' . substr($class, strlen($prefix)) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

final class InMemoryPublicationStore implements PublicationStoreInterface
{
    public array $posts = [];
    public array $news = [];
    public array $events = [];
    public array $failExternalKeys = [];
    public int $reconcileCalls = 0;
    private int $nextPostId = 1;
    private int $nextNewsId = 1;
    private int $nextEventId = 1;

    public function findByKey(int $sourceId, string $externalKey): ?array
    {
        foreach ($this->posts as $post) {
            if ((int)$post['source_id'] === $sourceId && $post['external_key'] === $externalKey) {
                return $post;
            }
        }
        return null;
    }

    public function findExactDuplicate(
        int $sourceId,
        string $externalKey,
        ?string $originalUrl,
        string $contentHash,
        ?string $normalizedHash
    ): ?array {
        foreach ($this->posts as $post) {
            if ((int)$post['source_id'] === $sourceId || $post['deleted_at'] !== null) {
                continue;
            }
            if (
                hash_equals((string)$post['content_hash'], $contentHash)
                || ($originalUrl !== null && $post['original_url'] === $originalUrl)
                || ($normalizedHash !== null && $post['normalized_hash'] === $normalizedHash)
            ) {
                return $post;
            }
        }
        return null;
    }

    public function findDuplicateCandidates(int $sourceId, string $externalKey): array
    {
        return array_values(array_filter(
            $this->posts,
            static fn (array $post): bool => (int)$post['source_id'] !== $sourceId
                && $post['deleted_at'] === null
                && $post['title'] !== ''
        ));
    }

    public function findImportedEvents(int $sourceId, string $externalKey): array
    {
        return array_values(array_filter(
            $this->posts,
            static fn (array $post): bool => $post['deleted_at'] === null
                && $post['material_type'] === 'event'
                && $post['local_type'] === 'events'
                && $post['local_id'] !== null
                && !((int)$post['source_id'] === $sourceId && $post['external_key'] === $externalKey)
        ));
    }

    public function save(array $record, bool $dryRun = false): array
    {
        if (in_array($record['external_key'], $this->failExternalKeys, true)) {
            throw new RuntimeException('Запланированный сбой fake store.');
        }
        $existing = $this->findByKey((int)$record['source_id'], (string)$record['external_key']);
        $existingIndex = $existing === null ? null : $this->postIndex((int)$existing['id']);
        $review = $record['material_type'] === 'review_required';
        $duplicate = !empty($record['duplicate_of_id']);
        $action = $duplicate ? 'skipped' : ($existing === null ? 'created' : 'updated');
        if (
            $existing !== null
            && $existing['deleted_at'] === null
            && hash_equals((string)$existing['content_hash'], (string)$record['content_hash'])
        ) {
            return $this->result('skipped', $existing['material_type'] === 'review_required', $existing);
        }
        if ($dryRun) {
            return $this->result($action, $review, $existing);
        }

        $oldType = $existing['local_type'] ?? null;
        $oldId = isset($existing['local_id']) ? (int)$existing['local_id'] : null;
        $post = array_merge($existing ?? [], $record);
        $post['id'] = $existing['id'] ?? $this->nextPostId++;
        $post['deleted_at'] = null;
        $post['local_type'] = null;
        $post['local_id'] = null;
        $post['attachments_json'] = json_encode($record['attachments'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $post['raw_json'] = json_encode($record['raw'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $statusTarget = null;
        if (!$duplicate && !empty($record['status_target_id'])) {
            $targetIndex = $this->postIndex((int)$record['status_target_id']);
            if ($targetIndex !== null) {
                $statusTarget = $this->posts[$targetIndex];
                $this->posts[$targetIndex]['event_status'] = $record['event_status'];
                if ($record['event_status'] === 'postponed' && $record['event_date'] !== null) {
                    $eventEndDate = $record['event_end_date'];
                    if ($eventEndDate !== null && $eventEndDate < $record['event_date']) {
                        $eventEndDate = null;
                    }
                    $this->posts[$targetIndex]['event_date'] = $record['event_date'];
                    $this->posts[$targetIndex]['event_end_date'] = $eventEndDate;
                    $this->posts[$targetIndex]['event_time'] = $record['event_time'];
                    $eventId = (int)$statusTarget['local_id'];
                    $this->events[$eventId]['event_date'] = $record['event_date'];
                    $this->events[$eventId]['event_time'] = $record['event_time'];
                }
                $this->posts[$targetIndex]['processed_at'] = $record['processed_at'];
            }
        }

        $targetType = $duplicate ? null : $record['target_type'];
        if ($statusTarget !== null) {
            $localRecord = $record;
            $localRecord['event_date'] ??= $statusTarget['event_date'];
            $localRecord['event_time'] ??= $statusTarget['event_time'];
            $localRecord['place'] ??= $statusTarget['place'];
            $post['local_type'] = 'events';
            $post['local_id'] = (int)$statusTarget['local_id'];
            $this->updateLocal('events', (int)$statusTarget['local_id'], $localRecord);
        } elseif ($targetType !== null) {
            if ($oldType === $targetType && $oldId !== null) {
                $post['local_type'] = $oldType;
                $post['local_id'] = $oldId;
                $this->updateLocal($oldType, $oldId, $record);
            } else {
                $post['local_type'] = $targetType;
                $post['local_id'] = $this->createLocal($targetType, $record, $this->localImage($oldType, $oldId));
            }
        }

        if ($existingIndex === null) {
            $this->posts[] = $post;
        } else {
            $this->posts[$existingIndex] = $post;
        }
        if (
            $oldType !== null
            && $oldId !== null
            && ($oldType !== $post['local_type'] || $oldId !== $post['local_id'])
        ) {
            $this->deleteIfUnlinked($oldType, $oldId);
        }
        return $this->result($action, $review, $post);
    }

    public function reconcileParts(
        int $sourceId,
        string $externalId,
        array $activeExternalKeys,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array {
        $this->reconcileCalls++;
        $activeExternalKeys = array_map('strval', $activeExternalKeys);
        $indexes = [];
        $first = null;
        foreach ($this->posts as $index => $post) {
            if (
                (int)$post['source_id'] === $sourceId
                && $post['external_id'] === $externalId
                && $post['deleted_at'] === null
                && !in_array($post['external_key'], $activeExternalKeys, true)
            ) {
                $indexes[] = $index;
                $first ??= $post;
            }
        }
        if (!$dryRun) {
            $this->retirePosts($indexes, $now);
        }
        return $this->deleteResult($indexes !== [], $first);
    }

    public function delete(
        int $sourceId,
        string $externalId,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array {
        $indexes = [];
        $first = null;
        foreach ($this->posts as $index => $post) {
            if (
                (int)$post['source_id'] === $sourceId
                && $post['external_id'] === $externalId
                && $post['deleted_at'] === null
            ) {
                $indexes[] = $index;
                $first ??= $post;
            }
        }
        if (!$dryRun) {
            $this->retirePosts($indexes, $now);
        }
        return $this->deleteResult($indexes !== [], $first);
    }

    private function retirePosts(array $indexes, DateTimeImmutable $now): void
    {
        $locals = [];
        foreach ($indexes as $index) {
            $this->posts[$index]['deleted_at'] = $now->format('Y-m-d H:i:s');
            $post = $this->posts[$index];
            if ($post['local_id'] !== null && in_array($post['local_type'], ['news', 'events'], true)) {
                $key = $post['local_type'] . ':' . $post['local_id'];
                $locals[$key] = [$post['local_type'], (int)$post['local_id']];
            }
        }
        foreach ($locals as $local) {
            $this->draftLocalIfUnused($local[0], $local[1]);
        }
    }

    private function draftLocalIfUnused(string $type, int $id): void
    {
        foreach ($this->posts as $post) {
            if (
                $post['deleted_at'] === null
                && $post['local_type'] === $type
                && (int)$post['local_id'] === $id
            ) {
                return;
            }
        }
        if (isset($this->{$type}[$id])) {
            $this->{$type}[$id]['status'] = 'draft';
        }
    }

    private function deleteResult(bool $found, ?array $first): array
    {
        return [
            'action' => $found ? 'updated' : 'skipped',
            'review' => false,
            'post' => $first,
            'local_type' => $first['local_type'] ?? null,
            'local_id' => $first['local_id'] ?? null,
        ];
    }

    private function createLocal(string $type, array $record, ?string $inheritedImage): int
    {
        $image = $record['image_path'] ?? $inheritedImage;
        if ($type === 'news') {
            $id = $this->nextNewsId++;
            $this->news[$id] = [
                'id' => $id,
                'category' => 'Внешние публикации',
                'title' => $record['title'],
                'summary' => $record['summary'],
                'content' => $record['content'],
                'published_at' => $this->publishedDate($record),
                'image_path' => $image ?? '',
                'status' => 'published',
            ];
            return $id;
        }
        if ($record['event_date'] === null) {
            throw new RuntimeException('InMemory: событие без даты.');
        }
        $id = $this->nextEventId++;
        $this->events[$id] = [
            'id' => $id,
            'title' => $record['title'],
            'description' => $record['content'],
            'event_date' => $record['event_date'],
            'event_time' => $record['event_time'],
            'place' => $record['place'] ?? '',
            'image_path' => $image ?? '',
            'status' => 'published',
        ];
        return $id;
    }

    private function updateLocal(string $type, int $id, array $record): void
    {
        if ($type === 'news') {
            $this->news[$id] = array_merge($this->news[$id], [
                'title' => $record['title'],
                'summary' => $record['summary'],
                'content' => $record['content'],
                'published_at' => $this->publishedDate($record),
                'status' => 'published',
            ]);
        } else {
            $date = $record['event_date'] ?? $this->events[$id]['event_date'];
            if ($date === null) {
                throw new RuntimeException('InMemory: событие без даты.');
            }
            $this->events[$id] = array_merge($this->events[$id], [
                'title' => $record['title'],
                'description' => $record['content'],
                'event_date' => $date,
                'event_time' => $record['event_time'],
                'place' => $record['place'] ?? '',
                'status' => 'published',
            ]);
        }
        if (($record['image_path'] ?? null) !== null) {
            $this->{$type}[$id]['image_path'] = $record['image_path'];
        }
    }

    private function localImage(?string $type, ?int $id): ?string
    {
        if ($type === null || $id === null || !isset($this->{$type}[$id])) {
            return null;
        }
        return $this->{$type}[$id]['image_path'] !== '' ? $this->{$type}[$id]['image_path'] : null;
    }

    private function deleteIfUnlinked(string $type, int $id): void
    {
        foreach ($this->posts as $post) {
            if ($post['local_type'] === $type && (int)$post['local_id'] === $id) {
                return;
            }
        }
        unset($this->{$type}[$id]);
    }

    private function postIndex(int $id): ?int
    {
        foreach ($this->posts as $index => $post) {
            if ((int)$post['id'] === $id) {
                return $index;
            }
        }
        return null;
    }

    private function publishedDate(array $record): string
    {
        if (is_string($record['published_at']) && preg_match('/^\d{4}-\d{2}-\d{2}/', $record['published_at'], $match)) {
            return $match[0];
        }
        return $record['event_date'] ?? substr($record['processed_at'], 0, 10);
    }

    private function result(string $action, bool $review, ?array $post): array
    {
        return [
            'action' => $action,
            'review' => $review,
            'post' => $post,
            'local_type' => $post['local_type'] ?? null,
            'local_id' => $post['local_id'] ?? null,
        ];
    }
}

final class StoreAssert
{
    public static function same($expected, $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(($message !== '' ? $message . ': ' : '')
                . 'ожидалось ' . var_export($expected, true)
                . ', получено ' . var_export($actual, true));
        }
    }

    public static function true(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    public static function contains(string $needle, string $haystack): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException('Строка не содержит ' . $needle . ': ' . $haystack);
        }
    }

    public static function throws(callable $callback, string $class): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof $class) {
                return;
            }
            throw new RuntimeException('Получено ' . $exception::class . ' вместо ' . $class, 0, $exception);
        }
        throw new RuntimeException('Ожидалось исключение ' . $class);
    }
}

function storeNow(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-12-07 12:00:00');
}

function storeItem(string $id, string $text, ?string $url = null): array
{
    return [
        'operation' => 'upsert',
        'external_id' => $id,
        'original_url' => $url,
        'published_at' => '2026-12-07 10:00:00',
        'text' => $text,
        'attachments' => [],
        'raw' => ['id' => $id, 'text' => $text],
    ];
}

function storeService(InMemoryPublicationStore $store, ?ImageStore $images = null): PublicationSyncService
{
    return new PublicationSyncService($store, new Classifier(), $images);
}

function storeNews(string $id = 'news-1'): array
{
    return storeItem($id, 'Состоялась встреча студентов и преподавателей. Обсудили итоги проекта.');
}

function storeEvent(string $id = 'event-1', string $suffix = ''): array
{
    return storeItem(
        $id,
        'Приглашаем на семинар 20 декабря 2026 в 12:00. Место: актовый зал' . $suffix
    );
}

function storeMultiEvent(string $id, int $count): array
{
    $lines = [
        'Приглашаем на семинар 20 декабря 2026 в 12:00. Место: актовый зал',
        'Приглашаем на лекцию 21 декабря 2026 в 13:00. Место: аудитория 2',
        'Приглашаем на концерт 22 декабря 2026 в 14:00. Место: холл',
    ];
    return storeItem($id, implode("\n", array_slice($lines, 0, $count)));
}

$tests = [];

$tests['repeat import is idempotent and preserves manual edit'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $first = $service->ingest(1, ['platform' => 'max'], [storeNews()], false, storeNow());
    StoreAssert::same(1, $first['created']);
    StoreAssert::same(1, count($store->posts));
    StoreAssert::same(1, count($store->news));
    StoreAssert::same('Внешние публикации', $store->news[1]['category']);

    $store->news[1]['title'] = 'Ручной заголовок';
    $second = $service->ingest(1, ['platform' => 'max'], [storeNews()], false, storeNow());
    StoreAssert::same(1, $second['skipped']);
    StoreAssert::same(1, count($store->posts));
    StoreAssert::same(1, count($store->news));
    StoreAssert::same('Ручной заголовок', $store->news[1]['title']);
};

$tests['image-only post is review without local publication'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $item = storeItem('image-1', '');
    $item['attachments'] = [['type' => 'photo', 'file_id' => 'photo-file']];
    $stats = storeService($store)->ingest(1, ['platform' => 'telegram'], [$item], false, storeNow());
    StoreAssert::same(1, $stats['review']);
    StoreAssert::same('review_required', $store->posts[0]['material_type']);
    StoreAssert::same(null, $store->posts[0]['local_id']);
    StoreAssert::same([], $store->news);
    StoreAssert::same([], $store->events);
};

$tests['edit updates linked news and delete drafts it'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeNews()], false, storeNow());
    $edit = storeItem('news-1', 'Состоялась встреча студентов и преподавателей. Опубликован обновлённый отчёт.');
    $stats = $service->ingest(1, ['platform' => 'max'], [$edit], false, storeNow());
    StoreAssert::same(1, $stats['updated']);
    StoreAssert::same(1, count($store->news));
    StoreAssert::same($edit['text'], $store->news[1]['content']);

    $delete = ['operation' => 'delete', 'external_id' => 'news-1'];
    $deleted = $service->ingest(1, ['platform' => 'max'], [$delete], false, storeNow());
    StoreAssert::same(1, $deleted['updated']);
    StoreAssert::true($store->posts[0]['deleted_at'] !== null, 'Не установлен deleted_at');
    StoreAssert::same('draft', $store->news[1]['status']);
    $repeat = $service->ingest(1, ['platform' => 'max'], [$delete], false, storeNow());
    StoreAssert::same(1, $repeat['skipped']);
};

$tests['moderation retype moves news to event and back without duplicates'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeNews('retype')], false, storeNow());
    $toEvent = storeEvent('retype');
    $service->ingest(1, ['platform' => 'max'], [$toEvent], false, storeNow());
    StoreAssert::same([], $store->news);
    StoreAssert::same(1, count($store->events));
    StoreAssert::same('events', $store->posts[0]['local_type']);

    $toNews = storeItem('retype', 'Состоялся семинар. Подвели итоги работы.');
    $service->ingest(1, ['platform' => 'max'], [$toNews], false, storeNow());
    StoreAssert::same([], $store->events);
    StoreAssert::same(1, count($store->news));
    StoreAssert::same('news', $store->posts[0]['local_type']);
    StoreAssert::same(1, count($store->posts));
};

$tests['exact cross-source duplicate has no second local publication'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $first = storeNews('source-a');
    $first['original_url'] = 'https://t.me/source_a/1';
    $service->ingest(1, ['platform' => 'telegram'], [$first], false, storeNow());
    $second = storeNews('source-b');
    $second['original_url'] = 'https://t.me/source_b/2';
    $stats = $service->ingest(2, ['platform' => 'telegram'], [$second], false, storeNow());
    StoreAssert::same(1, $stats['skipped']);
    StoreAssert::same(2, count($store->posts));
    StoreAssert::same(1, count($store->news));
    StoreAssert::same($store->posts[0]['id'], $store->posts[1]['duplicate_of_id']);
    StoreAssert::same(null, $store->posts[1]['local_id']);
};

$tests['probable duplicate requires review and never auto merges'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeEvent('event-a')], false, storeNow());
    $probable = storeEvent('event-b', '. Дополнительная информация для участников.');
    $stats = $service->ingest(2, ['platform' => 'max'], [$probable], false, storeNow());
    StoreAssert::same(1, $stats['review']);
    StoreAssert::same('review_required', $store->posts[1]['material_type']);
    StoreAssert::same($store->posts[0]['id'], $store->posts[1]['duplicate_of_id']);
    StoreAssert::same(null, $store->posts[1]['local_id']);
    StoreAssert::same(1, count($store->events));
    StoreAssert::contains('автоматическое объединение не выполнено', $store->posts[1]['classification_reason']);
};

$tests['low confidence and event without date stay review only'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $low = storeItem('low', '20 декабря 2026 важная информация для всех студентов.');
    $withoutDate = storeItem('no-date', 'Приглашаем всех желающих принять участие в работе клуба.');
    $stats = storeService($store)->ingest(1, ['platform' => 'max'], [$low, $withoutDate], false, storeNow());
    StoreAssert::same(2, $stats['review']);
    StoreAssert::same([], $store->news);
    StoreAssert::same([], $store->events);
    StoreAssert::same(null, $store->posts[0]['local_id']);
    StoreAssert::same(null, $store->posts[1]['local_id']);
};

$tests['unambiguous postponed update changes original event and reuses local row'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeEvent()], false, storeNow());
    $postponed = storeItem(
        'event-postponed',
        'Семинар перенесен на 22 декабря 2026 в 15:00. Место: актовый зал'
    );
    $service->ingest(1, ['platform' => 'max'], [$postponed], false, storeNow());
    StoreAssert::same(1, count($store->events));
    StoreAssert::same('postponed', $store->posts[0]['event_status']);
    StoreAssert::same('2026-12-22', $store->posts[0]['event_date']);
    StoreAssert::same('2026-12-22', $store->events[1]['event_date']);
    StoreAssert::same('15:00', $store->events[1]['event_time']);
    StoreAssert::same(1, $store->posts[1]['local_id']);
    StoreAssert::same('events', $store->posts[1]['local_type']);
};

$tests['unambiguous cancellation without date updates original event only'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeEvent()], false, storeNow());
    $cancelled = storeItem('event-cancelled', 'Семинар отменен. Место: актовый зал');
    $stats = $service->ingest(1, ['platform' => 'max'], [$cancelled], false, storeNow());
    StoreAssert::same(1, $stats['review']);
    StoreAssert::same('cancelled', $store->posts[0]['event_status']);
    StoreAssert::same('2026-12-20', $store->events[1]['event_date']);
    StoreAssert::same(1, count($store->events));
    StoreAssert::same(1, $store->posts[1]['local_id']);
};

$tests['ambiguous cancellation is review without mass update'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeEvent('event-a')], false, storeNow());
    $service->ingest(1, ['platform' => 'max'], [storeEvent('event-b')], false, storeNow());
    $cancelled = storeItem('event-cancelled', 'Семинар отменен 20 декабря 2026. Место: актовый зал');
    $stats = $service->ingest(1, ['platform' => 'max'], [$cancelled], false, storeNow());
    StoreAssert::same(1, $stats['review']);
    StoreAssert::same('scheduled', $store->posts[0]['event_status']);
    StoreAssert::same('scheduled', $store->posts[1]['event_status']);
    StoreAssert::same(null, $store->posts[2]['local_id']);
    StoreAssert::same(2, count($store->events));
};

$tests['image validation failure does not roll back text import'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $images = new ImageStore(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ktits-sync-test-images');
    $item = storeNews('with-image');
    $item['attachments'] = [['type' => 'photo', 'url' => 'https://evil.example/image.png']];
    $stats = storeService($store, $images)->ingest(1, ['platform' => 'max'], [$item], false, storeNow());
    StoreAssert::same(1, $stats['created']);
    StoreAssert::same(1, $stats['errors']);
    StoreAssert::same(1, count($store->news));
    StoreAssert::same('', $store->news[1]['image_path']);
    StoreAssert::contains('списке разрешённых', (string)$store->posts[0]['last_error']);
};

$tests['edit reconciles removed parts only after success and dry-run stays read-only'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeMultiEvent('multi', 2)], false, storeNow());
    StoreAssert::same(2, count($store->events));
    $edit = storeItem(
        'multi',
        'Приглашаем на семинар 23 декабря 2026 в 12:00. Место: актовый зал'
    );

    $service->ingest(1, ['platform' => 'max'], [$edit], true, storeNow());
    StoreAssert::same(null, $store->posts[1]['deleted_at']);
    StoreAssert::same('published', $store->events[2]['status']);

    $stats = $service->ingest(1, ['platform' => 'max'], [$edit], false, storeNow());
    StoreAssert::same(0, $stats['errors']);
    StoreAssert::true($store->posts[1]['deleted_at'] !== null, 'Старая часть не получила deleted_at');
    StoreAssert::same('draft', $store->events[2]['status']);
    StoreAssert::same('published', $store->events[1]['status']);
    StoreAssert::same(null, $store->posts[0]['deleted_at']);
};

$tests['part failure prevents reconcile of missing old parts'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $service = storeService($store);
    $service->ingest(1, ['platform' => 'max'], [storeMultiEvent('partial', 3)], false, storeNow());
    $store->reconcileCalls = 0;
    $store->failExternalKeys = ['partial#1'];
    $edit = storeItem('partial', implode("\n", [
        'Приглашаем на семинар 24 декабря 2026 в 12:00. Место: актовый зал',
        'Приглашаем на лекцию 25 декабря 2026 в 13:00. Место: аудитория 2',
    ]));
    $stats = $service->ingest(1, ['platform' => 'max'], [$edit], false, storeNow());
    StoreAssert::same(1, $stats['errors']);
    StoreAssert::same(0, $store->reconcileCalls);
    StoreAssert::same(null, $store->posts[2]['deleted_at']);
    StoreAssert::same('published', $store->events[3]['status']);
};

$tests['delete keeps shared event published until last active reference is removed'] = static function (): void {
    $secondaryFirst = new InMemoryPublicationStore();
    $service = storeService($secondaryFirst);
    $service->ingest(1, ['platform' => 'max'], [storeEvent()], false, storeNow());
    $postponed = storeItem('event-postponed', 'Семинар перенесен на 22 декабря 2026 в 15:00. Место: актовый зал');
    $service->ingest(1, ['platform' => 'max'], [$postponed], false, storeNow());
    $service->ingest(1, ['platform' => 'max'], [['operation' => 'delete', 'external_id' => 'event-postponed']], false, storeNow());
    StoreAssert::same('published', $secondaryFirst->events[1]['status']);
    StoreAssert::same(null, $secondaryFirst->posts[0]['deleted_at']);
    $service->ingest(1, ['platform' => 'max'], [['operation' => 'delete', 'external_id' => 'event-1']], false, storeNow());
    StoreAssert::same('draft', $secondaryFirst->events[1]['status']);

    $mainFirst = new InMemoryPublicationStore();
    $service = storeService($mainFirst);
    $service->ingest(1, ['platform' => 'max'], [storeEvent()], false, storeNow());
    $service->ingest(1, ['platform' => 'max'], [$postponed], false, storeNow());
    $service->ingest(1, ['platform' => 'max'], [['operation' => 'delete', 'external_id' => 'event-1']], false, storeNow());
    StoreAssert::same('published', $mainFirst->events[1]['status']);
    $service->ingest(1, ['platform' => 'max'], [['operation' => 'delete', 'external_id' => 'event-postponed']], false, storeNow());
    StoreAssert::same('draft', $mainFirst->events[1]['status']);
};

$tests['postponed ranges update end date and single date clears obsolete end'] = static function (): void {
    $oldRange = storeItem(
        'range',
        'Приглашаем на выставку с 20 декабря по 25 декабря 2026 в 12:00. Место: холл'
    );
    $newRange = storeItem(
        'range-update',
        'Приглашаем на выставку: перенос с 22 декабря по 27 декабря 2026 в 15:00. Место: холл'
    );
    $rangeStore = new InMemoryPublicationStore();
    $service = storeService($rangeStore);
    $service->ingest(1, ['platform' => 'max'], [$oldRange], false, storeNow());
    $service->ingest(1, ['platform' => 'max'], [$newRange], false, storeNow());
    StoreAssert::same('2026-12-22', $rangeStore->posts[0]['event_date']);
    StoreAssert::same('2026-12-27', $rangeStore->posts[0]['event_end_date']);
    StoreAssert::same(1, count($rangeStore->events));

    $singleStore = new InMemoryPublicationStore();
    $service = storeService($singleStore);
    $service->ingest(1, ['platform' => 'max'], [$oldRange], false, storeNow());
    $singleDate = storeItem(
        'range-single',
        'Приглашаем на выставку: перенос на 30 декабря 2026 в 16:00. Место: холл'
    );
    $service->ingest(1, ['platform' => 'max'], [$singleDate], false, storeNow());
    StoreAssert::same('2026-12-30', $singleStore->posts[0]['event_date']);
    StoreAssert::same(null, $singleStore->posts[0]['event_end_date']);
};

$tests['image identity reuses unchanged path, replaces changed image and clears removed image'] = static function (): void {
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ktits-image-lifecycle-' . bin2hex(random_bytes(4));
    $calls = 0;
    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        true
    );
    $images = new ImageStore(
        $directory,
        ['cdn.max.ru'],
        5,
        20,
        static function () use (&$calls, $png): array {
            $calls++;
            return ['status' => 200, 'headers' => [], 'body' => $png];
        }
    );
    $store = new InMemoryPublicationStore();
    $service = storeService($store, $images);
    $paths = [];
    try {
        $item = storeNews('image-lifecycle');
        $item['attachments'] = [['type' => 'photo', 'file_id' => 'a', 'url' => 'https://cdn.max.ru/a.png']];
        $service->ingest(1, ['platform' => 'max'], [$item], false, storeNow());
        $paths[] = $store->news[1]['image_path'];
        StoreAssert::same(1, $calls);

        $unchanged = storeItem('image-lifecycle', 'Состоялась встреча. Обновлённый текст без смены изображения.');
        $unchanged['attachments'] = $item['attachments'];
        $service->ingest(1, ['platform' => 'max'], [$unchanged], false, storeNow());
        StoreAssert::same(1, $calls);
        StoreAssert::same($paths[0], $store->news[1]['image_path']);

        $changed = storeItem('image-lifecycle', 'Состоялась встреча. Текст сопровождает новое изображение.');
        $changed['attachments'] = [['type' => 'photo', 'file_id' => 'b', 'url' => 'https://cdn.max.ru/b.png']];
        $service->ingest(1, ['platform' => 'max'], [$changed], false, storeNow());
        StoreAssert::same(2, $calls);
        $paths[] = $store->news[1]['image_path'];
        StoreAssert::true($paths[0] !== $paths[1], 'Изменённое изображение не было загружено');

        $removed = storeItem('image-lifecycle', 'Состоялась встреча. Изображение удалено из внешнего поста.');
        $removed['attachments'] = [];
        $service->ingest(1, ['platform' => 'max'], [$removed], false, storeNow());
        StoreAssert::same(2, $calls);
        StoreAssert::same('', $store->news[1]['image_path']);
        StoreAssert::same([], $store->posts[0]['attachments']);
        foreach ($paths as $path) {
            StoreAssert::true(is_file(dirname(__DIR__, 2) . '/' . $path) || is_file($directory . '/' . basename($path)), 'Старый файл изображения удалён');
        }
    } finally {
        foreach ($paths as $path) {
            $file = $directory . DIRECTORY_SEPARATOR . basename($path);
            if (is_file($file)) {
                @unlink($file);
            }
        }
        if (is_dir($directory)) {
            @rmdir($directory);
        }
    }
};

$tests['error log contains identifiers but no token or raw text'] = static function (): void {
    $log = tempnam(sys_get_temp_dir(), 'ktits-sync-log-');
    $previous = ini_get('error_log');
    ini_set('error_log', $log);
    try {
        $store = new InMemoryPublicationStore();
        $store->failExternalKeys = ['secure-id#0'];
        $item = storeNews('secure-id');
        $item['raw'] = ['token' => 'BOT-SECRET', 'text' => 'RAW-SECRET'];
        $stats = storeService($store)->ingest(7, ['platform' => 'max'], [$item], false, storeNow());
        StoreAssert::same(1, $stats['errors']);
        $contents = (string)file_get_contents($log);
        StoreAssert::contains('operation=save_part', $contents);
        StoreAssert::contains('source_id=7', $contents);
        StoreAssert::contains('external_id=secure-id', $contents);
        StoreAssert::contains('part_index=0', $contents);
        StoreAssert::true(!str_contains($contents, 'BOT-SECRET'), 'В журнал попал токен');
        StoreAssert::true(!str_contains($contents, 'RAW-SECRET'), 'В журнал попал raw-текст');
    } finally {
        ini_set('error_log', (string)$previous);
        @unlink($log);
    }
};

$tests['dry run returns statistics without writes'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $stats = storeService($store)->ingest(1, ['platform' => 'max'], [storeNews()], true, storeNow());
    StoreAssert::same(1, $stats['created']);
    StoreAssert::same([], $store->posts);
    StoreAssert::same([], $store->news);
    StoreAssert::same([], $store->events);
};

$tests['runner propagates temporary adapter failure without importing'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $adapter = new class implements SourceAdapterInterface {
        public function fetch(?string $cursor, int $limit = 100): array
        {
            throw new RuntimeException('Временная ошибка адаптера.');
        }

        public function normalizeUpdates(array $updates, array $source): array
        {
            return [];
        }
    };
    $runner = new SourceRunner(new AdapterFactory(static fn (): SourceAdapterInterface => $adapter), storeService($store));
    StoreAssert::throws(
        static fn (): array => $runner->syncSource(['id' => 1, 'platform' => 'max'], null, 20, false),
        RuntimeException::class
    );
    StoreAssert::same([], $store->posts);
};

$tests['runner returns items cursor and dry-run stats'] = static function (): void {
    $store = new InMemoryPublicationStore();
    $item = storeNews();
    $adapter = new class($item) implements SourceAdapterInterface {
        private array $item;

        public function __construct(array $item)
        {
            $this->item = $item;
        }

        public function fetch(?string $cursor, int $limit = 100): array
        {
            return ['items' => [$this->item], 'cursor' => 'next-cursor'];
        }

        public function normalizeUpdates(array $updates, array $source): array
        {
            return [];
        }
    };
    $runner = new SourceRunner(new AdapterFactory(static fn (): SourceAdapterInterface => $adapter), storeService($store));
    $result = $runner->syncSource(['id' => 1, 'platform' => 'max'], 'old', 20, true);
    StoreAssert::same('next-cursor', $result['nextCursor']);
    StoreAssert::same([$item], $result['items']);
    StoreAssert::same(1, $result['stats']['created']);
    StoreAssert::same([], $store->posts);
};

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $failed = 0;
    $started = microtime(true);
    foreach ($tests as $name => $test) {
        try {
            $test();
            echo '[OK] ' . $name . PHP_EOL;
        } catch (Throwable $exception) {
            $failed++;
            echo '[FAIL] ' . $name . PHP_EOL;
            echo '       ' . $exception->getMessage() . PHP_EOL;
            echo '       ' . $exception->getFile() . ':' . $exception->getLine() . PHP_EOL;
        }
    }
    $duration = number_format(microtime(true) - $started, 3, '.', '');
    echo PHP_EOL . count($tests) . ' tests, ' . $failed . ' failed, ' . $duration . ' s' . PHP_EOL;
    exit($failed === 0 ? 0 : 1);
}

return $tests;
