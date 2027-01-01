<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Api;

use App\Service\Api\IssuedToolCalls;
use App\Service\Infrastructure\RedisService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The script that takes the returns runs inside Redis, so a double cannot show that it works. */
final class IssuedToolCallsInRedisTest extends KernelTestCase
{
    private const USER_ID = 7;
    private const IDS = ['call_1', 'call_2', 'call_3'];

    private RedisService $redis;
    private IssuedToolCalls $calls;
    private string $conversation;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->redis = static::getContainer()->get(RedisService::class);
        if (!$this->redis->isAvailable()) {
            self::markTestSkipped('Redis is not reachable. This is expected in local dev without a running Redis.');
        }
        $this->conversation = 'issued-tool-calls-'.bin2hex(random_bytes(8));
        $this->calls = new IssuedToolCalls($this->redis);
        $this->calls->issued(self::USER_ID, $this->conversation, self::IDS);
    }

    protected function tearDown(): void
    {
        if (isset($this->calls)) {
            foreach (self::IDS as $id) {
                $this->redis->delete($this->key($id));
                // The short form that Kilo Code and OpenCode send for a Mistral model.
                $this->redis->delete('openai_tool_call_short:'.self::USER_ID.':'.hash('sha256', $this->conversation.'|'.str_replace('_', '', $id).'0000'));
            }
        }
        parent::tearDown();
    }

    public function testARequestTakesOneReturnOfEachCallOrNone(): void
    {
        self::assertTrue($this->take('call_1', 'call_2'));
        self::assertSame(['5', '5', '6'], $this->left());

        foreach (range(1, 5) as $ignored) {
            self::assertTrue($this->take('call_1'));
        }
        self::assertFalse($this->take('call_3', 'call_2', 'call_1'));
        self::assertFalse($this->take('call_2', 'call_9'));
        self::assertSame(['0', '5', '6'], $this->left());
    }

    public function testACallThatLapsedIsNotCountedAnew(): void
    {
        $this->redis->delete($this->key('call_2'));

        self::assertFalse($this->take('call_1', 'call_2'));
        self::assertSame(['6', null, '6'], $this->left());
    }

    private function take(string ...$ids): bool
    {
        return $this->calls->takeReturns(self::USER_ID, $this->conversation, array_values($ids));
    }

    /** @return list<string|null> */
    private function left(): array
    {
        return array_map(fn (string $id): ?string => $this->redis->get($this->key($id)), self::IDS);
    }

    private function key(string $id): string
    {
        return 'openai_tool_call:'.self::USER_ID.':'.hash('sha256', $this->conversation.'|'.$id);
    }
}
