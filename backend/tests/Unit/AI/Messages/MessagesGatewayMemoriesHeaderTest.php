<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Credential\UserProviderKeyResolver;
use App\AI\Messages\MessagesContextInjector;
use App\AI\Messages\MessagesGateway;
use App\AI\Messages\MessagesModelResolver;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\GatewayToolLoop;
use App\AI\Messages\Tools\WebFetchPolicy;
use App\AI\Messages\Translator\AnthropicPassthroughTranslator;
use App\AI\Messages\Vision\VisionPolicy;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentRuntimeResolver;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Vision\VisionModelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `x-synaplan-memories: off` lets a client decline the account's memories
 * for one turn. It only ever takes them away, and it leaves the knowledge
 * search alone, which `x-synaplan-context: off` does not.
 */
final class MessagesGatewayMemoriesHeaderTest extends TestCase
{
    /** What the gateway asked the injector for; null when it did not ask. */
    private ?bool $includeMemories = null;

    /** The override the injector received; 'off' means no session block. */
    private ?string $override = null;

    /**
     * @return iterable<string, array{0: bool, 1: array<string, string>, 2: bool}>
     */
    public static function turnsWithInjection(): iterable
    {
        yield 'injection on, nothing said' => [true, [], true];
        yield 'injection on, memories declined' => [true, ['x-synaplan-memories' => 'off'], false];
        yield 'declined in another case' => [true, ['x-synaplan-memories' => 'OFF'], false];
        yield 'on is not a way to ask for more' => [true, ['x-synaplan-memories' => 'on'], true];
        yield 'injection off, a folder pinned, memories declined' => [
            false,
            ['x-synaplan-rag-group-key' => 'DESKTOP:personal', 'x-synaplan-memories' => 'off'],
            false,
        ];
        yield 'injection off, a folder pinned' => [
            false,
            ['x-synaplan-rag-group-key' => 'DESKTOP:personal'],
            false,
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('turnsWithInjection')]
    public function testTheInjectorIsToldWhetherMemoriesBelongInTheTurn(bool $injectionOn, array $headers, bool $expected): void
    {
        $this->prepare($injectionOn, $headers);

        $this->assertSame($expected, $this->includeMemories);
    }

    public function testDecliningMemoriesKeepsTheKnowledgeSearch(): void
    {
        $this->prepare(true, [
            'x-synaplan-rag-group-key' => 'DESKTOP:personal',
            'x-synaplan-memories' => 'off',
        ]);

        $this->assertFalse($this->includeMemories);
        $this->assertNotSame('off', $this->override, 'the session block with the folder search must still be built');
    }

    public function testContextOnCannotWidenTheAdminSwitch(): void
    {
        $this->prepare(false, ['x-synaplan-context' => 'on']);

        $this->assertNull($this->includeMemories, 'with injection off the client cannot switch it on for a turn');
    }

    public function testDecliningMemoriesAloneDoesNotTurnInjectionOn(): void
    {
        $this->prepare(false, ['x-synaplan-memories' => 'off']);

        $this->assertNull($this->includeMemories, 'with injection off and nothing pinned the injector is not asked at all');
    }

    /**
     * @param array<string, string> $headers
     */
    private function prepare(bool $injectionOn, array $headers): void
    {
        $this->includeMemories = null;
        $this->override = null;

        $injector = $this->createStub(MessagesContextInjector::class);
        $injector->method('inject')->willReturnCallback(
            function (array $requestBody, User $user, string $sessionKey, ?string $headerOverride, $desktop, $profile, bool $includeMemories = true): array {
                $this->includeMemories = $includeMemories;
                $this->override = $headerOverride;

                return ['body' => $requestBody, 'injected' => false, 'hash' => null];
            },
        );

        $request = Request::create('/v1/messages', 'POST', [], [], [], [], (string) json_encode([
            'model' => 'chat-model',
            'max_tokens' => 256,
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ]));
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getRateLimitLevel')->willReturn('PRO');

        $result = $this->gateway($injectionOn, $injector)->prepare($request, $user);

        $this->assertTrue($result['ok']);
    }

    private function gateway(bool $injectionOn, MessagesContextInjector $injector): MessagesGateway
    {
        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('allowOperatorKey')->willReturn(true);
        $config->method('isMcpToolsEnabled')->willReturn(false);
        $config->method('isContextInjectionEnabled')->willReturn($injectionOn);
        $config->method('visionMode')->willReturn(MessagesGatewayConfig::VISION_AUTO);
        $config->method('webFetchMode')->willReturn(MessagesGatewayConfig::WEB_FETCH_OFF);
        $config->method('upstreamUrl')->willReturn('https://api.anthropic.com');

        $modelResolver = $this->createStub(MessagesModelResolver::class);
        $modelResolver->method('resolve')->willReturn([
            'provider' => 'anthropic',
            'providerModelId' => 'chat-model',
            'displayModel' => 'chat-model',
            'model_id' => 42,
            'requested' => 'chat-model',
            'aliased_from' => null,
        ]);

        $keyResolver = $this->createStub(UserProviderKeyResolver::class);
        $keyResolver->method('resolve')->willReturn(['key' => 'operator-key', 'source' => 'operator']);

        $rateLimitService = $this->createStub(RateLimitService::class);
        $rateLimitService->method('checkLimit')->willReturn(['allowed' => true, 'limit' => 100, 'used' => 1, 'remaining' => 99]);
        $rateLimitService->method('checkCostBudget')->willReturn([
            'allowed' => true,
            'used_cost' => '1.00',
            'budget' => '19.95',
            'remaining' => '18.95',
            'percent' => 5.0,
        ]);

        $passthrough = $this->createStub(AnthropicPassthroughTranslator::class);
        $passthrough->method('supports')->willReturn(true);

        $toolCatalog = $this->createStub(GatewayToolCatalog::class);
        $toolCatalog->method('build')->willReturn([
            'tools' => [],
            'dispatch' => [],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ]);
        $toolCatalog->method('replacedServerTools')->willReturn([]);

        $visionPolicy = $this->createStub(VisionPolicy::class);
        $visionPolicy->method('apply')->willReturnCallback(
            static fn (array $body): array => [
                'body' => $body,
                'mutated' => false,
                'mode' => MessagesGatewayConfig::VISION_AUTO,
                'detail' => MessagesGatewayConfig::IMAGE_DETAIL_AUTO,
                'images_forwarded' => 0,
                'images_omitted' => 0,
            ],
        );

        return new MessagesGateway(
            $config,
            $modelResolver,
            $this->createStub(ModelRepository::class),
            $this->createStub(VisionModelResolver::class),
            $keyResolver,
            $rateLimitService,
            new PremiumFeatureGate(new BillingService('', new StripePriceMap([]))),
            $passthrough,
            $toolCatalog,
            $this->createStub(GatewayToolLoop::class),
            new WebFetchPolicy(),
            $visionPolicy,
            $injector,
            $this->createStub(CacheItemPoolInterface::class),
            $this->createStub(MessageBusInterface::class),
            new NullLogger(),
            [],
            $this->createStub(AgentConfig::class),
            $this->createStub(AgentRuntimeResolver::class),
        );
    }
}
