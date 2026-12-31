<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginTickets;
use PHPUnit\Framework\TestCase;

final class CodingLoginTicketsTest extends TestCase
{
    public function testTheSecretBelongsToItsCode(): void
    {
        $tickets = new CodingLoginTickets('test-app-secret');
        ['code' => $code, 'secret' => $secret] = $tickets->issue();
        $other = $tickets->issue();

        self::assertTrue(CodingLogin::isCode($code));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $secret);
        self::assertTrue($tickets->matches($code, $secret));
        self::assertFalse($tickets->matches($code, $other['secret']));
        self::assertFalse($tickets->matches($code, ''));
        self::assertFalse($tickets->matches($other['code'], $secret));
    }

    public function testAnyServerOfTheInstallationKnowsTheSecret(): void
    {
        ['code' => $code, 'secret' => $secret] = (new CodingLoginTickets('test-app-secret'))->issue();

        self::assertTrue((new CodingLoginTickets('test-app-secret'))->matches($code, $secret));
        self::assertFalse((new CodingLoginTickets('test-other-secret'))->matches($code, $secret));
    }
}
