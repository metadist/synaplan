<?php

declare(strict_types=1);

namespace App\Controller;

use App\AI\Messages\ClaudeCodeTurnText;
use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\Entity\Model;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Security\ModelsOnlyKey;
use App\Service\Agent\AgentRuntimeResolver;
use App\Service\Agent\AssistantAliasResolver;
use App\Service\Api\GatewayErrorMapper;
use App\Service\Api\OpenAiChatCaller;
use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiChatCompletionRequestException;
use App\Service\Api\OpenAiChatCompletionResponder;
use App\Service\Api\OpenAiChatProviderOptions;
use App\Service\Api\OpenAiChatRunner;
use App\Service\Api\OpenAiChatStream;
use App\Service\Api\OpenAiChatTurn;
use App\Service\Api\OpenAiGatewayAdmission;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\CodingClient\CodingModels;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Usage\FacadeMeteredChat;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * OpenAI-compatible API endpoints.
 *
 * Allows any OpenAI SDK to use Synaplan as a drop-in replacement
 * by pointing the base_url to this server's /v1/ path.
 */
#[OA\Tag(name: 'OpenAI Compatible', description: 'Drop-in compatible endpoints for OpenAI SDKs')]
class OpenAICompatibleController extends AbstractController
{
    use ReadsRequestId;

    public function __construct(
        private OpenAiChatRunner $chatRunner,
        private OpenAiGatewayModels $gatewayModels,
        private OpenAiModelList $modelList,
        private RateLimitService $rateLimitService,
        private MessagesGatewayConfig $messagesGatewayConfig,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        private OpenAiChatProviderOptions $providerOptions,
        private ?AssistantAliasResolver $assistantAliases = null,
        private ?AgentRuntimeResolver $agentRuntimeResolver = null,
    ) {
    }

