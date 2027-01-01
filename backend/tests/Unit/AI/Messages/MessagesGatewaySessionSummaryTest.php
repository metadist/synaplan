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
use App\Message\SummarizeApiSessionCommand;
use App\Repository\ModelRepository;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Vision\VisionModelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** The person picked the model in the coding client, so no other one reads their session. */
final class MessagesGatewaySessionSummaryTest extends TestCase
{
    private const string ANTHROPIC = 'https://api.anthropic.com';
    private const string OWN_ADDRESS = 'https://claude.example.org';

    #[DataProvider('sessions')]
    public function testTheSummaryIsLeftToTheRightModel(string $client, string $keySource, string $provider, string $upstream, ?int $expected): void
    {
        $sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$sent): Envelope {
            $sent[] = $message;

            return new Envelope($message);
        });
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(5);

        $this->gateway($bus)->dispatchSessionSummary($this->prepared($client, $keySource, $provider, $upstream), $user, 'Done.');

        self::assertCount(1, $sent);
        self::assertInstanceOf(SummarizeApiSessionCommand::class, $sent[0]);
        self::assertSame(['Fix the parser', $expected], [$sent[0]->getRequestExcerpt(), $sent[0]->getSummaryModelId()]);
        self::assertNotEmpty($sent[0]->getId());
        self::assertEqualsWithDelta(time(), $sent[0]->getAt(), 5);
    }

    /** @return iterable<string, array{string, string, string, string, ?int}> */
    public static function sessions(): iterable
    {
        yield 'Kilo Code' => ['kilo-code', 'operator', 'tensorx', self::ANTHROPIC, 77];
        yield 'OpenCode' => ['opencode', 'operator', 'tensorx', self::ANTHROPIC, 77];
        yield 'Kilo Code on a key of their own' => ['kilo-code', 'user', 'tensorx', self::ANTHROPIC, SummarizeApiSessionCommand::NO_MODEL];
        yield 'Kilo Code with Claude' => ['kilo-code', 'operator', 'Anthropic', self::ANTHROPIC, 77];
        yield 'Kilo Code with Claude at an address of the operator' => ['kilo-code', 'operator', 'Anthropic', self::OWN_ADDRESS, SummarizeApiSessionCommand::NO_MODEL];
        yield 'Kilo Code with a model that address does not serve' => ['kilo-code', 'operator', 'tensorx', self::OWN_ADDRESS, 77];
        yield 'Claude Code' => ['claude-code', 'operator', 'Anthropic', self::ANTHROPIC, null];
        yield 'Claude Code on a key of their own' => ['claude-code', 'user', 'Anthropic', self::ANTHROPIC, null];
    }

    /** @return array<string, mixed> what the summary reads of an answered request */
    private function prepared(string $client, string $keySource, string $provider, string $upstream): array
    {
        return [
            'session_key' => 'sess',
            'session_client' => $client,
            'key_source' => $keySource,
            'resolved' => ['displayModel' => 'glm-5.3', 'model_id' => 77, 'provider' => $provider],
            'translator_context' => ['upstream_url' => $upstream],
            'request_body' => ['messages' => [['role' => 'user', 'content' => 'Fix the parser']]],
        ];
    }

    private function gateway(MessageBusInterface $bus): MessagesGateway
    {
        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('isSessionSummaryEnabled')->willReturn(true);

        return new MessagesGateway(
            $config,
            $this->createStub(MessagesModelResolver::class),
            $this->createStub(ModelRepository::class),
            $this->createStub(VisionModelResolver::class),
            $this->createStub(UserProviderKeyResolver::class),
            $this->createStub(RateLimitService::class),
            $this->createStub(PremiumFeatureGate::class),
            $this->createStub(AnthropicPassthroughTranslator::class),
            $this->createStub(GatewayToolCatalog::class),
            $this->createStub(GatewayToolLoop::class),
            new WebFetchPolicy(),
            $this->createStub(VisionPolicy::class),
            $this->createStub(MessagesContextInjector::class),
            $this->createStub(CacheItemPoolInterface::class),
            $bus,
            new NullLogger(),
        );
    }
}
