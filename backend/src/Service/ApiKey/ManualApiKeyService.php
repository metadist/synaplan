<?php

declare(strict_types=1);

namespace App\Service\ApiKey;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Exception\ApiKeyLimitReachedException;
use App\Exception\InvalidApiKeyInputException;
use App\Repository\ApiKeyRepository;
use App\Security\ApiKeyScopeVocabulary;

/**
 * Keys a person creates and edits on the API keys page. The plan check stays
 * with the caller; this service checks the input and the key count.
 */
final readonly class ManualApiKeyService
{
    /** Active keys one account may hold. */
    public const MAX_ACTIVE_KEYS = 50;

    private const STATUSES = ['active', 'inactive'];

    public function __construct(
        private ApiKeyRepository $apiKeyRepository,
    ) {
    }

    /**
     * @param array<mixed> $data the request body
     *
     * @return array{entity: ApiKey, plainKey: string}
     *
     * @throws InvalidApiKeyInputException
     * @throws ApiKeyLimitReachedException
     */
    public function create(User $user, array $data): array
    {
        $name = ApiKeyInput::name($data['name'] ?? null);
        $scopes = \array_key_exists('scopes', $data)
            ? ApiKeyInput::scopes($data['scopes'])
            : ApiKeyScopeVocabulary::DEFAULT_SCOPES;
        $this->assertBelowLimit((int) $user->getId());

        // sk_ (3) + 58 hex chars = 61 chars (fits in VARCHAR(64))
        $plainKey = 'sk_'.bin2hex(random_bytes(29));

        $apiKey = new ApiKey();
        $apiKey->setOwner($user);
        $apiKey->setKey($plainKey);
        $apiKey->setName($name);
        $apiKey->setStatus('active');
        $apiKey->setScopes($scopes);
        $this->apiKeyRepository->save($apiKey);

        return ['entity' => $apiKey, 'plainKey' => $plainKey];
    }

    /**
     * Applies the fields the body sends. Nothing is stored when one is invalid.
     *
     * @param array<mixed> $data the request body
     *
     * @throws InvalidApiKeyInputException
     * @throws ApiKeyLimitReachedException
     */
    public function update(ApiKey $apiKey, array $data): void
    {
        $status = $data['status'] ?? null;
        if (null !== $status && !\in_array($status, self::STATUSES, true)) {
            throw new InvalidApiKeyInputException('Invalid status. Must be: active, inactive', 'status');
        }
        $name = \array_key_exists('name', $data) ? ApiKeyInput::name($data['name']) : null;
        $scopes = \array_key_exists('scopes', $data) ? ApiKeyInput::scopes($data['scopes']) : null;

        if ('active' === $status && 'active' !== $apiKey->getStatus()) {
            $this->assertBelowLimit($apiKey->getOwnerId());
        }

        if (\is_string($status)) {
            $apiKey->setStatus($status);
        }
        if (null !== $name) {
            $apiKey->setName($name);
        }
        if (null !== $scopes) {
            $apiKey->setScopes($scopes);
        }
        $this->apiKeyRepository->save($apiKey);
    }

    /** @throws ApiKeyLimitReachedException */
    public function assertBelowLimit(int $ownerId): void
    {
        if ($this->apiKeyRepository->countActiveByOwner($ownerId) >= self::MAX_ACTIVE_KEYS) {
            throw new ApiKeyLimitReachedException(self::MAX_ACTIVE_KEYS);
        }
    }
}
