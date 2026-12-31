<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Entity\User;
use App\Entity\Widget;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Widget\WidgetDomainGuard;
use App\Service\Widget\WidgetOriginValidator;
use App\Service\Widget\WidgetRequestRefused;
use App\Service\Widget\WidgetTestAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final class WidgetDomainGuardTest extends TestCase
{
    public function testAnEmptyAllowlistLetsEverySiteEmbedTheWidget(): void
    {
        $this->guard()->check(self::widget([]), Request::create('/'));
        $this->guard()->check(self::widget(['allowedDomains' => []]), $this->from('https://anywhere.test'));

        $this->addToAssertionCount(1);
    }

    public function testARequestWithoutAHostIsRefused(): void
    {
        self::assertSame(
            [403, ['error' => 'Domain not allowed', 'reason' => 'missing_host']],
            $this->refusal(['allowedDomains' => ['shop.example.com']], Request::create('/')),
        );
    }

    public function testAHostOutsideTheAllowlistIsRefused(): void
    {
        self::assertSame(
            [403, ['error' => 'Domain not allowed', 'reason' => 'domain_not_whitelisted']],
            $this->refusal(['allowedDomains' => ['shop.example.com']], $this->from('https://elsewhere.test')),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: Request}>
     */
    public static function allowedHosts(): iterable
    {
        yield 'wildcard' => ['*.example.com', Request::create('/', 'POST', [], [], [], ['HTTP_ORIGIN' => 'https://shop.example.com'])];
        yield 'port' => ['example.com:8080', Request::create('/', 'POST', [], [], [], ['HTTP_ORIGIN' => 'http://example.com:8080'])];
        yield 'any port' => ['example.com', Request::create('/', 'POST', [], [], [], ['HTTP_REFERER' => 'https://example.com:8443/page'])];
        yield 'wildcard covers the domain itself' => ['*.example.com', Request::create('/', 'POST', [], [], [], ['HTTP_ORIGIN' => 'https://example.com'])];
        yield 'origin and matching embed header' => ['shop.example.com', Request::create('/', 'POST', [], [], [], ['HTTP_ORIGIN' => 'https://shop.example.com', 'HTTP_X_WIDGET_HOST' => 'shop.example.com'])];
        yield 'embed host header' => ['shop.example.com', Request::create('/', 'POST', [], [], [], ['HTTP_X_WIDGET_HOST' => 'https://SHOP.example.com/path?q=1'])];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>}>
     */
    public static function refusedHosts(): iterable
    {
        yield 'a foreign page names an allowed host in the embed header' => ['shop.example.com', ['HTTP_ORIGIN' => 'https://evil.test', 'HTTP_X_WIDGET_HOST' => 'shop.example.com']];
        yield 'a foreign page names an allowed host in the referer' => ['shop.example.com', ['HTTP_ORIGIN' => 'https://evil.test', 'HTTP_REFERER' => 'https://shop.example.com/']];
        yield 'a name that only ends in the same letters' => ['*.example.com', ['HTTP_ORIGIN' => 'https://evilexample.com']];
        yield 'the allowed name as a prefix' => ['*.example.com', ['HTTP_ORIGIN' => 'https://example.com.evil.test']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('refusedHosts')]
    public function testAHostThatOnlyClaimsToBeAllowedIsRefused(string $entry, array $server): void
    {
        self::assertSame(
            [403, ['error' => 'Domain not allowed', 'reason' => 'domain_not_whitelisted']],
            $this->refusal(['allowedDomains' => [$entry]], Request::create('/', 'POST', [], [], [], $server)),
        );
    }

    public function testAnOpaqueOriginDoesNotFallBackToTheEmbedHeader(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['HTTP_ORIGIN' => 'null', 'HTTP_X_WIDGET_HOST' => 'shop.example.com']);

        self::assertSame(
            [403, ['error' => 'Domain not allowed', 'reason' => 'missing_host']],
            $this->refusal(['allowedDomains' => ['shop.example.com']], $request),
        );
    }

    #[DataProvider('allowedHosts')]
    public function testAnAllowedHostPasses(string $entry, Request $request): void
    {
        $this->guard()->check(self::widget(['allowedDomains' => ['', $entry]]), $request);

        $this->addToAssertionCount(1);
    }

    public function testTheOwnersTestAndInternalRequestsSkipTheCheck(): void
    {
        $config = ['allowedDomains' => ['shop.example.com']];

        foreach (['HTTP_X_WIDGET_TEST_MODE', 'HTTP_X_WIDGET_INTERNAL_MODE'] as $header) {
            $this->guard($this->user(7))->check(self::widget($config), self::dashboard($header));
        }

        self::assertSame([403, ['error' => 'Domain not allowed', 'reason' => 'missing_host']], $this->refusal($config, self::dashboard('HTTP_X_WIDGET_INTERNAL_MODE'), $this->user(8)));
    }

    /**
     * The dashboard is not on the list of sites, and a test is the widget's
     * to give: whoever may test it is not stopped by the list.
     */
    public function testATestOfSomeoneTheWidgetIsSharedWithSkipsTheCheck(): void
    {
        $config = ['allowedDomains' => ['shop.example.com']];

        $this->guard($this->user(9))->check(self::widget($config), self::dashboard('HTTP_X_WIDGET_TEST_MODE'));

        self::assertSame(
            [403, ['error' => 'Domain not allowed', 'reason' => 'missing_host']],
            $this->refusal($config, self::dashboard('HTTP_X_WIDGET_INTERNAL_MODE'), $this->user(9)),
            'The internal chat stays the owner\'s.',
        );
    }

    /**
     * Also from an allowed site: it would go on as a visitor's request.
     */
    public function testATestWithoutTheRightToIsRefused(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['HTTP_X_WIDGET_TEST_MODE' => 'true', 'HTTP_ORIGIN' => 'https://shop.example.com']);

        foreach ([['allowedDomains' => ['shop.example.com']], []] as $config) {
            self::assertSame([403, ['error' => 'Access denied']], $this->refusal($config, $request, $this->user(8)));
        }
    }

    /**
     * The sign-in lasts minutes: the dashboard has to learn that it ran out,
     * not that the domain is wrong.
     */
    public function testATestWithoutASignInIsAskedToSignIn(): void
    {
        $request = self::dashboard('HTTP_X_WIDGET_TEST_MODE');

        self::assertSame([401, ['error' => 'Not authenticated', 'reason' => 'test_mode_sign_in']], $this->refusal(['allowedDomains' => ['shop.example.com']], $request));
        self::assertSame([401, ['error' => 'Not authenticated', 'reason' => 'test_mode_sign_in']], $this->refusal([], $request));
    }

    public function testAnInternalChatWithoutASignInIsAskedToSignIn(): void
    {
        $request = self::dashboard('HTTP_X_WIDGET_INTERNAL_MODE');

        self::assertSame([401, ['error' => 'Not authenticated', 'reason' => 'internal_mode_sign_in']], $this->refusal(['allowedDomains' => ['shop.example.com']], $request));
        self::assertSame([401, ['error' => 'Not authenticated', 'reason' => 'internal_mode_sign_in']], $this->refusal([], $request));
    }

    /** The widget is shared with user 9, for reading. */
    private function guard(?User $user = null): WidgetDomainGuard
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $gate = $this->createStub(AccessGate::class);
        $gate->method('decide')->willReturnCallback(static fn (User $asked, string $kind, string $id, Permission $wanted): bool => 9 === $asked->getId() && Permission::Read === $wanted);

        return new WidgetDomainGuard($security, new NullLogger(), new WidgetOriginValidator(), new WidgetTestAccess($security, $gate));
    }

    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function widget(array $config): Widget
    {
        return (new Widget())->setOwnerId(7)->setConfig($config);
    }

    private static function dashboard(string $modeHeader): Request
    {
        return Request::create('/', 'POST', [], [], [], [$modeHeader => 'true']);
    }

    private function from(string $origin): Request
    {
        return Request::create('/', 'POST', [], [], [], ['HTTP_ORIGIN' => $origin]);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function refusal(array $config, Request $request, ?User $user = null): array
    {
        try {
            $this->guard($user)->check(self::widget($config), $request);
        } catch (WidgetRequestRefused $refused) {
            return [$refused->httpStatus, $refused->payload];
        }

        self::fail('The request was not refused.');
    }
}
