<?php
declare(strict_types=1);

use Ktits\Services\Sync\Classifier;
use Ktits\Services\Sync\HttpClient;
use Ktits\Services\Sync\HttpTransportException;
use Ktits\Services\Sync\MaxSourceAdapter;
use Ktits\Services\Sync\PublicationStoreInterface;
use Ktits\Services\Sync\PublicationSyncService;
use Ktits\Services\Sync\SourceAdapterInterface;
use Ktits\Services\Sync\TelegramBatchRunner;
use Ktits\Services\Sync\TelegramSourceAdapter;

final class SyncAssert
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

    public static function contains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException($message !== '' ? $message : 'Строка не содержит ' . $needle);
        }
    }

    public static function throws(callable $callback, string $class, string $messagePart = ''): Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if (!($exception instanceof $class)) {
                throw new RuntimeException('Получено исключение ' . $exception::class . ' вместо ' . $class, 0, $exception);
            }
            if ($messagePart !== '') {
                self::contains($messagePart, $exception->getMessage(), 'Сообщение исключения неинформативно');
            }
            return $exception;
        }
        throw new RuntimeException('Ожидалось исключение ' . $class);
    }
}

final class TelegramBatchTestStore implements PublicationStoreInterface
{
    public array $records = [];
    public ?int $failSourceId = null;

    public function findByKey(int $sourceId, string $externalKey): ?array
    {
        return $this->records[$sourceId . ':' . $externalKey] ?? null;
    }

    public function findExactDuplicate(
        int $sourceId,
        string $externalKey,
        ?string $originalUrl,
        string $contentHash,
        ?string $normalizedHash
    ): ?array {
        return null;
    }

    public function findDuplicateCandidates(int $sourceId, string $externalKey): array
    {
        return [];
    }

    public function findImportedEvents(int $sourceId, string $externalKey): array
    {
        return [];
    }

    public function save(array $record, bool $dryRun = false): array
    {
        if ($this->failSourceId === (int)$record['source_id']) {
            throw new RuntimeException('Запланированный сбой Telegram batch.');
        }
        $key = $record['source_id'] . ':' . $record['external_key'];
        $existing = $this->records[$key] ?? null;
        $action = $existing === null ? 'created' : 'updated';
        if (!$dryRun) {
            $record['id'] = $existing['id'] ?? count($this->records) + 1;
            $record['deleted_at'] = null;
            $this->records[$key] = $record;
        }
        return [
            'action' => $action,
            'review' => $record['material_type'] === 'review_required',
            'post' => $existing,
            'local_type' => null,
            'local_id' => null,
        ];
    }

    public function reconcileParts(
        int $sourceId,
        string $externalId,
        array $activeExternalKeys,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array {
        return $this->emptyResult();
    }

    public function delete(
        int $sourceId,
        string $externalId,
        DateTimeImmutable $now,
        bool $dryRun = false
    ): array {
        return $this->emptyResult();
    }

    private function emptyResult(): array
    {
        return ['action' => 'skipped', 'review' => false, 'post' => null, 'local_type' => null, 'local_id' => null];
    }
}

function syncFixture(string $name): array
{
    $json = file_get_contents(__DIR__ . '/fixtures/' . $name . '.json');
    if ($json === false) {
        throw new RuntimeException('Fixture не найден: ' . $name);
    }
    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
}

function syncWithEnv(string $name, ?string $value, callable $callback): void
{
    $previous = getenv($name);
    if ($value === null) {
        putenv($name);
    } else {
        putenv($name . '=' . $value);
    }
    try {
        $callback();
    } finally {
        if ($previous === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $previous);
        }
    }
}

function syncUnusedHttp(): HttpClient
{
    return new HttpClient(
        ['api.telegram.org', 'platform-api2.max.ru'],
        5,
        20,
        1000000,
        0,
        static function (float $seconds): void {
        },
        static function (): array {
            throw new RuntimeException('Сетевой вызов в normalize-тесте запрещён.');
        }
    );
}

function telegramBatchTestSource(int $id, string $code, string $username): array
{
    return [
        'id' => $id,
        'code' => $code,
        'platform' => 'telegram',
        'channel_url' => 'https://t.me/' . $username,
        'channel_id' => '',
        'token_env' => 'SYNC_TEST_TELEGRAM_TOKEN',
    ];
}

