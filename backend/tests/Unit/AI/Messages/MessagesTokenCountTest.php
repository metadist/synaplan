<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Credential\UserProviderKeyResolver;
use App\AI\Messages\DesktopOmittedModel;
use App\AI\Messages\MessagesModelResolver;
use App\AI\Messages\MessagesTokenCount;
use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Security\ApiKeyScope;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Counting tokens is free upstream, so it must not pay for what a real turn
 * pays for, and it must not let a client reach a model it may not use.
 */
final class MessagesTokenCountTest extends TestCase
{
    private const ANTHROPIC = [
        'provider' => 'anthropic',
        'providerModelId' => 'claude-sonnet-upstream',
        'displayModel' => 'Claude Sonnet',
        'model_id' => 7,
        'requested' => 'claude-sonnet',
        'aliased_from' => null,
    ];

    public function testAnAllowedAnthropicModelGetsTheClientBodyWithTheUpstreamModel(): void
    {
        $result = $this->counter()->prepare($this->request([
            'model' => 'claude-sonnet',
            'max_tokens' => 1024,
            'stream' => true,
            'system' => 'Be brief.',
            'messages' => [['role' => 'user', 'content' => 'Hi']],
        ]), $this->user());

        self::assertTrue($result['ok']);
        self::assertSame('sk-ant-test-fake', $result['api_key']);
        self::assertSame([
            'model' => 'claude-sonnet-upstream',
            'system' => 'Be brief.',
            'messages' => [['role' => 'user', 'content' => 'Hi']],
        ], $result['body'], 'stream and max_tokens are not count_tokens fields; nothing is injected.');
    }

    public function testAnUnknownModelIsA404(): void
    {
        $result = $this->counter(resolved: null)->prepare($this->request(['model' => 'nope', 'messages' => [['role' => 'user', 'content' => 'Hi']]]), $this->user());

        self::assertFalse($result['ok']);
        self::assertSame(404, $result['status']);
        self::assertSame('not_found_error', $result['error_type']);
    }

    public function testAModelOutsideTheAllowListIsA403(): void
    {
        $result = $this->counter(outsideAllowList: true)->prepare($this->request(['model' => 'claude-sonnet', 'messages' => [['role' => 'user', 'content' => 'Hi']]]), $this->user());

        self::assertFalse($result['ok']);
        self::assertSame(403, $result['status']);
        self::assertSame('permission_error', $result['error_type']);
        self::assertStringContainsString('not included in your plan', $result['message'], 'the caller reads the sentence of the rule that refused the model');
    }

    public function testAnotherProviderIsA404SoTheClientEstimatesLocally(): void
    {
        $result = $this->counter(resolved: ['provider' => 'openai'] + self::ANTHROPIC)->prepare($this->request(['model' => 'gpt', 'messages' => [['role' => 'user', 'content' => 'Hi']]]), $this->user());

        self::assertFalse($result['ok']);
        self::assertSame(404, $result['status']);
    }

    public function testNoKeyIsA403(): void
    {
        $result = $this->counter(key: null)->prepare($this->request(['model' => 'claude-sonnet', 'messages' => [['role' => 'user', 'content' => 'Hi']]]), $this->user());

        self::assertFalse($result['ok']);
        self::assertSame(403, $result['status']);
    }

    public function testAnOwnKeyBelowTheProPlanIsA403(): void
    {
        $result = $this->counter(source: 'user', premium: false)->prepare($this->request(['model' => 'claude-sonnet', 'messages' => [['role' => 'user', 'content' => 'Hi']]]), $this->user());

        self::assertFalse($result['ok']);
        self::assertSame(403, $result['status']);
    }

    public function testAMissingMessagesArrayOrBadJsonIsA400(): void
    {
        $counter = $this->counter();

        self::assertSame(400, $counter->prepare($this->request(['model' => 'claude-sonnet', 'messages' => []]), $this->user())['status'] ?? null);
        self::assertSame(400, $counter->prepare(Request::create('/v1/messages/count_tokens', 'POST', content: '{nope'), $this->user())['status'] ?? null);
    }

