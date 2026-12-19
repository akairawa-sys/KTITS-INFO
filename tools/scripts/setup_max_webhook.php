<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('Скрипт предназначен только для запуска из командной строки.');
}
require dirname(__DIR__, 2) . '/api/bootstrap.php';

$token = getenv('MAX_BOT_TOKEN');
$secret = getenv('MAX_WEBHOOK_SECRET');
$url = getenv('MAX_WEBHOOK_URL');
if (!$token || !$secret || !$url || !preg_match('~^https://[^/]+/~', $url)) {
    fwrite(STDERR, "Задайте MAX_BOT_TOKEN, MAX_WEBHOOK_SECRET и публичный HTTPS MAX_WEBHOOK_URL.\n");
    exit(1);
}
$payload = json_encode([
    'url' => $url,
    'secret' => $secret,
    'update_types' => ['message_created', 'message_edited', 'message_removed'],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$curl = curl_init('https://platform-api2.max.ru/subscriptions');
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => $payload,
]);
$response = curl_exec($curl);
$error = curl_errno($curl);
$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
curl_close($curl);
if ($response === false || $error || $status < 200 || $status >= 300) {
    fwrite(STDERR, "MAX не зарегистрировал webhook (HTTP {$status}, cURL {$error}). Проверьте токен, HTTPS и доступность URL.\n");
    exit(1);
}
$data = json_decode((string)$response, true);
if (!is_array($data) || (($data['success'] ?? true) !== true)) {
    fwrite(STDERR, "MAX отклонил регистрацию webhook. Проверьте ответ API и права бота.\n");
    exit(1);
}
echo "Webhook MAX зарегистрирован для message_created, message_edited и message_removed.\n";