function telegramBatchTestRunner(TelegramBatchTestStore $store, HttpClient $http): TelegramBatchRunner
{
    $adapters = new \Ktits\Services\Sync\AdapterFactory(
        static fn (array $source): TelegramSourceAdapter => new TelegramSourceAdapter($source, $http)
    );
    return new TelegramBatchRunner($adapters, new PublicationSyncService($store));
}

$tests = [];

$tests['classifier: dated cases and temporal direction'] = static function (): void {
    $cases = require __DIR__ . '/fixtures/classifier-cases.php';
    $classifier = new Classifier();
    $requiredFields = [
        'part_index', 'title', 'summary', 'content', 'material_type', 'confidence',
        'classification_reason', 'event_date', 'event_end_date', 'event_time', 'place',
        'participation', 'cost', 'event_status',
    ];

    foreach ($cases as $name => $case) {
        $result = $classifier->classify(
            ['text' => $case['text'], 'attachments' => []],
            new DateTimeImmutable($case['now'])
        );
        if (isset($case['expected_parts'])) {
            SyncAssert::same(count($case['expected_parts']), count($result), $name . ': число частей');
            foreach ($case['expected_parts'] as $index => $expected) {
                foreach ($expected as $field => $value) {
                    SyncAssert::same($value, $result[$index][$field], $name . ': ' . $field);
                }
            }
            continue;
        }

        SyncAssert::same(1, count($result), $name . ': одна часть');
        foreach ($requiredFields as $field) {
            SyncAssert::true(array_key_exists($field, $result[0]), $name . ': нет поля ' . $field);
        }
        foreach ($case['expected'] as $field => $value) {
            SyncAssert::same($value, $result[0][$field], $name . ': ' . $field);
        }
        SyncAssert::true($result[0]['confidence'] >= 0.0 && $result[0]['confidence'] <= 1.0, $name . ': confidence');
        SyncAssert::true($result[0]['classification_reason'] !== '', $name . ': пустая причина');
        SyncAssert::true($result[0]['summary'] === '' || str_contains(
            (string)preg_replace('/\s+/u', ' ', $case['text']),
            rtrim($result[0]['summary'], '…')
        ), $name . ': summary добавляет факты');
    }
};

$tests['classifier: image-only requires review'] = static function (): void {
    $result = (new Classifier())->classify(
        ['text' => '', 'attachments' => [['type' => 'photo', 'file_id' => 'image']]],
        new DateTimeImmutable('2026-05-20 12:00:00')
    );
    SyncAssert::same(1, count($result));
    SyncAssert::same('review_required', $result[0]['material_type']);
    SyncAssert::contains('вложение', $result[0]['classification_reason']);
    SyncAssert::same('', $result[0]['summary']);
};

$tests['telegram: normalize create and edit, largest image, foreign channels'] = static function (): void {
    syncWithEnv('SYNC_TEST_TELEGRAM_TOKEN', 'telegram-test-token', static function (): void {
        $source = [
            'code' => 'telegram-test',
            'platform' => 'telegram',
            'channel_url' => 'https://t.me/ktits_news',
            'channel_id' => '',
            'token_env' => 'SYNC_TEST_TELEGRAM_TOKEN',
        ];
        $adapter = new TelegramSourceAdapter($source, syncUnusedHttp());
        $updates = syncFixture('telegram-updates');
        $items = $adapter->normalizeUpdates($updates, $source);

        SyncAssert::same(2, count($items));
        SyncAssert::same('777', $items[0]['external_id']);
        SyncAssert::same('777', $items[1]['external_id']);
        SyncAssert::same('upsert', $items[0]['operation']);
        SyncAssert::same('upsert', $items[1]['operation']);
        SyncAssert::same('https://t.me/ktits_news/777', $items[0]['original_url']);
        SyncAssert::same('Исправленный текст публикации', $items[1]['text']);
        SyncAssert::same('large', $items[0]['attachments'][0]['file_id']);
        SyncAssert::same(2, count($items[0]['attachments']));
        SyncAssert::same('image/png', $items[0]['attachments'][1]['mime']);
        SyncAssert::same($updates[0], $items[0]['raw']);
    });
};

