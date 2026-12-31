<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\User;
use App\Exception\ApiKeyLimitReachedException;
use App\Exception\ApiKeyPlanRequiredException;
use App\Repository\UserRepository;
use App\Security\ApiKeyScope;
use App\Service\ApiKey\ManualApiKeyService;
use App\Service\Billing\PremiumFeatureGate;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * The API key a terminal gets at the end of a {@see CodingLogin}. Each sign-in
 * creates a key of its own, which reaches the models and nothing else, so one
 * computer can be cut off without touching the others.
 */
final readonly class CodingLoginKeys
{
    /** Shown on the API keys page; the terminal does not say which of the two it is. */
    private const NAME = 'Kilo Code / OpenCode, %s';

    public function __construct(
        private CodingLogin $login,
        private UserRepository $users,
        private ManualApiKeyService $apiKeys,
        private PremiumFeatureGate $premium,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool false when no terminal waits, or the login was decided before
     *
     * @throws ApiKeyPlanRequiredException when the plan of the account has no API access
     * @throws ApiKeyLimitReachedException when the account cannot hold another key
     */
    public function approve(string $code, User $user): bool
    {
        $this->premium->assertApiKeysAllowed($user);
        $this->apiKeys->assertBelowLimit((int) $user->getId());

        return $this->login->approve($code, (int) $user->getId());
    }

    /**
     * A question of the terminal. The key is in the answer once.
     *
     * @return array{status: CodingLoginStatus, key: ?string}
     */
    public function collect(string $code, string $ip): array
    {
        ['status' => $status, 'userId' => $userId] = $this->login->poll($code, $ip);
        $user = null === $userId ? null : $this->users->find($userId);
        if (!$user instanceof User) {
            return ['status' => null === $userId ? $status : CodingLoginStatus::Denied, 'key' => null];
        }

        try {
            $created = $this->apiKeys->create($user, [
                'name' => sprintf(self::NAME, $this->clock->now()->format('Y-m-d H:i')),
                'scopes' => [ApiKeyScope::API],
            ]);
        } catch (ApiKeyLimitReachedException) {
            return ['status' => CodingLoginStatus::Denied, 'key' => null];
        }
        $this->logger->info('Coding client signed in', ['user_id' => $userId, 'api_key_id' => $created['entity']->getId()]);

        return ['status' => CodingLoginStatus::Connected, 'key' => $created['plainKey']];
    }
}
