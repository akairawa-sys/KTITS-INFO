<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;

final class Classifier
{
    private const MONTHS = [
        'января' => 1,
        'февраля' => 2,
        'марта' => 3,
        'апреля' => 4,
        'мая' => 5,
        'июня' => 6,
        'июля' => 7,
        'августа' => 8,
        'сентября' => 9,
        'октября' => 10,
        'ноября' => 11,
        'декабря' => 12,
    ];

    public function classify(array $item, DateTimeImmutable $now): array
    {
        $text = html_entity_decode((string)($item['text'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(str_replace(["\r\n", "\r"], "\n", strip_tags($text)));
        if ($text === '') {
            $hasAttachments = !empty($item['attachments']) && is_array($item['attachments']);
            return [$this->part(
                0,
                '',
                '',
                '',
                'review_required',
                $hasAttachments ? 0.45 : 0.25,
                $hasAttachments
                    ? 'Текст отсутствует; вложение требует ручной проверки.'
                    : 'Текст отсутствует; классифицировать материал невозможно.'
            )];
        }

        $parts = [];
        foreach ($this->splitParts($text) as $index => $content) {
            $parts[] = $this->classifyPart($content, $now, $index);
        }
        return $parts;
    }

    private function classifyPart(string $content, DateTimeImmutable $now, int $index): array
    {
        $lower = $this->lower($content);
        $temporal = $this->temporal($content, $now);
        $start = $temporal['start'];
        $end = $temporal['end'];
        $time = $temporal['time'];
        $hasDate = $start !== null || $end !== null;
        $today = $now->format('Y-m-d');
        $latestDate = $end ?? $start;
        $isPast = $latestDate !== null && $latestDate < $today;
        $isFuture = $latestDate !== null && $latestDate > $today;
        $isRange = $start !== null && $end !== null && $start !== $end;
        $isActiveRange = $isRange && $start <= $today && $end >= $today;

        $isReport = $this->matches(
            $lower,
            '/\b(?:состоял(?:ся|ась|ось)|прош(?:ёл|ел|ла|ло)|прошедш\w*|итоги|отч[ёе]т|подвели\s+итоги|приняли\s+участие|посетили|награжден\w*)\b/u'
        );
        $isInvitation = $this->matches(
            $lower,
            '/\b(?:приглаша\w*|приглашени\w*|жд[ёе]м|состоится|пройд[ёе]т|начн[ёе]тся|откроется|записаться|регистраци\w*|примите\s+участие|принять\s+участие)\b/u'
        );
        $hasEventSubject = $this->matches(
            $lower,
            '/\b(?:мероприяти\w*|встреч\w*|концерт\w*|выставк\w*|конференци\w*|семинар\w*|мастер[-\s]класс\w*|олимпиад\w*|соревновани\w*|лекци\w*|форум\w*|экскурси\w*|собрани\w*|фестивал\w*|спектакл\w*|день\s+открытых\s+дверей)\b/u'
        );
        $isExhibition = $this->matches($lower, '/\bвыставк\w*/u');
        $isDeadline = $this->matches(
            $lower,
            '/\b(?:дедлайн|срок\s+(?:подачи|при[ёе]ма)|подать\s+(?:заявк\w*|документ\w*)|при[ёе]м\s+(?:заявок|документов))\b/u'
        );
        $isCancelled = $this->matches($lower, '/\b(?:отмен\w*|не\s+состоится)\b/u');
        $isPostponed = $this->matches($lower, '/\bперен(?:ос|ес)\w*/u');

        $place = $this->extractPlace($content);
        $participation = $this->extractParticipation($content);
        $cost = $this->extractCost($content);
        $hasParticipation = $participation !== null || $isInvitation;

        if ($isReport) {
            $type = 'news';
            $confidence = 0.92;
            $reason = 'Есть отчётная лексика и описание уже произошедшего события.';
        } elseif ($isDeadline && !$hasEventSubject && !$hasParticipation) {
            $type = 'news';
            $confidence = 0.84;
            $reason = 'Это информационный дедлайн без события и участия в нём, поэтому анонс не создан.';
        } elseif ($isInvitation && !$hasDate) {
            $type = 'review_required';
            $confidence = 0.58;
            $reason = 'Есть приглашение, но не указана дата; анонс неполный и требует проверки.';
        } elseif (
            $hasDate
            && ($hasEventSubject || $isInvitation)
            && ($isFuture || $isPast || $isActiveRange || $latestDate === $today || $time !== null)
        ) {
            $type = 'event';
            $confidence = min(0.97, 0.57
                + ($isInvitation ? 0.14 : 0.0)
                + ($hasDate ? 0.10 : 0.0)
                + ($time !== null ? 0.06 : 0.0)
                + ($place !== null ? 0.05 : 0.0)
                + ($isRange ? 0.05 : 0.0));
            $reason = $this->eventReason($isInvitation, $isPast, $isActiveRange, $time !== null, $place !== null);
        } elseif ($hasDate) {
            $type = 'news';
            $confidence = 0.68;
            $reason = 'Дата носит информационный характер; признаков самостоятельного события недостаточно.';
        } else {
            $type = 'review_required';
            $confidence = 0.42;
            $reason = 'Не найдено достаточно признаков новости или анонса; требуется ручная проверка.';
        }

        $status = $isPast ? 'completed' : 'scheduled';
        if ($isCancelled) {
            $status = 'cancelled';
        } elseif ($isPostponed) {
            $status = 'postponed';
        }

        return $this->part(
            $index,
            $this->title($content),
            $this->summary($content),
            $content,
            $type,
            $confidence,
            $reason,
            $start,
            $end,
            $time,
            $place,
            $participation,
            $cost,
            $status
        );
    }

    private function part(
        int $index,
        string $title,
        string $summary,
        string $content,
        string $type,
        float $confidence,
        string $reason,
        ?string $start = null,
        ?string $end = null,
        ?string $time = null,
        ?string $place = null,
        ?string $participation = null,
        ?string $cost = null,
        string $status = 'scheduled'
    ): array {
        return [
            'part_index' => $index,
            'title' => $title,
            'summary' => $summary,
            'content' => $content,
            'material_type' => $type,
            'confidence' => max(0.0, min(1.0, $confidence)),
            'classification_reason' => $reason,
            'event_date' => $start,
            'event_end_date' => $end,
            'event_time' => $time,
            'place' => $place,
            'participation' => $participation,
            'cost' => $cost,
            'event_status' => $status,
        ];
    }

    private function splitParts(string $text): array
    {
        $lines = preg_split('/\n/u', $text) ?: [$text];
        $candidates = [];
        foreach ($lines as $lineNumber => $line) {
            if (trim($line) === '') {
                continue;
            }
            $temporal = $this->temporal($line, new DateTimeImmutable('2000-01-01 00:00:00'));
            if (($temporal['start'] !== null || $temporal['end'] !== null) && $temporal['time'] !== null) {
                $candidates[] = $lineNumber;
            }
        }
        if (count($candidates) < 2) {
            return [$text];
        }

        $parts = [];
        $candidateSet = array_fill_keys($candidates, true);
        $current = null;
        foreach ($lines as $lineNumber => $line) {
            if (isset($candidateSet[$lineNumber])) {
                if ($current !== null && trim($current) !== '') {
                    $parts[] = trim($current);
                }
                $current = trim($line);
            } elseif ($current !== null) {
                $current .= "\n" . $line;
            }
        }
        if ($current !== null && trim($current) !== '') {
            $parts[] = trim($current);
        }
        return count($parts) >= 2 ? $parts : [$text];
    }

    private function temporal(string $text, DateTimeImmutable $now): array
    {
        $monthPattern = '(января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)';
        $start = null;
        $end = null;

        if (preg_match(
            '/\bс\s+(\d{1,2})\s+' . $monthPattern . '(?:\s+(\d{4}))?\s+по\s+(\d{1,2})\s+' . $monthPattern . '(?:\s+(\d{4}))?/iu',
            $text,
            $match
        )) {
            $start = $this->russianDate($match[1], $match[2], $match[3] ?: null, $now);
            $end = $this->russianDate($match[4], $match[5], $match[6] ?: null, $now);
        } elseif (preg_match(
            '/\bс\s+(\d{1,2})\s+по\s+(\d{1,2})\s+' . $monthPattern . '(?:\s+(\d{4}))?/iu',
            $text,
            $match
        )) {
            $start = $this->russianDate($match[1], $match[3], $match[4] ?? null, $now);
            $end = $this->russianDate($match[2], $match[3], $match[4] ?? null, $now);
        } elseif (preg_match(
            '/\b(\d{1,2})\s*[-–—]\s*(\d{1,2})\s+' . $monthPattern . '(?:\s+(\d{4}))?/iu',
            $text,
            $match
        )) {
            $start = $this->russianDate($match[1], $match[3], $match[4] ?: null, $now);
            $end = $this->russianDate($match[2], $match[3], $match[4] ?: null, $now);
        }

        $dates = [];
        if (preg_match_all(
            '/(?<!\d)(\d{1,2})\s+' . $monthPattern . '(?:\s+(\d{4}))?(?!\d)/iu',
            $text,
            $matches,
            PREG_SET_ORDER
        )) {
            foreach ($matches as $match) {
                $date = $this->russianDate($match[1], $match[2], $match[3] ?? null, $now);
                if ($date !== null) {
                    $dates[] = $date;
                }
            }
        }
        if (preg_match_all(
            '/(?<!\d)(\d{1,2})[.](\d{1,2})(?:[.](\d{4}))?(?!\d)/u',
            $text,
            $matches,
            PREG_SET_ORDER
        )) {
            foreach ($matches as $match) {
                $date = $this->numericDate($match[1], $match[2], $match[3] ?? null, $now);
                if ($date !== null) {
                    $dates[] = $date;
                }
            }
        }

        if ($start === null && $dates !== []) {
            $start = $dates[0];
        }
        if ($start !== null && $end !== null && $end < $start) {
            $endDate = new DateTimeImmutable($end);
            $end = $endDate->modify('+1 year')->format('Y-m-d');
        }

        if (preg_match('/\bдо\s+(\d{1,2})\s+' . $monthPattern . '(?:\s+(\d{4}))?/iu', $text, $match)) {
            $deadline = $this->russianDate($match[1], $match[2], $match[3] ?? null, $now);
            if ($deadline !== null) {
                if ($start === $deadline && $end === null) {
                    $start = null;
                }
                $end = $deadline;
            }
        }

        if ($start === null && $end === null) {
            if (preg_match('/\b(?:сегодня|завтра|вчера)\b/iu', $text, $match)) {
                $modifier = match ($this->lower($match[0])) {
                    'завтра' => '+1 day',
                    'вчера' => '-1 day',
                    default => '+0 days',
                };
                $start = $now->modify($modifier)->format('Y-m-d');
            }
        }

        $time = null;
        if (preg_match('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/u', $text, $match)) {
            $time = sprintf('%02d:%02d', (int)$match[1], (int)$match[2]);
        }

        return ['start' => $start, 'end' => $end, 'time' => $time];
    }

    private function russianDate(string $day, string $month, ?string $year, DateTimeImmutable $now): ?string
    {
        $monthNumber = self::MONTHS[$this->lower($month)] ?? null;
        if ($monthNumber === null) {
            return null;
        }
        return $this->validDate((int)$day, $monthNumber, $year !== null && $year !== '' ? (int)$year : (int)$now->format('Y'), $now);
    }

    private function numericDate(string $day, string $month, ?string $year, DateTimeImmutable $now): ?string
    {
        return $this->validDate(
            (int)$day,
            (int)$month,
            $year !== null && $year !== '' ? (int)$year : (int)$now->format('Y'),
            $now
        );
    }

    private function validDate(int $day, int $month, int $year, DateTimeImmutable $now): ?string
    {
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        return $now->setDate($year, $month, $day)->format('Y-m-d');
    }

    private function eventReason(
        bool $invitation,
        bool $past,
        bool $activeRange,
        bool $hasTime,
        bool $hasPlace
    ): string {
        if ($activeRange) {
            $reason = 'Диапазон дат включает текущую дату; действующее событие остаётся анонсом.';
        } elseif ($past) {
            $reason = 'Это анонс с прошедшей датой; событие сохранено со статусом completed.';
        } elseif ($invitation) {
            $reason = 'Сочетание приглашения и наступающей даты указывает на анонс события.';
        } else {
            $reason = 'Тип события и его временная направленность указывают на анонс.';
        }
        $details = [];
        if ($hasTime) {
            $details[] = 'указано время';
        }
        if ($hasPlace) {
            $details[] = 'указано место';
        }
        return $reason . ($details !== [] ? ' Дополнительно ' . implode(' и ', $details) . '.' : '');
    }

    private function extractPlace(string $text): ?string
    {
        if (preg_match('/\b(?:место(?:\s+проведения)?|адрес|где)\s*[:\-]\s*([^\n.!?]+)/iu', $text, $match)) {
            return trim($match[1]);
        }
        if (preg_match('/\bпо\s+адресу\s*[:\-]?\s*([^\n.!?]+)/iu', $text, $match)) {
            return trim($match[1]);
        }
        return null;
    }

    private function extractParticipation(string $text): ?string
    {
        if (preg_match('/\b(?:регистрация|запись)\s*[:\-]?\s*(https?:\/\/[^\s]+)/iu', $text, $match)) {
            return 'Регистрация: ' . trim($match[1], " \t\n\r\0\x0B.,;");
        }
        if (preg_match('/\b(?:предварительная\s+запись|регистрация|запись\s+на\s+участие|участие\s+по\s+регистрации|вход\s+свободный)\b[^\n.!?]*/iu', $text, $match)) {
            return trim($match[0], " \t\n\r\0\x0B,;");
        }
        return null;
    }

    private function extractCost(string $text): ?string
    {
        if (preg_match('/\b(?:стоимость(?:\s+участия)?\s*[:\-]?\s*[^\n.!?]+|бесплатно|вход\s+свободный|\d+\s*(?:руб(?:лей|ля|\.|)|₽))/iu', $text, $match)) {
            return trim($match[0], " \t\n\r\0\x0B,;");
        }
        return null;
    }

    private function title(string $content): string
    {
        $lines = preg_split('/\n/u', $content) ?: [$content];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^[#\p{L}\d_ ,]+$/u', $line) && str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^(?:всем\s+привет|дорогие\s+друзья|уважаемые\s+коллеги)[!,. ]*$/iu', $line)) {
                continue;
            }
            if (str_contains($line, '—')) {
                [$prefix, $title] = explode('—', $line, 2);
                if ($this->hasDateOrTime($prefix) && trim($title) !== '') {
                    $line = trim($title);
                }
            }
            $sentences = preg_split('/(?<=[.!?])\s+/u', $line) ?: [$line];
            $title = trim($sentences[0]);
            if ($title !== '' && !$this->isOnlyTemporal($title)) {
                return $this->truncate($title, 140);
            }
        }
        return '';
    }

    private function summary(string $content): string
    {
        $summary = trim((string)preg_replace('/\s+/u', ' ', $content));
        return $this->truncate($summary, 240);
    }

    private function hasDateOrTime(string $text): bool
    {
        return (bool)preg_match('/(?:\d{1,2}\s+(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)|\d{1,2}[.]\d{1,2}|\d{1,2}:\d{2}|сегодня|завтра|вчера)/iu', $text);
    }

    private function isOnlyTemporal(string $text): bool
    {
        $withoutTemporal = preg_replace('/(?:\d{1,2}\s+(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?:\s+\d{4})?|\d{1,2}[.]\d{1,2}(?:[.]\d{4})?|\d{1,2}:\d{2}|сегодня|завтра|вчера|\bв\b)/iu', '', $text);
        return trim((string)$withoutTemporal, " \t\n\r.,:;!?—-") === '';
    }

    private function truncate(string $text, int $length): string
    {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') <= $length) {
                return $text;
            }
            return rtrim(mb_substr($text, 0, $length - 1, 'UTF-8')) . '…';
        }
        return strlen($text) <= $length ? $text : substr($text, 0, $length);
    }

    private function matches(string $text, string $pattern): bool
    {
        return preg_match($pattern, $text) === 1;
    }

    private function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