$tests['telegram: exact numeric chat id'] = static function (): void {
    syncWithEnv('SYNC_TEST_TELEGRAM_TOKEN', 'telegram-test-token', static function (): void {
        $source = [
            'channel_url' => '',
            'channel_id' => '-1001234567890',
            'token_env' => 'SYNC_TEST_TELEGRAM_TOKEN',
        ];
        $adapter = new TelegramSourceAdapter($source, syncUnusedHttp());
        $items = $adapter->normalizeUpdates(syncFixture('telegram-updates'), $source);
        SyncAssert::same(2, count($items));
        SyncAssert::same(null, $items[0]['original_url']);
    });
};

$tests['telegram: fetch cursor and allowed updates'] = static function (): void {
    syncWithEnv('SYNC_TEST_TELEGRAM_TOKEN', 'telegram-test-token', static function (): void {
        $query = [];
        $http = new HttpClient(
            ['api.telegram.org'],
            5,
            20,
            1000000,
            0,
            null,
            static function (string $method, string $url) use (&$query): array {
                SyncAssert::same('GET', $method);
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode(['ok' => true, 'result' => syncFixture('telegram-updates')], JSON_THROW_ON_ERROR),
                ];
            }
        );
        $adapter = new TelegramSourceAdapter([
            'channel_url' => 'https://t.me/ktits_news',
            'channel_id' => '',
            'token_env' => 'SYNC_TEST_TELEGRAM_TOKEN',
        ], $http);
        $result = $adapter->fetch('100', 75);
        SyncAssert::same('101', $query['offset']);
        SyncAssert::same('75', $query['limit']);
        SyncAssert::same('0', $query['timeout']);
        SyncAssert::same(['channel_post', 'edited_channel_post'], json_decode($query['allowed_updates'], true));
        SyncAssert::same('104', $result['cursor']);
        SyncAssert::same(2, count($result['items']));
    });
};

$tests['telegram batch: one fetch distributes updates and shared cursor ignores filters'] = static function (): void {
    syncWithEnv('SYNC_TEST_TELEGRAM_TOKEN', 'telegram-test-token', static function (): void {
        $fetchCount = 0;
        $query = [];
        $http = new HttpClient(
            ['api.telegram.org'],
            5,
            20,
            1000000,
            0,
            null,
            static function (string $method, string $url) use (&$fetchCount, &$query): array {
                SyncAssert::same('GET', $method);
                $fetchCount++;
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode(['ok' => true, 'result' => syncFixture('telegram-updates')], JSON_THROW_ON_ERROR),
                ];
            }
        );
        $store = new TelegramBatchTestStore();
        $runner = telegramBatchTestRunner($store, $http);
        $sources = [
            telegramBatchTestSource(1, 'telegram-first', 'ktits_news'),
            telegramBatchTestSource(2, 'telegram-second', 'other_channel'),
        ];

        $result = $runner->syncBatch($sources, '100', 75, false);
        SyncAssert::same(1, $fetchCount);
        SyncAssert::same('101', $query['offset']);
        SyncAssert::same('104', $result['nextCursor']);
        SyncAssert::same(2, count($result['results']['telegram-first']['items']));
        SyncAssert::same(1, count($result['results']['telegram-second']['items']));
        SyncAssert::same(0, $result['results']['telegram-first']['stats']['errors']);
        SyncAssert::same(0, $result['results']['telegram-second']['stats']['errors']);
        SyncAssert::same(2, count($store->records));
        SyncAssert::same(102, $store->records['1:777#0']['raw']['update_id']);
        SyncAssert::same(103, $store->records['2:778#0']['raw']['update_id']);

        $sources[1] = telegramBatchTestSource(2, 'telegram-second', 'no_matching_posts');
        $filtered = $runner->syncBatch($sources, '100', 75, true);
        SyncAssert::same(2, $fetchCount);
        SyncAssert::same([], $filtered['results']['telegram-second']['items']);
        SyncAssert::same('104', $filtered['nextCursor']);
        SyncAssert::same(2, count($store->records), 'dry-run не должен менять store');
    });
};

