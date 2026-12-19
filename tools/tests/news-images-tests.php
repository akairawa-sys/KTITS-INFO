<?php
declare(strict_types=1);

use Ktits\Core\ApiException;
use Ktits\Core\NewsImages;

$tests = [];

$tests['news images: row without images_json falls back to image_path'] = static function (): void {
    SyncAssert::same(['uploads/a.jpg'], NewsImages::fromRow(['image_path' => 'uploads/a.jpg']));
    SyncAssert::same([], NewsImages::fromRow(['image_path' => '', 'images_json' => null]));
    SyncAssert::same([], NewsImages::fromRow(['image_path' => '', 'images_json' => '[]']));
};

$tests['news images: ordered images_json wins and keeps cover first'] = static function (): void {
    $row = [
        'image_path' => 'uploads/old.jpg',
        'images_json' => NewsImages::encode(['uploads/b.jpg', 'uploads/a.jpg', 'uploads/b.jpg', 'assets/news/c.webp']),
    ];
    $expected = ['uploads/b.jpg', 'uploads/a.jpg', 'assets/news/c.webp'];
    SyncAssert::same($expected, NewsImages::fromRow($row));
};

$tests['news images: sanitizeInput validates, trims, dedupes and rejects bad paths'] = static function (): void {
    $cleaned = NewsImages::sanitizeInput([' uploads/1.jpg ', 'uploads/2.png', 'uploads/1.jpg', '']);
    SyncAssert::same(['uploads/1.jpg', 'uploads/2.png'], $cleaned);
    SyncAssert::true(NewsImages::isValidPath('assets/news/robotics.webp'), 'Допустимый путь assets/news');
    foreach (['../secret.php', '/uploads/1.jpg', 'https://evil.test/a.jpg', 'uploads/../x.jpg', 'uploads/a b.jpg', 'uploads/\\x.jpg'] as $bad) {
        SyncAssert::throws(static function () use ($bad): void {
            NewsImages::sanitizeInput([$bad]);
        }, ApiException::class);
    }
    SyncAssert::throws(static function (): void {
        NewsImages::sanitizeInput('uploads/1.jpg');
    }, ApiException::class);
    SyncAssert::throws(static function (): void {
        NewsImages::sanitizeInput([123]);
    }, ApiException::class);
    SyncAssert::throws(static function (): void {
        NewsImages::sanitizeInput(array_fill(0, NewsImages::MAX_IMAGES + 1, 'uploads/1.jpg'));
    }, ApiException::class);
};

return $tests;
