<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\ApiInFlightLimit;
use App\Service\Api\ApiInFlightSlots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ApiInFlightLimitTest extends TestCase
{
    private ApiInFlightSlots $slots;

    protected function setUp(): void
    {
        $this->slots = new ApiInFlightSlots(new LockFactory(new InMemoryStore()), new NullLogger());
    }

    private function limit(?User $user): ApiInFlightLimit
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new ApiInFlightLimit($this->slots, $security);
    }

    private function user(int $id = 7): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private function request(string $route): Request
    {
        $request = Request::create('/v1/x', 'POST');
        $request->attributes->set('_route', $route);

        return $request;
    }

    private function enter(ApiInFlightLimit $limit, Request $request): RequestEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $limit->onKernelRequest($event);

        return $event;
    }

    private function leave(ApiInFlightLimit $limit, Request $request): void
    {
        $limit->onKernelTerminate(new TerminateEvent($this->createStub(HttpKernelInterface::class), $request, new Response()));
    }

    public function testTheRequestPastTheCapIsRefusedInTheOpenAiShapeAndAFinishedOneFreesASlot(): void
    {
        $limit = $this->limit($this->user());
        $running = [];
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT; ++$i) {
            $running[] = $request = $this->request('openai_chat_completions');
            self::assertFalse($this->enter($limit, $request)->hasResponse());
        }

        $refused = $this->enter($limit, $this->request('openai_embeddings'))->getResponse();
        self::assertNotNull($refused);
        self::assertSame(429, $refused->getStatusCode());
        self::assertSame('1', $refused->headers->get('Retry-After'));
        $body = json_decode((string) $refused->getContent(), true);
        self::assertSame('too_many_concurrent_requests', $body['error']['code']);
        self::assertSame('rate_limit_error', $body['error']['type']);

        $this->leave($limit, $running[0]);
        self::assertFalse($this->enter($limit, $this->request('openai_embeddings'))->hasResponse());
    }

    public function testASlotGoesBackEvenWhenTerminateNeverRunsForItsRequest(): void
    {
        $limit = $this->limit($this->user());
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT; ++$i) {
            // Each request is dropped without terminate: its lock is released
            // when the request is freed, so the slots do not leak.
            $this->enter($limit, $this->request('openai_chat_completions'));
        }

        self::assertFalse($this->enter($limit, $this->request('openai_chat_completions'))->hasResponse());
    }

    public function testTheMessagesRouteIsRefusedInTheAnthropicShape(): void
    {
        $limit = $this->limit($this->user());
        $running = [];
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT; ++$i) {
            $this->enter($limit, $running[] = $this->request('anthropic_messages'));
        }

        $refused = $this->enter($limit, $this->request('anthropic_messages'))->getResponse();
        self::assertNotNull($refused);
        self::assertSame(429, $refused->getStatusCode());
        $body = json_decode((string) $refused->getContent(), true);
        self::assertSame('error', $body['type']);
        self::assertSame('rate_limit_error', $body['error']['type']);
        self::assertSame(ApiInFlightLimit::MESSAGE, $body['error']['message']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function freeRoutes(): iterable
    {
        yield 'model list' => ['openai_models'];
        yield 'token count' => ['anthropic_count_tokens'];
        yield 'session audio upload' => ['openai_audio_sessions_audio'];
    }

    #[DataProvider('freeRoutes')]
    public function testRoutesThatDoNotSpendTakeNoSlot(string $route): void
    {
        $limit = $this->limit($this->user());
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT + 2; ++$i) {
            self::assertFalse($this->enter($limit, $this->request($route))->hasResponse());
        }
        self::assertNotNull($this->slots->acquire(7), 'A free route must not hold a slot.');
    }

    public function testARequestWithoutASignedInAccountIsLeftToTheFirewall(): void
    {
        self::assertFalse($this->enter($this->limit(null), $this->request('openai_chat_completions'))->hasResponse());
    }

    public function testTheCapIsPerAccount(): void
    {
        $first = $this->limit($this->user(7));
        $running = [];
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT; ++$i) {
            $this->enter($first, $running[] = $this->request('openai_chat_completions'));
        }
        self::assertNull($this->slots->acquire(7));

        self::assertFalse($this->enter($this->limit($this->user(8)), $this->request('openai_chat_completions'))->hasResponse());
    }
}
