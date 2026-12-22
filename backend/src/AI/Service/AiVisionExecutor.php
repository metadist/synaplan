<?php

declare(strict_types=1);

namespace App\AI\Service;

use App\AI\Exception\ProviderException;
use App\AI\Interface\MeteredVisionProviderInterface;
use App\AI\Interface\VisionProviderInterface;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Pipeline\AiUsage;
use App\AI\Stream\VisibleAnswer;
use App\AI\Vision\VisionReply;
use App\Service\Billing\SeatVisionCall;
use App\Service\File\VisionReplyText;
use App\Service\ModelConfigService;
use App\Service\Usage\VisionUsageMeter;
use Psr\Log\LoggerInterface;

/**
 * Vision provider candidate selection, fallback chain and pipeline execution
 * behind {@see AiFacade::analyzeImage()}.
 *
 * Every call that answers is metered ({@see VisionUsageMeter}); the result
 * carries `facade_charged_cost` the same way {@see AiFacade::chat()} does.
 *
 * `content` is the answer without the reasoning a model wrote into it. It is
 * empty when the model wrote nothing else; `answer_cut` then tells a reply
 * that ended while the model was still reasoning from one with nothing to say.
 *
 * A provider further down the chain is called with the model it picks by
 * itself. For an account on a seat each candidate is
 * asked about before its call ({@see SeatVisionCall}), and one the seat
 * does not reach is passed over. When the seat reaches none of them, the
 * analysis ends as a refused call does, and no provider is called.
 */
