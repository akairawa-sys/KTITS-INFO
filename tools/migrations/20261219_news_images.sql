-- Галерея фотографий новости: упорядоченный JSON-массив локальных путей.
-- Применять идемпотентно через tools/scripts/migrate_news_images.php (MySQL не поддерживает ADD COLUMN IF NOT EXISTS).
-- image_path остаётся обложкой (первой фотографией); при images_json IS NULL или пустом массиве используется image_path.
ALTER TABLE `news` ADD COLUMN `images_json` JSON NULL AFTER `image_path`;
