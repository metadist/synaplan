<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Messages\ApiSessionClient;
use App\AI\OpenAI\OpenAiGatewayToolCatalog;
use App\AI\Provider\ChatSamplingFields;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\AI\ToolCalling\ToolCallingCapability;
use App\Entity\Model;
use App\Entity\User;
use App\Service\Office\Assistant\EditorKnowledge;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns a checked Chat Completions request into the options of one provider
 * call.
 *
 * A field the provider cannot honour in a way the client would notice is
 * refused with 400 rather than dropped: a JSON schema the model cannot
 * enforce, tools next to a schema where the provider takes only one, an image
 * link the provider cannot fetch. Fields that only nudge the sampling (seed,
 * penalties, stop on some upstreams) are left out where an upstream does not
 * document them; {@see ChatSamplingFields} owns that list.
 */
final readonly class OpenAiChatProviderOptions
{
    private const USER_HASH_PREFIX = 'syn-';

    /** Keeps this HMAC apart from every other use of the kernel secret. */
    private const USER_HASH_CONTEXT = 'openai-chat-end-user';

    public function __construct(
        private OpenAiToolCallingGate $toolCallingGate,
        #[Autowire('%kernel.secret%')]
        private string $userHashKey,
        private ?ProviderCatalog $catalog = null,
        private StructuredOutputCapability $structuredOutput = new StructuredOutputCapability(),
        private ToolCallingCapability $toolCalling = new ToolCallingCapability(),
        private ?EditorKnowledge $editorKnowledge = null,
    ) {
    }

    public function toolsAllowed(Model $model): bool
    {
        return $this->toolCallingGate->allows($model);
    }

    /**
     * The tools of Synaplan for this call: those the client asked for, and the
     * one the office editor gets without asking.
     *
     * @return list<string> names from {@see OpenAiGatewayToolCatalog}
     */
    public function serverTools(User $user, OpenAiChatCompletionRequest $parsed, OpenAiChatCaller $caller, Model $model): array
    {
        if ('none' === $parsed->toolChoice || !$this->toolsAllowed($model)) {
            return [];
        }
        $forEditor = $caller->isEditor && $parsed->requestsTools() && true === $this->editorKnowledge?->isOffered($user);

        return $forEditor ? [...$parsed->flags->serverTools, OpenAiGatewayToolCatalog::EDITOR_KNOWLEDGE] : $parsed->flags->serverTools;
    }

    /**
     * @param array{provider: string, providerModelId: string, displayModel: string, model_id: int, entity: Model} $resolvedModel
     * @param list<array<string, mixed>>                                                                           $messages
     * @param string                                                                                               $client        a client id of {@see ApiSessionClient}
     *
     * @return array<string, mixed>
     *
     * @throws OpenAiChatCompletionRequestException when the provider cannot honour a field
     */
    public function build(OpenAiChatCompletionRequest $parsed, array $resolvedModel, array $messages, int $userId, bool $serverTools, string $client = ApiSessionClient::OPENAI_API): array
    {
        $this->refuseImageLinks($resolvedModel, $messages);

        $options = array_merge([
            'model' => $resolvedModel['providerModelId'],
            'provider' => $resolvedModel['provider'],
            'include_usage' => $parsed->includeUsage,
            'usage_source' => ApiSessionClient::usageSource($client),
        ], $parsed->providerToolOptions());
        if (null !== $parsed->temperature) {
            $options['temperature'] = $parsed->temperature;
        }
        if (null !== $parsed->maxTokens) {
            $options['max_tokens'] = $parsed->maxTokensWithin($resolvedModel['entity']->getMaxOutputTokens());
        }

        $schema = $this->structuredOutputFor($parsed, $resolvedModel, $serverTools);
        if (null !== $schema) {
            $options['structured_output'] = $schema;
        }

        return $options + $this->sampling($parsed->flags->passThrough, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampling(OpenAiChatPassThrough $fields, int $userId): array
    {
        $out = [];
        if ([] !== $fields->stop) {
            $out[ChatSamplingFields::STOP] = $fields->stop;
        }
        if (null !== $fields->seed) {
            $out[ChatSamplingFields::SEED] = $fields->seed;
        }
        if (null !== $fields->presencePenalty) {
            $out[ChatSamplingFields::PRESENCE_PENALTY] = $fields->presencePenalty;
        }
        if (null !== $fields->frequencyPenalty) {
            $out[ChatSamplingFields::FREQUENCY_PENALTY] = $fields->frequencyPenalty;
        }
        if (null !== $fields->user) {
            // Keyed per account so the same client id in two accounts never
            // links them, and the raw id (often an email) never leaves.
            $out[ChatSamplingFields::END_USER] = self::USER_HASH_PREFIX.substr(hash_hmac('sha256', self::USER_HASH_CONTEXT."\n".$userId.':'.$fields->user, $this->userHashKey), 0, 32);
        }

        return $out;
    }

    /**
     * @param array{provider: string, providerModelId: string, displayModel: string, model_id: int, entity: Model} $resolvedModel
     */
    private function structuredOutputFor(OpenAiChatCompletionRequest $parsed, array $resolvedModel, bool $serverTools): ?StructuredOutputSchema
    {
        $format = $parsed->flags->passThrough->responseFormat;
        if (null === $format) {
            return null;
        }

        $provider = $resolvedModel['provider'];
        if (!$this->structuredOutput->supports($provider, $resolvedModel['providerModelId'], $parsed->stream)) {
            $streamOnly = $parsed->stream && $this->structuredOutput->supports($provider, $resolvedModel['providerModelId'], false);
            throw new OpenAiChatCompletionRequestException(sprintf('The model `%s` cannot return structured output%s. Remove response_format%s.', $resolvedModel['displayModel'], $streamOnly ? ' while streaming' : '', $streamOnly ? ' or set stream to false' : ' or choose another model'), 'unsupported_parameter', 'response_format');
        }
        if (([] !== $parsed->tools || $serverTools) && $this->toolCalling->conflictsWithStructuredOutput($provider)) {
            throw new OpenAiChatCompletionRequestException(sprintf('The model `%s` cannot take tools and response_format in one request. Send one of them.', $resolvedModel['displayModel']), 'unsupported_parameter', 'response_format');
        }

        if ('json_object' === $format['type']) {
            return new StructuredOutputSchema('json_object', ['type' => 'object'], false);
        }

        // OpenAiChatRequestRules::acceptedFields() checked the shape.
        $spec = \is_array($format['json_schema'] ?? null) ? $format['json_schema'] : [];
        $schema = \is_array($spec['schema'] ?? null) && [] !== $spec['schema'] ? $spec['schema'] : ['type' => 'object'];

        return new StructuredOutputSchema((string) ($spec['name'] ?? 'response'), $schema, true === ($spec['strict'] ?? false));
    }

    /**
     * @param array{provider: string, providerModelId: string, displayModel: string, model_id: int, entity: Model} $resolvedModel
     * @param list<array<string, mixed>>                                                                           $messages
     */
    private function refuseImageLinks(array $resolvedModel, array $messages): void
    {
        $rule = ($this->catalog ?? ProviderCatalog::builtIn())->find($resolvedModel['provider'])?->dialects->inlineImages;
        if (null === $rule || $rule->acceptsLinks()) {
            return;
        }
        foreach ($messages as $i => $message) {
            $content = $message['content'] ?? null;
            if (!\is_array($content)) {
                continue;
            }
            foreach ($content as $j => $part) {
                $image = \is_array($part) && 'image_url' === ($part['type'] ?? null) ? ($part['image_url'] ?? null) : null;
                $url = \is_array($image) ? ($image['url'] ?? null) : $image;
                if (\is_string($url) && !str_starts_with($url, 'data:')) {
                    throw new OpenAiChatCompletionRequestException(sprintf('The model `%s` takes images as base64 data URLs only. Send the image inline instead of a link.', $resolvedModel['displayModel']), 'invalid_image_url', sprintf('messages[%d].content[%d].image_url', $i, $j));
                }
            }
        }
    }
}
