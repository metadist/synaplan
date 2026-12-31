<?php

namespace App\Service\Usage;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\File\FileStorageService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Storage Quota Service.
 *
 * Manages user storage limits based on subscription level
 */
final readonly class StorageQuotaService
{
    /**
     * Practical "unlimited" cap (100 TB) used when billing is off or the user is ADMIN.
     * Mirrors RateLimitService: admins have no usage limits.
     */
    public const UNLIMITED_BYTES = 100 * 1024 * 1024 * 1024 * 1024;

    public function __construct(
        private FileRepository $fileRepository,
        private ConfigRepository $configRepository,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private PlanLimitEnforcement $planLimits,
        private RateLimitService $rateLimitService,
    ) {
    }

    /**
     * Whether this user is exempt from storage quota (open-source mode or admin).
     */
    public function isUnlimited(User $user): bool
    {
        return !$this->planLimits->isEnforced() || 'ADMIN' === $user->getRateLimitLevel();
    }

    /**
     * Get storage limit in bytes for a user.
     */
    public function getStorageLimit(User $user): int
    {
        // Open Source Mode and admins have no storage quota
        if ($this->isUnlimited($user)) {
            return self::UNLIMITED_BYTES;
        }

        $level = $this->rateLimitService->resolveRateLimitLevel($user);

        // Get limit from config (in MB or GB depending on plan)
        $limitConfig = $this->configRepository->findOneBy([
            'ownerId' => 0,
            'group' => "RATELIMITS_{$level}",
            'setting' => 'STORAGE_GB',
        ]);

        if ($limitConfig) {
            // GB limit for paid plans
            return (int) $limitConfig->getValue() * 1024 * 1024 * 1024; // Convert GB to bytes
        }

        $limitConfig = $this->configRepository->findOneBy([
            'ownerId' => 0,
            'group' => "RATELIMITS_{$level}",
            'setting' => 'STORAGE_MB',
        ]);

        if ($limitConfig) {
            // MB limit for free plans
            return (int) $limitConfig->getValue() * 1024 * 1024; // Convert MB to bytes
        }

        // Default fallback: 100 MB
        return 100 * 1024 * 1024;
    }

    /**
     * Get current storage usage in bytes for a user.
     */
    public function getStorageUsage(User $user): int
    {
        $qb = $this->fileRepository->createQueryBuilder('f');
        $qb->select('SUM(f.fileSize) as total')
           ->where('f.userId = :userId')
           ->setParameter('userId', $user->getId());

        $result = $qb->getQuery()->getSingleScalarResult();

        return (int) ($result ?? 0);
    }

    /**
     * Get remaining storage in bytes.
     */
    public function getRemainingStorage(User $user): int
    {
        $limit = $this->getStorageLimit($user);
        $usage = $this->getStorageUsage($user);

        return max(0, $limit - $usage);
    }

    /**
     * Check if user has enough storage for a file.
     */
    public function hasStorageFor(User $user, int $fileSize): bool
    {
        $remaining = $this->getRemainingStorage($user);

        return $remaining >= $fileSize;
    }

    /**
     * Check if user can upload a file, throw exception if not.
     *
     * @param int $freed bytes the upload gives back, because it replaces a file
     *
     * @throws \RuntimeException if storage limit exceeded
     */
    public function checkStorageLimit(User $user, int $fileSize, int $freed = 0): void
    {
        if ($this->isUnlimited($user)) {
            return;
        }

        $limit = $this->getStorageLimit($user);
        $usage = $this->getStorageUsage($user);
        $remaining = $limit - $usage + $freed;

        // A file that takes no more room than the one it replaces always fits.
        if ($fileSize > max($remaining, $freed)) {
            $this->logger->warning('Storage limit exceeded', [
                'user_id' => $user->getId(),
                'user_level' => $this->rateLimitService->resolveRateLimitLevel($user),
                'limit' => $limit,
                'usage' => $usage,
                'remaining' => $remaining,
                'file_size' => $fileSize,
            ]);

            throw new \RuntimeException(sprintf('Storage limit exceeded. You have %s remaining, but the file is %s. Upgrade your plan for more storage.', $this->formatBytes($remaining), $this->formatBytes($fileSize)));
        }

        $this->logger->debug('Storage check passed', [
            'user_id' => $user->getId(),
            'user_level' => $this->rateLimitService->resolveRateLimitLevel($user),
            'usage' => $usage,
            'limit' => $limit,
            'remaining' => $remaining,
            'file_size' => $fileSize,
        ]);
    }

    /**
     * Get storage statistics for a user.
     *
     * @return array{
     *   limit: int,
     *   usage: int,
     *   remaining: int,
     *   percentage: float,
     *   limit_formatted: string,
     *   usage_formatted: string,
     *   remaining_formatted: string,
     *   max_file_size: int,
     *   max_file_size_formatted: string,
     *   unlimited: bool
     * }
     */
    public function getStorageStats(User $user): array
    {
        $unlimited = $this->isUnlimited($user);
        $limit = $this->getStorageLimit($user);
        $usage = $this->getStorageUsage($user);
        $remaining = max(0, $limit - $usage);
        $percentage = $unlimited || $limit <= 0 ? 0.0 : ($usage / $limit) * 100;
        $maxFileSize = FileStorageService::getMaxFileSize();

        return [
            'limit' => $limit,
            'usage' => $usage,
            'remaining' => $remaining,
            'percentage' => round($percentage, 2),
            'limit_formatted' => $this->formatBytes($limit),
            'usage_formatted' => $this->formatBytes($usage),
            'remaining_formatted' => $this->formatBytes($remaining),
            'max_file_size' => $maxFileSize,
            'max_file_size_formatted' => $this->formatBytes($maxFileSize),
            'unlimited' => $unlimited,
        ];
    }

    /**
     * Format bytes to human-readable format.
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 2).' KB';
        }

        if ($bytes < 1024 * 1024 * 1024) {
            return round($bytes / (1024 * 1024), 2).' MB';
        }

        if ($bytes < 1024 * 1024 * 1024 * 1024) {
            return round($bytes / (1024 * 1024 * 1024), 2).' GB';
        }

        return round($bytes / (1024 * 1024 * 1024 * 1024), 2).' TB';
    }
}