    public function testATurnedOffGatewayIsA403(): void
    {
        $result = $this->counter(enabled: false)->prepare($this->request(['model' => 'claude-sonnet', 'messages' => [['role' => 'user', 'content' => 'Hi']]]), $this->user());

        self::assertFalse($result['ok']);
        self::assertSame(403, $result['status']);
    }

    public function testCountsPastThePerPersonLimitAre429WithRetryAfter(): void
    {
        $counter = $this->counter(limit: 2);
        $request = fn (): Request => $this->request(['model' => 'claude-sonnet', 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

        [$first, $second, $refused] = array_map(fn (): array => $counter->prepare($request(), $this->user()), [1, 2, 3]);

        self::assertTrue($first['ok']);
        self::assertTrue($second['ok']);
        self::assertFalse($refused['ok']);
        self::assertSame(429, $refused['status']);
        self::assertSame('rate_limit_error', $refused['error_type']);
        self::assertGreaterThanOrEqual(1, (int) $refused['headers']['Retry-After']);
        self::assertTrue($counter->prepare($request(), $this->user(id: 43))['ok'], 'Another person has their own limit.');
    }

    public function testAPairedDesktopThatOmitsTheModelCountsAgainstTheAccountChatModel(): void
    {
        $model = $this->createStub(Model::class);
        $model->method('getActive')->willReturn(1);
        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(7);
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('find')->willReturn($model);

        $request = $this->request(['messages' => [['role' => 'user', 'content' => 'Hi']]]);
        $request->attributes->set('api_key', (new ApiKey())->setScopes(ApiKeyScope::pairingScopes()));

        $result = $this->counter(resolved: null, outsideAllowList: true, omitted: new DesktopOmittedModel($modelConfig, $repository))
            ->prepare($request, $this->user());

        self::assertTrue($result['ok'], 'The account model is the one the desktop would chat with; the allow-list does not apply to it.');
        self::assertSame('claude-sonnet-upstream', $result['body']['model']);
    }

    /**
     * @param array<string, mixed>|null $resolved
     */
    private function counter(
        ?array $resolved = self::ANTHROPIC,
        bool $outsideAllowList = false,
        ?string $key = 'sk-ant-test-fake',
        string $source = 'operator',
        bool $premium = true,
        bool $enabled = true,
        int $limit = 120,
        ?DesktopOmittedModel $omitted = null,
    ): MessagesTokenCount {
        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('isEnabled')->willReturn($enabled);
        $config->method('allowOperatorKey')->willReturn(true);

        $models = $this->createStub(MessagesModelResolver::class);
        $models->method('resolve')->willReturn($resolved);
        $models->method('resolveSelected')->willReturn(self::ANTHROPIC);
        $models->method('isOutsideAllowList')->willReturn($outsideAllowList);
        $models->method('refusalMessage')->willReturn('The model `claude-sonnet` is not included in your plan. It is available on PRO.');
        $models->method('notFoundMessage')->willReturn('Unknown model.');

        $keys = $this->createStub(UserProviderKeyResolver::class);
        $keys->method('isLocalHost')->willReturn(false);
        $keys->method('resolve')->willReturn(null === $key ? null : ['key' => $key, 'source' => $source]);

        $gate = $this->createStub(PremiumFeatureGate::class);
        $gate->method('isUnlockedFor')->willReturn($premium);

        $limiter = new RateLimiterFactory(
            ['id' => 'messages_count_tokens', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 minute'],
            new InMemoryStorage(),
        );

        return new MessagesTokenCount($config, $models, $keys, $gate, $limiter, null, $omitted);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        return Request::create('/v1/messages/count_tokens', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function user(int $id = 42): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }
}
