<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;
use RuntimeException;

final class HttpClient
{
    private array $allowedHosts;
    private int $connectTimeout;
    private int $timeout;
    private int $maxBytes;
    private int $maxRetries;
    private $sleeper;
    private $transport;

    public function __construct(
        array $allowedHosts,
        int $connectTimeout = 5,
        int $timeout = 20,
        int $maxBytes = 5242880,
        int $maxRetries = 3,
        ?callable $sleeper = null,
        ?callable $transport = null
    ) {
        $this->allowedHosts = array_map(
            static fn (string $host): string => strtolower(rtrim($host, '.')),
            $allowedHosts
        );
        $this->connectTimeout = max(1, $connectTimeout);
        $this->timeout = max(1, $timeout);
        $this->maxBytes = max(1, $maxBytes);
        $this->maxRetries = max(0, $maxRetries);
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int)round($seconds * 1000000));
        };
        $this->transport = $transport;
    }

    public function get(string $url, array $query = [], array $headers = []): array
    {
        return $this->request('GET', $url, $query, $headers);
    }

    public function request(string $method, string $url, array $query = [], array $headers = []): array
    {
        $url = $this->buildUrl($url, $query);
        $attempt = 0;

        while (true) {
            try {
                $response = $this->send(strtoupper($method), $url, $headers);
            } catch (HttpTransportException $exception) {
                if ($attempt >= $this->maxRetries) {
                    throw $exception;
                }
                $this->sleep($this->backoff($attempt));
                $attempt++;
                continue;
            }

            $status = (int)($response['status'] ?? 0);
            $body = (string)($response['body'] ?? '');
            if (strlen($body) > $this->maxBytes) {
                throw new RuntimeException('HTTP-ответ превышает допустимый размер.');
            }

            $decoded = null;
            if ($body !== '') {
                $decoded = json_decode($body, true);
            }

            if ($status === 429 || $status >= 500) {
                if ($attempt < $this->maxRetries) {
                    $retryAfter = $this->retryAfter($response['headers'] ?? [], $decoded);
                    $this->sleep($retryAfter ?? $this->backoff($attempt));
                    $attempt++;
                    continue;
                }
                throw new RuntimeException('Сервис вернул HTTP ' . $status . ' после повторных попыток.');
            }

            if ($status < 200 || $status >= 300) {
                $detail = is_array($decoded) ? ($decoded['description'] ?? $decoded['message'] ?? null) : null;
                $suffix = is_string($detail) && trim($detail) !== '' ? ': ' . mb_substr(trim($detail), 0, 500) : '';
                throw new RuntimeException('Сервис вернул HTTP ' . $status . $suffix . '.');
            }

            if (!is_array($decoded)) {
                $error = json_last_error_msg();
                throw new RuntimeException('Сервис вернул некорректный JSON: ' . $error . '.');
            }

            return $decoded;
        }
    }

    private function buildUrl(string $url, array $query): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            throw new RuntimeException('Разрешены только HTTPS-запросы.');
        }
        $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
        if ($host === '' || !in_array($host, $this->allowedHosts, true)) {
            throw new RuntimeException('HTTP-хост отсутствует в списке разрешённых.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Учётные данные в URL запрещены.');
        }

        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    private function send(string $method, string $url, array $headers): array
    {
        if ($this->transport !== null) {
            $response = ($this->transport)($method, $url, $headers);
            if (!is_array($response)) {
                throw new HttpTransportException('Транспорт вернул некорректный ответ.');
            }
            return $response;
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для синхронизации требуется расширение cURL.');
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new HttpTransportException('Не удалось инициализировать HTTP-запрос.');
        }

        $responseHeaders = [];
        $size = 0;
        $tooLarge = false;
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$body, &$size, &$tooLarge): int {
                $size += strlen($chunk);
                if ($size > $this->maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);

        $body = '';
        $result = curl_exec($curl);
        $errorNumber = curl_errno($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($tooLarge) {
            throw new RuntimeException('HTTP-ответ превышает допустимый размер.');
        }
        if ($result === false || $errorNumber !== 0) {
            throw new HttpTransportException('Сетевой запрос не выполнен (ошибка cURL ' . $errorNumber . ').');
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body];
    }

    private function retryAfter(array $headers, ?array $decoded): ?float
    {
        $value = null;
        foreach ($headers as $name => $headerValue) {
            if (strtolower((string)$name) === 'retry-after') {
                $value = trim((string)$headerValue);
                break;
            }
        }
        if ($value === null && is_array($decoded)) {
            $value = $decoded['retry_after']
                ?? $decoded['parameters']['retry_after']
                ?? null;
        }
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            return min(60.0, max(0.0, (float)$value));
        }
        try {
            $timestamp = (new DateTimeImmutable((string)$value))->getTimestamp();
            return min(60.0, max(0.0, (float)($timestamp - time())));
        } catch (\Exception $exception) {
            return null;
        }
    }

    private function backoff(int $attempt): float
    {
        return min(30.0, 0.25 * (2 ** $attempt));
    }

    private function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleeper)($seconds);
        }
    }
}
