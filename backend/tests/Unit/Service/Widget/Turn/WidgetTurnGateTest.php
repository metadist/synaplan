<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget\Turn;

use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Http\LimitWindow;
use App\Service\Iam\AccessGate;
use App\Service\Widget\Turn\WidgetTurn;
use App\Service\Widget\Turn\WidgetTurnGate;
use App\Service\Widget\WidgetConnectionLimit;
use App\Service\Widget\WidgetDomainGuard;
use App\Service\Widget\WidgetRequestRefused;
use App\Service\Widget\WidgetService;
use App\Service\Widget\WidgetSessionResolver;
use App\Service\Widget\WidgetSessionService;
use App\Service\Widget\WidgetTestAccess;
use App\Service\Widget\WidgetVisitorIdentity;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class WidgetTurnGateTest extends TestCase
{
    private WidgetSession $session;
    private ?User $owner;
    /** @var list<int> the message limits the session was checked against */
    private array $limitsChecked = [];
    private int $flushes = 0;
    /** Messages one connection may send in a minute; 0 is no limit. */
    private int $connectionLimit = 0;
    private ?LimitWindow $connectionWindow = null;
    /** @var list<string> the session ids that were looked up or made */
    private array $sessionsResolved = [];

    protected function setUp(): void
    {
        $this->session = (new WidgetSession())->setWidgetId('wdg_1')->setSessionId('sess');
        $this->owner = $this->createStub(User::class);
    }

    public function testABodyThatIsNotJsonIsRefused(): void
    {
        self::assertSame([400, ['error' => 'Invalid JSON in request body']], $this->refusal($this->gate(), 'wdg_1', 'not json'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function incompleteBodies(): iterable
    {
        yield 'no text' => ['{"sessionId": "sess"}'];
        yield 'no session' => ['{"text": "Hi"}'];
        yield 'empty text' => ['{"sessionId": "sess", "text": ""}'];
        yield 'text as a list' => ['{"sessionId": "sess", "text": ["Hi"]}'];
        yield 'session as a list' => ['{"sessionId": ["sess"], "text": "Hi"}'];
        yield 'not an object' => ['"Hi"'];
    }

    #[DataProvider('incompleteBodies')]
    public function testAMessageWithoutTextOrSessionIsRefused(string $body): void
    {
        self::assertSame([400, ['error' => 'Missing required fields: sessionId, text']], $this->refusal($this->gate(), 'wdg_1', $body));
    }

    public function testAnUnknownWidgetIsRefused(): void
    {
        self::assertSame([404, ['error' => 'Widget not found']], $this->refusal($this->gate(), 'wdg_other', $this->body()));
    }

    public function testAnInactiveWidgetIsRefused(): void
    {
        self::assertSame(
            [503, ['error' => 'Widget is not active', 'reason' => 'owner_limits_exceeded']],
            $this->refusal($this->gate(['active' => false]), 'wdg_1', $this->body()),
        );
    }

    public function testASessionOverItsLimitIsRefusedWithTheRetryHint(): void
    {
        $gate = $this->gate(['limit' => ['allowed' => false, 'reason' => 'rate_limit_exceeded', 'remaining' => 0, 'retry_after' => 42]]);

        self::assertSame(
            [429, ['error' => 'Rate limit exceeded', 'reason' => 'rate_limit_exceeded', 'remaining' => 0, 'retryAfter' => 42]],
            $this->refusal($gate, 'wdg_1', $this->body()),
        );
        self::assertSame([3], $this->limitsChecked);
    }

    public function testAConnectionThatTakesAFreshSessionForEveryMessageIsStopped(): void
    {
        $this->connectionLimit = 3;
        $gate = $this->gate();
        $from = ['REMOTE_ADDR' => '203.0.113.9'];

        foreach (['sess-1', 'sess-2', 'sess-3'] as $sessionId) {
            $gate->admit('wdg_1', $this->request($this->body(['sessionId' => $sessionId]), [], $from));
        }
        $refused = $this->refusal($gate, 'wdg_1', $this->body(['sessionId' => 'sess-4']), $from);

        self::assertSame(429, $refused[0]);
        self::assertSame('Rate limit exceeded', $refused[1]['error']);
        self::assertSame('connection_limit_exceeded', $refused[1]['reason']);
        self::assertSame(0, $refused[1]['remaining']);
        self::assertGreaterThanOrEqual(1, $refused[1]['retryAfter']);
        self::assertSame(['sess-1', 'sess-2', 'sess-3'], $this->sessionsResolved, 'The refused message makes no session');
    }

    public function testAnotherConnectionIsNotHeldUp(): void
    {
        $this->connectionLimit = 1;
        $gate = $this->gate();
        $gate->admit('wdg_1', $this->request($this->body(), [], ['REMOTE_ADDR' => '203.0.113.9']));

        $gate->admit('wdg_1', $this->request($this->body(), [], ['REMOTE_ADDR' => '203.0.113.10']));

        self::assertCount(2, $this->sessionsResolved);
    }

    public function testAnIpv6ConnectionIsItsNetwork(): void
    {
        $this->connectionLimit = 1;
        $gate = $this->gate();
        $gate->admit('wdg_1', $this->request($this->body(), [], ['REMOTE_ADDR' => '2001:db8:12:34::1']));

        $refused = $this->refusal($gate, 'wdg_1', $this->body(), ['REMOTE_ADDR' => '2001:db8:12:34:ffff::2']);

        self::assertSame(429, $refused[0], 'A new address inside the same /64 is the same connection');
    }

    public function testWithTheSettingAtZeroNoConnectionIsCounted(): void
    {
        $this->connectionLimit = 0;
        $gate = $this->gate();

        for ($i = 0; $i < 200; ++$i) {
            $gate->admit('wdg_1', $this->request($this->body(), [], ['REMOTE_ADDR' => '203.0.113.9']));
        }

        self::assertCount(200, $this->sessionsResolved);
    }

    public function testWithoutAConfiguredLimitTheDefaultApplies(): void
    {
        $this->gate(['config' => []])->admit('wdg_1', $this->request($this->body()));

        self::assertSame([WidgetSessionService::DEFAULT_MAX_MESSAGES], $this->limitsChecked);
    }

    public function testTheOwnersInternalSessionSkipsTheLimit(): void
    {
        $this->session->setMode(WidgetSession::MODE_INTERNAL);

        $this->gate(['limit' => ['allowed' => false]])->admit('wdg_1', $this->request($this->body()));

        self::assertSame([], $this->limitsChecked);
    }

    public function testAWidgetWithoutItsOwnerIsRefused(): void
    {
        $this->owner = null;

        self::assertSame([500, ['error' => 'Widget owner not found']], $this->refusal($this->gate(), 'wdg_1', $this->body()));
    }

    public function testAFileOnlyTurnWithEmptyTextIsAdmitted(): void
    {
        $turn = $this->gate()->admit('wdg_1', $this->request(json_encode([
            'sessionId' => 'sess',
            'text' => '',
            'files' => [9],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(['', [9]], [$turn->text, $turn->files]);
    }

    public function testAnAdmittedTurnCarriesWhatTheVisitorSent(): void
    {
        $turn = $this->gate()->admit('wdg_1', $this->request(json_encode([
            'sessionId' => 'sess',
            'text' => 'Hi',
            'files' => [3, 'x'],
            'chatId' => '12',
            'externalUserId' => '  user-1 ',
            'externalUserIdSignature' => $this->identity()->sign($this->widget(), 'user-1', time() + 600),
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(
            ['Hi', [3, 'x'], 'user-1', false, ['messageLimit' => 3, 'allowedDomains' => []]],
            [$turn->text, $turn->files, $turn->externalUserId, $turn->heldForOperator, $turn->config],
        );
        self::assertSame([$this->session, $this->owner], [$turn->session, $turn->owner]);
    }

    public function testAVisitorIdTheEmbeddingSiteDidNotSignIsDropped(): void
    {
        $ids = [];
        foreach ([null, 'not-a-signature', $this->identity()->sign($this->widget(), 'user-2', time() + 600)] as $signature) {
            $ids[] = $this->gate()->admit('wdg_1', $this->request(json_encode(array_filter([
                'sessionId' => 'sess',
                'text' => 'Hi',
                'externalUserId' => 'user-1',
                'externalUserIdSignature' => $signature,
            ]), JSON_THROW_ON_ERROR)))->externalUserId;
        }

        self::assertSame(['', '', ''], $ids);
    }

    public function testASessionAPersonRunsIsHeldForTheOperator(): void
    {
        $held = [];
        foreach ([WidgetSession::MODE_HUMAN, WidgetSession::MODE_WAITING, WidgetSession::MODE_AI] as $mode) {
            $this->session->setMode($mode);
            $held[$mode] = $this->admit()->heldForOperator;
        }

        self::assertSame([WidgetSession::MODE_HUMAN => true, WidgetSession::MODE_WAITING => true, WidgetSession::MODE_AI => false], $held);
    }

    public function testTheFirstMessageRecordsTheVisitorsCountry(): void
    {
        $this->admit(['HTTP_CF_IPCOUNTRY' => 'DE']);
        $this->admit(['HTTP_CF_IPCOUNTRY' => 'FR']);

        self::assertSame(['DE', 1], [$this->session->getCountry(), $this->flushes]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function admit(array $headers = []): WidgetTurn
    {
        return $this->gate()->admit('wdg_1', $this->request($this->body(), $headers));
    }

    /**
     * @param array{active?: bool, limit?: array<string, mixed>, config?: array<string, mixed>} $setup
     */
    private function gate(array $setup = []): WidgetTurnGate
    {
        $widget = $this->widget($setup['config'] ?? ['messageLimit' => 3]);
        $widgets = $this->createStub(WidgetService::class);
        $widgets->method('getWidgetById')->willReturnCallback(static fn (string $id): ?Widget => 'wdg_1' === $id ? $widget : null);
        $widgets->method('isWidgetActive')->willReturn($setup['active'] ?? true);

        $resolver = $this->createStub(WidgetSessionResolver::class);
        $resolver->method('resolve')->willReturnCallback(function (Request $request, Widget $widget, string $sessionId): WidgetSession {
            $this->sessionsResolved[] = $sessionId;

            return $this->session;
        });

        $sessions = $this->createStub(WidgetSessionService::class);
        $sessions->method('checkSessionLimit')->willReturnCallback(function (WidgetSession $session, ?int $maxMessages) use ($setup): array {
            $this->limitsChecked[] = (int) $maxMessages;

            return $setup['limit'] ?? ['allowed' => true];
        });

        $users = $this->createStub(EntityRepository::class);
        $users->method('find')->willReturn($this->owner);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($users);
        $em->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        // One window for every gate of a test: the count belongs to the connection, not to the gate.
        $this->connectionWindow ??= new LimitWindow(
            new RateLimiterFactory(['id' => 'widget_message_ip', 'policy' => 'sliding_window', 'limit' => max(1, $this->connectionLimit), 'interval' => '1 minute'], new InMemoryStorage()),
            $this->connectionLimit,
        );

        $security = $this->createStub(Security::class);
        $domains = new WidgetDomainGuard($security, new NullLogger(), new \App\Service\Widget\WidgetOriginValidator(), new WidgetTestAccess($security, $this->createStub(AccessGate::class)));

        return new WidgetTurnGate($widgets, $domains, $resolver, $sessions, $em, $this->identity(), new WidgetConnectionLimit($this->connectionWindow, new NullLogger()));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function widget(array $config = ['messageLimit' => 3]): Widget
    {
        return (new Widget())->setWidgetId('wdg_1')->setOwnerId(7)->setConfig($config);
    }

    private function identity(): WidgetVisitorIdentity
    {
        return new WidgetVisitorIdentity('test-app-secret', $this->createStub(EntityManagerInterface::class), new NullLogger());
    }

    /**
     * @param array<string, string> $fields replaces fields of the usual body
     */
    private function body(array $fields = []): string
    {
        return json_encode($fields + ['sessionId' => 'sess', 'text' => 'Hi'], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server  server values, such as the caller's REMOTE_ADDR
     */
    private function request(string $body, array $headers = [], array $server = []): Request
    {
        return Request::create('/api/v1/widget/wdg_1/message', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'] + $headers + $server, $body);
    }

    /**
     * @param array<string, string> $server
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function refusal(WidgetTurnGate $gate, string $widgetId, string $body, array $server = []): array
    {
        try {
            $gate->admit($widgetId, $this->request($body, [], $server));
        } catch (WidgetRequestRefused $refused) {
            return [$refused->httpStatus, $refused->payload];
        }

        self::fail('The message was admitted.');
    }
}