    #[Route('/v1/chat/completions', name: 'openai_chat_completions', methods: ['POST'])]
    #[OA\Post(
        path: '/v1/chat/completions',
        summary: 'Create a chat completion (OpenAI-compatible)',
        description: 'Generates a chat completion. Accepts the same request format as the OpenAI API. Supports streaming via SSE when stream=true. Client tools are relayed as finish_reason=tool_calls when the resolved model passes the dual tool-calling gate.',
        security: [['Bearer' => []]],
        tags: ['OpenAI Compatible']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['messages'],
            properties: [
                new OA\Property(property: 'model', type: 'string', example: 'gpt-4o', description: 'Model ID (providerId from Synaplan). Falls back to user default if omitted.'),
                new OA\Property(
                    property: 'messages',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'role', type: 'string', enum: ['system', 'user', 'assistant', 'tool']),
                            new OA\Property(property: 'content', description: 'String or array of content parts'),
                            new OA\Property(property: 'tool_calls', type: 'array', items: new OA\Items(type: 'object')),
                            new OA\Property(property: 'tool_call_id', type: 'string'),
                        ]
                    ),
                    example: [['role' => 'user', 'content' => 'Hello!']]
                ),
                new OA\Property(property: 'temperature', type: 'number', example: 0.7),
                new OA\Property(property: 'max_tokens', type: 'integer', example: 4096),
                new OA\Property(property: 'stream', type: 'boolean', example: false),
                new OA\Property(property: 'incognito', type: 'boolean', example: false, description: 'Process this call and store nothing. When true, no session chat, message, or digest row is created.'),
                new OA\Property(property: 'synaplan_tools', type: 'array', items: new OA\Items(type: 'string', enum: ['web_search', 'mcp', 'code_execution']), example: ['web_search'], description: 'Synaplan tools the model may use on this call; absent means none. web_search: Brave search. mcp: your connected read-only MCP servers. code_execution: the sandbox, needs the compute:run scope. Ignored with tool_choice none. Requires a model with synaplan:tool_use.'),
                new OA\Property(
                    property: 'tools',
                    type: 'array',
                    description: 'OpenAI function declarations. Requires a model with synaplan:tool_use.',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'type', type: 'string', example: 'function'),
                            new OA\Property(
                                property: 'function',
                                properties: [
                                    new OA\Property(property: 'name', type: 'string', example: 'get_weather'),
                                    new OA\Property(property: 'description', type: 'string'),
                                    new OA\Property(property: 'parameters', type: 'object'),
                                ],
                                type: 'object'
                            ),
                        ],
                        type: 'object'
                    )
                ),
                new OA\Property(property: 'tool_choice', description: 'auto | none | required | {type:function,function:{name}}'),
                new OA\Property(property: 'parallel_tool_calls', type: 'boolean', example: true),
                new OA\Property(property: 'response_format', type: 'object', example: ['type' => 'json_object'], description: 'text (default), json_object, or json_schema with json_schema: {name, schema, strict}. Translated to the provider\'s own schema mode; 400 unsupported_parameter when the model cannot honour it.'),
                new OA\Property(property: 'stop', description: 'A string or up to 4 strings that end the answer. Sent where the provider documents it.', example: ['END']),
                new OA\Property(property: 'seed', type: 'integer', example: 42, description: 'Best-effort repeatable sampling. Sent where the provider documents it.'),
                new OA\Property(property: 'presence_penalty', type: 'number', minimum: -2, maximum: 2, example: 0),
                new OA\Property(property: 'frequency_penalty', type: 'number', minimum: -2, maximum: 2, example: 0),
                new OA\Property(property: 'user', type: 'string', maxLength: 256, example: 'customer-1234', description: 'Your end-user id. The provider receives only a keyed hash of it.'),
                new OA\Property(
                    property: 'stream_options',
                    properties: [
                        new OA\Property(property: 'include_usage', type: 'boolean', example: true),
                    ],
                    type: 'object'
                ),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Chat completion response (non-streaming) or SSE stream (streaming)',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'id', type: 'string', example: 'chatcmpl-synaplan-abc123'),
                new OA\Property(property: 'object', type: 'string', example: 'chat.completion'),
                new OA\Property(property: 'created', type: 'integer', example: 1700000000),
                new OA\Property(property: 'model', type: 'string', example: 'gpt-4o'),
                new OA\Property(
                    property: 'choices',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'index', type: 'integer', example: 0),
                            new OA\Property(
                                property: 'message',
                                properties: [
                                    new OA\Property(property: 'role', type: 'string', example: 'assistant'),
                                    new OA\Property(property: 'content', type: 'string', example: 'Hello! How can I help?', nullable: true),
                                    new OA\Property(property: 'tool_calls', type: 'array', items: new OA\Items(type: 'object')),
                                ],
                                type: 'object'
                            ),
                            new OA\Property(property: 'finish_reason', type: 'string', example: 'stop'),
                        ]
                    )
                ),
                new OA\Property(
                    property: 'usage',
                    properties: [
                        new OA\Property(property: 'prompt_tokens', type: 'integer', example: 0),
                        new OA\Property(property: 'completion_tokens', type: 'integer', example: 0),
                        new OA\Property(property: 'total_tokens', type: 'integer', example: 0),
                        new OA\Property(
                            property: 'prompt_tokens_details',
                            description: 'Present when the provider read a part of the prompt from its cache',
                            properties: [new OA\Property(property: 'cached_tokens', type: 'integer', example: 16192)],
                            type: 'object'
                        ),
                    ],
                    type: 'object'
                ),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid request: a field with a value it does not accept (error.param names it), tools not supported on this model, response_format the model cannot honour (unsupported_parameter), or an image link the provider cannot fetch (invalid_image_url)')]
    #[OA\Response(response: 413, description: 'The request body is larger than 50 MB')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'The plan of the account does not include the named model (model_not_in_plan), or the group allow-list does not contain it (model_not_allowed). With a key for the models only: the request names an assistant or synaplan_tools (insufficient_scope), or a Claude model while the administrator has not allowed Claude for coding clients (model_not_allowed)')]
    #[OA\Response(response: 404, description: 'No active chat model has that id (model_not_found); a named model never falls back to the default')]
    #[OA\Response(response: 429, description: 'Rate limit or budget exceeded')]
    public function chatCompletions(Request $request, #[CurrentUser] ?User $user): Response
    {
        if (!$user) {
            return $this->openAiError('Authentication required', 'invalid_request_error', 'invalid_api_key', 401);
        }

        try {
            $parsed = OpenAiChatCompletionRequest::fromJson($request->getContent());
            OpenAiGatewayAdmission::assertCovered($request, $parsed);
            $caller = OpenAiChatCaller::of($request, $parsed->messages);
            $isStep = OpenAiGatewayAdmission::admitTurn($this->rateLimitService, $this->chatRunner->issuedToolCalls, $user, $caller, $parsed->flags->serverTools);

            return $this->dispatchChatCompletion($user, $parsed, $caller, $isStep);
        } catch (OpenAiChatCompletionRequestException $e) {
            return $this->openAiError($e->getMessage(), 'invalid_request_error', $e->errorCode, 'request_too_large' === $e->errorCode ? 413 : 400, $e->param);
        } catch (OpenAiGatewayException $e) {
            return $e->toResponse();
        }
    }

    #[Route('/v1/models', name: 'openai_list_models', methods: ['GET'])]
    #[OA\Get(
        path: '/v1/models',
        summary: 'List available models (OpenAI-compatible)',
        description: 'Returns every active model the caller may use, filtered by the group allow-list, one row per id. synaplan:kind names the route that takes it: chat, embedding, image, video, speech or transcription. Models that pass the dual tool-calling gate include capabilities: ["synaplan:tool_use"].',
        security: [['Bearer' => []]],
        tags: ['OpenAI Compatible']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of models',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'object', type: 'string', example: 'list'),
                new OA\Property(
                    property: 'data',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'string', example: 'gpt-4o'),
                            new OA\Property(property: 'object', type: 'string', example: 'model'),
                            new OA\Property(property: 'created', type: 'integer', example: 1700000000),
                            new OA\Property(property: 'owned_by', type: 'string', example: 'openai'),
                            new OA\Property(property: 'name', type: 'string', example: 'GPT-4o'),
                            new OA\Property(property: 'context_window', type: 'integer', example: 128000, description: 'Chat models: how many tokens the model takes, when known'),
                            new OA\Property(property: 'max_completion_tokens', type: 'integer', example: 16384, description: 'Chat models: how many tokens the model writes at most, when known'),
                            new OA\Property(property: 'synaplan:kind', type: 'string', enum: ['chat', 'embedding', 'image', 'video', 'speech', 'transcription'], example: 'chat'),
                            new OA\Property(
                                property: 'capabilities',
                                type: 'array',
                                items: new OA\Items(type: 'string'),
                                example: ['synaplan:tool_use']
                            ),
                        ]
                    )
                ),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    public function listModels(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->openAiError('Authentication required', 'invalid_request_error', 'invalid_api_key', 401);
        }

        $data = $this->modelList->forUser((int) $user->getId());
        if (!ModelsOnlyKey::sent($request)) {
            $data = [...$data, ...($this->assistantAliases?->listAliases($user) ?? [])];
        }

        return new JsonResponse([
            'object' => 'list',
            'data' => $data,
        ]);
    }

    private function dispatchChatCompletion(User $user, OpenAiChatCompletionRequest $parsed, OpenAiChatCaller $caller, bool $isStep): Response
    {
        $messages = $parsed->messages;
        $optionsProfile = null;
        if ($this->assistantAliases?->isAlias($parsed->model)) {
            $alias = $this->assistantAliases->resolveAlias($user, (string) $parsed->model);
            if (null === $alias) {
                return $this->openAiError(
                    sprintf('The model `%s` does not exist or is not available.', (string) $parsed->model),
                    'invalid_request_error',
                    'model_not_found',
                    404,
                );
            }
            $resolvedModel = $this->resolveChatModel(null === $alias['chatModel'] ? null : (string) $parsed->model, $user->getId(), $alias['chatModel']);
            if ('' !== $alias['instruction']) {
                array_unshift($messages, ['role' => 'system', 'content' => $alias['instruction']]);
            }
            $agentId = $alias['agent']->getId();
            if (null !== $agentId && null !== $this->agentRuntimeResolver) {
                try {
                    $optionsProfile = $this->agentRuntimeResolver->resolve((int) $agentId, $user, false, null);
                } catch (\Throwable) {
                    $optionsProfile = null;
                }
            }
        } else {
            $resolvedModel = $this->resolveChatModel($parsed->model, $user->getId(), claudeAllowed: !$caller->modelsOnly || $this->messagesGatewayConfig->allowOperatorKey($user->getId()));
        }
        if ($resolvedModel instanceof OpenAiGatewayException) {
            return $resolvedModel->toResponse();
        }

        $gateAllows = $this->providerOptions->toolsAllowed($resolvedModel['entity']);
        if ($parsed->requestsTools() && !$gateAllows) {
            return $this->openAiError(
                sprintf('The model `%s` does not support tools.', $resolvedModel['displayModel']),
                'invalid_request_error',
                'tools_not_supported',
                400,
            );
        }

        $serverTools = $gateAllows && 'none' !== $parsed->toolChoice && [] !== $parsed->flags->serverTools;
        try {
            $options = $this->providerOptions->build($parsed, $resolvedModel, $messages, (int) $user->getId(), $serverTools);
        } catch (OpenAiChatCompletionRequestException $e) {
            return $this->openAiError($e->getMessage(), 'invalid_request_error', $e->errorCode, 400, $e->param);
        }
        if (null !== $optionsProfile) {
            $options['runtime_profile'] = $optionsProfile;
        }
        if ($serverTools) {
            $options = array_merge($options, ['server_tool_loop' => true, OpenAiGatewayToolLoop::DEMO_HOURLY_CAP_WAIVED => $caller->gated, OpenAiGatewayToolLoop::SERVER_TOOLS => $parsed->flags->serverTools]);
        }

        $this->logger->info('OpenAI-compatible chat request', [
            'user_id' => $user->getId(),
            'model_requested' => $parsed->model,
            'model_resolved' => $resolvedModel['providerModelId'],
            'provider' => $resolvedModel['provider'],
            'stream' => $parsed->stream,
            'messages_count' => count($messages),
            'tools' => count($parsed->tools),
        ]);

        $turn = new OpenAiChatTurn($user, $messages, $options, $resolvedModel['displayModel'], $resolvedModel['model_id'], $caller, $isStep && OpenAiGatewayAdmission::admitStep($this->rateLimitService, $user, $resolvedModel['entity']), $parsed->flags->incognito);

        return $parsed->stream ? $this->handleStream($turn) : $this->handleNonStream($turn);
    }

    private function handleNonStream(OpenAiChatTurn $turn): JsonResponse
    {
        try {
            $result = $this->chatRunner->complete($turn);
            $payload = OpenAiChatCompletionResponder::nonStreamPayload($turn->id, $turn->created, $turn->model, $result);
            $toolCalls = is_array($payload['choices'][0]['message']['tool_calls'] ?? null)
                ? $payload['choices'][0]['message']['tool_calls']
                : [];
            $content = is_string($result['content'] ?? null) ? $result['content'] : '';
            $this->recordTurn($turn, $result, $content, OpenAiChatCompletionResponder::responseTextForMetering($content, $toolCalls), false);

            return new JsonResponse($payload);
        } catch (\Throwable $e) {
            $error = GatewayErrorMapper::fromThrowable($e, $this->currentRequestId());

            $this->logger->error('OpenAI-compatible chat failed', [
                'error' => $e->getMessage(),
                'user_id' => $turn->user->getId(),
                'status' => $error->status,
            ]);

            return new JsonResponse($error->openAiBody(), $error->status, $error->headers);
        }
    }

    private function handleStream(OpenAiChatTurn $turn): StreamedResponse
    {
        // Read now: the request stack is empty once the callback runs.
        $requestId = $this->currentRequestId();

        return new StreamedResponse(function () use ($turn, $requestId): void {
            set_time_limit(0);
            ignore_user_abort(true);
            $stream = new OpenAiChatStream($turn->id, $turn->created, $turn->model);
            $stream->open();
            try {
                $result = $this->chatRunner->stream($turn, $stream);
                $usage = is_array($result['usage'] ?? null) ? $result['usage'] : [];
                $stream->finish(!empty($turn->options['include_usage']) ? $usage : null);
                $this->recordTurn($turn, $result, $stream->text(), $stream->answer(), $stream->interrupted());
            } catch (\Throwable $e) {
                $error = GatewayErrorMapper::fromThrowable($e, $requestId);
                $stream->fail($error->openAiBody());

                $this->logger->error('OpenAI-compatible stream failed', [
                    'error' => $e->getMessage(),
                    'user_id' => $turn->user->getId(),
                    'status' => $error->status,
                ]);
            }
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Meters the answer and notes it in the session chat.
     *
     * A coding agent's tool calls carry the files it writes and the commands
     * it runs. They count as output, but the session chat gets the text only.
     *
     * @param array<string, mixed> $result      what the provider reported
     * @param string               $text        what the model said
     * @param string               $answer      the same plus a note for each tool call
     * @param bool                 $interrupted the client left before the end
     */
    private function recordTurn(OpenAiChatTurn $turn, array $result, string $text, string $answer, bool $interrupted): void
    {
        $loopNotes = is_array($result['loop_notes'] ?? null) ? $result['loop_notes'] : [];
        if ([] !== $loopNotes) {
            $text = trim($text."\n".implode("\n", $loopNotes));
            $answer = trim($answer."\n".implode("\n", $loopNotes));
        }

        $this->recordChatUsage($turn, FacadeMeteredChat::messages($result, 'OPENAI_API', $this->lastUserText($turn->messages), $answer, [
            'model_id' => $turn->modelId,
        ]));
        $this->dispatchSessionSummary($turn, $text, $interrupted);
    }

    /**
     * Queue the debounced per-session summary (rolling summary chat + usage
     * trail). {@see OpenAiChatCaller::sessionKey()} says which session it is.
     * A request that returns a tool result repeats the person's message, so
     * only its answer is noted.
     *
     * Shares MESSAGES_GATEWAY.SESSION_SUMMARY_ENABLED with the Anthropic
     * gateway: one switch governs "summarize my API traffic".
     */
    private function dispatchSessionSummary(OpenAiChatTurn $turn, string $responseText, bool $interrupted): void
    {
        $userId = (int) $turn->user->getId();
        if ($turn->incognito || !$this->messagesGatewayConfig->isSessionSummaryEnabled($userId)) {
            return;
        }

        $firstUserMessage = '';
        foreach ($turn->messages as $message) {
            if ('' === $firstUserMessage && 'user' === ($message['role'] ?? '')) {
                $firstUserMessage = $this->contentToText($message['content'] ?? '');
            }
        }

        // Without any user content the session key would degenerate to a
        // constant per-user hash and merge unrelated sessions — skip instead.
        // A client that asks for a title sends the conversation as its text.
        if ('' === $firstUserMessage || ClaudeCodeTurnText::isSideRequest($firstUserMessage)) {
            return;
        }

        $visibleRequest = ClaudeCodeTurnText::visibleRequest($this->lastUserText($turn->messages));
        if ('' === $visibleRequest) {
            return;
        }

        $cap = ApiSessionSummaryService::EXCERPT_MAX_CHARS;
        $request = $turn->caller->continuesTurn ? '' : mb_substr($visibleRequest, 0, $cap);
        if ('' === $request && '' === trim($responseText) && !$interrupted) {
            return;
        }

        try {
            $this->messageBus->dispatch(new SummarizeApiSessionCommand(
                userId: $userId,
                sessionKey: $turn->caller->sessionKey($userId, $firstUserMessage),
                client: $turn->caller->client,
                model: $turn->model,
                requestExcerpt: $request,
                responseExcerpt: mb_substr($responseText, 0, $cap),
                interrupted: $interrupted,
                summaryModelId: $turn->caller->keepsToItsModel() ? $turn->modelId : null,
            ));
        } catch (\Throwable $e) {
            $this->logger->warning('OpenAI-compatible: session summary dispatch failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);
        }
    }

    /**
     * Meter a completed chat call against the same `MESSAGES` action the
     * request was gated on. Metering runs after the answer is produced
     * (and, when streaming, after it has already been written to the wire), so
     * a bookkeeping failure must never turn a successful completion into a 500.
     *
     * The facade has written the tokens and the cost of a metered call to a
     * row of its own; the `MESSAGES` row then only counts a message. A step of
     * a turn that was counted before needs none.
     *
     * @param array<string, mixed> $metadata
     */
    private function recordChatUsage(OpenAiChatTurn $turn, array $metadata): void
    {
        if ($turn->isStep && FacadeMeteredChat::isMetered($metadata)) {
            return;
        }
        try {
            \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $turn->user, 'MESSAGES', $metadata);
        } catch (\Throwable $e) {
            $this->logger->error('OpenAI-compatible: recordUsage failed', [
                'error' => $e->getMessage(),
                'user_id' => $turn->user->getId(),
            ]);
        }
    }

    /**
     * Text of the last user turn, for metering and the session summary.
     *
     * @param list<array<string, mixed>> $messages
     */
    private function lastUserText(array $messages): string
    {
        foreach (array_reverse($messages) as $msg) {
            if ('user' !== ($msg['role'] ?? '')) {
                continue;
            }

            return $this->contentToText($msg['content'] ?? '');
        }

        return '';
    }

    /**
     * Readable text of an OpenAI-shaped `content` field.
     *
     * Content is a plain string for text-only turns and a list of content parts
     * as soon as the turn carries an image or audio. Metering, the session
     * summary and the activity trail all want the text a human would read, not
     * the base64 payload of the attachment.
     */
    private function contentToText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (!is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;
                continue;
            }
            if (!is_array($part)) {
                continue;
            }

            $text = match ((string) ($part['type'] ?? '')) {
                'text' => is_string($part['text'] ?? null) ? $part['text'] : '',
                'image_url' => '[image]',
                'input_audio' => '[audio]',
                'file' => '[file]',
                default => '',
            };
            if ('' !== $text) {
                $parts[] = $text;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * A configured CHAT or SORT default wins on identity; SORT matching a chat
     * row is the free-sort custom-endpoint case.
     *
     * The chat model of a published assistant is taken as it is, once the
     * seat of the caller reaches it.
     *
     * @return array{provider: string, providerModelId: string, displayModel: string, model_id: int, entity: Model}|OpenAiGatewayException
     */
    private function resolveChatModel(?string $requested, int $userId, ?Model $ofAssistant = null, bool $claudeAllowed = true): array|OpenAiGatewayException
    {
        try {
            $model = null !== $ofAssistant
                ? $this->gatewayModels->ofAssistant($ofAssistant, (string) $requested, $userId)
                : $this->gatewayModels->ofChat($requested, $userId);

            return $claudeAllowed || !CodingModels::isClaude($model)
                ? $this->resolvedFromEntity($model)
                : OpenAiGatewayException::claudeNotForCodingClients();
        } catch (OpenAiGatewayException $e) {
            return $e;
        }
    }

    /**
     * @return array{provider: string, providerModelId: string, displayModel: string, model_id: int, entity: Model}
     */
    private function resolvedFromEntity(Model $model): array
    {
        return [
            'provider' => strtolower($model->getService()),
            'providerModelId' => $model->getProviderId(),
            'displayModel' => $model->getProviderId(),
            'model_id' => (int) $model->getId(),
            'entity' => $model,
        ];
    }

    private function openAiError(string $message, string $type, string $code, int $httpStatus, ?string $param = null): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'message' => $message,
                'type' => $type,
                'param' => $param,
                'code' => $code,
            ],
        ], $httpStatus);
    }
}