$tests['telegram batch: one source failure does not stop the other source'] = static function (): void {
    syncWithEnv('SYNC_TEST_TELEGRAM_TOKEN', 'telegram-test-token', static function (): void {
        $fetchCount = 0;
        $http = new HttpClient(
            ['api.telegram.org'],
            5,
            20,
            1000000,
            0,
            null,
            static function () use (&$fetchCount): array {
                $fetchCount++;
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode(['ok' => true, 'result' => syncFixture('telegram-updates')], JSON_THROW_ON_ERROR),
                ];
            }
        );
        $store = new TelegramBatchTestStore();
        $store->failSourceId = 1;
        $result = telegramBatchTestRunner($store, $http)->syncBatch([
            telegramBatchTestSource(1, 'telegram-first', 'ktits_news'),
            telegramBatchTestSource(2, 'telegram-second', 'other_channel'),
        ], null, 100, false);

        SyncAssert::same(1, $fetchCount);
        SyncAssert::true($result['results']['telegram-first']['stats']['errors'] > 0, 'Сбой первого источника не учтён');
        SyncAssert::same(0, $result['results']['telegram-second']['stats']['errors']);
        SyncAssert::same(1, count($store->records));
        SyncAssert::true(isset($store->records['2:778#0']), 'Второй источник не обработан');
    });
};

$tests['telegram batch: conservative cursor and required raw updates'] = static function (): void {
    SyncAssert::same(null, TelegramBatchRunner::sharedCursor(['105', null]));
    SyncAssert::same('100', TelegramBatchRunner::sharedCursor(['104', '100', '102']));
    SyncAssert::throws(
        static fn (): ?string => TelegramBatchRunner::sharedCursor(['invalid']),
        RuntimeException::class,
        'update_id'
    );

    $adapter = new class implements SourceAdapterInterface {
        public function fetch(?string $cursor, int $limit = 100): array
        {
            return ['items' => [], 'cursor' => $cursor];
        }

        public function normalizeUpdates(array $updates, array $source): array
        {
            return [];
        }
    };
    $store = new TelegramBatchTestStore();
    $adapters = new \Ktits\Services\Sync\AdapterFactory(static fn (): SourceAdapterInterface => $adapter);
    $runner = new TelegramBatchRunner($adapters, new PublicationSyncService($store));
    SyncAssert::throws(static function () use ($runner): void {
        $runner->syncBatch([telegramBatchTestSource(1, 'telegram-first', 'ktits_news')], null, 100, false);
    }, RuntimeException::class, 'raw_updates');
    SyncAssert::same([], $store->records);
};

$tests['telegram: missing token is informative'] = static function (): void {
    syncWithEnv('SYNC_TEST_TELEGRAM_MISSING', null, static function (): void {
        SyncAssert::throws(static function (): void {
            new TelegramSourceAdapter([
                'channel_url' => 'https://t.me/ktits_news',
                'token_env' => 'SYNC_TEST_TELEGRAM_MISSING',
            ], syncUnusedHttp());
        }, RuntimeException::class, 'SYNC_TEST_TELEGRAM_MISSING');
    });
};

$tests['max: normalize create, edit, delete and foreign chat'] = static function (): void {
    syncWithEnv('SYNC_TEST_MAX_TOKEN', 'max-test-token', static function (): void {
        $source = [
            'code' => 'max-test',
            'platform' => 'max',
            'channel_url' => '',
            'channel_id' => '555',
            'token_env' => 'SYNC_TEST_MAX_TOKEN',
        ];
        $adapter = new MaxSourceAdapter($source, syncUnusedHttp());
        $updates = syncFixture('max-updates');
        $items = $adapter->normalizeUpdates($updates, $source);
        SyncAssert::same(3, count($items));
        SyncAssert::same('upsert', $items[0]['operation']);
        SyncAssert::same('upsert', $items[1]['operation']);
        SyncAssert::same('delete', $items[2]['operation']);
        SyncAssert::same('mid-1', $items[0]['external_id']);
        SyncAssert::same('mid-1', $items[1]['external_id']);
        SyncAssert::same('mid-2', $items[2]['external_id']);
        SyncAssert::same('Исправленная публикация MAX', $items[1]['text']);
        SyncAssert::same('987', $items[0]['attachments'][0]['file_id']);
        SyncAssert::same('image/jpeg', $items[0]['attachments'][0]['mime']);
        SyncAssert::same(gmdate('Y-m-d H:i:s', 1779000000), $items[0]['published_at']);
        SyncAssert::same(null, $items[2]['published_at']);
        SyncAssert::same($updates[2], $items[2]['raw']);
    });
};

