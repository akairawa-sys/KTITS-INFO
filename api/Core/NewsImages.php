<?php
declare(strict_types=1);

namespace Ktits\Core;

use PDO;

final class NewsImages
{
    public const MAX_IMAGES = 30;

    public static function fromRow(array $row): array
    {
        $raw = $row['images_json'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        if (is_array($decoded) && $decoded !== []) {
            $images = [];
            foreach ($decoded as $path) {
                if (is_string($path) && self::isValidPath($path) && !\in_array($path, $images, true)) {
                    $images[] = $path;
                }
            }
            if ($images !== []) {
                return $images;
            }
        }
        $fallback = isset($row['image_path']) && is_string($row['image_path']) ? \trim($row['image_path']) : '';
        return $fallback !== '' ? [$fallback] : [];
    }

    public static function sanitizeInput(mixed $input): array
    {
        if (!is_array($input)) {
            throw new ApiException('Поле images должно быть массивом путей к фотографиям.');
        }
        if (\count($input) > self::MAX_IMAGES) {
            throw new ApiException('В одной новости может быть не более ' . self::MAX_IMAGES . ' фотографий.');
        }
        $images = [];
        foreach ($input as $value) {
            if (!is_string($value)) {
                throw new ApiException('Путь к фотографии должен быть строкой.');
            }
            $path = \trim($value);
            if ($path === '') {
                continue;
            }
            if (!self::isValidPath($path)) {
                throw new ApiException('Некорректный путь к фотографии новости.');
            }
            if (!\in_array($path, $images, true)) {
                $images[] = $path;
            }
        }
        return $images;
    }

    public static function isValidPath(string $path): bool
    {
        if ($path === '' || \strlen($path) > 255 || str_contains($path, '\\') || str_contains($path, '..')) {
            return false;
        }
        return (bool)\preg_match('#^(?:uploads|assets)/[A-Za-z0-9][A-Za-z0-9._/-]*$#', $path);
    }

    public static function encode(array $images): string
    {
        return json_encode(\array_values($images), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function hasColumn(PDO $pdo): bool
    {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute(['news', 'images_json']);
        return $has = (bool)$stmt->fetchColumn();
    }
}
