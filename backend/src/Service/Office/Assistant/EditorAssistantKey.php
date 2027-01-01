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
 * is made when the person opens the first document, and stands on their API
 * keys page like every other: pausing it there turns the assistant off for
 * them, deleting it makes the next document start with a new one.
 */
final readonly class EditorAssistantKey
{
    private const NAME = 'Collabora editor';

    public function __construct(
        private ApiKeyRepository $apiKeys,
        private ManualApiKeyService $manualKeys,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    /** Null when the person paused the key, or when the account cannot hold another one. */
    public function of(User $user): ?string
    {
        $userId = (int) $user->getId();
        // Two documents opened at the same moment must not leave two keys.
        $lock = $this->locks->createLock('office-assistant-key:'.$userId);
        $lock->acquire(true);
        try {
            $mine = array_filter($this->apiKeys->findByOwner($userId), static fn (ApiKey $key): bool => [ApiKeyScope::OFFICE_ASSISTANT] === array_values($key->getScopes()));
            if ([] !== $mine) {
                return array_find($mine, static fn (ApiKey $key): bool => 'active' === $key->getStatus())?->getKey();
            }

            return $this->manualKeys->create($user, ['name' => self::NAME, 'scopes' => [ApiKeyScope::OFFICE_ASSISTANT]])['plainKey'];
        } catch (ApiKeyLimitReachedException) {
            $this->logger->info('The office editor opens without its assistant: the account cannot hold another API key', ['user_id' => $userId]);

            return null;
        } finally {
            $lock->release();
        }
    }
}