$tests['max: fetch marker and authorization header'] = static function (): void {
    syncWithEnv('SYNC_TEST_MAX_TOKEN', 'max-test-token', static function (): void {
        $query = [];
        $headers = [];
        $http = new HttpClient(
            ['platform-api2.max.ru'],
            5,
            20,
            1000000,
            0,
            null,
            static function (string $method, string $url, array $requestHeaders) use (&$query, &$headers): array {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                $headers = $requestHeaders;
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode(['updates' => syncFixture('max-updates'), 'marker' => 'next-marker'], JSON_THROW_ON_ERROR),
                ];
            }
        );
        $adapter = new MaxSourceAdapter([
            'channel_id' => '555',
            'token_env' => 'SYNC_TEST_MAX_TOKEN',
        ], $http);
        $result = $adapter->fetch('old-marker', 50);
        SyncAssert::same('old-marker', $query['marker']);
        SyncAssert::same('50', $query['limit']);
        SyncAssert::same('0', $query['timeout']);
        SyncAssert::same(['Authorization: max-test-token'], $headers);
        SyncAssert::same('next-marker', $result['cursor']);
        SyncAssert::same(3, count($result['items']));
    });
};

$tests['max: missing token is informative'] = static function (): void {
    syncWithEnv('SYNC_TEST_MAX_MISSING', null, static function (): void {
        SyncAssert::throws(static function (): void {
            new MaxSourceAdapter([
                'channel_id' => '555',
                'token_env' => 'SYNC_TEST_MAX_MISSING',
            ], syncUnusedHttp());
        }, RuntimeException::class, 'SYNC_TEST_MAX_MISSING');
    });
};

$tests['http: retries 429 using Retry-After and retry_after'] = static function (): void {
    $responses = [
        ['status' => 429, 'headers' => ['retry-after' => '1'], 'body' => '{}'],
        ['status' => 429, 'headers' => [], 'body' => '{"parameters":{"retry_after":2}}'],
        ['status' => 200, 'headers' => [], 'body' => '{"ok":true,"result":[]}'],
    ];
    $attempts = 0;
    $sleeps = [];
    $client = new HttpClient(
        ['api.telegram.org'],
        5,
        20,
        1000000,
        3,
        static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        },
        static function () use (&$responses, &$attempts): array {
            $attempts++;
            return array_shift($responses);
        }
    );
    SyncAssert::same(['ok' => true, 'result' => []], $client->get('https://api.telegram.org/test'));
    SyncAssert::same(3, $attempts);
    SyncAssert::same([1.0, 2.0], $sleeps);
};

$tests['http: retries network error with exponential backoff'] = static function (): void {
    $attempts = 0;
    $sleeps = [];
    $client = new HttpClient(
        ['api.telegram.org'],
        5,
        20,
        1000000,
        2,
        static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        },
        static function () use (&$attempts): array {
            $attempts++;
            if ($attempts === 1) {
                throw new HttpTransportException('Временная сетевая ошибка.');
            }
            return ['status' => 200, 'headers' => [], 'body' => '{"ok":true}'];
        }
    );
    SyncAssert::same(['ok' => true], $client->get('https://api.telegram.org/test'));
    SyncAssert::same(2, $attempts);
    SyncAssert::same([0.25], $sleeps);
};

$tests['http: HTTPS allowlist and response size are enforced'] = static function (): void {
    $client = new HttpClient(['api.telegram.org'], 5, 20, 1, 0, null, static function (): array {
        return ['status' => 200, 'headers' => [], 'body' => '{}'];
    });
    SyncAssert::throws(static function () use ($client): void {
        $client->get('http://api.telegram.org/test');
    }, RuntimeException::class, 'HTTPS');
    SyncAssert::throws(static function () use ($client): void {
        $client->get('https://evil.example/test');
    }, RuntimeException::class, 'разрешённых');
    SyncAssert::throws(static function () use ($client): void {
        $client->get('https://api.telegram.org/test');
    }, RuntimeException::class, 'размер');
};

return $tests;
