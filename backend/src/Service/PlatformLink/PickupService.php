<?php

declare(strict_types=1);

namespace App\Service\PlatformLink;

use App\Entity\CloudPickup;
use App\Entity\CloudPickupFile;
use App\Entity\ExternalIdentity;
use App\Entity\File;
use App\Entity\PlatformInstance;
use App\Exception\CloudDeliveryException;
use App\Repository\CloudPickupFileRepository;
use App\Repository\CloudPickupRepository;
use App\Repository\ExternalIdentityRepository;
use App\Repository\PlatformInstanceRepository;
use App\Service\Connection\PlannerChannelCatalog;
use App\Service\File\FileStorageService;
use App\Service\Iam\AuditLogWriter;
use App\Service\Infrastructure\RedisService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks a linked cloud for files and records what came back.
 */
final readonly class PickupService
{
    private const TICKET_PREFIX = 'pickup:ticket:';
    private const UPLOAD_PREFIX = 'pickup:upload:';
    private const TTL = 600;
    private const HOUR_LIMIT = 20;
    /** Longer than the ticket and the run's wait together. */
    private const SWEEP_AFTER = 1200;
    private const UNCONFIRMED = 'unconfirmed';
    public const MAX_FILES = 50;
    public const MAX_BYTES = 209715200;
    public const MAX_FILE_BYTES = 104857600;

    public function __construct(
        private CloudPickupRepository $pickups,
        private CloudPickupFileRepository $held,
        private ExternalIdentityRepository $identities,
        private PlatformInstanceRepository $platforms,
        private FileStorageService $storage,
        private EntityManagerInterface $em,
        private RedisService $redis,
        private DeliveryNotifier $notifier,
        private AuditLogWriter $audit,
        private PlatformLinksConfig $platformLinks,
    ) {
    }

    /**
     * @param array<string, mixed> $selector
     *
     * @return array{ok: bool, error: string, pickup_id: int, sentence: string}
     */
    public function open(int $ownerId, int $identityId, array $selector, string $mode): array
    {
        if (!$this->platformLinks->isEnabled($ownerId)) {
            return $this->refused('not_linked', 'Synaplan is not linked to this cloud. Nothing was read.');
        }
        $identity = $this->identities->find($identityId);
        if (!$identity instanceof ExternalIdentity || $identity->getUserId() !== $ownerId || null === $identity->getId()
            || ExternalIdentity::STATUS_ACTIVE !== $identity->getStatus()) {
            return $this->refused('unauthorized', 'Nothing was read.');
        }
        $instance = $this->platforms->findByInstanceId($identity->getInstanceId());
        $folder = is_string($selector['folder_path'] ?? null) && '' !== $selector['folder_path'] ? $selector['folder_path'] : 'that folder';
        $client = $instance instanceof PlatformInstance ? $this->clientLabel($instance->getClient()) : 'cloud';
        $host = $instance instanceof PlatformInstance ? $instance->getHost() : 'this cloud';
        if (!$this->scopeAllows($identity, $selector)) {
            return $this->refused('outside_scope', 'Synaplan may not read '.$folder.' in your '.$client.'. Nothing was read.');
        }
        if ($this->pickups->countSince($ownerId, time() - 3600) >= self::HOUR_LIMIT) {
            return $this->refused('rate_limited', 'Synaplan already read many files from this cloud this hour. Nothing was read.');
        }
        if (!$instance instanceof PlatformInstance || !$instance->reports('pickups')) {
            return $this->refused('unreachable', 'Synaplan could not reach '.$host.'. Nothing was read.');
        }

        $pickup = new CloudPickup($ownerId, (int) $identity->getId(), $instance->getInstanceId(), $mode, $selector);
        $this->pickups->save($pickup);
        $id = (int) $pickup->getId();
        $this->redis->set(self::TICKET_PREFIX.$id, $instance->getInstanceId(), self::TTL);
        $this->audit->record($ownerId, 'cloud_pickup.opened', 'cloud_pickup', (string) $id, [
            'folder' => (string) ($selector['folder_path'] ?? ''),
            'mode' => $mode,
        ]);
        $this->notifier->pickup($instance, $id, $identity->getExternalId());

        return ['ok' => true, 'error' => '', 'pickup_id' => $id, 'sentence' => ''];
    }

    /**
     * @return array<string, mixed>
     */
    public function claim(CloudCaller $caller, int $id): array
    {
        $pickup = $this->requireOwn($caller, $id);
        if (CloudPickup::STATE_QUEUED !== $pickup->getState()) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'already_claimed');
        }
        if (time() - $pickup->getCreated() > self::TTL) {
            throw new CloudDeliveryException(Response::HTTP_GONE, 'expired');
        }
        $ticket = $this->redis->getAndDelete(self::TICKET_PREFIX.$id);
        if ($ticket !== $caller->instanceId()) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'already_claimed');
        }
        $pickup->markClaimed();
        $this->pickups->save($pickup);
        $identity = $this->identities->find($pickup->getIdentityId());

        return [
            'id' => (string) $id,
            'external_id' => $identity instanceof ExternalIdentity ? $identity->getExternalId() : '',
            'mode' => $pickup->getMode(),
            'selector' => $pickup->selector(),
            'read_scope' => $identity instanceof ExternalIdentity ? $identity->readScope() : ['mode' => 'watched', 'folders' => []],
            'limits' => [
                'max_files' => self::MAX_FILES,
                'max_bytes' => self::MAX_BYTES,
                'max_file_bytes' => self::MAX_FILE_BYTES,
            ],
            'expires_at' => $pickup->getCreated() + self::TTL,
        ];
    }

    /**
     * @param array<mixed> $items
     *
     * @return array{upload: list<string>, reuse: list<array{id: string, file_id: int}>, skip: list<array{id: string, reason: string}>}
     */
    public function listing(CloudCaller $caller, int $id, array $items): array
    {
        $pickup = $this->requireClaimed($caller, $id);

        return $this->em->wrapInTransaction(function () use ($pickup, $caller, $id, $items): array {
            $this->em->lock($pickup, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($pickup);

            return $this->listingLocked($pickup, $caller->instance, $id, $items);
        });
    }

    public function storeFile(CloudCaller $caller, int $id, string $remoteId, string $version, string $bytes, string $name, string $mime): int
    {
        $pickup = $this->requireClaimed($caller, $id);
        if (CloudPickup::MODE_LIST === $pickup->getMode()) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'not_requested');
        }
        $allowed = json_decode((string) $this->redis->get(self::UPLOAD_PREFIX.$id), true);
        $reserved = is_array($allowed) ? $this->reservedBytes($allowed, $remoteId) : null;
        if (strlen($remoteId) > 255 || strlen($version) > 255 || null === $reserved) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'not_requested');
        }
        $existing = $this->reusable($pickup, $caller->instance, $remoteId, $version);
        if (null !== $existing) {
            return $existing;
        }
        $actual = strlen($bytes);
        if ($actual > self::MAX_FILE_BYTES) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'too_large');
        }
        $extra = max(0, $actual - $reserved);
        if ($pickup->acceptBytes() + $extra > self::MAX_BYTES) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'over_limit');
        }
        if ($extra > 0) {
            $pickup->addAccepted(0, $extra);
        }

        return $this->placeCopy($pickup, $caller->instance, $remoteId, $version, $bytes, $name, $mime);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{state: string}
     */
    public function result(CloudCaller $caller, int $id, array $body): array
    {
        $pickup = $this->requireOwn($caller, $id);
        if ($this->isSettled($pickup)) {
            return ['state' => $pickup->getState()];
        }
        $status = is_string($body['status'] ?? null) ? $body['status'] : '';
        $state = match ($status) {
            'done' => CloudPickup::STATE_DONE,
            'partial' => CloudPickup::STATE_PARTIAL,
            'failed' => CloudPickup::STATE_FAILED,
            default => null,
        };
        if (null === $state) {
            return ['state' => $pickup->getState()];
        }
        $reported = is_array($body['skipped'] ?? null) ? array_values(array_filter($body['skipped'], 'is_array')) : [];
        $skipped = self::withReported($pickup->skipped(), $reported);
        $this->pickups->finishIfOpen(
            $id,
            $state,
            is_string($body['error_code'] ?? null) ? $body['error_code'] : null,
            is_numeric($body['listed'] ?? null) ? (int) $body['listed'] : null,
            is_numeric($body['sent'] ?? null) ? (int) $body['sent'] : null,
            [] !== $skipped ? $skipped : null,
        );
        $this->em->refresh($pickup);

        return ['state' => $pickup->getState()];
    }

    /**
     * The rows Synaplan recorded while listing carry the names; the app may add
     * files it could not send. One row per file id, the recorded one first.
     *
     * @param list<array<mixed>> $recorded
     * @param list<array<mixed>> $reported
     *
     * @return list<array<mixed>>
     */
    private static function withReported(array $recorded, array $reported): array
    {
        $seen = [];
        foreach ($recorded as $row) {
            if (is_string($row['id'] ?? null)) {
                $seen[$row['id']] = true;
            }
        }
        foreach ($reported as $row) {
            $rowId = is_string($row['id'] ?? null) ? $row['id'] : null;
            if (null === $rowId || !isset($seen[$rowId])) {
                $recorded[] = $row;
            }
        }

        return $recorded;
    }

    /**
     * @param array<mixed> $folders
     */
    public function reportScope(CloudCaller $caller, string $externalId, string $mode, array $folders): void
    {
        if (!in_array($mode, ['watched', 'allowed', 'all'], true)) {
            throw new CloudDeliveryException(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_scope');
        }
        $identity = $this->identities->findOneBy([
            'instanceId' => $caller->instanceId(),
            'externalId' => $externalId,
        ]);
        if (!$identity instanceof ExternalIdentity || ExternalIdentity::STATUS_ACTIVE !== $identity->getStatus()) {
            throw new CloudDeliveryException(Response::HTTP_NOT_FOUND, 'unknown_identity');
        }
        $caller->requireOwner($identity->getUserId(), 'unknown_identity');
        $clean = [];
        foreach ($folders as $folder) {
            if (!is_array($folder)) {
                continue;
            }
            $clean[] = [
                'id' => is_string($folder['id'] ?? null) ? $folder['id'] : '',
                'path' => is_string($folder['path'] ?? null) ? $folder['path'] : '',
            ];
        }
        $identity->setReadScope(['mode' => $mode, 'folders' => $clean]);
        $this->em->flush();
    }

    public function find(int $id): ?CloudPickup
    {
        $pickup = $this->pickups->find($id);
        if (!$pickup instanceof CloudPickup) {
            return null;
        }
        // The runner saved this row. A later claim arrives in another request,
        // so the copy still in this unit of work is stale until it is re-read.
        if ($this->em->contains($pickup)) {
            $this->em->refresh($pickup);
        }

        return $pickup;
    }

    /**
     * Linked clouds this person may read, named the way the planner names channels.
     *
     * @param list<string> $usedChannels keys already taken by other folder channels
     *
     * @return list<array{identity_id: int, channel: string, host: string, client: string, mode: string, folders: list<string>}>
     */
    public function readableLinks(int $ownerId, array $usedChannels = []): array
    {
        if (!$this->platformLinks->isEnabled($ownerId)) {
            return [];
        }
        $out = [];
        $used = $usedChannels;
        foreach ($this->identities->findByUserId($ownerId) as $identity) {
            if (null === $identity->getId() || '' === $identity->getInstanceId()
                || ExternalIdentity::STATUS_ACTIVE !== $identity->getStatus()) {
                continue;
            }
            $instance = $this->platforms->findByInstanceId($identity->getInstanceId());
            if (!$instance instanceof PlatformInstance || !$instance->reports('pickups')) {
                continue;
            }
            $base = PlannerChannelCatalog::sanitize($instance->getClient());
            $channel = PlannerChannelCatalog::unique('' !== $base ? $base : 'cloud', $used);
            $used[] = $channel;
            $folders = [];
            foreach ($identity->readScope()['folders'] as $folder) {
                if ('' !== $folder['path']) {
                    $folders[] = $folder['path'];
                }
            }
            $out[] = [
                'identity_id' => (int) $identity->getId(),
                'channel' => $channel,
                'host' => $instance->getHost(),
                'client' => $instance->getClient(),
                'mode' => $identity->readScope()['mode'],
                'folders' => $folders,
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $usedChannels
     *
     * @return array{identity_id: int, channel: string, host: string, client: string, mode: string, folders: list<string>}|null
     */
    public function linkForChannel(int $ownerId, string $channel, array $usedChannels = []): ?array
    {
        $needle = PlannerChannelCatalog::sanitize($channel);
        if ('' === $needle) {
            return null;
        }
        foreach ($this->readableLinks($ownerId, $usedChannels) as $link) {
            if ($link['channel'] === $needle) {
                return $link;
            }
        }

        return null;
    }

    /**
     * The run stopped waiting. A pickup still open fails, and its ticket goes,
     * so a late claim or upload is refused instead of landing in no run. False
     * when a result landed first; the caller then reads that result.
     */
    public function giveUp(int $id): bool
    {
        if (!$this->pickups->finishIfOpen($id, CloudPickup::STATE_FAILED, self::UNCONFIRMED)) {
            return false;
        }
        $this->redis->delete(self::TICKET_PREFIX.$id);

        return true;
    }

    /**
     * Fails pickups no run is waiting for any more (the runner crashed or the
     * worker restarted), so every ledger row ends in a terminal state.
     */
    public function sweep(): int
    {
        return $this->pickups->failOpenOlderThan(time() - self::SWEEP_AFTER, self::UNCONFIRMED);
    }

    private function isSettled(CloudPickup $pickup): bool
    {
        return in_array($pickup->getState(), [CloudPickup::STATE_DONE, CloudPickup::STATE_PARTIAL, CloudPickup::STATE_FAILED], true);
    }

    /**
     * @return list<array{path: string, type: string, local_path: string, name: string}>
     */
    public function producedFiles(CloudPickup $pickup): array
    {
        $out = [];
        foreach ($pickup->fileIds() as $id) {
            $file = $this->em->find(File::class, $id);
            if (!$file instanceof File || '' === $file->getFilePath()) {
                continue;
            }
            $out[] = [
                'path' => '/api/v1/files/uploads/'.$file->getFilePath(),
                'type' => 'document',
                'local_path' => $file->getFilePath(),
                'name' => $file->getFileName(),
                'file_id' => $id,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $selector
     */
    private function scopeAllows(ExternalIdentity $identity, array $selector): bool
    {
        $scope = $identity->readScope();
        if ('all' === $scope['mode']) {
            return true;
        }
        $folderId = is_string($selector['folder_id'] ?? null) ? $selector['folder_id'] : '';
        $folderPath = is_string($selector['folder_path'] ?? null) ? $selector['folder_path'] : '';
        foreach ($scope['folders'] as $folder) {
            if ('' !== $folderId && $folder['id'] === $folderId) {
                return true;
            }
            if ('' !== $folderPath && $folder['path'] === $folderPath) {
                return true;
            }
        }

        return false;
    }

    private function nameMatches(CloudPickup $pickup, string $name): bool
    {
        $pattern = $pickup->selector()['pattern'] ?? null;
        if (!is_string($pattern) || '' === $pattern || '*' === $pattern) {
            return true;
        }
        $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/i';

        return 1 === preg_match($regex, $name);
    }

    private function requireOwn(CloudCaller $caller, int $id): CloudPickup
    {
        $pickup = $this->pickups->find($id);
        if (!$pickup instanceof CloudPickup) {
            throw new CloudDeliveryException(Response::HTTP_NOT_FOUND, 'unknown_delivery');
        }
        $identity = $this->identities->find($pickup->getIdentityId());
        if (!$caller->instance->isActive() || $pickup->getInstanceId() !== $caller->instanceId()
            || !$identity instanceof ExternalIdentity
            || $identity->getUserId() !== $pickup->getOwnerId()
            || $identity->getInstanceId() !== $caller->instanceId()
            || ExternalIdentity::STATUS_ACTIVE !== $identity->getStatus()) {
            throw new CloudDeliveryException(Response::HTTP_NOT_FOUND, 'unknown_delivery');
        }
        $caller->requireOwner($pickup->getOwnerId(), 'unknown_delivery');

        return $pickup;
    }

    /**
     * @return array{id: string, version: string, size: int, name: string}|null
     */
    private function listingRow(mixed $item): ?array
    {
        if (!is_array($item) || !is_string($item['id'] ?? null)) {
            return null;
        }
        $remoteId = $item['id'];
        $version = is_string($item['version'] ?? null) ? $item['version'] : '';
        if (strlen($remoteId) > 255 || strlen($version) > 255) {
            return null;
        }

        return [
            'id' => $remoteId,
            'version' => $version,
            'size' => is_numeric($item['size'] ?? null) ? (int) $item['size'] : 0,
            'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
        ];
    }

    /**
     * @param array<mixed> $items
     *
     * @return array{upload: list<string>, reuse: list<array{id: string, file_id: int}>, skip: list<array{id: string, reason: string}>}
     */
    private function listingLocked(CloudPickup $pickup, PlatformInstance $instance, int $id, array $items): array
    {
        $known = $pickup->decisions();
        $upload = [];
        $reserve = [];
        $reuse = [];
        $skip = [];
        $recordSkip = [];
        /** @var list<array{row: array{id: string, version: string, size: int, name: string}, decision: array{outcome: string, file_id?: int, reason?: string, size?: int}}> $fresh */
        $fresh = [];
        $emitted = [];
        $acceptCount = $pickup->acceptCount();
        $acceptBytes = $pickup->acceptBytes();
        foreach (array_slice($items, 0, 500) as $item) {
            $row = $this->listingRow($item);
            if (null === $row || isset($emitted[$row['id']])) {
                continue;
            }
            $emitted[$row['id']] = true;
            $prior = $known[$row['id']] ?? null;
            if (is_array($prior)) {
                $this->repeatDecision($prior, $row['id'], $upload, $reuse, $skip);
                $this->reserveUpload($prior, $row, $reserve);

                continue;
            }
            $decision = $this->classifyListing($pickup, $instance, $row, $acceptCount, $acceptBytes);
            if ('upload' === $decision['outcome'] || 'reuse' === $decision['outcome']) {
                ++$acceptCount;
                $acceptBytes += $row['size'];
            }
            $known[$row['id']] = $decision;
            $fresh[] = ['row' => $row, 'decision' => $decision];
            $this->repeatDecision($decision, $row['id'], $upload, $reuse, $skip);
            $this->reserveUpload($decision, $row, $reserve);
            $reason = $decision['reason'] ?? null;
            if ('skip' === $decision['outcome'] && is_string($reason)) {
                $recordSkip[] = ['id' => $row['id'], 'name' => $row['name'], 'reason' => $reason];
            }
        }
        if ([] !== $reserve && !$this->rememberUploads($id, $reserve)) {
            throw new CloudDeliveryException(Response::HTTP_SERVICE_UNAVAILABLE, 'unreachable');
        }
        foreach ($fresh as $change) {
            $this->applyListing($pickup, $change['row'], $change['decision']);
        }
        $pickup->replaceDecisions($known);
        $pickup->addListed(count($items));
        $pickup->addSkipped($recordSkip);
        $this->pickups->save($pickup);

        return ['upload' => array_map('strval', $upload), 'reuse' => $reuse, 'skip' => $skip];
    }

    /**
     * @param array{id: string, version: string, size: int, name: string} $row
     *
     * @return array{outcome: string, file_id?: int, reason?: string, size?: int}
     */
    private function classifyListing(CloudPickup $pickup, PlatformInstance $instance, array $row, int $acceptCount, int $acceptBytes): array
    {
        if (!$this->nameMatches($pickup, $row['name'])) {
            return ['outcome' => 'skip', 'reason' => 'type_not_read'];
        }
        if (CloudPickup::MODE_LIST === $pickup->getMode()) {
            return ['outcome' => 'name'];
        }
        if ($row['size'] > self::MAX_FILE_BYTES) {
            return ['outcome' => 'skip', 'reason' => 'too_large'];
        }
        if ($acceptCount >= self::MAX_FILES || $acceptBytes + $row['size'] > self::MAX_BYTES) {
            return ['outcome' => 'skip', 'reason' => 'over_limit'];
        }
        $reuseId = $this->reusable($pickup, $instance, $row['id'], $row['version']);
        if (null !== $reuseId) {
            return ['outcome' => 'reuse', 'file_id' => $reuseId];
        }

        return ['outcome' => 'upload', 'size' => $row['size']];
    }

    /**
     * @param array{id: string, version: string, size: int, name: string}        $row
     * @param array{outcome: string, file_id?: int, reason?: string, size?: int} $decision
     */
    private function applyListing(CloudPickup $pickup, array $row, array $decision): void
    {
        if ('reuse' === $decision['outcome'] && is_numeric($decision['file_id'] ?? null)) {
            $pickup->rememberFile((int) $decision['file_id']);
            $pickup->rememberName($row['name']);
            $pickup->addAccepted(1, $row['size']);

            return;
        }
        if ('upload' === $decision['outcome'] || 'name' === $decision['outcome']) {
            $pickup->rememberName($row['name']);
        }
        if ('upload' === $decision['outcome']) {
            $pickup->addAccepted(1, $row['size']);
        }
    }

    /**
     * @param array<string, mixed>                                        $decision
     * @param array{id: string, version: string, size: int, name: string} $row
     * @param array<string, int>                                          $reserve
     */
    private function reserveUpload(array $decision, array $row, array &$reserve): void
    {
        if ('upload' !== ($decision['outcome'] ?? null)) {
            return;
        }
        $size = $decision['size'] ?? $row['size'];
        $reserve[$row['id']] = is_numeric($size) ? (int) $size : $row['size'];
    }

    /**
     * @param array<string, mixed>                    $decision
     * @param list<string>                            $upload
     * @param list<array{id: string, file_id: int}>   $reuse
     * @param list<array{id: string, reason: string}> $skip
     */
    private function repeatDecision(array $decision, string $remoteId, array &$upload, array &$reuse, array &$skip): void
    {
        $outcome = $decision['outcome'] ?? '';
        if ('upload' === $outcome) {
            $upload[] = $remoteId;

            return;
        }
        $fileId = $decision['file_id'] ?? null;
        if ('reuse' === $outcome && is_numeric($fileId)) {
            $reuse[] = ['id' => $remoteId, 'file_id' => (int) $fileId];

            return;
        }
        $reason = $decision['reason'] ?? null;
        if ('skip' === $outcome && is_string($reason)) {
            $skip[] = ['id' => $remoteId, 'reason' => $reason];
        }
    }

    /**
     * @param array<string, int> $upload remote id => reserved size
     */
    private function rememberUploads(int $id, array $upload): bool
    {
        $known = json_decode((string) $this->redis->get(self::UPLOAD_PREFIX.$id), true);
        $map = [];
        if (is_array($known) && !$this->stringList($known)) {
            foreach ($known as $remoteId => $size) {
                if (is_numeric($size)) {
                    $map[(string) $remoteId] = (int) $size;
                }
            }
        }
        foreach ($upload as $remoteId => $size) {
            $map[$remoteId] = $size;
        }

        return $this->redis->set(self::UPLOAD_PREFIX.$id, json_encode($map, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), self::TTL);
    }

    /** @param array<mixed> $values */
    private function stringList(array $values): bool
    {
        if (!array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $allowed
     */
    private function reservedBytes(array $allowed, string $remoteId): ?int
    {
        if ($this->stringList($allowed)) {
            return in_array($remoteId, $allowed, true) ? 0 : null;
        }
        if (!array_key_exists($remoteId, $allowed) || !is_numeric($allowed[$remoteId])) {
            return null;
        }

        return (int) $allowed[$remoteId];
    }

    private function reusable(CloudPickup $pickup, PlatformInstance $instance, string $remoteId, string $version): ?int
    {
        $held = $this->held->findHeld($pickup->getOwnerId(), $instance->getInstanceId(), $remoteId, $version);
        if (!$held instanceof CloudPickupFile) {
            return null;
        }
        if ($this->copyStillHeld($held)) {
            return $held->getFileId();
        }
        $this->forget($held);

        return null;
    }

    private function copyStillHeld(CloudPickupFile $held): bool
    {
        $file = $this->em->find(File::class, $held->getFileId());

        return $file instanceof File
            && '' !== $file->getFilePath()
            && $this->storage->fileExists($file->getFilePath());
    }

    private function forget(CloudPickupFile $held): void
    {
        $file = $this->em->find(File::class, $held->getFileId());
        $this->em->remove($held);
        if ($file instanceof File) {
            $path = $file->getFilePath();
            $this->em->remove($file);
            if ('' !== $path) {
                $this->storage->deleteFile($path);
            }
        }
        $this->em->flush();
    }

    private function placeCopy(CloudPickup $pickup, PlatformInstance $instance, string $remoteId, string $version, string $bytes, string $name, string $mime): int
    {
        $stored = $this->storage->storeRawContent($bytes, $pickup->getOwnerId(), '' !== $name ? $name : 'file', $mime);
        if (true !== $stored['success']) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'unreachable');
        }
        $file = new File();
        $file->setUserId($pickup->getOwnerId());
        $file->setFilePath($stored['path']);
        $file->setFileName($name);
        $file->setFileSize($stored['size']);
        $file->setFileMime($mime);
        $file->setFileType(pathinfo($name, PATHINFO_EXTENSION) ?: 'bin');
        $file->setStatus('complete');
        $file->setSource($this->sourceFor($instance));
        $file->setSourceId($remoteId);
        $file->setSourceEtag($version);
        $file->setSourceInstance($instance->getInstanceId());
        $file->setIncoming(false);
        $file->setEphemeral(true);
        $this->em->persist($file);
        $this->em->flush();
        $fileId = (int) $file->getId();
        if (!$this->held->insertIgnore(new CloudPickupFile($pickup->getOwnerId(), $instance->getInstanceId(), $remoteId, $version, $fileId))) {
            $this->discardWorkingCopy($file, $stored['path']);
            $winner = $this->reusable($pickup, $instance, $remoteId, $version);
            if (null === $winner) {
                throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'unreachable');
            }

            return $winner;
        }
        $pickup->rememberFile($fileId);
        $pickup->addSent();
        $this->pickups->save($pickup);

        return $fileId;
    }

    private function discardWorkingCopy(File $file, string $path): void
    {
        $this->em->remove($file);
        $this->em->flush();
        if ('' !== $path) {
            $this->storage->deleteFile($path);
        }
    }

    private function requireClaimed(CloudCaller $caller, int $id): CloudPickup
    {
        $pickup = $this->requireOwn($caller, $id);
        if (CloudPickup::STATE_CLAIMED !== $pickup->getState()) {
            throw new CloudDeliveryException(Response::HTTP_CONFLICT, 'already_claimed');
        }
        if (time() - $pickup->getCreated() > self::TTL) {
            throw new CloudDeliveryException(Response::HTTP_GONE, 'expired');
        }

        return $pickup;
    }

    private function sourceFor(PlatformInstance $instance): string
    {
        $client = $instance->getClient();

        return in_array($client, File::SOURCES, true) ? $client : 'api';
    }

    private function clientLabel(string $client): string
    {
        return match ($client) {
            PlatformInstance::CLIENT_NEXTCLOUD => 'Nextcloud',
            PlatformInstance::CLIENT_OPENCLOUD => 'OpenCloud',
            PlatformInstance::CLIENT_OWNCLOUD => 'ownCloud',
            default => 'cloud',
        };
    }

    /**
     * @return array{ok: bool, error: string, pickup_id: int, sentence: string}
     */
    private function refused(string $error, string $sentence): array
    {
        return ['ok' => false, 'error' => $error, 'pickup_id' => 0, 'sentence' => $sentence];
    }
}
