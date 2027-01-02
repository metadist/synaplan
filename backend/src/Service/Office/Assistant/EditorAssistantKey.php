<?php

declare(strict_types=1);

namespace App\Service\Office\Assistant;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Exception\ApiKeyLimitReachedException;
use App\Repository\ApiKeyRepository;
use App\Security\ApiKeyScope;
use App\Service\ApiKey\ManualApiKeyService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The one API key an account has for the assistant in the office editor. It
 * stands on the person's API keys page like every other: pausing it there
 * turns the assistant off for them, deleting it ends the one that is out.
 *
 * Only the signed-in page makes or replaces it ({@see open()}). The editor's
 * own question about a file comes with an access token out of an address, and
 * reads the key as it stands ({@see current()}): such a token never brings a
 * deleted key back.
 */
final readonly class EditorAssistantKey
{
    private const NAME = 'Collabora editor';

    /** A key older than this is replaced when the person starts editing again. */
    private const REPLACED_AFTER_SECONDS = 43200;

    public function __construct(
        private ApiKeyRepository $apiKeys,
        private ManualApiKeyService $manualKeys,
        private EditorAssistantSession $session,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * For the signed-in page that opens a document or fetches the editor's next
     * access: whether the editor has a key to work with from now on.
     *
     * False when the person paused the key, or when the account cannot hold
     * another one. A key from an earlier day is replaced when nothing is open
     * any more, so one that was read back then stays dead for good.
     */
    public function open(User $user): bool
    {
        $userId = (int) $user->getId();
        // Two documents opened at the same moment must not leave two keys.
        $lock = $this->locks->createLock('office-assistant-key:'.$userId);
        $lock->acquire(true);
        try {
            $mine = $this->held($userId);
            $active = self::activeOf($mine);
            if ([] !== $mine && null === $active) {
                return false;
            }
            if (null !== $active && !$this->session->isOpen($userId) && $active->getCreated() < time() - self::REPLACED_AFTER_SECONDS) {
                $this->apiKeys->remove($active);
                $active = null;
            }
            if (null === $active) {
                $this->manualKeys->create($user, ['name' => self::NAME, 'scopes' => [ApiKeyScope::OFFICE_ASSISTANT]]);
            }
            $this->session->keepOpen($userId);

            return true;
        } catch (ApiKeyLimitReachedException) {
            $this->logger->info('The office editor opens without its assistant: the account cannot hold another API key', ['user_id' => $userId]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * For the editor's question about a file: the key as it stands. Null when
     * the person paused or deleted it, or when no document is open any more.
     */
    public function current(User $user): ?string
    {
        $userId = (int) $user->getId();

        return $this->session->isOpen($userId) ? self::activeOf($this->held($userId))?->getKey() : null;
    }

    /** @return list<ApiKey> */
    private function held(int $userId): array
    {
        return array_values(array_filter($this->apiKeys->findByOwner($userId), static fn (ApiKey $key): bool => [ApiKeyScope::OFFICE_ASSISTANT] === array_values($key->getScopes())));
    }

    /** @param list<ApiKey> $keys */
    private static function activeOf(array $keys): ?ApiKey
    {
        return array_find($keys, static fn (ApiKey $key): bool => $key->isActive());
    }
}
