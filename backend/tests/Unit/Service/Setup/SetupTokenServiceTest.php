<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Setup;

use App\Entity\Config;
use App\Repository\ConfigRepository;
use App\Service\Setup\ProvidedSetupToken;
use App\Service\Setup\SetupTokenService;
use App\Service\Setup\SetupTokenSource;
use PHPUnit\Framework\TestCase;

final class SetupTokenServiceTest extends TestCase
{
    private const PROVIDED = 'k7Qm2xVb9TzR4LpW8nHs6YdC3fGj5AeU';

    private ?string $stored = null;

    public function testAnIssuedTokenMatchesHoweverItIsTyped(): void
    {
        $service = $this->service();

        $token = $service->issue();

        self::assertMatchesRegularExpression('/^([A-HJKMNP-Z2-9]{4}-){4}[A-HJKMNP-Z2-9]{4}$/', $token);
        self::assertTrue($service->matches($token));
        self::assertTrue($service->matches(' '.strtolower(str_replace('-', ' ', $token)).' '));
        self::assertNotSame($token, $this->stored, 'only a hash is stored');
    }

    public function testAWrongOrEmptyTokenDoesNotMatch(): void
    {
        $service = $this->service();
        $service->issue();

        self::assertFalse($service->matches(''));
        self::assertFalse($service->matches('AAAA-BBBB-CCCC-DDDD-EEEE'));
    }

    public function testNothingMatchesBeforeATokenWasIssued(): void
    {
        $service = $this->service();

        self::assertFalse($service->matches(''));
        self::assertFalse($service->matches('AAAA-BBBB-CCCC-DDDD-EEEE'));
    }

    public function testANewTokenRetiresTheEarlierOne(): void
    {
        $service = $this->service();
        $first = $service->issue();
        $second = $service->issue();

        self::assertFalse($service->matches($first));
        self::assertTrue($service->matches($second));

        $service->clear();

        self::assertFalse($service->matches($second));
    }

    public function testWithoutAProvidedTokenTheSourceIsTheLog(): void
    {
        $service = $this->service();

        self::assertSame(SetupTokenSource::Log, $service->source());
        self::assertFalse($service->isProvidedTokenRejected());
    }

    public function testAProvidedTokenIsTheOnlyOneThatMatches(): void
    {
        $service = $this->service(self::PROVIDED);
        $printed = $service->issue();

        self::assertSame(SetupTokenSource::Environment, $service->source());
        self::assertTrue($service->matches(self::PROVIDED));
        self::assertTrue($service->matches(' '.strtolower(self::PROVIDED).' '));
        self::assertFalse($service->matches($printed), 'a token from the log no longer works');
        self::assertFalse($service->matches(''));
        self::assertFalse($service->matches(substr(self::PROVIDED, 0, -1)));
    }

    public function testAShortProvidedTokenIsIgnored(): void
    {
        $service = $this->service('short-token');

        self::assertSame(SetupTokenSource::Log, $service->source());
        self::assertTrue($service->isProvidedTokenRejected());
        self::assertFalse($service->matches('short-token'));

        $printed = $service->issue();

        self::assertTrue($service->matches($printed));
    }

    private function service(string $provided = ''): SetupTokenService
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(fn (): ?string => $this->stored);
        $repository->method('setValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value): Config {
            $this->stored = $value;

            return new Config();
        });
        $repository->method('deleteValue')->willReturnCallback(function (): bool {
            $this->stored = null;

            return true;
        });

        return new SetupTokenService($repository, new ProvidedSetupToken($provided));
    }
}
