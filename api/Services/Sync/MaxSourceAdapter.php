<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use RuntimeException;

final class MaxSourceAdapter implements SourceAdapterInterface
{
    private array $source;
    private HttpClient $http;
    private string $apiBase;
    private string $token;
    private string $chatId;

    public function __construct(array $source, ?HttpClient $http = null)
    {
        $this->source = $source;
        $tokenEnv = trim((string)($source['token_env'] ?? 'MAX_BOT_TOKEN'));
        $token = getenv($tokenEnv);
        if ($tokenEnv === '' || $token === false || trim($token) === '') {
            throw new RuntimeException('Не задан токен MAX Bot API в переменной окружения ' . $tokenEnv . '.');
        }
        $this->token = trim($token);

        $this->apiBase = rtrim(
            (string)($source['api_base'] ?? 'https://platform-api2.max.ru'),
            '/'
        );
        $host = parse_url($this->apiBase, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new RuntimeException('Некорректный api_base MAX Bot API.');
        }
        $this->http = $http ?? new HttpClient([strtolower($host)]);

        $chatId = trim((string)($source['channel_id'] ?? ''));
        if (!preg_match('/^-?\d+$/', $chatId)) {
            throw new RuntimeException('MAX channel_id должен быть точным числовым ID чата.');
        }
        $this->chatId = $chatId;
    }

    public function fetch(?string $cursor, int $limit = 100): array
    {
        $query = [
            'limit' => max(1, min(100, $limit)),
            'timeout' => 0,
        ];
        if ($cursor !== null) {
            $query['marker'] = $cursor;
        }
        $response = $this->http->get(
            $this->apiBase . '/updates',
            $query,
            ['Authorization: ' . $this->token]
        );
        if (!is_array($response['updates'] ?? null)) {
            throw new RuntimeException('MAX Bot API вернул некорректный ответ updates.');
        }

        $nextCursor = array_key_exists('marker', $response) && $response['marker'] !== null
            ? (string)$response['marker']
            : null;
        return [
            'cursor' => $nextCursor,
            'items' => $this->normalizeUpdates($response['updates'], $this->source),
        ];
    }

    public function normalizeUpdates(array $updates, array $source): array
    {
        if (isset($updates['update_type'])) {
            $updates = [$updates];
        }

        $items = [];
        foreach ($updates as $update) {
            if (!is_array($update)) {
                continue;
            }
            $type = (string)($update['update_type'] ?? '');
            if (!in_array($type, ['message_created', 'message_edited', 'message_removed'], true)) {
                continue;
            }
            $message = is_array($update['message'] ?? null) ? $update['message'] : [];
            $actualChat = $message['recipient']['chat_id'] ?? $message['chat_id'] ?? $update['chat_id'] ?? null;
            if ((string)$actualChat !== $this->chatId || !preg_match('/^-?\d+$/', (string)$actualChat)) {
                continue;
            }
            $body = is_array($message['body'] ?? null) ? $message['body'] : [];
            $mid = $body['mid'] ?? $update['message_id'] ?? null;
            if (!is_scalar($mid) || (string)$mid === '') {
                continue;
            }
            $isDelete = $type === 'message_removed';
            $timestamp = $message['timestamp'] ?? $update['timestamp'] ?? null;

            $items[] = [
                'operation' => $isDelete ? 'delete' : 'upsert',
                'external_id' => (string)$mid,
                'original_url' => isset($message['url']) && is_string($message['url'])
                    && filter_var($message['url'], FILTER_VALIDATE_URL) ? $message['url'] : null,
                'published_at' => $isDelete || !is_numeric($timestamp)
                    ? null
                    : gmdate('Y-m-d H:i:s', (int)floor(((float)$timestamp) / 1000)),
                'text' => $isDelete ? '' : trim((string)($body['text'] ?? '')),
                'attachments' => $isDelete ? [] : $this->attachments($body['attachments'] ?? []),
                'raw' => $update,
            ];
        }
        return $items;
    }

    private function attachments($rawAttachments): array
    {
        if (!is_array($rawAttachments)) {
            return [];
        }
        $attachments = [];
        foreach ($rawAttachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $payload = is_array($attachment['payload'] ?? null) ? $attachment['payload'] : [];
            $url = $payload['url'] ?? $attachment['url'] ?? null;
            $fileId = $payload['file_id']
                ?? $payload['photo_id']
                ?? $attachment['file_id']
                ?? null;
            $mime = $payload['mime_type'] ?? $attachment['mime_type'] ?? null;
            $normalized = [
                'type' => (string)($attachment['type'] ?? 'file'),
                'url' => is_string($url) && $url !== '' ? $url : null,
                'file_id' => is_scalar($fileId) ? (string)$fileId : null,
            ];
            if (is_string($mime) && $mime !== '') {
                $normalized['mime'] = $mime;
            }
            $attachments[] = $normalized;
        }
        return $attachments;
    }
}
