<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\User;
use App\Repository\UseLogRepository;
use App\Service\File\FileReadingLimit;
use App\Service\RateLimitService;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Places in a person's limit for reading files, held by the watched files that
 * are read right now.
 *
 * The limit counts a file once it was read. Two workers that ask it at the
 * same time would both take the last place, so a file takes its place here
 * before it is read. Every watched file asks here, whether it is made
 * searchable or read for a task.
 *
 * Nothing is charged by this. A place whose worker died is free again after a
 * while.
 */
final readonly class ReadingSlots
{
    /** As long as a worker may keep a file for itself ({@see WatchLocks}). */
    private const HOLD_SECONDS = 3600;

    public function __construct(
        private RateLimitService $rates,
        private UseLogRepository $usage,
        private WatchLocks $locks,
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * Takes a place for this version of the file, or keeps the one it has.
     *
     * @return bool false when the person's limit has no place left
     */
    public function take(User $reader, int $fileId, ?string $version): bool
    {
        $lock = $this->locks->ofReadingLimit((int) $reader->getId());
        $lock->acquire(true);
        try {
            $free = $this->free($reader);
            if (null === $free) {
                return true;
            }
            $slots = $this->held($reader);
            $slot = self::slot($fileId, $version);
            $others = array_diff_key($slots, [$slot => 0]);
            if (count($others) >= $free) {
                return false;
            }
            $this->store($reader, $others + [$slot => ['file' => $fileId, 'version' => $version, 'until' => time() + self::HOLD_SECONDS]]);

            return true;
        } finally {
            $lock->release();
        }
    }

    /** The file was read, and counts by itself now, or it is not read after all. */
    public function release(User $reader, int $fileId, ?string $version): void
    {
        $lock = $this->locks->ofReadingLimit((int) $reader->getId());
        $lock->acquire(true);
        try {
            // Written whatever is left, so a place that counts by now does not come back.
            $this->store($reader, array_diff_key($this->held($reader), [self::slot($fileId, $version) => 0]));
        } finally {
            $lock->release();
        }
    }

    /** Files the person's limit still lets through, or null without a limit. */
    private function free(User $reader): ?int
    {
        $check = $this->rates->checkLimit($reader, FileReadingLimit::ACTION);
        $free = (int) ($check['remaining'] ?? 0);
        // The answer for the month carries the one for the hour, which can be tighter.
        $hour = $check['hourly'] ?? null;
        if (is_array($hour)) {
            $free = min($free, (int) ($hour['remaining'] ?? 0));
        }

        return PHP_INT_MAX === $free ? null : $free;
    }

    /**
     * The places that are taken and not counted by the limit yet.
     *
     * @return array<string, array{file: int, version: string|null, until: int}>
     */
    private function held(User $reader): array
    {
        $stored = $this->cache->getItem(self::key($reader))->get();
        /** @var array<string, array{file: int, version: string|null, until: int}> $slots */
        $slots = is_array($stored) ? $stored : [];
        $now = time();
        $slots = array_filter($slots, static fn (array $slot): bool => $slot['until'] > $now);
        if ([] === $slots) {
            return [];
        }
        // Only what was counted since the oldest place was taken can be one of these.
        $read = $this->usage->filesReadSince((int) $reader->getId(), min(array_column($slots, 'until')) - self::HOLD_SECONDS);

        return array_filter($slots, static function (array $slot) use ($read): bool {
            $versions = $read[$slot['file']] ?? [];

            return [] === $versions || (null !== $slot['version'] && !in_array($slot['version'], $versions, true));
        });
    }

    /** @param array<string, array{file: int, version: string|null, until: int}> $slots */
    private function store(User $reader, array $slots): void
    {
        $item = $this->cache->getItem(self::key($reader));
        $this->cache->save($item->set($slots)->expiresAfter(self::HOLD_SECONDS));
    }

    private static function key(User $reader): string
    {
        return 'watched_reading_slots_'.$reader->getId();
    }

    private static function slot(int $fileId, ?string $version): string
    {
        return $fileId.':'.($version ?? '');
    }
}
