<?php
declare(strict_types=1);

namespace Ktits\Services\Sync;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class PublicationSyncService
{
    private PublicationStoreInterface $store;
    private Classifier $classifier;
    private ?ImageStore $imageStore;
    private float $confidenceThreshold;

    public function __construct(
        PublicationStoreInterface $store,
        ?Classifier $classifier = null,
        ?ImageStore $imageStore = null,
        float $confidenceThreshold = 0.80
    ) {
        $this->store = $store;
        $this->classifier = $classifier ?? new Classifier();
        $this->imageStore = $imageStore;
        $this->confidenceThreshold = max(0.0, min(1.0, $confidenceThreshold));
    }

    public function ingest(
        int $sourceId,
        array $source,
        array $items,
        bool $dryRun = false,
        ?DateTimeImmutable $now = null
    ): array {
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'review' => 0, 'errors' => 0];
        $now ??= new DateTimeImmutable('now');

        foreach ($items as $item) {
            if (!is_array($item)) {
                $stats['errors']++;
                $this->logError('classify', $sourceId, '-', 'InvalidNormalizedItem');
                continue;
            }
            $externalId = trim((string)($item['external_id'] ?? ''));
            if ($externalId === '') {
                $stats['errors']++;
                $this->logError('classify', $sourceId, '-', 'MissingExternalId');
                continue;
            }

            if (($item['operation'] ?? 'upsert') === 'delete') {
                try {
                    $result = $this->store->delete($sourceId, $externalId, $now, $dryRun);
                    $stats[$result['action']]++;
                } catch (Throwable $exception) {
                    $stats['errors']++;
                    $this->logError('delete', $sourceId, $externalId, $exception::class);
                }
                continue;
            }

            try {
                $parts = $this->classifier->classify($item, $now);
            } catch (Throwable $exception) {
                $stats['errors']++;
                $this->logError('classify', $sourceId, $externalId, $exception::class);
                continue;
            }

            $activeExternalKeys = [];
            $partFailed = false;
            foreach ($parts as $part) {
                $partIndex = (int)($part['part_index'] ?? 0);
                $activeExternalKeys[] = $externalId . '#' . $partIndex;
                try {
                    $result = $this->ingestPart($sourceId, $source, $item, $part, $now, $dryRun, $stats);
                    $stats[$result['action']]++;
                    if ($result['review']) {
                        $stats['review']++;
                    }
                } catch (Throwable $exception) {
                    $partFailed = true;
                    $stats['errors']++;
                    $this->logError('save_part', $sourceId, $externalId, $exception::class, $partIndex);
                }
            }
            if ($partFailed) {
                continue;
            }
            try {
                $reconciled = $this->store->reconcileParts(
                    $sourceId,
                    $externalId,
                    $activeExternalKeys,
                    $now,
                    $dryRun
                );
                if ($reconciled['action'] === 'updated') {
                    $stats['updated']++;
                }
            } catch (Throwable $exception) {
                $stats['errors']++;
                $this->logError('reconcile_parts', $sourceId, $externalId, $exception::class);
            }
        }
        return $stats;
    }

    private function ingestPart(
        int $sourceId,
        array $source,
        array $item,
        array $part,
        DateTimeImmutable $now,
        bool $dryRun,
        array &$stats
    ): array {
        $partIndex = (int)($part['part_index'] ?? 0);
        $externalKey = (string)$item['external_id'] . '#' . $partIndex;
        $attachments = is_array($item['attachments'] ?? null) ? $item['attachments'] : [];
        $contentHash = $this->contentHash($item, $attachments);
        $normalizedText = $this->normalizeText((string)($part['content'] ?? $item['text'] ?? ''));
        $normalizedHash = hash('sha256', $normalizedText);
        $existing = $this->store->findByKey($sourceId, $externalKey);

        if (
            $existing !== null
            && ($existing['deleted_at'] ?? null) === null
            && hash_equals((string)$existing['content_hash'], $contentHash)
        ) {
            return [
                'action' => 'skipped',
                'review' => ($existing['material_type'] ?? '') === 'review_required',
            ];
        }

        $duplicateOfId = null;
        $materialType = (string)$part['material_type'];
        $reason = (string)$part['classification_reason'];
        $originalUrl = isset($item['original_url']) && is_string($item['original_url'])
            ? trim($item['original_url'])
            : null;
        $exactDuplicate = $this->store->findExactDuplicate(
            $sourceId,
            $externalKey,
            $originalUrl !== '' ? $originalUrl : null,
            $contentHash,
            $normalizedText !== '' ? $normalizedHash : null
        );
        if ($exactDuplicate !== null) {
            $duplicateOfId = (int)$exactDuplicate['id'];
            $materialType = (string)$part['material_type'];
        } else {
            $probable = $this->findProbableDuplicate($sourceId, $externalKey, $part, $normalizedText);
            if ($probable !== null) {
                $duplicateOfId = (int)$probable['id'];
                $materialType = 'review_required';
                $reason = $this->appendReason(
                    $reason,
                    'Вероятный дубликат внешней публикации #' . $duplicateOfId
                        . '; требуется ручная проверка, автоматическое объединение не выполнено.'
                );
            }
        }

        $statusTargetId = null;
        $eventStatus = (string)($part['event_status'] ?? 'scheduled');
        if ($duplicateOfId === null && in_array($eventStatus, ['postponed', 'cancelled'], true)) {
            $matches = $this->matchingStatusEvents($sourceId, $externalKey, $part, $eventStatus);
            if (count($matches) === 1) {
                $statusTargetId = (int)$matches[0]['id'];
                $materialType = 'event';
                $reason = $this->appendReason($reason, 'Однозначно связано с ранее импортированным событием #' . $statusTargetId . '.');
            } elseif (count($matches) > 1) {
                $materialType = 'review_required';
                $reason = $this->appendReason(
                    $reason,
                    'Найдено несколько событий для переноса или отмены; автоматическое обновление не выполнено.'
                );
            }
        }

        if (in_array($materialType, ['news', 'event'], true)) {
            if ((float)$part['confidence'] < $this->confidenceThreshold) {
                $materialType = 'review_required';
                $reason = $this->appendReason($reason, 'Уверенность классификации ниже порога автоматической публикации.');
            } elseif ($materialType === 'event' && empty($part['event_date']) && $statusTargetId === null) {
                $materialType = 'review_required';
                $reason = $this->appendReason($reason, 'Событие без даты не может быть опубликовано автоматически.');
            }
        }

        $targetType = null;
        if ($duplicateOfId === null && $materialType !== 'review_required') {
            $targetType = $materialType === 'news' ? 'news' : 'events';
        }
        if ($statusTargetId !== null) {
            $targetType = 'events';
        }

        $previousImagePath = $this->existingImagePath($existing);
        $previousImageIdentity = $this->firstImageIdentity($this->existingAttachments($existing));
        $imageIdentity = $this->firstImageIdentity($attachments);
        $sameImage = $duplicateOfId === null
            && $imageIdentity !== null
            && $imageIdentity === $previousImageIdentity;
        $hadImage = $previousImageIdentity !== null || $previousImagePath !== null;
        $imagePath = $sameImage ? $previousImagePath : ($hadImage ? '' : null);
        $lastError = null;
        $shouldLoadImage = $imageIdentity !== null && (!$sameImage || $imagePath === null);
        if (!$dryRun && $duplicateOfId === null && $this->imageStore !== null && $shouldLoadImage) {
            try {
                $imagePath = $this->imageStore->storeFirstImage($attachments, $source);
                if ($imagePath === null && $hadImage) {
                    $imagePath = '';
                }
            } catch (Throwable $exception) {
                $imagePath = $hadImage ? '' : null;
                $lastError = 'Изображение не импортировано: ' . $exception->getMessage();
                $stats['errors']++;
                $this->logError('store_image', $sourceId, (string)$item['external_id'], $exception::class, $partIndex);
            }
        }
        if ($imagePath !== null && $imagePath !== '') {
            $imageIndex = $this->firstImageIndex($attachments);
            if ($imageIndex !== null) {
                $attachments[$imageIndex]['image_path'] = $imagePath;
            }
        }

        $record = [
            'source_id' => $sourceId,
            'external_id' => (string)$item['external_id'],
            'external_key' => $externalKey,
            'original_url' => $originalUrl !== '' ? $originalUrl : null,
            'title' => (string)($part['title'] ?? ''),
            'summary' => (string)($part['summary'] ?? ''),
            'content' => (string)($part['content'] ?? ''),
            'published_at' => $this->nullableScalar($item['published_at'] ?? null),
            'attachments' => $attachments,
            'material_type' => $materialType,
            'confidence' => (float)($part['confidence'] ?? 0.0),
            'classification_reason' => $reason,
            'event_date' => $this->nullableScalar($part['event_date'] ?? null),
            'event_end_date' => $this->nullableScalar($part['event_end_date'] ?? null),
            'event_time' => $this->nullableScalar($part['event_time'] ?? null),
            'place' => $this->nullableScalar($part['place'] ?? null),
            'participation' => $this->nullableScalar($part['participation'] ?? null),
            'cost' => $this->nullableScalar($part['cost'] ?? null),
            'event_status' => in_array($eventStatus, ['scheduled', 'postponed', 'cancelled', 'completed'], true)
                ? $eventStatus
                : 'scheduled',
            'raw' => $item['raw'] ?? null,
            'content_hash' => $contentHash,
            'normalized_hash' => $normalizedHash,
            'duplicate_of_id' => $duplicateOfId,
            'last_error' => $lastError !== null ? substr($lastError, 0, 2000) : null,
            'processed_at' => $now->format('Y-m-d H:i:s'),
            'target_type' => $targetType,
            'image_path' => $imagePath,
            'status_target_id' => $statusTargetId,
        ];
        return $this->store->save($record, $dryRun);
    }

    private function findProbableDuplicate(
        int $sourceId,
        string $externalKey,
        array $part,
        string $normalizedText
    ): ?array {
        $title = $this->normalizeTitle((string)($part['title'] ?? ''));
        if ($title === '') {
            return null;
        }
        $date = $part['event_date'] ?? null;
        $place = $this->normalizePlace($part['place'] ?? null);
        foreach ($this->store->findDuplicateCandidates($sourceId, $externalKey) as $candidate) {
            if ($this->normalizeTitle((string)($candidate['title'] ?? '')) !== $title) {
                continue;
            }
            $candidateDate = $candidate['event_date'] ?? null;
            if ($date !== null && $candidateDate !== null && $date !== $candidateDate) {
                continue;
            }
            $sameDate = $date !== null && $candidateDate !== null && $date === $candidateDate;
            $candidatePlace = $this->normalizePlace($candidate['place'] ?? null);
            $samePlace = $place !== '' && $candidatePlace !== '' && $place === $candidatePlace;
            $similarity = $this->textSimilarity(
                $normalizedText,
                $this->normalizeText((string)($candidate['content'] ?? ''))
            );
            if ($sameDate || $samePlace || $similarity >= 0.80) {
                return $candidate;
            }
        }
        return null;
    }

    private function matchingStatusEvents(
        int $sourceId,
        string $externalKey,
        array $part,
        string $eventStatus
    ): array {
        $title = $this->normalizeTitle((string)($part['title'] ?? ''));
        if ($title === '') {
            return [];
        }
        $place = $this->normalizePlace($part['place'] ?? null);
        $date = $part['event_date'] ?? null;
        $matches = [];
        foreach ($this->store->findImportedEvents($sourceId, $externalKey) as $candidate) {
            if ($this->normalizeTitle((string)($candidate['title'] ?? '')) !== $title) {
                continue;
            }
            $candidatePlace = $this->normalizePlace($candidate['place'] ?? null);
            if ($place !== '' && $candidatePlace !== '' && $place !== $candidatePlace) {
                continue;
            }
            if (
                $eventStatus === 'cancelled'
                && $date !== null
                && ($candidate['event_date'] ?? null) !== null
                && $candidate['event_date'] !== $date
            ) {
                continue;
            }
            $matches[] = $candidate;
        }
        return $matches;
    }

    private function contentHash(array $item, array $attachments): string
    {
        return hash('sha256', (string)json_encode([
            'text' => (string)($item['text'] ?? ''),
            'published_at' => $item['published_at'] ?? null,
            'original_url' => $item['original_url'] ?? null,
            'attachments' => $attachments,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        $text = $this->lower(str_replace('ё', 'е', str_replace('Ё', 'Е', $text)));
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    private function normalizeTitle(string $title): string
    {
        $title = $this->normalizeText($title);
        $title = (string)preg_replace('~https?://\S+~iu', ' ', $title);
        $title = (string)preg_replace(
            '/\b(?:\d{1,2}\s+(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?:\s+\d{4})?|\d{1,2}[.]\d{1,2}(?:[.]\d{4})?|\d{1,2}:\d{2})\b/iu',
            ' ',
            $title
        );
        $title = (string)preg_replace(
            '/\b(?:перен(?:ос|ес)\w*|отмен\w*|не\s+состоится|приглаша\w*|приглашени\w*|анонс)\b/iu',
            ' ',
            $title
        );
        $title = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title);
        $title = (string)preg_replace('/\b(?:на|в|во|с|по|состоится|пройдет|пройдёт)\b/iu', ' ', $title);
        return trim((string)preg_replace('/\s+/u', ' ', $title));
    }

    private function normalizePlace($place): string
    {
        if (!is_string($place) || trim($place) === '') {
            return '';
        }
        $place = $this->normalizeText($place);
        $place = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $place);
        return trim((string)preg_replace('/\s+/u', ' ', $place));
    }

    private function textSimilarity(string $left, string $right): float
    {
        if ($left === '' || $right === '') {
            return 0.0;
        }
        if ($left === $right) {
            return 1.0;
        }
        similar_text($left, $right, $percentage);
        $sequenceSimilarity = $percentage / 100;
        $leftTokens = array_unique(preg_split('/\s+/u', $left, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $rightTokens = array_unique(preg_split('/\s+/u', $right, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $intersection = count(array_intersect($leftTokens, $rightTokens));
        $union = count(array_unique(array_merge($leftTokens, $rightTokens)));
        $jaccard = $union > 0 ? $intersection / $union : 0.0;
        return max($sequenceSimilarity, $jaccard);
    }

    private function existingImagePath(?array $existing): ?string
    {
        foreach ($this->existingAttachments($existing) as $attachment) {
            if (is_array($attachment) && isset($attachment['image_path']) && is_string($attachment['image_path'])) {
                return $attachment['image_path'] !== '' ? $attachment['image_path'] : null;
            }
        }
        return null;
    }

    private function existingAttachments(?array $existing): array
    {
        if ($existing === null) {
            return [];
        }
        $attachments = $existing['attachments'] ?? ($existing['attachments_json'] ?? []);
        if (is_string($attachments)) {
            $attachments = json_decode($attachments, true);
        }
        return is_array($attachments) ? $attachments : [];
    }

    private function firstImageIdentity(array $attachments): ?string
    {
        $index = $this->firstImageIndex($attachments);
        if ($index === null) {
            return null;
        }
        $attachment = $attachments[$index];
        $fileId = isset($attachment['file_id']) && is_scalar($attachment['file_id'])
            ? (string)$attachment['file_id']
            : null;
        $url = isset($attachment['url']) && is_string($attachment['url'])
            ? trim($attachment['url'])
            : null;
        return json_encode(
            ['file_id' => $fileId, 'url' => $url],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
    }

    private function firstImageIndex(array $attachments): ?int
    {
        foreach ($attachments as $index => $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $type = strtolower((string)($attachment['type'] ?? ''));
            $mime = strtolower((string)($attachment['mime'] ?? ''));
            if (in_array($type, ['image', 'photo'], true) || str_starts_with($mime, 'image/')) {
                return (int)$index;
            }
        }
        return null;
    }

    private function nullableScalar($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_scalar($value)) {
            throw new RuntimeException('Нормализованное поле должно быть скалярным или null.');
        }
        return (string)$value;
    }

    private function appendReason(string $reason, string $additional): string
    {
        return trim($reason . ' ' . $additional);
    }

    private function logError(
        string $operation,
        int $sourceId,
        string $externalId,
        string $error,
        ?int $partIndex = null
    ): void {
        $externalId = substr((string)preg_replace('/[^A-Za-z0-9_.:-]/', '?', $externalId), 0, 191);
        error_log(sprintf(
            '[sync] operation=%s source_id=%d external_id=%s part_index=%s error=%s',
            $operation,
            $sourceId,
            $externalId,
            $partIndex === null ? '-' : (string)$partIndex,
            $error
        ));
    }

    private function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
