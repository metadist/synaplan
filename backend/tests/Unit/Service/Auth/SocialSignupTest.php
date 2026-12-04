<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Service\Auth\SignupDoor;
use App\Service\Auth\SocialSignup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SocialSignupTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function socialProviders(): iterable
    {
        foreach (SignupDoor::cases() as $door) {
            if (SignupDoor::Email !== $door) {
                yield $door->value => [$door->value];
            }
        }
        yield 'oidc' => ['keycloak'];
    }

    /**
     * Accounts that are no person's own sign-up through a social provider.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function otherProviders(): iterable
    {
        foreach (['local', 'email', 'whatsapp', 'guest', 'external', ''] as $provider) {
            yield '' === $provider ? 'empty' : $provider => [$provider];
        }
    }

    #[DataProvider('socialProviders')]
    public function testEverySignupDoorButTheEmailFormIsSocial(string $provider): void
    {
        self::assertTrue(SocialSignup::isSocialProvider($provider));
    }

    #[DataProvider('otherProviders')]
    public function testOtherAccountsAreNotSocial(string $provider): void
    {
        self::assertFalse(SocialSignup::isSocialProvider($provider));
    }
}
