<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\AI\Credential\TurnCredentialResolver;
use App\AI\Credential\UserProviderKeyResolver;
use App\Entity\Model;
use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Desktop\DesktopAgentConfig;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Checks a `/v1/messages/count_tokens` request and builds the body Anthropic
 * counts. Counting is free upstream, so it skips everything a real turn pays
 * for: no MCP catalog fetch, no RAG or memory injection, no budget. The count
 * covers what the client sent; tools Synaplan would add to a real turn are not
 * part of it. A per-person limiter keeps a client in a loop from hammering
 * the provider through it.
 *
 * @phpstan-type CountReady array{ok: true, api_key: string, anthropic_beta: ?string, body: array<string, mixed>}
 * @phpstan-type CountRefused array{ok: false, status: int, error_type: string, message: string, headers: array<string, string>}
 */
final readonly class MessagesTokenCount
{
    public function __construct(
        private MessagesGatewayConfig $config,
        private MessagesModelResolver $modelResolver,
        private UserProviderKeyResolver $keyResolver,
        private PremiumFeatureGate $premiumFeatureGate,
        #[Autowire(service: 'limiter.messages_count_tokens')]
        private RateLimiterFactoryInterface $limiter,
        private ?DesktopAgentConfig $desktopAgentConfig = null,
        private ?DesktopOmittedModel $desktopOmittedModel = null,
    ) {
    }

    /**
     * @return CountReady|CountRefused
     */
    public function prepare(Request $request, User $user): array
    {
        $userId = (int) $user->getId();
        if (null !== $this->desktopAgentConfig
            && ApiSessionClient::DESKTOP === ApiSessionClient::fromRequest($request)
            && !$this->desktopAgentConfig->isEnabled($userId)) {
            return self::refuse(403, 'permission_error', 'Synaplan Desktop is turned off on this instance. The app cannot chat, pair, or run tasks until an admin turns it on under Features.');
        }
        if (!$this->config->isEnabled($userId)) {
            return self::refuse(403, 'permission_error', 'Messages gateway is disabled on this Synaplan instance.');
        }

        $limit = $this->limiter->create('user:'.$userId)->consume();
        if (!$limit->isAccepted()) {
            $wait = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return self::refuse(429, 'rate_limit_error', 'Too many token counts. Wait a moment, then retry.', ['Retry-After' => (string) $wait]);
        }

        $decoded = json_decode($request->getContent(), true);
        if (!\is_array($decoded)) {
            return self::refuse(400, 'invalid_request_error', 'Invalid JSON body.');
        }
        if (!isset($decoded['messages']) || !\is_array($decoded['messages']) || [] === $decoded['messages']) {
            return self::refuse(400, 'invalid_request_error', 'messages is required and must be a non-empty array.');
        }

        $requested = \is_string($decoded['model'] ?? null) ? $decoded['model'] : null;
        // Same rule as a real turn: a paired desktop that omits the model
        // counts against the account chat model it would chat with.
        $selected = null !== $this->desktopOmittedModel && $this->desktopOmittedModel->applies($request, $requested)
            ? $this->desktopOmittedModel->selectedModel($user)
            : null;
        $resolved = $selected instanceof Model ? $this->modelResolver->resolveSelected($selected) : $this->modelResolver->resolve($requested);
        if (null === $resolved) {
            return self::refuse(404, 'not_found_error', $this->modelResolver->notFoundMessage($requested, $userId));
        }
        if (!$selected instanceof Model && $this->modelResolver->isOutsideAllowList($userId, $resolved)) {
            return self::refuse(403, 'permission_error', (new ModelNotAllowedException($resolved['requested']))->getMessage());
        }
        if ('anthropic' !== $resolved['provider']) {
            return self::refuse(404, 'not_found_error', 'count_tokens is only available for Anthropic models. Claude Code will estimate locally.');
        }

        $credential = (new TurnCredentialResolver($this->keyResolver))
            ->forGateway($resolved['provider'], $userId, $this->config->allowOperatorKey($userId));
        if (!$credential->present && ApiSessionClient::DESKTOP === ApiSessionClient::fromRequest($request)) {
            // Not 401: the desktop app reads every 401 as "this computer was disconnected".
            return self::refuse(403, 'permission_error', 'This computer is still paired, but app chat has no provider key. Ask an admin to allow the instance key under Coding clients, or save your own provider key. Nothing was sent.');
        }
        if (!$credential->present) {
            return self::refuse(403, 'permission_error', 'No API key available for provider `anthropic`. Save your own key under Manage → Your AI accounts, or ask an admin to allow the server key under Manage → Developer & devices → Coding clients. Nothing was sent.');
        }
        if ('user' === $credential->keySource && !$this->premiumFeatureGate->isUnlockedFor($user)) {
            return self::refuse(403, 'permission_error', 'Using your own provider API key requires at least the Pro plan. Upgrade your Synaplan subscription to keep using BYO keys.');
        }

        $body = $decoded;
        unset($body['stream'], $body['max_tokens']);
        $body['model'] = $resolved['providerModelId'];

        return [
            'ok' => true,
            'api_key' => $credential->key,
            'anthropic_beta' => AnthropicBetaHeader::forKey($request->headers->get('anthropic-beta'), $credential->keySource),
            'body' => $body,
        ];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return CountRefused
     */
    private static function refuse(int $status, string $type, string $message, array $headers = []): array
    {
        return ['ok' => false, 'status' => $status, 'error_type' => $type, 'message' => $message, 'headers' => $headers];
    }
}
