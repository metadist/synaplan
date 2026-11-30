<?php

declare(strict_types=1);

namespace App\Service\Guard;

use App\Service\File\UserUploadPathBuilder;
use App\Service\Media\OutboundChannelMedia;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * A public URL for one of the bundled cat pictures, for channels that fetch
 * media by URL (WhatsApp).
 *
 * Each picture is copied into the uploads once and the copy is reused, so a
 * flood of attempts cannot fill the disk. A copy that went missing is made
 * again.
 */
final readonly class GuardCatImage
{
    private const TTL_SECONDS = 2592000;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private UserUploadPathBuilder $pathBuilder,
        private LoggerInterface $logger,
        private string $uploadsDir,
        private string $appUrl,
    ) {
    }

    public function publicUrl(string $absolutePath, int $userId): ?string
    {
        $base = rtrim($this->appUrl, '/');
        if ('' === $base || !is_file($absolutePath)) {
            return null;
        }

        try {
            $item = $this->cache->getItem('guard_cat_'.hash('sha256', $absolutePath.'|'.$userId));
            $relative = $item->isHit() ? $item->get() : null;
            if (!is_string($relative) || !is_file(rtrim($this->uploadsDir, '/').'/'.$relative)) {
                $relative = OutboundChannelMedia::publishCopy($absolutePath, $this->uploadsDir, $userId, 'image', $this->pathBuilder);
                if (null === $relative) {
                    return null;
                }
                $item->set($relative);
                $item->expiresAfter(self::TTL_SECONDS);
                $this->cache->save($item);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Guard cat picture could not be published', ['error_class' => $e::class]);

            return null;
        }

        return $base.'/api/v1/files/uploads/'.ltrim($relative, '/');
    }
}
