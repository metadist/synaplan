<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Model\AccountOrigin;
use App\Service\Auth\OidcPartnerAccounts;
use App\Service\Auth\RegistrationConfig;
use App\Service\OidcUserService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every `new User()` in src/ is a known door.
 *
 * Self-sign-up goes through UserLifecycleService. Directory provisioning,
 * a sign-in partner's people, channel identities, fixtures and the login
 * timing dummy stay listed here and do not read REGISTRATION_ENABLED. An
 * unlisted file fails.
 */
final class AccountCreationDoorsTest extends TestCase
{
    /** @var array<string, string> */
    private const DOORS = [
        'src/Command/SeedSystemAgentsCommand.php' => 'operator',
        'src/Controller/AuthController.php' => 'timing-dummy',
        'src/DataFixtures/UserFixtures.php' => 'operator',
        'src/Service/Auth/OidcPartnerAccounts.php' => 'partner',
        'src/Service/Chat/GuestSessionService.php' => 'channel',
        'src/Service/Email/EmailChatService.php' => 'channel',
        'src/Service/Iam/UserLifecycleService.php' => 'self-signup',
        'src/Service/OidcUserService.php' => 'directory',
    ];

    public function testEveryUserConstructorIsAKnownDoor(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src'));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if (!is_string($contents) || !str_contains($contents, 'new User()')) {
                continue;
            }
            $found[] = 'src/'.ltrim(substr($file->getPathname(), strlen($root.'/src')), '/');
        }

        sort($found);
        self::assertSame(array_keys(self::DOORS), $found);
    }

    /** A `new User()` that is never stored has no origin to record. */
    private const NOT_STORED = [
        'src/Command/SeedSystemAgentsCommand.php' => 'the actor of the seeding, never persisted',
        'src/Controller/AuthController.php' => 'the login timing dummy, never persisted',
    ];

    /**
     * Each file that builds an account, or asks the lifecycle service for
     * one, names its {@see AccountOrigin}. A door without one would leave
     * the account `unknown` in People → Users.
     */
    public function testEveryDoorRecordsWhereTheAccountCameFrom(): void
    {
        $root = dirname(__DIR__, 2);
        $doors = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src'));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if (!is_string($contents)) {
                continue;
            }
            $path = 'src/'.ltrim(substr($file->getPathname(), strlen($root.'/src')), '/');
            $builds = str_contains($contents, 'new User()') && !isset(self::NOT_STORED[$path]);
            $asks = 1 === preg_match('/->(?:lifecycle|userLifecycleService)->createUser\(/', $contents);
            if ($builds || $asks) {
                $doors[$path] = str_contains($contents, 'AccountOrigin::');
            }
        }

        self::assertNotEmpty($doors);
        self::assertSame([], array_keys(array_filter($doors, static fn (bool $named): bool => !$named)), 'These doors create accounts without an origin.');
        self::assertArrayHasKey('src/Service/Admin/AdminPeopleAccountService.php', $doors);
    }

    /**
     * @param class-string $door
     */
    #[DataProvider('directoryDoors')]
    public function testDirectoryProvisioningDoesNotReadTheRegistrationSwitch(string $door): void
    {
        $constructor = (new \ReflectionClass($door))->getConstructor();
        self::assertNotNull($constructor);
        $types = array_map(
            static fn (\ReflectionParameter $parameter): ?string => $parameter->getType() instanceof \ReflectionNamedType ? $parameter->getType()->getName() : null,
            $constructor->getParameters(),
        );

        self::assertNotContains(RegistrationConfig::class, $types);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function directoryDoors(): iterable
    {
        yield 'main provider' => [OidcUserService::class];
        yield 'sign-in partner' => [OidcPartnerAccounts::class];
    }
}
