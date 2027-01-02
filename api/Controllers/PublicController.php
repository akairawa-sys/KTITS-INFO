<?php
declare(strict_types=1);

namespace Ktits\Controllers;

use Ktits\Core\Database;
use Ktits\Core\NewsImages;
use PDO;

final class PublicController
{
    public function bootstrap(): array
    {
        $pdo = Database::pdo();
        $data = [];

        $bells = $pdo->query('SELECT * FROM bell_schedules WHERE is_active = 1 ORDER BY day_type, pair_number')->fetchAll();
        $data['BELLS_WEEK'] = [];
        $data['BELLS_SAT'] = [];
        foreach ($bells as $bell) {
            $data[$bell['day_type'] === 'sat' ? 'BELLS_SAT' : 'BELLS_WEEK'][] = [
                'n' => (int)$bell['pair_number'],
                'start' => \substr($bell['start_time'], 0, 5),
                'end' => \substr($bell['end_time'], 0, 5),
                'br' => $bell['break_text'],
            ];
        }

        $staffRows = $pdo->query('SELECT * FROM staff WHERE is_active = 1 ORDER BY sort_order, id')->fetchAll();
        $staff = ['management' => [], 'departments' => [], 'teachers' => [], 'itcubeHead' => '', 'itcube' => []];
        foreach ($staffRows as $row) {
            $photo = $row['photo_path'];
            switch ($row['category']) {
                case 'teachers':
                    $staff['teachers'][] = ['n' => $row['full_name'], 'cat' => $row['qualification'], 'subj' => $row['position'], 'photo' => $photo];
                    break;
                case 'management':
                    $staff['management'][] = ['name' => $row['full_name'], 'role' => $row['position'], 'room' => $row['room'], 'photo' => $photo];
                    break;
                case 'departments':
                    $staff['departments'][] = ['name' => $row['full_name'], 'head' => $row['department_head'], 'room' => $row['room'], 'spec' => $row['position'], 'photo' => $photo];
                    break;
                case 'itcube':
                    if ($row['is_head']) {
                        $staff['itcubeHead'] = $row['full_name'];
                        $staff['itcubeHeadPhoto'] = $photo;
                    } else {
                        $staff['itcube'][] = ['name' => $row['full_name'], 'subj' => $row['position'], 'photo' => $photo];
                    }
                    break;
            }
        }
        $data['STAFF'] = $staff;

        $tableStmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $tableStmt->execute(['external_posts']);
        $hasExternalPosts = (bool)$tableStmt->fetchColumn();
        $hasSyncSources = false;
        if ($hasExternalPosts) {
            $tableStmt->execute(['sync_sources']);
            $hasSyncSources = (bool)$tableStmt->fetchColumn();
        }

        if ($hasExternalPosts) {
            $sourceJoin = $hasSyncSources ? ' LEFT JOIN sync_sources ss ON ss.id = ep.source_id' : '';
            $sourceFields = $hasSyncSources ? 'ss.name AS source_name, ss.channel_url AS source_url' : 'NULL AS source_name, NULL AS source_url';
            $newsRows = $pdo->query(
                "SELECT news.*, ep.original_url, ep.published_at AS external_published_at, {$sourceFields} FROM news "
                . "LEFT JOIN external_posts ep ON ep.id = (SELECT linked.id FROM external_posts linked WHERE linked.local_type = 'news' AND linked.local_id = news.id ORDER BY linked.id ASC LIMIT 1){$sourceJoin} "
                . "WHERE news.status = 'published' ORDER BY news.published_at DESC, news.id DESC"
            )->fetchAll();
        } else {
            $newsRows = $pdo->query("SELECT * FROM news WHERE status = 'published' ORDER BY published_at DESC, id DESC")->fetchAll();
        }
        $data['NEWS'] = \array_map(static function ($row) use ($hasExternalPosts) {
            $images = NewsImages::fromRow($row);
            $item = [
                'id' => (int)$row['id'],
                'tag' => $row['category'],
                'date' => \DateTime::createFromFormat('Y-m-d', $row['published_at'])->format('d.m.Y'),
                'title' => $row['title'],
                'text' => $row['summary'],
                'details' => $row['content'] ?? '',
                'image' => $images[0] ?? '',
                'images' => $images,
            ];
            if ($hasExternalPosts) {
                $item += [
                    'source_name' => $row['source_name'],
                    'source_url' => $row['source_url'],
                    'original_url' => $row['original_url'],
                    'published_at' => $row['external_published_at']
                        ? (new \DateTime($row['external_published_at']))->format(\DateTime::ATOM)
                        : null,
                ];
            }
            return $item;
        }, $newsRows);

        $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        $mapEvent = static function ($row) use ($months, $hasExternalPosts) {
            $date = new \DateTime($row['event_date']);
            $item = [
                'id' => (int)$row['id'],
                'title' => $row['title'],
                'description' => $row['description'] ?? '',
                'd' => $date->format('d'),
                'm' => $months[(int)$date->format('n')],
                'time' => $row['event_time'] ? \substr($row['event_time'], 0, 5) : '',
                'place' => $row['place'],
                'image' => $row['image_path'],
                'room_key' => $row['room_key'],
            ];
            if ($hasExternalPosts) {
                $item += [
                    'source_name' => $row['source_name'],
                    'source_url' => $row['source_url'],
                    'original_url' => $row['original_url'],
                    'event_end_date' => $row['event_end_date'],
                    'event_status' => $row['event_status'],
                    'cost' => $row['cost'],
                    'participation' => $row['participation'],
                    'date' => $date->format('Y-m-d'),
                ];
            }
            return $item;
        };
        if ($hasExternalPosts) {
            $sourceJoin = $hasSyncSources ? ' LEFT JOIN sync_sources ss ON ss.id = ep.source_id' : '';
            $sourceFields = $hasSyncSources ? 'ss.name AS source_name, ss.channel_url AS source_url' : 'NULL AS source_name, NULL AS source_url';
            $eventSelect = "SELECT e.*, ep.original_url, ep.event_end_date, ep.event_status, ep.cost, ep.participation, {$sourceFields} "
                . "FROM events e LEFT JOIN external_posts ep ON ep.id = (SELECT linked.id FROM external_posts linked WHERE linked.local_type = 'events' AND linked.local_id = e.id ORDER BY linked.id ASC LIMIT 1){$sourceJoin} ";
            $eventRows = $pdo->query(
                $eventSelect . "WHERE e.status = 'published' "
                . "AND (ep.id IS NULL OR ep.event_status IS NULL OR ep.event_status <> 'cancelled') "
                . "AND COALESCE(ep.event_end_date, e.event_date) >= CURDATE() "
                . "ORDER BY e.event_date ASC, e.event_time ASC, e.id ASC"
            )->fetchAll();
            $archiveRows = $pdo->query(
                $eventSelect . "WHERE e.status = 'published' AND "
                . "((ep.id IS NOT NULL AND ep.event_status = 'cancelled') OR COALESCE(ep.event_end_date, e.event_date) < CURDATE()) "
                . "ORDER BY e.event_date DESC, e.event_time DESC, e.id DESC"
            )->fetchAll();
        } else {
            $eventRows = $pdo->query("SELECT * FROM events WHERE status = 'published' AND event_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) ORDER BY event_date, event_time, id")->fetchAll();
            $archiveRows = [];
        }
        $data['EVENTS'] = \array_map($mapEvent, $eventRows);
        $data['EVENTS_ARCHIVE'] = \array_map($mapEvent, $archiveRows);

        $floors = $pdo->query('SELECT * FROM floors ORDER BY sort_order, id')->fetchAll();
        $byFloor = static function (string $query) use ($pdo): array {
            $result = [];
            foreach ($pdo->query($query) as $row) {
                $result[$row['floor_id']][] = $row;
            }
            return $result;
        };
        $rooms = $byFloor('SELECT * FROM rooms ORDER BY floor_id, sort_order, id');
        $nodes = $byFloor('SELECT * FROM route_nodes ORDER BY floor_id, id');
        $edges = $byFloor('SELECT n.floor_id, e.node_a, e.node_b FROM route_edges e JOIN route_nodes n ON n.id = e.node_a ORDER BY n.floor_id, e.node_a, e.node_b');
        $data['FLOOR_PLANS'] = [];
        foreach ($floors as $floor) {
            $data['FLOOR_PLANS'][] = [
                'key' => $floor['floor_key'],
                'btn' => $floor['button_label'],
                'short' => $floor['short_title'],
                'title' => $floor['title'],
                'underlay_path' => $floor['underlay_path'],
                'underlay_opacity' => (float)$floor['underlay_opacity'],
                'underlay_scale' => (float)$floor['underlay_scale'],
                'rooms' => \array_map(static fn(array $room) => [
                    'id' => $room['room_key'], 'name' => $room['name'], 'type' => $room['type'],
                    'x' => (int)$room['x'], 'y' => (int)$room['y'], 'w' => (int)$room['w'], 'h' => (int)$room['h'],
                ], $rooms[$floor['id']] ?? []),
                'route_nodes' => \array_map(static fn(array $node) => [
                    'id' => (int)$node['id'], 'floor_id' => (int)$node['floor_id'],
                    'x' => (int)$node['x'], 'y' => (int)$node['y'],
                    'kind' => $node['kind'], 'room_key' => $node['room_key'],
                ], $nodes[$floor['id']] ?? []),
                'route_edges' => \array_map(static fn(array $edge) => [
                    'node_a' => (int)$edge['node_a'], 'node_b' => (int)$edge['node_b'],
                ], $edges[$floor['id']] ?? []),
            ];
        }

        $groups = $pdo->query('SELECT * FROM `groups` ORDER BY course, code')->fetchAll();
        $groupMap = [];
        $data['SCHEDULE_FULL'] = ['groups' => [], 'lessons' => []];
        foreach ($groups as $group) {
            $groupMap[(int)$group['id']] = $group['code'];
            $data['SCHEDULE_FULL']['groups'][] = ['id' => (int)$group['id'], 'code' => $group['code'], 'course' => (int)$group['course'], 'curator' => $group['curator']];
        }
        $lessons = $pdo->query('SELECT * FROM lessons ORDER BY group_id, day_of_week, pair_number')->fetchAll();
        foreach ($lessons as $lesson) {
            $data['SCHEDULE_FULL']['lessons'][] = [
                'id' => (int)$lesson['id'],
                'g' => $groupMap[(int)$lesson['group_id']],
                'day' => (int)$lesson['day_of_week'] - 1,
                'pair' => (int)$lesson['pair_number'],
                'room' => $lesson['room'],
                'subj' => $lesson['subject'],
                'teacher' => $lesson['teacher'],
                'cancelled' => (bool)$lesson['is_cancelled'],
            ];
        }

        $practiceRows = $pdo->query(
            'SELECT b.*, g.code AS group_code, g.course FROM practice_blocks b '
            . 'JOIN `groups` g ON g.id = b.group_id WHERE b.is_active = 1 ORDER BY b.sort_order, b.id'
        )->fetchAll();
        $practiceLessonRows = $pdo->query(
            'SELECT l.block_id, l.lesson_date, l.pair_number, l.room FROM practice_lessons l '
            . 'JOIN practice_blocks b ON b.id = l.block_id WHERE b.is_active = 1 '
            . 'ORDER BY l.block_id, l.lesson_date, l.pair_number, l.id'
        )->fetchAll();
        $practiceLessons = [];
        foreach ($practiceLessonRows as $lesson) {
            $practiceLessons[(int)$lesson['block_id']][] = [
                'date' => $lesson['lesson_date'],
                'pair' => (int)$lesson['pair_number'],
                'room' => $lesson['room'],
            ];
        }
        $data['PRACTICE'] = [];
        foreach ($practiceRows as $row) {
            $data['PRACTICE'][] = [
                'id' => (int)$row['id'],
                'group' => $row['group_code'],
                'course' => (int)$row['course'],
                'module' => $row['module'],
                'specialty' => $row['specialty'],
                'subgroup' => $row['subgroup'],
                'teacher' => $row['teacher'],
                'date_start' => $row['date_start'],
                'date_end' => $row['date_end'],
                'lessons' => $practiceLessons[(int)$row['id']] ?? [],
            ];
        }

        $itcubeRows = $pdo->query('SELECT day_of_week, start_time, end_time, room, subject, teacher, group_name FROM itcube_lessons ORDER BY day_of_week, start_time, sort_order')->fetchAll();
        $data['ITCUBE'] = \array_map(static fn ($row) => [
            'd' => (int)$row['day_of_week'] - 1,
            's' => \substr($row['start_time'], 0, 5),
            'e' => \substr($row['end_time'], 0, 5),
            'r' => $row['room'],
            'subj' => $row['subject'],
            't' => $row['teacher'],
            'g' => $row['group_name'],
        ], $itcubeRows);

        $settings = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
        $data['META'] = [];
        foreach ($settings as $setting) {
            $data['META'][$setting['setting_key']] = $setting['setting_value'];
        }
        $data['ok'] = true;
        return $data;
    }
}