final readonly class AiVisionExecutor
{
    public function __construct(
        private ProviderRegistry $registry,
        private ModelConfigService $modelConfig,
        private AiCallPipeline $pipeline,
        private LoggerInterface $logger,
        private ?VisionUsageMeter $usageMeter = null,
        private ?SeatVisionCall $seat = null,
    ) {
    }

    /**
     * Reads the picture with the first candidate that answers.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     *
     * @throws AiCallRefusedException when a hook refuses the call, or the seat of the account reaches no candidate
     * @throws ProviderException      when every candidate that was called failed
     */
    public function analyzeImage(string $imagePath, string $prompt, ?int $userId = null, array $options = []): array
    {
        [$candidates, $modelOwnerProvider] = $this->resolveCandidates($imagePath, $userId, $options);
        $attempted = [];
        $lastException = null;
        $notInPlan = null;
        $called = false;

        foreach ($candidates as $candidate) {
            $candidateName = $candidate['name'];
            $normalizedCandidate = strtolower($candidateName);

            if (\in_array($normalizedCandidate, $attempted, true)) {
                continue;
            }
            $attempted[] = $normalizedCandidate;

            try {
                $provider = $this->registry->getVisionProvider($candidateName, $candidate['requireCapability']);
            } catch (ProviderException $e) {
                $this->logger->warning('AI vision provider not available', [
                    'provider' => $candidateName,
                    'require_capability' => $candidate['requireCapability'],
                    'error' => $e->getMessage(),
                ]);
                $lastException = $e;
                continue;
            }

            $candidateOptions = $options;
            $candidateOptions['provider'] = $candidateName;
            if (null !== $modelOwnerProvider && $modelOwnerProvider !== $normalizedCandidate) {
                unset($candidateOptions['model']);
            }

            // The seat of the account is asked about the model this call would use.
            $refusal = $this->seat?->refusal($userId, $provider->getName(), self::reportedModel($provider->getDefaultModels(), $candidateOptions, 'vision'));
            if (null !== $refusal) {
                $notInPlan = new AiCallRefusedException('policy', $refusal->getMessage(), $provider->getName(), $refusal);
                continue;
            }

            $called = true;
            try {
                return $this->attemptCandidate($provider, $imagePath, $prompt, $userId, $candidateOptions);
            } catch (AiCallRefusedException $refused) {
                throw $refused;
            } catch (ProviderException $e) {
                $this->logger->warning('AI vision provider failed: '.$provider->getName().' - '.$e->getMessage(), [
                    'provider' => $provider->getName(),
                    'error' => $e->getMessage(),
                ]);
                $lastException = $e;
            } catch (\Throwable $e) {
                $this->logger->error('AI vision provider error: '.$provider->getName().' - '.$e->getMessage(), [
                    'provider' => $provider->getName(),
                    'error' => $e->getMessage(),
                ]);
                $lastException = new ProviderException(
                    'Vision provider error: '.$e->getMessage(),
                    $provider->getName(),
                    null,
                    0,
                    $e,
                );
            }
        }

        // No provider was called because the seat reaches none of their models: that is the answer.
        if (null !== $notInPlan && !$called) {
            throw $notInPlan;
        }

        $this->logger->error('AI vision failed after exhausting providers', [
            'image' => basename($imagePath),
            'attempted' => $attempted,
        ]);

        throw $lastException ?? new ProviderException('Vision failed', 'unknown');
    }

    /**
     * @param array<string, mixed> $candidateOptions
     *
     * @return array<string, mixed>
     */
    private function attemptCandidate(
        VisionProviderInterface $provider,
        string $imagePath,
        string $prompt,
        ?int $userId,
        array $candidateOptions,
    ): array {
        $this->logger->info('AI vision request via '.$provider->getName(), [
            'provider' => $provider->getName(),
            'user_id' => $userId,
            'image' => basename($imagePath),
            'model' => $candidateOptions['model'] ?? null,
        ]);

        $reportedModel = self::reportedModel($provider->getDefaultModels(), $candidateOptions, 'vision');
        $call = new AiCall(
            capability: AiCapability::Vision,
            provider: $provider->getName(),
            model: $reportedModel,
            context: new AiCallContext(userId: $userId, source: AiCallSource::ChatWeb),
            payload: AiCallPayload::vision($imagePath, $prompt),
            options: AiCallOptions::fromArray($candidateOptions),
        );
        $answered = $this->pipeline->run(
            $call,
            static fn (AiCall $c): VisionReply => $provider instanceof MeteredVisionProviderInterface
                ? $provider->explainImageMetered((string) $c->payload->filePath, (string) $c->payload->prompt, $c->options->providerOptions)
                : new VisionReply($provider->explainImage((string) $c->payload->filePath, (string) $c->payload->prompt, $c->options->providerOptions)),
            static fn (mixed $value): ?AiUsage => $value instanceof VisionReply && [] !== $value->usage ? AiUsage::fromTokenArray($value->usage) : null,
        );
        $reply = $answered->value;
        $reply = $reply instanceof VisionReply ? $reply : new VisionReply(\is_string($reply) ? $reply : '');

        $result = [
            'content' => VisionReplyText::clean($reply->content),
            'answer_cut' => VisibleAnswer::reasoningSwallowedTheAnswer($reply->content),
            'provider' => $provider->getName(),
            'model' => $reportedModel,
            'usage' => $reply->usage,
        ];
        // Metered on the whole reply: the provider bills the reasoning too.
        $recorded = $this->usageMeter?->record($userId, $provider->getName(), $reportedModel, $call->options->modelId, $prompt, $reply, $answered->timings->latencyMs());
        if (null !== $recorded) {
            $result['facade_metered'] = true;
            $result['facade_charged_cost'] = $recorded->chargedCost;
            $result['facade_price_known'] = $recorded->priceKnown;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: list<array{name: string, requireCapability: bool}>, 1: ?string}
     */
    private function resolveCandidates(string $imagePath, ?int $userId, array &$options): array
    {
        $providerWasExplicit = \array_key_exists('provider', $options);
        $callerSuppliedModel = \array_key_exists('model', $options);
        $resolvedVisionProvider = null;

        if (!$providerWasExplicit && null !== $userId) {
            $visionDefault = $this->modelConfig->resolveVisionDefault($userId);
            $resolvedVisionProvider = $visionDefault['provider'];

            if (null !== $visionDefault['model_id']) {
                $options['provider'] = $visionDefault['provider'];
                $providerWasExplicit = true;
                if (null !== $visionDefault['model'] && !$callerSuppliedModel) {
                    $options['model'] = $visionDefault['model'];
                }
            }
        }

        $requestedProvider = $options['provider'] ?? $resolvedVisionProvider ?? $this->modelConfig->getDefaultProvider($userId, 'vision');
        $normalizedRequested = $requestedProvider ? strtolower((string) $requestedProvider) : null;
        $modelOwnerProvider = (isset($options['model']) && $normalizedRequested)
            ? $normalizedRequested
            : null;

        return [
            $this->buildCandidates($providerWasExplicit, \is_string($requestedProvider) ? $requestedProvider : null, $normalizedRequested, $userId, $imagePath, $options),
            $modelOwnerProvider,
        ];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<array{name: string, requireCapability: bool}>
     */
    private function buildCandidates(
        bool $providerWasExplicit,
        ?string $requestedProvider,
        ?string $normalizedRequested,
        ?int $userId,
        string $imagePath,
        array $options,
    ): array {
        $candidates = [];

        if (($providerWasExplicit || null !== $requestedProvider) && $requestedProvider && 'test' !== $normalizedRequested) {
            $candidates[] = [
                'name' => $requestedProvider,
                'requireCapability' => true,
            ];
        }

        $this->logger->info('AI vision request - provider selection', [
            'requested_provider' => $requestedProvider,
            'user_id' => $userId,
            'image' => basename($imagePath),
            'options' => $options,
        ]);

        $fallbackRequireCapability = true;
        $fallbackProviders = $this->registry->getAvailableProviders('vision', includeTest: false, requireCapability: true);

        if (empty($fallbackProviders)) {
            $this->logger->info('AI vision fallback: no DB-enabled providers, probing available providers with API keys', [
                'requested_provider' => $requestedProvider,
                'user_id' => $userId,
            ]);

            $fallbackProviders = $this->registry->getAvailableProviders('vision', includeTest: false, requireCapability: false);
            $fallbackRequireCapability = false;
        }

        foreach ($fallbackProviders as $fallbackName) {
            if ($normalizedRequested && null !== $requestedProvider && 0 === strcasecmp($fallbackName, $requestedProvider)) {
                continue;
            }

            $candidates[] = [
                'name' => $fallbackName,
                'requireCapability' => $fallbackRequireCapability,
            ];
        }

        if (empty($candidates)) {
            $this->logger->warning('AI vision: No real providers available, falling back to TestProvider (development only)', [
                'user_id' => $userId,
            ]);
            $candidates[] = [
                'name' => 'test',
                'requireCapability' => false,
            ];
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $options
     */
    private static function reportedModel(array $defaults, array $options, string $capability): string
    {
        $requested = $options['model'] ?? null;
        if (\is_string($requested) && '' !== trim($requested)) {
            return $requested;
        }

        $default = $defaults[$capability] ?? null;
        if (\is_string($default) && '' !== trim($default)) {
            return $default;
        }

        return 'unknown';
    }
}
