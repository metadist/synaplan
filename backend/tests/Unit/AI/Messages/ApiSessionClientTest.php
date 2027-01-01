<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\ApiSessionClient;
use App\Entity\ApiKey;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Security\ApiKeyScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ApiSessionClientTest extends TestCase
{
    public function testPairedDesktopKeyIsNotLabeledClaudeCode(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $key = (new ApiKey())->setScopes(ApiKeyScope::pairingScopes());
        $request->attributes->set('api_key', $key);

        self::assertSame(ApiSessionClient::DESKTOP, ApiSessionClient::fromRequest($request));
        self::assertSame('Synaplan Desktop', ApiSessionClient::label(ApiSessionClient::DESKTOP));
    }

    public function testWildcardKeyStaysClaudeCodeEvenWithADesktopScope(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $key = (new ApiKey())->setScopes(['desktop:messages', '*']);
        $request->attributes->set('api_key', $key);
        $request->headers->set('x-claude-code-session-id', 'sess-1');

        self::assertSame(ApiSessionClient::CLAUDE_CODE, ApiSessionClient::fromRequest($request));
    }

    public function testWildcardKeyWithDesktopUserAgentStaysClaudeCode(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $key = (new ApiKey())->setScopes(['desktop:messages', '*']);
        $request->attributes->set('api_key', $key);
        $request->headers->set('User-Agent', 'synaplan-desktop/0.4.0');

        self::assertSame(ApiSessionClient::CLAUDE_CODE, ApiSessionClient::fromRequest($request));
    }

    public function testDesktopUserAgentIsRecognizedWithoutAPairedKey(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set('User-Agent', 'synaplan-desktop/0.4.0');

        self::assertSame(ApiSessionClient::DESKTOP, ApiSessionClient::fromRequest($request));
    }

    /** @param array<string, string> $headers */
    #[DataProvider('codingClients')]
    public function testACodingClientIsNamedOnBothRoutes(array $headers, string $messages, string $chatCompletions): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->attributes->set('api_key', (new ApiKey())->setScopes(['*']));
        $request->headers->remove('User-Agent');
        $request->headers->add($headers);

        self::assertSame($messages, ApiSessionClient::label(ApiSessionClient::fromRequest($request)));
        self::assertSame($chatCompletions, ApiSessionClient::label(ApiSessionClient::ofChatCompletion($request)));
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function codingClients(): iterable
    {
        yield 'Kilo Code by its user agent' => [['User-Agent' => 'Kilo-Code/7.11.3 ai-sdk/openai-compatible/2.0'], 'Kilo Code', 'Kilo Code'];
        yield 'Kilo Code by its title' => [['User-Agent' => 'opencode/1.2', 'X-Title' => 'Kilo Code'], 'Kilo Code', 'Kilo Code'];
        yield 'OpenCode' => [['User-Agent' => 'opencode/1.2.3'], 'OpenCode', 'OpenCode'];
        yield 'any other client' => [['User-Agent' => 'curl/8.5.0'], 'Claude Code', 'API client (OpenAI-compatible)'];
        yield 'no user agent' => [[], 'Claude Code', 'API client (OpenAI-compatible)'];
    }

    /** @param 'user'|'operator' $keySource */
    #[DataProvider('summaries')]
    public function testTheSummaryOfACodingSessionStaysWithItsModel(string $client, string $keySource, ?int $expected): void
    {
        self::assertSame($expected, ApiSessionClient::summaryModel($client, $keySource, 77));
    }

    /** @return iterable<string, array{string, 'user'|'operator', ?int}> */
    public static function summaries(): iterable
    {
        yield 'Kilo Code' => [ApiSessionClient::KILO_CODE, 'operator', 77];
        yield 'OpenCode' => [ApiSessionClient::OPENCODE, 'operator', 77];
        yield 'Kilo Code on a key of their own' => [ApiSessionClient::KILO_CODE, 'user', SummarizeApiSessionCommand::NO_MODEL];
        yield 'Claude Code' => [ApiSessionClient::CLAUDE_CODE, 'operator', null];
        yield 'Claude Code on a key of their own' => [ApiSessionClient::CLAUDE_CODE, 'user', null];
    }

    public function testAPairedDesktopKeyKeepsItsNameWhateverTheHeadersSay(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->attributes->set('api_key', (new ApiKey())->setScopes(ApiKeyScope::pairingScopes()));
        $request->headers->set('User-Agent', 'Kilo-Code/7.11.3');

        self::assertSame(ApiSessionClient::DESKTOP, ApiSessionClient::fromRequest($request));
    }

    public function testLocalStampUsesTheAccountTimezone(): void
    {
        $user = new User();
        $user->setUserDetails(['timezone' => 'Europe/Berlin']);
        $now = new \DateTimeImmutable('2026-09-25 15:11:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-09-25 17:11', ApiSessionClient::localStamp($user, $now));
    }

    public function testInvalidTimezoneFallsBackToUtc(): void
    {
        $user = new User();
        $user->setUserDetails(['timezone' => 'Not/AZone']);
        $now = new \DateTimeImmutable('2026-09-25 15:11:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-09-25 15:11Z', ApiSessionClient::localStamp($user, $now));
    }

    public function testExplicitUtcStampStaysInThatZone(): void
    {
        $user = new User();
        $user->setUserDetails(['timezone' => 'UTC']);
        $now = new \DateTimeImmutable('2026-09-25 15:11:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-09-25 15:11', ApiSessionClient::localStamp($user, $now));
    }

    public function testRetitleKeepsTheOriginalStamp(): void
    {
        self::assertSame(
            'Synaplan Desktop · 2026-09-25 15:11',
            ApiSessionClient::retitleDesktop('Claude Code · 2026-09-25 15:11'),
        );
        self::assertNull(ApiSessionClient::retitleDesktop('Synaplan Desktop · 2026-09-25 15:11'));
        self::assertNull(ApiSessionClient::retitleDesktop('Project notes'));
    }
}
