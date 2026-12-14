<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Incognito;

use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * An incognito session lives in Redis only, belongs to one account, and is
 * gone 30 minutes after its tab last showed a sign of life.
 */
final class IncognitoSessionsTest extends TestCase
{
    private MockClock $clock;
    private MemoryRunKeys $keys;
    private IncognitoSessions $sessions;
    private string $hash;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-14 09:00:00');
        $this->keys = new MemoryRunKeys($this->clock);
        $this->sessions = new IncognitoSessions($this->keys);
        $secret = IncognitoSecret::fromHeader(str_repeat('a', 43));
        self::assertNotNull($secret);
        $this->hash = $secret->hash;
    }

    public function testTheSecretIsKeptOnlyAsItsHash(): void
    {
        $secret = 'Zm9vYmFyLWJhei1xdXV4LTEyMzQ1Njc4OTAxMjM0NTY';
        $session = IncognitoSecret::fromHeader($secret);

        self::assertNotNull($session);
        self::assertSame(hash('sha256', $secret), $session->hash);
        self::assertTrue($this->sessions->keepAlive(7, $session->hash));
        foreach ($this->keys->keys() as $key) {
            self::assertStringNotContainsString($secret, $key);
        }
    }

    public function testOnlyASecretATabMakesNamesASession(): void
    {
        foreach ([null, '', 42, str_repeat('a', 42), str_repeat('a', 44), str_repeat('a', 42).'=', str_repeat('a', 42)."\n", ['x']] as $value) {
            self::assertNull(IncognitoSecret::fromHeader($value), var_export($value, true));
        }
        self::assertFalse(IncognitoSecret::isHash('nope'));
        self::assertFalse(IncognitoSecret::isHash(str_repeat('A', 64)));
    }

    public function testTheSessionBelongsToTheAccountThatOpenedIt(): void
    {
        self::assertTrue($this->sessions->keepAlive(7, $this->hash));

        self::assertTrue($this->sessions->owns(7, $this->hash));
        self::assertFalse($this->sessions->owns(8, $this->hash));
        self::assertFalse($this->sessions->keepAlive(8, $this->hash), 'another account cannot take the session over');
        self::assertTrue($this->sessions->owns(7, $this->hash));
        self::assertFalse($this->sessions->keepAlive(0, $this->hash));
        self::assertFalse($this->sessions->keepAlive(7, 'not-a-hash'));
    }

    public function testTheSessionEndsThirtyMinutesAfterTheLastSignOfLife(): void
    {
        $this->sessions->keepAlive(7, $this->hash);
        $this->clock->sleep(IncognitoSessions::LIFETIME_SECONDS - 60);
        $this->sessions->keepAlive(7, $this->hash);
        $this->clock->sleep(IncognitoSessions::LIFETIME_SECONDS - 60);

        self::assertTrue($this->sessions->owns(7, $this->hash), 'a sign of life renews the session');

        $this->clock->sleep(61);

        self::assertFalse($this->sessions->owns(7, $this->hash));
    }

    public function testItKnowsItsRunsAndFiles(): void
    {
        $this->sessions->keepAlive(7, $this->hash);
        $this->sessions->addRun($this->hash, '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P');
        $this->sessions->addFile($this->hash, 41);
        $this->sessions->addFile($this->hash, 0);

        self::assertTrue($this->sessions->hasRun($this->hash, '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P'));
        self::assertFalse($this->sessions->hasRun($this->hash, '01JD6Q3Z8Y9X7W6V5T4S3R2Q1Q'));
        self::assertSame([41], $this->sessions->files($this->hash));
        self::assertTrue($this->sessions->hasFile($this->hash, 41));
        self::assertFalse($this->sessions->hasFile($this->hash, 42));
        self::assertSame([], $this->sessions->runs('not-a-hash'));
    }

    public function testASignOfLifeCallsBackALeave(): void
    {
        $this->sessions->keepAlive(7, $this->hash);
        $token = $this->sessions->markLeaving($this->hash);

        self::assertTrue($this->sessions->stillLeaving($this->hash, $token));
        self::assertFalse($this->sessions->stillLeaving($this->hash, 'other'));
        self::assertFalse($this->sessions->stillLeaving($this->hash, ''));

        $this->sessions->keepAlive(7, $this->hash);

        self::assertFalse($this->sessions->stillLeaving($this->hash, $token), 'a reload of the tab keeps the session');
    }

    public function testDropLeavesNoKey(): void
    {
        $this->sessions->keepAlive(7, $this->hash);
        $this->sessions->addRun($this->hash, '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P');
        $this->sessions->addFile($this->hash, 41);
        $this->sessions->markLeaving($this->hash);

        $this->sessions->drop($this->hash);

        self::assertSame([], $this->keys->keys());
        self::assertFalse($this->sessions->owns(7, $this->hash));
    }
}
