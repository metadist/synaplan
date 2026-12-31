<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\File;
use App\Entity\PlatformInstance;
use App\Entity\User;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * One file version arriving for a watch. The same version again is already handled.
 */
final readonly class WatchUpload
{
    private const GRACE_SECONDS = 604800;

    public function __construct(
        private CloudWatchItemRepository $items,
        private LoopGuard $loops,
        private WatchLimits $limits,
        private QuietPeriod $quiet,
        private WatchedFileStore $store,
        private EntityManagerInterface $entityManager,
        private CloudWatchRepository $watches,
    ) {
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<int>            $instanceWatchIds
     *
     * @return array{item_id?: int, state: string, reason?: string|null}
     */
    public function receive(CloudWatch $watch, User $user, PlatformInstance $instance, array $fields, ?UploadedFile $upload, array $instanceWatchIds, int $now): array
    {
        $sourceId = $this->text($fields, 'id');
        $version = $this->text($fields, 'version');
        if ('' === $sourceId || '' === $version || strlen($sourceId) > 255 || strlen($version) > 255) {
            throw new CloudWatchException(400, 'A file id and version are required, each at most 255 characters.');
        }
        if (CloudWatch::KIND_FILE === $watch->getTargetKind() && $sourceId !== $watch->getTargetId()) {
            throw new CloudWatchException(422, 'This watch follows one file.');
        }
        $answer = $this->targetEvent($watch, $instance, $sourceId, $this->text($fields, 'event'), $now);
        if (null !== $answer) {
            return $answer;
        }
        if (CloudWatch::STATE_ACTIVE !== $watch->getState()) {
            throw new CloudWatchException(409, 'This watch is not running.');
        }
        $existing = $this->items->findVersion((int) $watch->getId(), $sourceId, $version);
        if ($existing instanceof CloudWatchItem) {
            return ['item_id' => (int) $existing->getId(), 'state' => 'already_handled'];
        }

        $name = $this->text($fields, 'name');
        if ('' === $name) {
            $name = $sourceId;
        }
        $loop = $this->loops->reason($watch, $sourceId, $name, '1' === $this->text($fields, 'own_write'), $now);
        if (null !== $loop) {
            return $this->skip($watch, $sourceId, $version, CloudWatchItem::REASON_OWN_WRITE === $loop || 'own_write' === $loop ? CloudWatchItem::REASON_OWN_WRITE : CloudWatchItem::REASON_LANGUAGE_SUFFIX);
        }
        if (!$this->limits->readable($name, true === ($watch->getFilter()['images'] ?? false))) {
            return $this->skip($watch, $sourceId, $version, CloudWatchItem::REASON_TYPE_NOT_READ);
        }
        $size = $upload instanceof UploadedFile ? (int) $upload->getSize() : 0;
        if ($size > WatchLimits::MAX_BYTES) {
            return $this->skip($watch, $sourceId, $version, CloudWatchItem::REASON_TOO_LARGE);
        }
        if (!$upload instanceof UploadedFile) {
            throw new CloudWatchException(400, 'The file itself is missing.');
        }
        $searchable = $watch->isSearchable() ? $this->store->searchableAlready($watch, $user, $instance, $sourceId, $version) : null;
        if ($searchable instanceof File) {
            return $this->alreadySearchable($watch, $searchable, $sourceId, $version, $now);
        }
        $claimed = $this->claim((int) $watch->getId(), $sourceId, $version, $now);
        if (!$claimed instanceof CloudWatchItem) {
            return ['state' => 'already_handled'];
        }

        $waiting = $this->overLimit($watch, $instanceWatchIds, $now);
        try {
            $stored = $watch->isSearchable()
                ? $this->store->searchable($watch, $user, $instance, $upload, $sourceId, $version, $name, $this->text($fields, 'path'), $instanceWatchIds)
                : $this->store->workingCopy($user, $instance, $upload, $sourceId, $version, $name);
        } catch (\Throwable $e) {
            $this->items->forget($claimed);
            throw $e;
        }
        $item = $claimed;
        if (null !== $stored) {
            $this->leaveOutPrevious($item, $now);
            $this->entityManager->refresh($item);
        }
        if (null === $stored || CloudWatchItem::STATE_SKIPPED === $item->getState()) {
            // The cloud sent this version late, or a newer one was stored while this one was.
            $this->store->dropWorkingCopy($stored);
            $item->mark(CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE);
            $this->entityManager->flush();

            return ['item_id' => (int) $item->getId(), 'state' => $item->getState(), 'reason' => $item->getReason()];
        }
        $item->setFileId($stored);
        if ($waiting) {
            $item->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
        }
        $this->entityManager->persist($item);
        $this->entityManager->flush();
        if ($waiting) {
            $this->watches->tally((int) $watch->getId(), 'waiting');
        }

        return [
            'item_id' => (int) $item->getId(),
            'state' => $item->getState(),
            'reason' => $item->getReason(),
        ];
    }

    /**
     * Versions of this file that still settle are not needed any more. Only
     * once the new one is stored: until then the last one is all there is.
     */
    private function leaveOutPrevious(CloudWatchItem $new, int $now): void
    {
        foreach ($this->items->waitingBefore($new) as $previous) {
            if (!$this->quiet->due($previous->getUpdated(), $now)) {
                if (CloudWatchItem::REASON_LIMIT_WAITING === $previous->getReason()) {
                    $this->watches->tally($previous->getWatchId(), 'waiting', -1);
                }
                $previous->mark(CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE);
                $this->store->dropWorkingCopy($previous->getFileId());
            }
        }
    }

    /**
     * The app says which version each file has now. That also tells which of two
     * versions is the older one when they came in the wrong order: one that was
     * handled, but whose file holds another version by now, is sent again.
     *
     * @param list<array{id: string, version: string}> $rows
     * @param list<int>                                $instanceWatchIds every watch of this cloud
     *
     * @return array{process: list<string>, forget: list<string>}
     */
    public function reconcile(CloudWatch $watch, array $rows, array $instanceWatchIds): array
    {
        $current = array_column($rows, 'version', 'id');
        foreach ($watch->isSearchable() ? $this->items->overtaken($instanceWatchIds, array_map(strval(...), array_keys($current))) : [] as $item) {
            if ($item->getVersion() !== $current[$item->getSourceId()]) {
                continue;
            }
            // From every watch: the first time a version came decides which one is older.
            $this->items->forget($item);
            if (CloudWatchItem::STATE_DONE === $item->getState()) {
                $this->watches->tally($item->getWatchId(), 'done', -1);
            }
        }
        $process = [];
        $forget = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $known = $this->items->findVersion((int) $watch->getId(), $id, $row['version']);
            if ($known instanceof CloudWatchItem) {
                $forget[] = $id;
            } else {
                $process[] = $id;
            }
        }

        return ['process' => $process, 'forget' => $forget];
    }

    /**
     * The watched file or folder itself was deleted, or it came back.
     *
     * @return array{state: string, reason: string|null}|null null when this is a file to handle
     */
    private function targetEvent(CloudWatch $watch, PlatformInstance $instance, string $sourceId, string $event, int $now): ?array
    {
        if ('deleted' === $event && $sourceId === $watch->getTargetId() && CloudWatch::STATE_ACTIVE === $watch->getState()) {
            $watch->mark(CloudWatch::STATE_ATTENTION, CloudWatch::REASON_TARGET_GONE);
            $watch->setLastEventAt($now);
            $this->watches->stamp($watch, $instance->getInstanceId());
            $this->entityManager->flush();

            return ['state' => CloudWatch::STATE_ATTENTION, 'reason' => CloudWatch::REASON_TARGET_GONE];
        }
        if ('restored' === $event && CloudWatch::STATE_ATTENTION === $watch->getState() && CloudWatch::REASON_TARGET_GONE === $watch->getReason()) {
            $goneAt = $watch->getLastEventAt() ?? 0;
            if ($now - $goneAt <= self::GRACE_SECONDS) {
                $watch->mark(CloudWatch::STATE_ACTIVE, null);
                $this->watches->stamp($watch, $instance->getInstanceId());
                $this->entityManager->flush();
            }

            return ['state' => $watch->getState(), 'reason' => $watch->getReason()];
        }

        return null;
    }

    /**
     * This version is searchable in this folder already, for example because
     * the cloud sent it again as a change of the file. It is not read twice.
     *
     * @return array{item_id?: int, state: string, reason?: string|null}
     */
    private function alreadySearchable(CloudWatch $watch, File $file, string $sourceId, string $version, int $now): array
    {
        $item = $this->claim((int) $watch->getId(), $sourceId, $version, $now);
        if (!$item instanceof CloudWatchItem) {
            return ['state' => 'already_handled'];
        }
        // The person may have added it by hand. From now on it follows the cloud.
        $file->setKeepSynced(true);
        $item->setFileId($file->getId())->mark(CloudWatchItem::STATE_DONE, null);
        $this->entityManager->flush();
        $this->watches->tally((int) $watch->getId(), 'done');

        return ['item_id' => (int) $item->getId(), 'state' => $item->getState(), 'reason' => null];
    }

    private function claim(int $watchId, string $sourceId, string $version, int $now): CloudWatchItem|string
    {
        try {
            $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO BCLOUDWATCHITEMS (BWATCHID, BSOURCEID, BVERSION, BSTATE, BCREATED, BUPDATED) VALUES (?, ?, ?, ?, ?, ?)',
                [$watchId, $sourceId, $version, CloudWatchItem::STATE_WAITING, $now, $now],
            );
        } catch (UniqueConstraintViolationException) {
            return 'already_handled';
        }
        $item = $this->items->findVersion($watchId, $sourceId, $version);

        return $item instanceof CloudWatchItem ? $item : 'already_handled';
    }

    /**
     * Whether this file has to wait for a later hour. The sweep holds the
     * limit ({@see WatchPromoter}); this tells the cloud right away.
     *
     * @param list<int> $instanceWatchIds
     */
    private function overLimit(CloudWatch $watch, array $instanceWatchIds, int $now): bool
    {
        $since = $now - 3600;

        // Both counts have this file in them already: its row is written first.
        return $this->items->countTakenInSince([(int) $watch->getId()], $since) > $this->limits->perHour($watch->isSearchable())
            || $this->items->countTakenInSince($instanceWatchIds, $since) > WatchLimits::INSTANCE_PER_HOUR;
    }

    /** @return array{item_id: int, state: string, reason: string} */
    private function skip(CloudWatch $watch, string $sourceId, string $version, string $reason): array
    {
        $item = new CloudWatchItem((int) $watch->getId(), $sourceId, $version, CloudWatchItem::STATE_SKIPPED);
        $item->mark(CloudWatchItem::STATE_SKIPPED, $reason);
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        return ['item_id' => (int) $item->getId(), 'state' => CloudWatchItem::STATE_SKIPPED, 'reason' => $reason];
    }

    /** @param array<string, mixed> $fields */
    private function text(array $fields, string $key): string
    {
        $value = $fields[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
