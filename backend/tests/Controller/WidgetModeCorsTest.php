<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Entity\Widget;
use App\Service\Auth\TokenService;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The mobile app calls the API from another origin, so the browser asks first
 * whether the headers of the widget test and the internal chat may be sent.
 * Any website may send them after that: only the sign-in opens a mode.
 */
final class WidgetModeCorsTest extends WebTestCase
{
    use CreatesTestEntities;
    use CreatesWidgetTests;

    private const APP_ORIGIN = 'capacitor://localhost';
    private const FOREIGN_ORIGIN = 'https://foreign.example';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function preflights(): iterable
    {
        foreach (['x-widget-test-mode', 'x-widget-internal-mode'] as $mode) {
            yield "message, $mode" => ['/api/v1/widget/wdg_x/message', 'POST', "authorization,content-type,x-widget-host,$mode,x-widget-session"];
            yield "upload, $mode" => ['/api/v1/widget/wdg_x/upload', 'POST', "authorization,x-widget-host,$mode,x-widget-session"];
            yield "download, $mode" => ['/api/v1/widget/wdg_x/files/1/download', 'GET', "authorization,$mode"];
            yield "re-attach, $mode" => ['/api/v1/messages/stream/attach', 'GET', "authorization,x-widget-id,$mode,x-widget-session"];
        }
    }

    #[DataProvider('preflights')]
    public function testTheAppMaySendTheModeHeaders(string $uri, string $method, string $headers): void
    {
        $this->preflight(self::APP_ORIGIN, $uri, $method, $headers);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', self::APP_ORIGIN);
        $allowed = explode(', ', strtolower((string) $this->client->getResponse()->headers->get('Access-Control-Allow-Headers')));
        self::assertSame([], array_values(array_diff(explode(',', $headers), $allowed)));
    }

    public function testAHeaderThatIsNotListedStaysRefused(): void
    {
        $this->preflight(self::APP_ORIGIN, '/api/v1/widget/wdg_x/message', 'POST', 'content-type,x-not-listed');

        self::assertResponseStatusCodeSame(400);
    }

    public function testAForeignSiteCannotSendTheSessionOfThePersonAlong(): void
    {
        $this->preflight(self::FOREIGN_ORIGIN, '/api/v1/widget/wdg_x/message', 'POST', 'content-type,x-widget-internal-mode');

        self::assertResponseNotHasHeader('Access-Control-Allow-Credentials');
    }

    #[DataProvider('modes')]
    public function testAForeignSiteOpensNoModeWithTheHeader(string $mode, string $reason): void
    {
        $owner = $this->createUser('widget-cors-owner');

        foreach ([$this->widgetOf($owner), $this->restrictedWidgetOf($owner)] as $widget) {
            $this->send($widget, self::FOREIGN_ORIGIN, $mode);

            self::assertResponseStatusCodeSame(401);
            self::assertSame($reason, $this->answer()['reason'] ?? null);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function modes(): iterable
    {
        yield 'test' => ['X-Widget-Test-Mode', 'test_mode_sign_in'];
        yield 'internal chat' => ['X-Widget-Internal-Mode', 'internal_mode_sign_in'];
    }

    public function testTheHeadersDoNotOpenARestrictedWidgetToSomeoneElse(): void
    {
        $widget = $this->restrictedWidgetOf($this->createUser('widget-cors-owner'));
        $stranger = $this->createUser('widget-cors-stranger');

        $this->send($widget, self::APP_ORIGIN, 'X-Widget-Internal-Mode', $stranger);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('domain_not_whitelisted', $this->answer()['reason'] ?? null);

        $this->send($widget, self::APP_ORIGIN, 'X-Widget-Test-Mode', $stranger);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Access denied', $this->answer()['error'] ?? null);
    }

    /**
     * Past the domain check only the made-up session is not found.
     */
    public function testTheOwnerReachesTheWidgetFromTheAppWithTheToken(): void
    {
        $owner = $this->createUser('widget-cors-owner');
        $widget = $this->restrictedWidgetOf($owner);

        foreach (['X-Widget-Test-Mode', 'X-Widget-Internal-Mode'] as $mode) {
            $this->send($widget, self::APP_ORIGIN, $mode, $owner);
            self::assertResponseStatusCodeSame(404, $mode);
            self::assertSame('Session not found', $this->answer()['error'] ?? null);
        }
    }

    private function restrictedWidgetOf(User $owner): Widget
    {
        $widget = $this->widgetOf($owner)->setConfig(['allowedDomains' => ['shop.example']]);
        $this->em->flush();

        return $widget;
    }

    private function preflight(string $origin, string $uri, string $method, string $headers): void
    {
        $this->client->request('OPTIONS', $uri, server: [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => $headers,
        ]);
    }

    private function send(Widget $widget, string $origin, string $mode, ?User $user = null): void
    {
        $server = [
            'HTTP_ORIGIN' => $origin,
            'HTTP_X_WIDGET_HOST' => (string) parse_url($origin, \PHP_URL_HOST),
            'HTTP_'.strtoupper(str_replace('-', '_', $mode)) => 'true',
        ];
        if (null !== $user) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.static::getContainer()->get(TokenService::class)->generateAccessToken($user);
        }

        $this->client->request('GET', '/api/v1/widget/'.$widget->getWidgetId().'/files/1/download?sessionId=sess_unknown', server: $server);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
