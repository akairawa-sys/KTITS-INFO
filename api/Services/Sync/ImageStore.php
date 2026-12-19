<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use RuntimeException;

final class ImageStore
{
    private const MAX_BYTES = 5242880;
    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private string $uploadDirectory;
    private array $allowedHosts;
    private int $connectTimeout;
    private int $timeout;
    private $transport;

    public function __construct(
        ?string $uploadDirectory = null,
        ?array $allowedHosts = null,
        int $connectTimeout = 5,
        int $timeout = 20,
        ?callable $transport = null
    ) {
        $this->uploadDirectory = rtrim(
            $uploadDirectory ?? dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'uploads',
            '/\\'
        );
        $hosts = $allowedHosts ?? [
            'api.telegram.org',
            'platform-api2.max.ru',
            'max.ru',
            'i.max.ru',
            'cdn.max.ru',
        ];
        if ($allowedHosts === null) {
            $extra = getenv('KTITS_SYNC_IMAGE_HOSTS');
            if (is_string($extra) && trim($extra) !== '') {
                $hosts = array_merge($hosts, preg_split('/\s*,\s*/', trim($extra)) ?: []);
            }
        }
        $this->allowedHosts = array_values(array_unique(array_filter(array_map(
            static fn ($host): string => strtolower(rtrim(trim((string)$host), '.')),
            $hosts
        ))));
        $this->connectTimeout = max(1, $connectTimeout);
        $this->timeout = max(1, $timeout);
        $this->transport = $transport;
    }

    public function storeFirstImage(array $attachments, array $source): ?string
    {
        $attachment = $this->firstImage($attachments);
        if ($attachment === null) {
            return null;
        }

        $platform = strtolower((string)($source['platform'] ?? ''));
        if ($platform === 'telegram' && !empty($attachment['file_id'])) {
            $url = $this->telegramFileUrl((string)$attachment['file_id'], $source);
        } else {
            $url = $attachment['url'] ?? null;
            if (!is_string($url) || trim($url) === '') {
                throw new RuntimeException('У первого изображения отсутствует URL или Telegram file_id.');
            }
            $url = trim($url);
            $this->validateUrl($url);
        }

        $body = $this->download($url);
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($body);
        $extension = self::MIME_EXTENSIONS[strtolower((string)$mime)] ?? null;
        if ($extension === null) {
            throw new RuntimeException('Изображение должно быть JPEG, PNG или WEBP.');
        }

        return $this->writeExclusive($body, $extension);
    }

    private function firstImage(array $attachments): ?array
    {
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $type = strtolower((string)($attachment['type'] ?? ''));
            $mime = strtolower((string)($attachment['mime'] ?? ''));
            if (in_array($type, ['image', 'photo'], true) || str_starts_with($mime, 'image/')) {
                return $attachment;
            }
        }
        return null;
    }

    private function telegramFileUrl(string $fileId, array $source): string
    {
        $tokenEnv = trim((string)($source['token_env'] ?? 'TELEGRAM_BOT_TOKEN'));
        $token = $tokenEnv !== '' ? getenv($tokenEnv) : false;
        if (!is_string($token) || trim($token) === '') {
            throw new RuntimeException('Не задан токен Telegram Bot API в переменной окружения ' . $tokenEnv . '.');
        }
        $token = trim($token);
        $http = new HttpClient(
            ['api.telegram.org'],
            $this->connectTimeout,
            $this->timeout,
            1048576,
            0,
            null,
            $this->transport
        );
        $response = $http->get(
            'https://api.telegram.org/bot' . $token . '/getFile',
            ['file_id' => $fileId]
        );
        $filePath = $response['result']['file_path'] ?? null;
        if (($response['ok'] ?? false) !== true || !is_string($filePath)) {
            throw new RuntimeException('Telegram getFile не вернул file_path.');
        }
        if (
            $filePath === ''
            || str_starts_with($filePath, '/')
            || str_contains($filePath, '..')
            || preg_match('~^[A-Za-z0-9_./-]+$~D', $filePath) !== 1
        ) {
            throw new RuntimeException('Telegram getFile вернул небезопасный file_path.');
        }
        return 'https://api.telegram.org/file/bot' . $token . '/' . $filePath;
    }

    private function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            throw new RuntimeException('Изображение доступно только по HTTPS.');
        }
        $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
        if ($host === '' || !in_array($host, $this->allowedHosts, true)) {
            throw new RuntimeException('Хост изображения отсутствует в списке разрешённых.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Учётные данные в URL изображения запрещены.');
        }
        if (isset($parts['port']) && (int)$parts['port'] !== 443) {
            throw new RuntimeException('Для изображения разрешён только HTTPS-порт 443.');
        }
    }

    private function download(string $url): string
    {
        $this->validateUrl($url);
        if ($this->transport !== null) {
            $response = ($this->transport)('GET', $url, []);
            if (!is_array($response)) {
                throw new RuntimeException('Транспорт изображения вернул некорректный ответ.');
            }
            $status = (int)($response['status'] ?? 0);
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('Загрузка изображения вернула HTTP ' . $status . '.');
            }
            $body = (string)($response['body'] ?? '');
            if (strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException('Изображение превышает 5 MiB.');
            }
            return $body;
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для загрузки изображений требуется расширение cURL.');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Не удалось инициализировать загрузку изображения.');
        }
        $body = '';
        $tooLarge = false;
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg, image/png, image/webp'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $result = curl_exec($curl);
        $errorNumber = curl_errno($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($tooLarge) {
            throw new RuntimeException('Изображение превышает 5 MiB.');
        }
        if ($result === false || $errorNumber !== 0) {
            throw new RuntimeException('Сетевая загрузка изображения не выполнена (ошибка cURL ' . $errorNumber . ').');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Загрузка изображения вернула HTTP ' . $status . '.');
        }
        return $body;
    }

    private function writeExclusive(string $body, string $extension): string
    {
        if (!is_dir($this->uploadDirectory) && !mkdir($this->uploadDirectory, 0775, true) && !is_dir($this->uploadDirectory)) {
            throw new RuntimeException('Не удалось создать каталог загрузок.');
        }
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $name = gmdate('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
            $path = $this->uploadDirectory . DIRECTORY_SEPARATOR . $name;
            $handle = @fopen($path, 'x+b');
            if ($handle === false) {
                continue;
            }
            try {
                $remaining = $body;
                while ($remaining !== '') {
                    $written = fwrite($handle, $remaining);
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Не удалось записать изображение.');
                    }
                    $remaining = (string)substr($remaining, $written);
                }
            } catch (\Throwable $exception) {
                fclose($handle);
                @unlink($path);
                throw $exception;
            }
            fclose($handle);
            return 'uploads/' . $name;
        }
        throw new RuntimeException('Не удалось выделить уникальное имя изображения.');
    }
}
