<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Service\AiFacade;
use App\Controller\OpenAICompatibleController;
use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Repository\ModelRepository;
use App\Security\ApiKeyScope;
use App\Service\Api\OpenAiChatProviderOptions;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\RecordedUsage;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class OpenAICompatibleControllerTest extends TestCase
{
    use OpenAiGatewayDoubles;

    // Intersection types so PHPStan sees both the collaborator API and PHPUnit's
    // mock API (`method()`/`expects()`) — avoids method.notFound baseline churn
    // every time a test stubs another method.
    private AiFacade&MockObject $aiFacade;
    private ModelRepository&MockObject $modelRepository;
    private ModelConfigService&MockObject $modelConfigService;
    private RateLimitService&MockObject $rateLimitService;
    private MessagesGatewayConfig&MockObject $messagesGatewayConfig;
    private MessageBusInterface&MockObject $messageBus;
    private LoggerInterface&MockObject $logger;
    private OpenAiToolCallingGate&MockObject $toolCallingGate;
    private OpenAiGatewayToolLoop&MockObject $toolLoop;
    private OpenAICompatibleController $controller;

    protected function setUp(): void
    {
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->modelRepository = $this->createMock(ModelRepository::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->messagesGatewayConfig = $this->createMock(MessagesGatewayConfig::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->toolCallingGate = $this->createMock(OpenAiToolCallingGate::class);
        $this->toolLoop = $this->createMock(OpenAiGatewayToolLoop::class);

        $this->controller = new OpenAICompatibleController(
            $this->chatRunner($this->aiFacade, $this->toolLoop),
            $this->gatewayModels($this->modelRepository, $this->modelConfigService),
            $this->modelList($this->modelRepository, $this->toolCallingGate),
            $this->turnMeter($this->rateLimitService),
            $this->messagesGatewayConfig,
            $this->messageBus,
            $this->logger,
            new OpenAiChatProviderOptions($this->toolCallingGate, 'test-secret'),
        );
    }

    public function testChatCompletionsRequiresAuth(): void
    {
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], '{}');

        $response = $this->controller->chatCompletions($request, null);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(401, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertArrayHasKey('error', $data);
        $this->assertSame('invalid_api_key', $data['error']['code']);
    }

    public function testChatCompletionsRequiresMessages(): void
    {
        $user = $this->createMockUser();
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], json_encode(['model' => 'gpt-4o']));
        $request->headers->set('Content-Type', 'application/json');

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(400, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertSame('missing_messages', $data['error']['code']);
    }

    public function testChatCompletionsRejectsInvalidJson(): void
    {
        $user = $this->createMockUser();
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], 'not-json');

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(400, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertSame('invalid_json', $data['error']['code']);
    }

    public function testChatCompletionsNonStreamingReturnsOpenAIFormat(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true]);

        // The named model resolves to an active chat row; an unknown name is a
        // 404 and never falls back to the default model.
        $model = $this->createMock(Model::class);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('chat');
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getProviderId')->willReturn('gpt-4o');
        $model->method('getId')->willReturn(5);
        $this->modelRepository->method('findActiveByTagAndIdentity')->willReturnCallback(static fn (string $tag, string $identity): ?Model => 'chat' === $tag && 'gpt-4o' === $identity ? $model : null);

        $this->aiFacade->method('chat')->willReturn([
            'content' => 'Hello! How can I help?',
            'provider' => 'openai',
            'model' => 'gpt-4o',
            'usage' => [],
        ]);

        $body = json_encode([
            'model' => 'gpt-4o',
            'messages' => [['role' => 'user', 'content' => 'Hello!']],
        ]);
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], $body);
        $request->headers->set('Content-Type', 'application/json');

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertSame('chat.completion', $data['object']);
        $this->assertStringStartsWith('chatcmpl-synaplan-', $data['id']);
        $this->assertIsInt($data['created']);
        $this->assertSame('gpt-4o', $data['model']);
        $this->assertCount(1, $data['choices']);
        $this->assertSame('assistant', $data['choices'][0]['message']['role']);
        $this->assertSame('Hello! How can I help?', $data['choices'][0]['message']['content']);
        $this->assertSame('stop', $data['choices'][0]['finish_reason']);
        $this->assertArrayHasKey('usage', $data);
        $this->assertArrayHasKey('prompt_tokens', $data['usage']);
    }

    public function testChatCompletionsRateLimitReturnsOpenAIError(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn([
            'allowed' => false,
            'limit' => 100,
            'used' => 100,
            'remaining' => 0,
        ]);

        $body = json_encode([
            'messages' => [['role' => 'user', 'content' => 'Hello!']],
        ]);
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], $body);

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(429, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertSame('rate_limit_exceeded', $data['error']['code']);
    }

    public function testChatCompletionsWithAnExhaustedBudgetNeverReachesTheProvider(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => false]);
        $this->aiFacade->expects($this->never())->method('chat');

        $body = json_encode([
            'messages' => [['role' => 'user', 'content' => 'Hello!']],
        ]);
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], $body);

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(429, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertSame('insufficient_quota', $data['error']['code']);
    }

    public function testListModelsRequiresAuth(): void
    {
        $response = $this->controller->listModels(new Request(), null);

        $this->assertSame(401, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertSame('invalid_api_key', $data['error']['code']);
    }

    public function testListModelsReturnsOpenAIFormat(): void
    {
        $user = $this->createMockUser();

        $model = $this->createMock(Model::class);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('chat');
        $model->method('getProviderId')->willReturn('gpt-4o');
        $model->method('getName')->willReturn('GPT-4o');
        $model->method('getService')->willReturn('OpenAI');

        $this->modelRepository->method('findActiveByTag')
            ->willReturnCallback(static fn (string $tag): array => 'chat' === $tag ? [$model] : []);

        $response = $this->controller->listModels(new Request(), $user);

        $this->assertSame(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertSame('list', $data['object']);
        $this->assertCount(1, $data['data']);
        $this->assertSame('gpt-4o', $data['data'][0]['id']);
        $this->assertSame('model', $data['data'][0]['object']);
        $this->assertSame('openai', $data['data'][0]['owned_by']);
        $this->assertIsInt($data['data'][0]['created']);
    }

    public function testErrorResponseMatchesOpenAIFormat(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true]);

        // Resolve a model so the request reaches the provider call that throws
        // (the point of this test) rather than short-circuiting on model lookup.
        $model = $this->createMock(Model::class);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('chat');
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getProviderId')->willReturn('gpt-4o');
        $model->method('getId')->willReturn(5);
        $this->modelConfigService->method('getDefaultModel')->willReturn(5);
        $this->modelRepository->method('find')->willReturn($model);

        $this->aiFacade->method('chat')->willThrowException(new \RuntimeException('Provider unavailable'));

        $body = json_encode([
            'messages' => [['role' => 'user', 'content' => 'Hello!']],
        ]);
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], $body);

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(500, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertArrayHasKey('error', $data);
        $this->assertArrayHasKey('message', $data['error']);
        $this->assertArrayHasKey('type', $data['error']);
        $this->assertArrayHasKey('code', $data['error']);
        $this->assertSame('server_error', $data['error']['type']);
    }

    public function testChatCompletionsReturns404WhenNoModelResolves(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true]);
        // No requested model matches and no CHAT default is configured: the
        // controller must 404 rather than silently route to a hardcoded model
        // and record usage with a null model_id (#1320).
        $this->modelRepository->method('find')->willReturn(null);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $body = json_encode([
            'model' => 'nonexistent-model',
            'messages' => [['role' => 'user', 'content' => 'Hello!']],
        ]);
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], $body);
        $request->headers->set('Content-Type', 'application/json');

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(404, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertSame('model_not_found', $data['error']['code']);
    }

    public function testChatCompletionsPrefersUserConfiguredDefaultModelAndForwardsReasoningEffort(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true]);

        $configuredModel = $this->createMock(Model::class);
        $configuredModel->method('getActive')->willReturn(1);
        $configuredModel->method('getTag')->willReturn('chat');
        $configuredModel->method('getService')->willReturn('OpenAICompatible');
        $configuredModel->method('getTag')->willReturn('chat');
        $configuredModel->method('getProviderId')->willReturn('gpt-oss-120b');
        $configuredModel->method('getName')->willReturn('FreeAPI · Cerebras GPT OSS 120B');
        $configuredModel->method('getId')->willReturn(500);

        $catalogDuplicate = $this->createMock(Model::class);
        $catalogDuplicate->method('getActive')->willReturn(1);
        $catalogDuplicate->method('getTag')->willReturn('chat');
        $catalogDuplicate->method('getService')->willReturn('Cerebras');
        $catalogDuplicate->method('getProviderId')->willReturn('gpt-oss-120b');
        $catalogDuplicate->method('getId')->willReturn(385);

        $this->modelConfigService->method('getConfiguredDefaultModel')
            ->willReturnCallback(static fn (string $cap, ?int $uid): ?int => 'SORT' === $cap && 1 === $uid ? 500 : null);
        $this->modelRepository->method('find')
            ->willReturnCallback(static fn (int $id): ?Model => 500 === $id ? $configuredModel : null);
        $this->modelRepository->method('findOneBy')->willReturn($catalogDuplicate);

        $capturedOptions = null;
        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->willReturnCallback(static function (array $messages, ?int $uid, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;

                return [
                    'content' => '{"BTOPIC":"general"}',
                    'provider' => 'openaicompatible',
                    'model' => 'gpt-oss-120b',
                    'usage' => [],
                ];
            });

        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], (string) json_encode([
            'model' => 'gpt-oss-120b',
            'reasoning_effort' => 'low',
            'messages' => [['role' => 'user', 'content' => 'Sort this']],
        ]));
        $request->headers->set('Content-Type', 'application/json');

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsArray($capturedOptions);
        $this->assertSame('openaicompatible', $capturedOptions['provider']);
        $this->assertSame('gpt-oss-120b', $capturedOptions['model']);
        $this->assertSame('low', $capturedOptions['reasoning_effort']);
    }

    public function testChatCompletionsIgnoresPic2TextDefaultThatSharesProviderId(): void
    {
        $user = $this->createMockUser();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true]);

        $chatDefault = $this->modelStub(10, 'other-chat', 'chat', 'Groq');
        $sortDefault = $this->modelStub(11, 'other-sort', 'chat', 'Groq');
        $visionDefault = $this->modelStub(384, 'qwen-3.8-27b', 'pic2text', 'Cerebras');
        $chatRow = $this->modelStub(383, 'qwen-3.8-27b', 'chat', 'Cerebras');

        $this->modelConfigService->method('getConfiguredDefaultModel')
            ->willReturnCallback(static fn (string $cap, ?int $uid): ?int => 1 !== $uid ? null : match ($cap) {
                'CHAT' => 10,
                'SORT' => 11,
                'PIC2TEXT' => 384,
                default => null,
            });
        $this->modelRepository->method('find')
            ->willReturnCallback(static function (int $id) use ($chatDefault, $sortDefault, $visionDefault): ?Model {
                return match ($id) {
                    10 => $chatDefault,
                    11 => $sortDefault,
                    384 => $visionDefault,
                    default => null,
                };
            });
        $this->modelRepository->method('findActiveByTagAndIdentity')->willReturn($chatRow);
        $this->modelRepository->method('findOneBy')->willReturn($visionDefault);
        $this->toolCallingGate->method('allows')
            ->willReturnCallback(static fn (Model $model): bool => 383 === (int) $model->getId());

        $meteredModelId = null;
        $this->rateLimitService->method('recordUsage')
            ->willReturnCallback(static function (User $user, string $action, array $metadata) use (&$meteredModelId): RecordedUsage {
                $meteredModelId = 1 === $user->getId() && 'MESSAGES' === $action ? ($metadata['model_id'] ?? null) : null;

                return new RecordedUsage('0.000000', '0.000000', 0, 0, 0);
            });

        $capturedOptions = null;
        $this->toolLoop->expects($this->once())
            ->method('complete')
            ->willReturnCallback(static function (User $user, array $messages, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;

                return [
                    'content' => 'ok',
                    'provider' => 'cerebras',
                    'model' => 'qwen-3.8-27b',
                    'usage' => [],
                ];
            });

        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], (string) json_encode([
            'model' => 'qwen-3.8-27b',
            'messages' => [['role' => 'user', 'content' => 'Hello']],
            'synaplan_tools' => ['web_search'],
            'tools' => [[
                'type' => 'function',
                'function' => [
                    'name' => 'get_weather',
                    'parameters' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
                ],
            ]],
        ]));
        $request->headers->set('Content-Type', 'application/json');

        $response = $this->controller->chatCompletions($request, $user);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsArray($capturedOptions);
        $this->assertSame('cerebras', $capturedOptions['provider']);
        $this->assertSame('qwen-3.8-27b', $capturedOptions['model']);
        $this->assertSame(['web_search'], $capturedOptions[OpenAiGatewayToolLoop::SERVER_TOOLS]);
        $this->assertSame(383, $meteredModelId);
    }

    public function testToolsWithoutSynaplanToolsSkipTheServerToolLoop(): void
    {
        $this->allowChat();
        $this->toolCallingGate->method('allows')->willReturn(true);
        $this->toolLoop->expects($this->never())->method('complete');

        $response = $this->controller->chatCompletions($this->completionRequest([
            'model' => 'echo',
            'messages' => [['role' => 'user', 'content' => 'Hello']],
            'tools' => [['type' => 'function', 'function' => ['name' => 'get_weather']]],
        ]), $this->createMockUser());

        $this->assertSame(200, $response->getStatusCode());
    }

    /** A coding client may name a model its list leaves out. */
    #[DataProvider('claudeRequests')]
    public function testClaudeRunsForACodingClientOnlyWhereItIsSwitchedOn(string $scope, string $service, bool $switchedOn, int $status): void
    {
        $this->allowChat(service: $service);
        $this->messagesGatewayConfig->method('allowOperatorKey')->willReturn($switchedOn);
        $request = $this->completionRequest(['model' => 'echo', 'messages' => [['role' => 'user', 'content' => 'Hello']]]);
        $request->attributes->set('api_key', (new ApiKey())->setScopes([$scope]));

        $response = $this->controller->chatCompletions($request, $this->createMockUser());

        $this->assertSame($status, $response->getStatusCode());
        if (403 === $status) {
            $this->assertSame('model_not_allowed', json_decode((string) $response->getContent(), true)['error']['code']);
        }
    }

    /** @return iterable<string, array{string, string, bool, int}> */
    public static function claudeRequests(): iterable
    {
        yield 'Claude for a coding client' => [ApiKeyScope::MODELS, 'Anthropic', false, 403];
        yield 'Claude for a coding client, switched on' => [ApiKeyScope::MODELS, 'Anthropic', true, 200];
        yield 'another model for a coding client' => [ApiKeyScope::MODELS, 'TensorX', false, 200];
        yield 'Claude for a key with API access' => [ApiKeyScope::API, 'Anthropic', false, 200];
    }

    public function testIncognitoCompletionDoesNotEnqueueSessionSummary(): void
    {
        $user = $this->createMockUser();
        $this->allowChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->never())->method('dispatch');

        $response = $this->controller->chatCompletions($this->completionRequest([
            'model' => 'echo',
            'incognito' => true,
            'messages' => [['role' => 'user', 'content' => 'third party record']],
        ]), $user);

        $this->assertSame(200, $response->getStatusCode());
    }

    /** What the assistant in the office editor reads of a document does not end up in the chats of the person. */
    public function testTheOfficeEditorDoesNotEnqueueASessionSummary(): void
    {
        $user = $this->createMockUser();
        $this->allowChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->never())->method('dispatch');
        $request = $this->completionRequest(['model' => 'echo', 'messages' => [['role' => 'user', 'content' => 'summarize this contract']]]);
        $request->headers->set('User-Agent', 'COOLWSD HTTP Agent 26.04.7.1');

        $this->assertSame(200, $this->controller->chatCompletions($request, $user)->getStatusCode());
    }

    public function testCompletionWithoutIncognitoStillEnqueuesSessionSummary(): void
    {
        $user = $this->createMockUser();
        $this->allowChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(SummarizeApiSessionCommand::class));

        $response = $this->controller->chatCompletions($this->completionRequest([
            'model' => 'echo',
            'messages' => [['role' => 'user', 'content' => 'remember this session']],
        ]), $user);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testIncognitoStreamDoesNotEnqueueSessionSummary(): void
    {
        $user = $this->createMockUser();
        $this->allowStreamingChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->never())->method('dispatch');

        $response = $this->controller->chatCompletions($this->completionRequest([
            'model' => 'echo',
            'stream' => true,
            'incognito' => true,
            'messages' => [['role' => 'user', 'content' => 'third party record']],
        ]), $user);

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->sendStream($response);
    }

    /**
     * A coding client sends the whole conversation after each tool call. That
     * is one message of the person, not one for every step.
     */
    public function testToolStepsAreOneMessageAndOneSession(): void
    {
        $sessions = [];
        $ids = [];
        $call = ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'read', 'arguments' => '{}']];
        $this->allowChat(budget: '20.00', metered: true, toolCalls: [$call]);
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->method('dispatch')->willReturnCallback(static function (object $command) use (&$sessions, &$ids): Envelope {
            self::assertInstanceOf(SummarizeApiSessionCommand::class, $command);
            $ids[] = (int) $command->getId();
            self::assertEqualsWithDelta(time(), $command->getAt(), 5);
            $sessions[] = [$command->getClient(), $command->getSessionKey(), $command->getRequestExcerpt(), $command->getSummaryModelId()];

            return new Envelope($command);
        });
        $this->rateLimitService->expects($this->once())->method('recordUsage')
            ->with($this->anything(), 'MESSAGES')
            ->willReturn(new RecordedUsage('0', '0', 0, 0, 0));

        $asked = [['role' => 'user', 'content' => 'fix the bug']];
        $step = [...$asked,
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'file content'],
        ];
        foreach ([$asked, $step] as $messages) {
            $request = $this->completionRequest(['model' => 'echo', 'messages' => $messages]);
            $request->headers->set('User-Agent', 'Kilo-Code/7.11.3');
            $request->headers->set('X-Session-Id', 'ses_1');
            $this->assertSame(200, $this->controller->chatCompletions($request, $this->createMockUser())->getStatusCode());
        }

        $this->assertSame([['kilo-code', 'fix the bug'], ['kilo-code', '']], array_map(static fn (array $s): array => [$s[0], $s[2]], $sessions));
        $this->assertSame($sessions[0][1], $sessions[1][1]);
        $this->assertSame([9, 9], array_column($sessions, 3), 'the model of the session writes the summary');
        $this->assertCount(2, array_unique(array_filter($ids)), 'each request is known by an id of its own');
    }

    /** Any history can be written. A result of a tool call this account was never given is a message. */
    public function testAMadeUpToolResultCountsAsAMessage(): void
    {
        $this->allowChat(budget: '20.00', metered: true);
        $this->rateLimitService->expects($this->exactly(2))->method('recordUsage')
            ->with($this->anything(), 'MESSAGES')
            ->willReturn(new RecordedUsage('0', '0', 0, 0, 0));
        $madeUp = [
            ['role' => 'user', 'content' => 'fix the bug'],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'read', 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'file content'],
        ];

        foreach (range(1, 2) as $ignored) {
            $request = $this->completionRequest(['model' => 'echo', 'messages' => $madeUp]);
            $request->headers->set('X-Session-Id', 'ses_1');
            $this->assertSame(200, $this->controller->chatCompletions($request, $this->createMockUser())->getStatusCode());
        }
    }

    /** A call given for one instruction does not carry the next one past the message limit. */
    public function testARealToolCallUnderAnotherInstructionCountsAsAMessage(): void
    {
        $call = ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'read', 'arguments' => '{}']];
        $this->allowChat(budget: '20.00', metered: true, toolCalls: [$call]);
        $this->rateLimitService->expects($this->exactly(2))->method('recordUsage')
            ->with($this->anything(), 'MESSAGES')
            ->willReturn(new RecordedUsage('0', '0', 0, 0, 0));
        $another = [
            ['role' => 'user', 'content' => 'write a website'],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'ok'],
        ];

        foreach ([[['role' => 'user', 'content' => 'fix the bug']], $another] as $messages) {
            $request = $this->completionRequest(['model' => 'echo', 'messages' => $messages]);
            $request->headers->set('X-Session-Id', 'ses_1');
            $this->assertSame(200, $this->controller->chatCompletions($request, $this->createMockUser())->getStatusCode());
        }
    }

    /**
     * Who chose a model in a coding client chose where their code goes. Any
     * other program keeps the model the account sums up with.
     *
     * @param list<string> $scopes
     */
    #[DataProvider('sessionClients')]
    public function testTheSummaryOfACodingSessionStaysWithItsModel(string $agent, array $scopes, ?int $summaryModel): void
    {
        $this->allowChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->once())->method('dispatch')
            ->with($this->callback(static fn (SummarizeApiSessionCommand $command): bool => $summaryModel === $command->getSummaryModelId()))
            ->willReturnCallback(static fn (object $command): Envelope => new Envelope($command));
        $request = $this->completionRequest(['model' => 'echo', 'messages' => [['role' => 'user', 'content' => 'fix the bug']]]);
        $request->headers->set('User-Agent', $agent);
        $request->attributes->set('api_key', (new ApiKey())->setScopes($scopes));

        $this->assertSame(200, $this->controller->chatCompletions($request, $this->createMockUser())->getStatusCode());
    }

    /** @return iterable<string, array{string, list<string>, ?int}> */
    public static function sessionClients(): iterable
    {
        yield 'Kilo Code with its login' => ['Kilo-Code/7.11.3', [ApiKeyScope::MODELS], 9];
        yield 'Kilo Code with a key made by hand' => ['Kilo-Code/7.11.3', [ApiKeyScope::WILDCARD], 9];
        yield 'OpenCode' => ['opencode/1.18.4', [ApiKeyScope::WILDCARD], 9];
        yield 'a client under another name with the key of the login' => ['my-agent/1.0', [ApiKeyScope::MODELS], 9];
        yield 'any other program' => ['OpenAI/Python 2.1', [ApiKeyScope::WILDCARD], null];
    }

    /** The usage page lists the tokens of an answer under the API, not as an unnamed call. */
    public function testTheTokensOfAnAnswerAreListedUnderTheApi(): void
    {
        $this->allowChat();
        $this->aiFacade->expects($this->once())->method('chat')->with($this->anything(), $this->anything(), $this->callback(static fn (array $options): bool => 'OPENAI_API' === ($options['usage_source'] ?? null)));

        $this->controller->chatCompletions($this->completionRequest(['model' => 'echo', 'messages' => [['role' => 'user', 'content' => 'hi']]]), $this->createMockUser());
    }

    /** The arguments of a tool call hold the files a coding agent writes. */
    public function testTheSessionChatGetsNoToolArguments(): void
    {
        $noted = [];
        $toolCall = ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'write', 'arguments' => '{"content":"private code"}']];
        $answers = [
            ['content' => 'I will write the file.', 'tool_calls' => [$toolCall], 'finish_reason' => 'tool_calls', 'usage' => []],
            ['content' => '', 'tool_calls' => [$toolCall], 'finish_reason' => 'tool_calls', 'usage' => []],
        ];
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true, 'budget' => '0.00']);
        $this->modelRepository->method('findActiveByTagAndIdentity')->willReturn($this->modelStub(9, 'echo', 'chat', 'Test'));
        $this->aiFacade->method('chat')->willReturnOnConsecutiveCalls(...$answers);
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->method('dispatch')->willReturnCallback(static function (object $command) use (&$noted): Envelope {
            self::assertInstanceOf(SummarizeApiSessionCommand::class, $command);
            $noted[] = $command->getResponseExcerpt();

            return new Envelope($command);
        });

        $asked = [['role' => 'user', 'content' => 'write it']];
        $step = [...$asked, ['role' => 'assistant', 'content' => null, 'tool_calls' => [$toolCall]], ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'ok']];
        foreach ([$asked, $step] as $messages) {
            $this->assertSame(200, $this->controller->chatCompletions($this->completionRequest(['model' => 'echo', 'messages' => $messages]), $this->createMockUser())->getStatusCode());
        }

        $this->assertSame(['I will write the file.'], $noted, 'a step that only calls a tool leaves nothing to note');
    }

    public function testARequestForATitleIsNoTurnOfTheSession(): void
    {
        $this->allowChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->never())->method('dispatch');

        $response = $this->controller->chatCompletions($this->completionRequest([
            'model' => 'echo',
            'messages' => [['role' => 'user', 'content' => "Generate a title for this conversation:\n\n1. fix the bug"]],
        ]), $this->createMockUser());

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testStreamWithoutIncognitoStillEnqueuesSessionSummary(): void
    {
        $user = $this->createMockUser();
        $this->allowStreamingChat();
        $this->messagesGatewayConfig->method('isSessionSummaryEnabled')->willReturn(true);
        $this->messageBus->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(SummarizeApiSessionCommand::class));

        $response = $this->controller->chatCompletions($this->completionRequest([
            'model' => 'echo',
            'stream' => true,
            'messages' => [['role' => 'user', 'content' => 'remember this session']],
        ]), $user);

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->sendStream($response);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function completionRequest(array $body): Request
    {
        $request = Request::create('/v1/chat/completions', 'POST', [], [], [], [], (string) json_encode($body));
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }

    /** @param list<array<string, mixed>> $toolCalls what the model answers each time */
    private function allowChat(string $budget = '0.00', bool $metered = false, string $service = 'Test', array $toolCalls = []): void
    {
        $model = $this->modelStub(9, 'echo', 'chat', $service);
        $model->method('getPriceIn')->willReturn($metered ? 1.75 : 0.0);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true, 'budget' => $budget]);
        $this->modelRepository->method('findActiveByTagAndIdentity')->willReturn($model);
        $this->aiFacade->method('chat')->willReturn([
            'content' => 'ok',
            'provider' => 'test',
            'model' => 'echo',
            'usage' => [],
            'facade_metered' => $metered,
            'tool_calls' => $toolCalls,
        ]);
    }

    private function allowStreamingChat(): void
    {
        $this->allowChat();
        $this->aiFacade->method('chatStream')->willReturnCallback(
            static function (array|string $messages, callable $onChunk): array {
                $onChunk('ok');

                return ['provider' => 'test', 'model' => 'echo', 'usage' => []];
            }
        );
    }

    private function sendStream(StreamedResponse $response): void
    {
        ob_start();
        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
        }
    }

    private function modelStub(int $id, string $providerId, string $tag, string $service): Model&MockObject
    {
        $model = $this->createMock(Model::class);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('chat');
        $model->method('getId')->willReturn($id);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getName')->willReturn($providerId);
        $model->method('getTag')->willReturn($tag);
        $model->method('getService')->willReturn($service);

        return $model;
    }

    private function createMockUser(): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        return $user;
    }
}
