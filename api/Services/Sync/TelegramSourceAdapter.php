<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use RuntimeException;

final class TelegramSourceAdapter implements SourceAdapterInterface
{
    private array $source;
    private HttpClient $http;
    private string $apiBase;
    private ?string $chatId;
    private ?string $username;

    public function __construct(array $source, ?HttpClient $http = null)
    {
        $this->source = $source;
        $tokenEnv = trim((string)($source['token_env'] ?? 'TELEGRAM_BOT_TOKEN'));
        $token = getenv($tokenEnv);
        if ($tokenEnv === '' || $token === false || trim($token) === '') {
            throw new RuntimeException('Не задан токен Telegram Bot API в переменной окружения ' . $tokenEnv . '.');
        }

        $this->apiBase = rtrim(
            (string)($source['api_base'] ?? 'https://api.telegram.org'),
            '/'
        ) . '/bot' . rawurlencode(trim($token));
        $host = parse_url($this->apiBase, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new RuntimeException('Некорректный api_base Telegram Bot API.');
        }
        $this->http = $http ?? new HttpClient([strtolower($host)]);

        $configuredChatId = trim((string)($source['channel_id'] ?? ''));
        if ($configuredChatId !== '' && !preg_match('/^-?\d+$/', $configuredChatId)) {
            throw new RuntimeException('Telegram channel_id должен быть числовым ID чата.');
        }
        $this->chatId = $configuredChatId !== '' ? $configuredChatId : null;
        $this->username = $this->parseUsername((string)($source['channel_url'] ?? ''));
        if ($this->chatId === null && $this->username === null) {
            throw new RuntimeException('Для Telegram укажите numeric channel_id или точный channel_url вида https://t.me/username.');
        }
    }

    public function fetch(?string $cursor, int $limit = 100): array
    {
        $query = [
            'limit' => max(1, min(100, $limit)),
            'timeout' => 0,
            'allowed_updates' => json_encode(
                ['channel_post', 'edited_channel_post'],
                JSON_THROW_ON_ERROR
            ),
        ];
        if ($cursor !== null) {
            if (!preg_match('/^\d+$/', $cursor)) {
                throw new RuntimeException('Cursor Telegram должен содержать update_id.');
            }
            $query['offset'] = (string)((int)$cursor + 1);
        }

        $response = $this->http->get($this->apiBase . '/getUpdates', $query);
        if (($response['ok'] ?? false) !== true || !is_array($response['result'] ?? null)) {
            throw new RuntimeException('Telegram Bot API отклонил запрос getUpdates.');
        }

        $updates = $response['result'];
        $nextCursor = $cursor;
        foreach ($updates as $update) {
            if (isset($update['update_id']) && is_numeric($update['update_id'])) {
                $nextCursor = (string)(int)$update['update_id'];
            }
        }

        return [
            'cursor' => $nextCursor,
            'items' => $this->normalizeUpdates($updates, $this->source),
            'raw_updates' => $updates,
        ];
    }

    public function normalizeUpdates(array $updates, array $source): array
    {
        if (isset($updates['update_id'])) {
            $updates = [$updates];
        }

        $items = [];
        foreach ($updates as $update) {
            if (!is_array($update)) {
                continue;
            }
            $type = isset($update['channel_post']) ? 'channel_post'
                : (isset($update['edited_channel_post']) ? 'edited_channel_post' : null);
            if ($type === null || !is_array($update[$type])) {
                continue;
            }
            $message = $update[$type];
            if (!$this->isExpectedChat($message['chat'] ?? null)) {
                continue;
            }
            $messageId = $message['message_id'] ?? null;
            if (!is_numeric($messageId)) {
                continue;
            }

            $items[] = [
                'operation' => 'upsert',
                'external_id' => (string)(int)$messageId,
                'original_url' => $this->messageUrl((string)(int)$messageId),
                'published_at' => isset($message['date']) && is_numeric($message['date'])
                    ? gmdate('Y-m-d H:i:s', (int)$message['date'])
                    : null,
                'text' => trim((string)($message['text'] ?? $message['caption'] ?? '')),
                'attachments' => $this->attachments($message),
                'raw' => $update,
            ];
        }
        return $items;
    }

    private function parseUsername(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        if (!preg_match('~^https?://(?:www\.)?t\.me/([A-Za-z0-9_]{5,})/?$~', $url, $match)) {
            throw new RuntimeException('Telegram channel_url должен быть точной ссылкой https://t.me/username.');
        }
        return strtolower($match[1]);
    }

    private function isExpectedChat($chat): bool
    {
        if (!is_array($chat)) {
            return false;
        }
        if ($this->chatId !== null) {
            $actualId = $chat['id'] ?? null;
            return (is_int($actualId) || (is_string($actualId) && preg_match('/^-?\d+$/', $actualId)))
                && (string)$actualId === $this->chatId;
        }
        return isset($chat['username'])
            && strtolower((string)$chat['username']) === $this->username;
    }

    private function messageUrl(string $messageId): ?string
    {
        $username = $this->username;
        if ($username === null) {
            $sourceUrl = (string)($this->source['channel_url'] ?? '');
            $username = $sourceUrl !== '' ? $this->parseUsername($sourceUrl) : null;
        }
        return $username === null ? null : 'https://t.me/' . $username . '/' . $messageId;
    }

    private function attachments(array $message): array
    {
        $attachments = [];
        $photos = is_array($message['photo'] ?? null) ? $message['photo'] : [];
        $largest = null;
        $largestArea = -1;
        foreach ($photos as $photo) {
            if (!is_array($photo) || !isset($photo['file_id'])) {
                continue;
            }
            $area = (int)($photo['width'] ?? 0) * (int)($photo['height'] ?? 0);
            if ($area >= $largestArea) {
                $largest = $photo;
                $largestArea = $area;
            }
        }
        if ($largest !== null) {
            $attachments[] = [
                'type' => 'photo',
                'url' => null,
                'file_id' => (string)$largest['file_id'],
            ];
        }

        $document = $message['document'] ?? null;
        $mime = is_array($document) ? (string)($document['mime_type'] ?? '') : '';
        if (is_array($document) && isset($document['file_id']) && str_starts_with(strtolower($mime), 'image/')) {
            $attachments[] = [
                'type' => 'document',
                'url' => null,
                'file_id' => (string)$document['file_id'],
                'mime' => $mime,
            ];
        }
        return $attachments;
    }
}
