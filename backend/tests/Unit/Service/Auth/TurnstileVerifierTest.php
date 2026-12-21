<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Service\Auth\TurnstileHostnames;
use App\Service\Auth\TurnstileVerifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TurnstileVerifierTest extends TestCase
{
    private const HOST = 'web.example.com';

    public function testNotConfiguredWithoutASecret(): void
    {
        $verifier = $this->verifier(new MockHttpClient(), '  ');

        $this->assertFalse($verifier->isConfigured());
        $this->assertFalse($verifier->verify('token', 'login', '1.2.3.4'), 'Unconfigured never verifies; SignupChallenge decides whether a check is required at all');
    }

    public function testAcceptsOnlyAnExplicitSuccessFromCloudflare(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://challenges.cloudflare.com/turnstile/v0/siteverify', $url);
            $this->assertStringContainsString('secret=0xSECRET', $options['body']);
            $this->assertStringContainsString('response=tok_1', $options['body']);
            $this->assertStringContainsString('remoteip=203.0.113.9', $options['body']);

            return self::answer(['action' => 'register']);
        });

        $verifier = $this->verifier($client);

        $this->assertTrue($verifier->isConfigured());
        $this->assertTrue($verifier->verify('tok_1', 'register', '203.0.113.9'));
    }

    public function testRejectsWhenCloudflareSaysNo(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['success' => false, 'error-codes' => ['invalid-input-response']], JSON_THROW_ON_ERROR)));

        $this->assertFalse($this->verifier($client)->verify('tok_bad', 'login', null));
    }

    public function testFailsClosedOnEmptyTokenNetworkErrorAndGarbage(): void
    {
        $noCall = new MockHttpClient(function (): MockResponse {
            $this->fail('An empty or oversized token must be refused before any request');
        });
        $this->assertFalse($this->verifier($noCall)->verify('', 'login', '1.2.3.4'));
        $this->assertFalse($this->verifier($noCall)->verify(str_repeat('a', 2049), 'login', '1.2.3.4'));

        $down = new MockHttpClient(new MockResponse('', ['error' => 'connection refused']));
        $this->assertFalse($this->verifier($down)->verify('tok', 'login', '1.2.3.4'));

        $garbage = new MockHttpClient(new MockResponse('not json', ['http_code' => 500]));
        $this->assertFalse($this->verifier($garbage)->verify('tok', 'login', '1.2.3.4'));
    }

    public function testATokenSolvedForAnotherFormIsRefused(): void
    {
        $log = new BufferingLogger();
        $verifier = $this->verifier(new MockHttpClient(fn (): MockResponse => self::answer(['action' => 'password_reset'])), log: $log);

        $this->assertFalse($verifier->verify('tok', 'login', null), 'A check solved on "forgot password" must not open the sign-in form');
        $this->assertTrue($verifier->verify('tok', 'password_reset', null));
        $lines = $log->cleanLogs();
        $this->assertCount(1, $lines);
        $this->assertSame(['expected' => 'login', 'action' => 'password_reset'], $lines[0][2]);
    }

    public function testATokenWithoutAnActionIsRefused(): void
    {
        $missing = new MockHttpClient(new MockResponse(json_encode(['success' => true, 'hostname' => self::HOST], JSON_THROW_ON_ERROR)));
        $this->assertFalse($this->verifier($missing)->verify('tok', 'login', null), 'A widget rendered without the form name proves nothing about the form');

        $notText = new MockHttpClient(new MockResponse(json_encode(['success' => true, 'hostname' => self::HOST, 'action' => ['login']], JSON_THROW_ON_ERROR)));
        $this->assertFalse($this->verifier($notText)->verify('tok', 'login', null));
    }

    public function testATokenSolvedOnAnotherHostNameIsRefused(): void
    {
        $log = new BufferingLogger();
        $client = new MockHttpClient(fn (): MockResponse => self::answer(['hostname' => 'www.example.com']));
        $verifier = $this->verifier($client, log: $log);

        $this->assertFalse($verifier->verify('tok', 'login', null), 'One widget covers the marketing site too; its tokens must not open the app');
        $context = $log->cleanLogs()[0][2];
        $this->assertSame('www.example.com', $context['hostname']);
        $this->assertSame([self::HOST], $context['accepted']);
        $this->assertSame('TURNSTILE_HOSTNAMES', $context['setting'], 'The line names the setting that lets an operator add a name');
    }

    public function testATokenWithoutAHostNameIsRefused(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['success' => true, 'action' => 'login'], JSON_THROW_ON_ERROR)));

        $this->assertFalse($this->verifier($client)->verify('tok', 'login', null));
    }

    public function testANameFromTheSettingCounts(): void
    {
        $client = new MockHttpClient(fn (): MockResponse => self::answer(['hostname' => 'App.Example.com']));
        $names = new TurnstileHostnames('https://'.self::HOST, 'https://'.self::HOST, 'app.example.com');

        $this->assertTrue($this->verifier($client, names: $names)->verify('tok', 'login', null));
    }

    public function testWithTheHostNameComparisonOffTheFormStillCounts(): void
    {
        $client = new MockHttpClient(fn (): MockResponse => self::answer(['hostname' => 'tenant-17.example.org']));
        $names = new TurnstileHostnames('https://'.self::HOST, 'https://'.self::HOST, '*');

        $this->assertTrue($this->verifier($client, names: $names)->verify('tok', 'login', null));
        $this->assertFalse($this->verifier($client, names: $names)->verify('tok', 'register', null), 'The setting is about host names only');
    }

    public function testCloudflaresTestSecretKeepsWorking(): void
    {
        // The published test secret answers "example.com" and no action.
        $client = new MockHttpClient(new MockResponse(json_encode(['success' => true, 'hostname' => 'example.com'], JSON_THROW_ON_ERROR)));

        $this->assertTrue($this->verifier($client, '1x0000000000000000000000000000000AA')->verify('XXXX.DUMMY.TOKEN.XXXX', 'login', null));
    }

    /**
     * Cloudflare's answer to a token it accepts, solved for the sign-in form on the app's own name.
     *
     * @param array<string, mixed> $overrides
     */
    private static function answer(array $overrides = []): MockResponse
    {
        return new MockResponse(json_encode($overrides + ['success' => true, 'action' => 'login', 'hostname' => self::HOST], JSON_THROW_ON_ERROR));
    }

    private function verifier(MockHttpClient $client, string $secret = '0xSECRET', ?TurnstileHostnames $names = null, ?LoggerInterface $log = null): TurnstileVerifier
    {
        return new TurnstileVerifier($client, $log ?? new NullLogger(), $names ?? new TurnstileHostnames('https://'.self::HOST, 'https://'.self::HOST, ''), $secret);
    }
}
