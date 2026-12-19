<?php
declare(strict_types=1);

namespace Ktits\Controllers;

use Ktits\Core\Auth;
use Ktits\Core\Database;
use Ktits\Core\Http;
use Ktits\Core\NewsImages;
use Ktits\Core\Validator;
use PDO;

final class PostsController
{
    private const KINDS = ['news', 'events'];

    private function pdo(): PDO
    {
        return Database::pdo();
    }

    private function kind(string $kind): string
    {
        if (!\in_array($kind, self::KINDS, true)) {
            Http::error('Неизвестный тип публикации.', 404);
        }
        return $kind;
    }

    public function get(string $kind): void
    {
        Auth::require('content');
        $kind = $this->kind($kind);
        $pdo = $this->pdo();
        $tableStmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $tableStmt->execute(['external_posts']);
        $hasExternalPosts = (bool)$tableStmt->fetchColumn();
        if ($hasExternalPosts) {
            $tableStmt->execute(['sync_sources']);
            $hasSyncSources = (bool)$tableStmt->fetchColumn();
            $sourceJoin = $hasSyncSources ? ' LEFT JOIN sync_sources ss ON ss.id = ep.source_id' : '';
            $sourceFields = $hasSyncSources ? 'ss.name AS source_name, ss.channel_url AS source_url' : 'NULL AS source_name, NULL AS source_url';
            $order = $kind === 'news' ? "{$kind}.published_at DESC, {$kind}.id DESC" : "{$kind}.event_date DESC, {$kind}.id DESC";
            $rows = $pdo->query(
                "SELECT {$kind}.*, ep.id AS external_post_id, ep.original_url, ep.classification_reason, {$sourceFields} "
                . "FROM {$kind} LEFT JOIN external_posts ep ON ep.id = (SELECT linked.id FROM external_posts linked WHERE linked.local_type = '{$kind}' AND linked.local_id = {$kind}.id ORDER BY linked.id ASC LIMIT 1){$sourceJoin} "
                . "ORDER BY {$order}"
            )->fetchAll();
        } else {
            $order = $kind === 'news' ? 'published_at DESC, id DESC' : 'event_date DESC, id DESC';
            $rows = $pdo->query("SELECT * FROM {$kind} ORDER BY {$order}")->fetchAll();
        }
        Http::json(['ok' => true, 'items' => \array_map(static function ($row) use ($kind, $hasExternalPosts) {
            $item = [
                'id' => (int)$row['id'], 'title' => $row['title'], 'status' => $row['status'],
                'image_path' => $row['image_path'], 'description' => $kind === 'events' ? ($row['description'] ?? '') : ($row['content'] ?? ''),
            ];
            if ($kind === 'news') {
                $images = NewsImages::fromRow($row);
                $item['images'] = $images;
                $item['image_path'] = $images[0] ?? '';
                $item += ['category' => $row['category'], 'summary' => $row['summary'], 'published_at' => $row['published_at']];
            } else {
                $item += ['summary' => $row['description'] ?? '', 'event_date' => $row['event_date'], 'event_time' => $row['event_time'] ? \substr($row['event_time'], 0, 5) : '', 'place' => $row['place'], 'room_key' => $row['room_key']];
            }
            if ($hasExternalPosts) {
                $item += [
                    'source_name' => $row['source_name'], 'source_url' => $row['source_url'],
                    'original_url' => $row['original_url'], 'classification_reason' => $row['classification_reason'],
                    'external_post_id' => $row['external_post_id'] !== null ? (int)$row['external_post_id'] : null,
                ];
            }
            return $item;
        }, $rows)]);
    }

    public function save(string $kind, ?int $id = null): void
    {
        Auth::require('content');
        Auth::requireCsrf();
        $kind = $this->kind($kind);
        $input = Http::input();
        $title = Validator::requireString($input, 'title', 255);
        $status = (string)($input['status'] ?? 'draft');
        if (!\in_array($status, ['draft', 'published'], true)) {
            Http::error('Некорректный статус публикации.');
        }
        $image = Validator::clean($input['image_path'] ?? '', 255);
        if ($kind === 'news') {
            $images = \array_key_exists('images', $input)
                ? NewsImages::sanitizeInput($input['images'])
                : ($image !== '' ? [$image] : []);
            $image = \array_key_exists('images', $input) ? ($images[0] ?? '') : $image;
            $category = Validator::requireString($input, 'category', 100);
            $summary = Validator::requireString($input, 'summary', 5000);
            $content = Validator::clean($input['description'] ?? '', 10000);
            $date = Validator::date((string)($input['published_at'] ?? ''));
            $fields = 'category=?, title=?, summary=?, content=?, published_at=?, image_path=?, status=?';
            $values = [$category, $title, $summary, $content, $date, $image, $status];
            if (NewsImages::hasColumn($this->pdo())) {
                $fields .= ', images_json=?';
                $values[] = NewsImages::encode($images);
            }
        } else {
            $description = Validator::clean($input['description'] ?? ($input['summary'] ?? ''), 10000);
            $date = Validator::date((string)($input['event_date'] ?? ''));
            $time = !empty($input['event_time']) ? Validator::time((string)$input['event_time']) : null;
            $place = Validator::clean($input['place'] ?? '', 255);
            $roomKey = Validator::clean($input['room_key'] ?? '', 100);
            $fields = 'title=?, description=?, event_date=?, event_time=?, place=?, image_path=?, room_key=?, status=?';
            $values = [$title, $description, $date, $time, $place, $image, $roomKey, $status];
        }
        if ($id === null) {
            $stmt = $this->pdo()->prepare("INSERT INTO {$kind} SET {$fields}");
            $stmt->execute($values);
            $id = (int)$this->pdo()->lastInsertId();
            $action = 'create';
        } else {
            $stmt = $this->pdo()->prepare("UPDATE {$kind} SET {$fields} WHERE id = ?");
            $stmt->execute(\array_merge($values, [$id]));
            $action = 'update';
        }
        if ($kind === 'news') {
            $this->pdo()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('news_updated_at', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                ->execute([\date('d.m.Y')]);
        }
        Auth::log($action, $kind, $id);
        Http::json(['ok' => true, 'id' => $id, 'message' => 'Публикация сохранена.'], $action === 'create' ? 201 : 200);
    }

    public function delete(string $kind, int $id): void
    {
        Auth::require('content');
        Auth::requireCsrf();
        $kind = $this->kind($kind);
        $stmt = $this->pdo()->prepare("DELETE FROM {$kind} WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->rowCount()) {
            Http::error('Публикация не найдена.', 404);
        }
        if ($kind === 'news') {
            $this->pdo()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('news_updated_at', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                ->execute([\date('d.m.Y')]);
        }
        Auth::log('delete', $kind, $id);
        Http::json(['ok' => true, 'message' => 'Публикация удалена.']);
    }
}
