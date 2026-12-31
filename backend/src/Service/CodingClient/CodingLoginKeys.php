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
 * creates a key of its own, so one computer can be cut off without touching
 * the others. The person allowed the use of the models and nothing else, and
 * that is all the key reaches ({@see ApiKeyScope::MODELS}).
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
     * @param string    $ip    the address of the person's browser
     * @param bool|null $shown what the person was told about the network of the terminal
     *
     * @return bool false when no terminal waits, or the login was decided before
     *
     * @throws ApiKeyPlanRequiredException when the plan of the account has no API access
     * @throws ApiKeyLimitReachedException when the account cannot hold another key
     * @throws CodingLoginMovedException   when the person has to look again
     */
    public function approve(string $code, User $user, string $ip, ?bool $shown): bool
    {
        $this->premium->assertApiKeysAllowed($user);
        $this->apiKeys->assertBelowLimit((int) $user->getId());

        return $this->login->approve($code, (int) $user->getId(), $ip, $shown);
    }

    /**
     * A question of the terminal. The key is in the answer once. The login
     * counts as connected only when the key exists; without one it lapses, and
     * the person runs the command again.
     *
     * @param int $expiresAt when the terminal has to give up, as a Unix time
     *
     * @return array{status: CodingLoginStatus, key: ?string}
     */
    public function collect(string $code, int $expiresAt, string $ip): array
    {
        ['status' => $status, 'userId' => $userId] = $this->login->poll($code, $expiresAt, $ip);
        if (null === $userId) {
            return ['status' => $status, 'key' => null];
        }

        $key = null;
        try {
            $key = $this->newKey($userId);
        } finally {
            $this->login->finish($code, null !== $key);
        }

        return ['status' => null === $key ? CodingLoginStatus::Expired : CodingLoginStatus::Connected, 'key' => $key];
    }

    /** Null when the account is gone, or was filled with keys since the person allowed the login. */
    private function newKey(int $userId): ?string
    {
        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            return null;
        }
        try {
            $created = $this->apiKeys->create($user, [
                'name' => sprintf(self::NAME, $this->clock->now()->format('Y-m-d H:i')),
                'scopes' => [ApiKeyScope::MODELS],
            ]);
        } catch (ApiKeyLimitReachedException) {
            $this->logger->info('Coding client got no key: the account cannot hold another one', ['user_id' => $userId]);

            return null;
        }
        $this->logger->info('Coding client signed in', ['user_id' => $userId, 'api_key_id' => $created['entity']->getId()]);

        return $created['plainKey'];
    }
}
