<?php
declare(strict_types=1);

namespace Ktits\Controllers;

use DateTimeImmutable;
use Ktits\Core\Auth;
use Ktits\Core\Database;
use Ktits\Core\Http;
use Ktits\Core\Validator;
use Ktits\Services\Sync\Classifier;
use PDO;
use Throwable;

final class SyncController
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::pdo();
    }

    public function get(): void
    {
        Auth::require('content');
        $sources = $this->pdo->query(
            'SELECT id, code, platform, name, channel_url, channel_id, enabled, `cursor`, last_sync_at, last_success_at, last_error FROM sync_sources ORDER BY id'
        )->fetchAll();
        $items = $this->pdo->query(
            "SELECT ep.*, s.name AS source_name, s.channel_url AS source_url, s.platform,
                    dup.title AS duplicate_title,
                    CASE WHEN ep.local_type = 'news' THEN n.status WHEN ep.local_type = 'events' THEN e.status ELSE 'draft' END AS status
             FROM external_posts ep
             JOIN sync_sources s ON s.id = ep.source_id
             LEFT JOIN external_posts dup ON dup.id = ep.duplicate_of_id
             LEFT JOIN news n ON ep.local_type = 'news' AND n.id = ep.local_id
             LEFT JOIN events e ON ep.local_type = 'events' AND e.id = ep.local_id
             WHERE ep.material_type = 'review_required' AND ep.deleted_at IS NULL
             ORDER BY ep.processed_at DESC, ep.id DESC"
        )->fetchAll();
        $runs = $this->pdo->query(
            'SELECT r.*, s.name AS source_name FROM sync_runs r LEFT JOIN sync_sources s ON s.id = r.source_id ORDER BY r.id DESC LIMIT 20'
        )->fetchAll();
        foreach ($items as &$item) {
            $item['id'] = (int)$item['id'];
            $item['duplicate_of_id'] = $item['duplicate_of_id'] !== null ? (int)$item['duplicate_of_id'] : null;
            $item['duplicate'] = $item['duplicate_of_id'] !== null
                ? ['id' => $item['duplicate_of_id'], 'title' => $item['duplicate_title']]
                : null;
            $item['attachments'] = $item['attachments_json'] ? json_decode((string)$item['attachments_json'], true) : [];
            unset($item['raw_json'], $item['attachments_json'], $item['duplicate_title']);
        }
        unset($item);
        Http::json(['ok' => true, 'sources' => $sources, 'items' => $items, 'runs' => $runs]);
    }

    public function save(int $id): void
    {
        Auth::require('content');
        Auth::requireCsrf();
        $input = Http::input();
        $record = $this->validate($input);
        $this->persist($id, $record, 'save', 'Материал сохранён.');
    }

    public function reclassify(int $id): void
    {
        Auth::require('content');
        Auth::requireCsrf();
        $statement = $this->pdo->prepare('SELECT * FROM external_posts WHERE id = ? AND deleted_at IS NULL');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            Http::error('Импортированная запись не найдена.', 404);
        }
        $parts = (new Classifier())->classify([
            'text' => (string)($row['content'] ?? ''),
            'attachments' => $row['attachments_json'] ? json_decode((string)$row['attachments_json'], true) : [],
        ], new DateTimeImmutable('now'));
        $part = $parts[0] ?? null;
        if (!is_array($part)) {
            Http::error('Не удалось повторно классифицировать материал.', 422);
        }
        $type = (string)$part['material_type'];
        $reason = (string)$part['classification_reason'];
        if ((float)$part['confidence'] < 0.80 || !empty($row['duplicate_of_id'])) {
            $type = 'review_required';
            $reason = trim($reason . ' Повторная классификация не публикует сомнительный материал автоматически.');
        }
        $record = [
            'material_type' => $type,
            'title' => (string)$part['title'],
            'summary' => (string)$part['summary'],
            'content' => (string)$part['content'],
            'event_date' => $part['event_date'],
            'event_end_date' => $part['event_end_date'],
            'event_time' => $part['event_time'],
            'place' => $part['place'] ?? '',
            'cost' => $part['cost'] ?? '',
            'participation' => $part['participation'] ?? '',
            'event_status' => $part['event_status'],
            'status' => 'draft',
            'confidence' => (float)$part['confidence'],
            'classification_reason' => $reason,
        ];
        $this->persist($id, $record, 'reclassify', 'Классификация обновлена.');
    }

    private function validate(array $input): array
    {
        $type = (string)($input['material_type'] ?? 'review_required');
        if (!in_array($type, ['news', 'event', 'review_required'], true)) {
            Http::error('Неизвестный тип материала.');
        }
        $status = (string)($input['status'] ?? 'draft');
        if (!in_array($status, ['draft', 'published'], true)) {
            Http::error('Неизвестный статус публикации.');
        }
        if ($type === 'review_required') {
            $status = 'draft';
        }
        $eventStatus = (string)($input['event_status'] ?? 'scheduled');
        if (!in_array($eventStatus, ['scheduled', 'postponed', 'cancelled', 'completed'], true)) {
            Http::error('Неизвестный статус события.');
        }
        $date = $this->nullableDate($input['event_date'] ?? null);
        $endDate = $this->nullableDate($input['event_end_date'] ?? null);
        if ($date !== null && $endDate !== null && $endDate < $date) {
            Http::error('Дата окончания не может быть раньше даты начала.');
        }
        $time = !empty($input['event_time']) ? Validator::time((string)$input['event_time']) : null;
        $title = Validator::requireString($input, 'title', 255);
        $summary = Validator::clean($input['summary'] ?? '', 5000);
        $content = Validator::clean($input['content'] ?? '', 10000);
        if ($summary === '') {
            $summary = Validator::clean($content !== '' ? $content : $title, 500);
        }
        if ($type === 'event' && $status === 'published' && $date === null) {
            Http::error('Для публикации события укажите дату начала или оставьте черновик.');
        }
        return [
            'material_type' => $type, 'status' => $status, 'title' => $title,
            'summary' => $summary, 'content' => $content, 'event_date' => $date,
            'event_end_date' => $endDate, 'event_time' => $time,
            'place' => Validator::clean($input['place'] ?? '', 255),
            'cost' => Validator::clean($input['cost'] ?? '', 255),
            'participation' => Validator::clean($input['participation'] ?? '', 1000),
            'event_status' => $eventStatus,
        ];
    }

    private function persist(int $id, array $record, string $action, string $message): void
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT * FROM external_posts WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            $row = $statement->fetch();
            if (!is_array($row)) {
                throw new \RuntimeException('Импортированная запись не найдена.');
            }
            $confidence = array_key_exists('confidence', $record) ? $record['confidence'] : $row['confidence'];
            $reason = $record['classification_reason'] ?? $row['classification_reason'];
            $statement = $this->pdo->prepare(
                'UPDATE external_posts SET material_type=?, title=?, summary=?, content=?, event_date=?, event_end_date=?, event_time=?, place=?, cost=?, participation=?, event_status=?, confidence=?, classification_reason=?, deleted_at=NULL, processed_at=NOW() WHERE id=?'
            );
            $statement->execute([
                $record['material_type'], $record['title'], $record['summary'], $record['content'],
                $record['event_date'], $record['event_end_date'], $record['event_time'], $record['place'],
                $record['cost'], $record['participation'], $record['event_status'], $confidence, $reason, $id,
            ]);

            $oldType = $row['local_type'];
            $oldId = $row['local_id'] !== null ? (int)$row['local_id'] : null;
            $newType = $record['material_type'] === 'news' ? 'news'
                : ($record['material_type'] === 'event' ? 'events' : null);
            if ($newType === 'events' && $record['event_date'] === null) {
                $newType = null;
            }
            $newId = $oldId;
            if ($record['material_type'] === 'review_required' || $newType === null) {
                $newType = $oldType;
                if ($oldType !== null && $oldId !== null) {
                    if ($oldType === 'events' && $record['event_date'] === null) {
                        $this->pdo->prepare("UPDATE events SET status='draft' WHERE id=?")->execute([$oldId]);
                    } else {
                        $this->updateLocal($oldType, $oldId, $record, $row, 'draft');
                    }
                }
            } elseif ($oldType === $newType && $oldId !== null) {
                $this->updateLocal($newType, $oldId, $record, $row, $record['status']);
            } else {
                $newId = $this->createLocal($newType, $record, $row);
                $statement = $this->pdo->prepare('UPDATE external_posts SET local_type=?, local_id=? WHERE id=?');
                $statement->execute([$newType, $newId, $id]);
                if ($oldType !== null && $oldId !== null && ($oldType !== $newType || $oldId !== $newId)) {
                    $cleanup = $this->pdo->prepare(
                        "DELETE FROM {$oldType} WHERE id=? AND NOT EXISTS (SELECT 1 FROM external_posts WHERE local_type=? AND local_id=?)"
                    );
                    $cleanup->execute([$oldId, $oldType, $oldId]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof \RuntimeException) {
                Http::error($e->getMessage(), 404);
            }
            throw $e;
        }
        Auth::log($action, 'external_posts', $id);
        Http::json(['ok' => true, 'message' => $message]);
    }

    private function createLocal(string $type, array $record, array $source): int
    {
        $image = $this->imagePath($source);
        if ($type === 'news') {
            $date = $source['published_at'] ? substr((string)$source['published_at'], 0, 10) : date('Y-m-d');
            $statement = $this->pdo->prepare(
                'INSERT INTO news (category,title,summary,content,published_at,image_path,status) VALUES (?,?,?,?,?,?,?)'
            );
            $statement->execute(['Внешние публикации', $record['title'], $record['summary'], $record['content'], $date, $image, $record['status']]);
        } else {
            $statement = $this->pdo->prepare(
                'INSERT INTO events (title,description,event_date,event_time,place,image_path,room_key,status) VALUES (?,?,?,?,?,?,?,?)'
            );
            $statement->execute([$record['title'], $record['content'], $record['event_date'], $record['event_time'], $record['place'], $image, '', $record['status']]);
        }
        return (int)$this->pdo->lastInsertId();
    }

    private function updateLocal(string $type, int $id, array $record, array $source, string $status): void
    {
        if ($type === 'news') {
            $date = $source['published_at'] ? substr((string)$source['published_at'], 0, 10) : date('Y-m-d');
            $statement = $this->pdo->prepare('UPDATE news SET title=?,summary=?,content=?,published_at=?,status=? WHERE id=?');
            $statement->execute([$record['title'], $record['summary'], $record['content'], $date, $status, $id]);
        } else {
            if ($record['event_date'] === null) {
                throw new \RuntimeException('Для события необходима дата начала.');
            }
            $statement = $this->pdo->prepare('UPDATE events SET title=?,description=?,event_date=?,event_time=?,place=?,status=? WHERE id=?');
            $statement->execute([$record['title'], $record['content'], $record['event_date'], $record['event_time'], $record['place'], $status, $id]);
        }
    }

    private function imagePath(array $row): string
    {
        $attachments = $row['attachments_json'] ? json_decode((string)$row['attachments_json'], true) : [];
        if (is_array($attachments)) {
            foreach ($attachments as $attachment) {
                if (is_array($attachment) && !empty($attachment['image_path'])) {
                    return Validator::clean($attachment['image_path'], 255);
                }
            }
        }
        return '';
    }

    private function nullableDate(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Validator::date((string)$value);
    }
}
