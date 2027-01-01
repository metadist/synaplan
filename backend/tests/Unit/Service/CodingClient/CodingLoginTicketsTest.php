<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginTickets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CodingLoginTicketsTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-31 12:00:00');
    }

    public function testTheSecretBelongsToItsCodeAndNamesItsExpiry(): void
    {
        $tickets = $this->tickets();
        ['code' => $code, 'secret' => $secret] = $tickets->issue();
        $other = $tickets->issue();
        $expiresAt = $this->clock->now()->getTimestamp() + CodingLogin::MAX_WAIT_SECONDS;

        self::assertTrue(CodingLogin::isCode($code));
        self::assertMatchesRegularExpression('/^'.$expiresAt.'\.[0-9a-f]{32}$/', $secret);
        self::assertSame($expiresAt, $tickets->expiryOf($code, $secret));
        self::assertNull($tickets->expiryOf($code, $other['secret']));
        self::assertNull($tickets->expiryOf($other['code'], $secret));
    }

    public function testAnExpiryCannotBeMovedAndStaysReadable(): void
    {
        $tickets = $this->tickets();
        ['code' => $code, 'secret' => $secret] = $tickets->issue();
        [$expiresAt, $signature] = explode('.', $secret);

        foreach (['', $signature, '.'.$signature, $expiresAt, $expiresAt.'.', ((int) $expiresAt + 1).'.'.$signature, '0'.$secret, $secret."\n", str_repeat('9', 30).'.'.$signature] as $forged) {
            self::assertNull($tickets->expiryOf($code, $forged), $forged);
        }
        $this->clock->sleep(86400);
        self::assertSame((int) $expiresAt, $tickets->expiryOf($code, $secret), 'lapsed, but not forged');
    }

    public function testAnyServerOfTheInstallationKnowsTheSecret(): void
    {
        ['code' => $code, 'secret' => $secret] = $this->tickets()->issue();

        self::assertNotNull($this->tickets()->expiryOf($code, $secret));
        self::assertNull($this->tickets('test-other-secret')->expiryOf($code, $secret));
    }

    private function tickets(string $appSecret = 'test-app-secret'): CodingLoginTickets
    {
        return new CodingLoginTickets($appSecret, $this->clock);
    }
}
