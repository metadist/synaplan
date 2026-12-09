<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\SetupTokenCommand;
use App\Entity\Config;
use App\Repository\ConfigRepository;
use App\Repository\UserRepository;
use App\Service\Setup\ProvidedSetupToken;
use App\Service\Setup\SetupStateService;
use App\Service\Setup\SetupTokenService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SetupTokenCommandTest extends TestCase
{
    private const PROVIDED = 'k7Qm2xVb9TzR4LpW8nHs6YdC3fGj5AeU';

    private ?string $storedHash = null;

    private bool $envWasSet = false;

    private ?string $originalEnv = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->envWasSet = \array_key_exists('SETUP_WIZARD_ENABLED', $_ENV);
        $this->originalEnv = $this->envWasSet ? (string) $_ENV['SETUP_WIZARD_ENABLED'] : null;
        unset($_ENV['SETUP_WIZARD_ENABLED']);
    }

    protected function tearDown(): void
    {
        if ($this->envWasSet) {
            $_ENV['SETUP_WIZARD_ENABLED'] = $this->originalEnv;
        } else {
            unset($_ENV['SETUP_WIZARD_ENABLED']);
        }

        parent::tearDown();
    }

    public function testWithoutAProvidedTokenARandomOneIsPrinted(): void
    {
        $tester = $this->tester('');

        self::assertSame(0, $tester->execute([]));
        self::assertMatchesRegularExpression('/Setup token: ([A-HJKMNP-Z2-9]{4}-){4}[A-HJKMNP-Z2-9]{4}\n/', $tester->getDisplay(true));
        self::assertNotNull($this->storedHash);
    }

    public function testAProvidedTokenIsNamedButNeverPrinted(): void
    {
        $this->storedHash = 'hash-of-an-earlier-printed-token';
        $tester = $this->tester(self::PROVIDED);

        self::assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay(true);
        self::assertStringContainsString('Setup token: the value of SETUP_TOKEN', $display);
        self::assertStringNotContainsStringIgnoringCase(self::PROVIDED, $display);
        self::assertNull($this->storedHash, 'the earlier printed token is retired');
    }

    public function testAShortProvidedTokenIsReportedAndARandomOneIsPrinted(): void
    {
        $tester = $this->tester('changeme');

        self::assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay(true);
        self::assertStringContainsString('SETUP_TOKEN is ignored', $display);
        self::assertStringNotContainsString('changeme', $display);
        self::assertMatchesRegularExpression('/Setup token: ([A-HJKMNP-Z2-9]{4}-){4}[A-HJKMNP-Z2-9]{4}\n/', $display);
    }

    public function testNothingIsIssuedOnceSetupIsDone(): void
    {
        $tester = $this->tester(self::PROVIDED, users: 1);

        self::assertSame(0, $tester->execute([]));
        self::assertSame('', $tester->getDisplay(true));
        self::assertNull($this->storedHash);
    }

    private function tester(string $provided, int $users = 0): CommandTester
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn(null);
        $config->method('setValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value): Config {
            $this->storedHash = $value;

            return new Config();
        });
        $config->method('deleteValue')->willReturnCallback(function (): bool {
            $this->storedHash = null;

            return true;
        });
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('countAll')->willReturn($users);

        return new CommandTester(new SetupTokenCommand(
            new SetupStateService($config, $userRepository),
            new SetupTokenService($config, new ProvidedSetupToken($provided)),
        ));
    }
}
