<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Security;

use App\Service\Security\FixtureHostResolver;
use App\Service\Security\HostResolver;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FixtureHostResolverTest extends TestCase
{
    /** A DNS that hangs made tests with a deadline fail at random. */
    #[TestWith(['s.example'])]
    #[TestWith(['wiki.e2e-signin.test'])]
    #[TestWith(['example.com'])]
    #[TestWith(['www.example.org'])]
    #[TestWith(['files.example.net'])]
    public function testAReservedNameAnswersWithoutTheDns(string $host): void
    {
        $dns = $this->createMock(HostResolver::class);
        $dns->expects(self::never())->method('addresses');

        self::assertSame([FixtureHostResolver::PUBLIC_ADDRESS], (new FixtureHostResolver($dns))->addresses($host));
    }

    public function testANameUnderInvalidHasNoAddress(): void
    {
        $dns = $this->createMock(HostResolver::class);
        $dns->expects(self::never())->method('addresses');

        self::assertSame([], (new FixtureHostResolver($dns))->addresses('files.example.invalid'));
    }

    /** Such as a service of the test stack, or a name that only looks reserved. */
    #[TestWith(['redis'])]
    #[TestWith(['test'])]
    #[TestWith(['latest'])]
    #[TestWith(['myexample.com'])]
    #[TestWith(['example.com.synaplan.net'])]
    #[TestWith(['example.de'])]
    public function testAnyOtherNameKeepsItsRealAnswer(string $host): void
    {
        $dns = $this->createMock(HostResolver::class);
        $dns->expects(self::once())->method('addresses')->with($host)->willReturn(['172.18.0.5', '2001:db8::5']);

        self::assertSame(['172.18.0.5', '2001:db8::5'], (new FixtureHostResolver($dns))->addresses($host));
    }

    public function testAnyOtherNameWithoutAnAnswerGetsThePublicAddress(): void
    {
        $dns = $this->createStub(HostResolver::class);
        $dns->method('addresses')->willReturn([]);

        self::assertSame([FixtureHostResolver::PUBLIC_ADDRESS], (new FixtureHostResolver($dns))->addresses('nowhere.synaplan.net'));
    }
}
