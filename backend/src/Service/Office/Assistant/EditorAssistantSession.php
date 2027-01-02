<?php

declare(strict_types=1);

namespace App\Service\Office\Assistant;

use App\Service\Office\Wopi\WopiTokenService;
use Psr\Cache\CacheItemPoolInterface;

/**
 * The mark that a person has a document open in the office editor.
 *
 * The signed-in page sets it when it opens a document, and again each time it
 * fetches the editor's next access. It lasts as long as that access, so it
 * ends with the last one the page handed out. The key of the assistant works
 * only while the mark stands ({@see \App\Security\EditorKeyGate}): a key that
 * somebody read from an open editor is of no use once the editor is closed.
 *
 * The cache is the shared store, so every node sees the same mark.
 */
final readonly class EditorAssistantSession
{
    public function __construct(
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function keepOpen(int $userId): void
    {
        $item = $this->cache->getItem(self::keyOf($userId));
        $item->set(true);
        $item->expiresAfter(WopiTokenService::TTL_SECONDS);
        $this->cache->save($item);
    }

    public function isOpen(int $userId): bool
    {
        return $this->cache->getItem(self::keyOf($userId))->isHit();
    }

    private static function keyOf(int $userId): string
    {
        return 'office_assistant_session_'.$userId;
    }
}
