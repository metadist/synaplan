<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\OidcRefreshAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OidcRefreshAnswerTest extends TestCase
{
    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function answersWithoutAnAccessToken(): iterable
    {
        yield 'no access token' => [['refresh_token' => 'r2', 'expires_in' => 300]];
        yield 'a null access token' => [['access_token' => null]];
        yield 'an empty access token' => [['access_token' => '']];
        yield 'an access token that is a list' => [['access_token' => ['a', 'b']]];
        yield 'an access token that is a number' => [['access_token' => 42]];
        yield 'an empty answer' => [[]];
    }

    /**
     * @param array<mixed> $answer
     */
    #[DataProvider('answersWithoutAnAccessToken')]
    public function testAnAnswerWithoutAnAccessTokenCarriesNoSession(array $answer): void
    {
        self::assertNull(OidcRefreshAnswer::tokens($answer, 'r1'));
    }

    public function testAWellFormedAnswerIsTakenAsItIs(): void
    {
        self::assertSame([
            'access_token' => 'a2',
            'refresh_token' => 'r2',
            'expires_in' => 300,
            'token_type' => 'Bearer',
            'id_token' => 'i2',
        ], OidcRefreshAnswer::tokens([
            'access_token' => 'a2',
            'refresh_token' => 'r2',
            'expires_in' => 300,
            'token_type' => 'Bearer',
            'id_token' => 'i2',
        ], 'r1'));
    }

    public function testFieldsOfTheWrongTypeCountAsLeftOut(): void
    {
        self::assertSame([
            'access_token' => 'a2',
            'refresh_token' => 'r1',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'id_token' => null,
        ], OidcRefreshAnswer::tokens([
            'access_token' => 'a2',
            'refresh_token' => ['r2'],
            'expires_in' => 'soon',
            'token_type' => 7,
            'id_token' => false,
        ], 'r1'), 'The refresh token sent is kept; the lifetime is the default.');
    }

    public function testALifetimeSentAsTextIsReadAsSeconds(): void
    {
        // Some providers send expires_in as a JSON string.
        self::assertSame(3599, OidcRefreshAnswer::tokens(['access_token' => 'a2', 'expires_in' => '3599'], 'r1')['expires_in'] ?? null);
    }
}
