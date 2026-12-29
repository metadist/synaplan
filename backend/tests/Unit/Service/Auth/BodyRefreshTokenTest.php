<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Service\Auth\BodyRefreshToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class BodyRefreshTokenTest extends TestCase
{
    public function testReadsTheTokenFromAJsonBody(): void
    {
        $request = $this->request('{"refreshToken":"token-of-the-app"}', 'application/json');

        self::assertSame('token-of-the-app', BodyRefreshToken::of($request));
    }

    #[DataProvider('bodiesWithoutAToken')]
    public function testFindsNoTokenIn(string $body, string $contentType): void
    {
        self::assertNull(BodyRefreshToken::of($this->request($body, $contentType)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bodiesWithoutAToken(): iterable
    {
        yield 'an empty body' => ['', 'application/json'];
        yield 'a body without the field' => ['{"token":"token-of-the-app"}', 'application/json'];
        yield 'an empty token' => ['{"refreshToken":""}', 'application/json'];
        yield 'a token that is a number' => ['{"refreshToken":42}', 'application/json'];
        yield 'a token that is a list' => ['{"refreshToken":["token-of-the-app"]}', 'application/json'];
        yield 'JSON that is not an object' => ['"token-of-the-app"', 'application/json'];
        yield 'broken JSON' => ['{"refreshToken":', 'application/json'];
        // A cross-site form can send these two, and neither is read.
        yield 'a form field' => ['refreshToken=token-of-the-app', 'application/x-www-form-urlencoded'];
        yield 'JSON sent as plain text' => ['{"refreshToken":"token-of-the-app"}', 'text/plain'];
    }

    private function request(string $body, string $contentType): Request
    {
        return Request::create('/api/v1/auth/logout', 'POST', server: ['CONTENT_TYPE' => $contentType], content: $body);
    }
}
