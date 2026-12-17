<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\GuestSession;
use App\Entity\User;
use App\Repository\GuestSessionRepository;
use App\Repository\UserRepository;
use App\Service\Chat\GuestChatConfig;
use App\Service\Chat\GuestSessionService;
use App\Service\Http\ClientAddress;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

class GuestSessionServiceTest extends TestCase
{
    /** @var list<string> */
    private array $previousProxies = [];

    private int $previousHeaderSet = 0;

    protected function setUp(): void
    {
        $this->previousProxies = Request::getTrustedProxies();
        $this->previousHeaderSet = Request::getTrustedHeaderSet();
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->previousProxies, $this->previousHeaderSet);
    }

    /**
     * @param EntityManagerInterface|null $em          override EntityManager
     * @param GuestSessionRepository|null $sessionRepo override session repository
     * @param UserRepository|null         $userRepo    override user repository
     * @param LoggerInterface|null        $logger      override logger
     */
    private function createService(
        ?EntityManagerInterface $em = null,
        ?GuestSessionRepository $sessionRepo = null,
        ?UserRepository $userRepo = null,
        ?LoggerInterface $logger = null,
        ?int $maxSessionsPerIp = null,
        bool $guestChatEnabled = true,
    ): GuestSessionService {
        $guestChatConfig = $this->createStub(GuestChatConfig::class);
        $guestChatConfig->method('isEnabled')->willReturn($guestChatEnabled);

        $args = [
            $em ?? $this->createStub(EntityManagerInterface::class),
            $sessionRepo ?? $this->createStub(GuestSessionRepository::class),
            $userRepo ?? $this->createStub(UserRepository::class),
            $logger ?? $this->createStub(LoggerInterface::class),
            $guestChatConfig,
        ];

        if (null !== $maxSessionsPerIp) {
            $args[] = $maxSessionsPerIp;
        }

        return new GuestSessionService(...$args);
    }

    public function testGetSessionResolvesNothingWhileGuestChatIsDisabled(): void
    {
        $sessionRepo = $this->createStub(GuestSessionRepository::class);
        $sessionRepo->method('findBySessionId')->willReturn(new GuestSession());

        $service = $this->createService(sessionRepo: $sessionRepo, guestChatEnabled: false);

        self::assertNull($service->getSession('any-id'));
    }

    public function testCreateSessionWithCloudflareHeaders(): void
    {
        Request::setTrustedProxies(['10.0.0.8', '104.16.0.0/13'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.8']);
        $request->headers->set('X-Forwarded-For', '104.16.1.1');
        $request->headers->set('CF-Connecting-IP', '203.0.113.42');
        $request->headers->set('CF-IPCountry', 'DE');

        $sessionRepo = $this->createStub(GuestSessionRepository::class);
        $sessionRepo->method('countActiveSessionsByIp')->willReturn(0);
        $sessionRepo->method('sumActiveMessageCountByIp')->willReturn(0);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('test-uuid-123', $request);

        $this->assertSame('test-uuid-123', $session->getSessionId());
        $this->assertSame('203.0.113.42', $session->getIpAddress());
        $this->assertSame(ClientAddress::resolve($request), $session->getIpAddress());
        $this->assertSame('DE', $session->getCountry());
        $this->assertSame(5, $session->getMaxMessages());
        $this->assertSame(0, $session->getMessageCount());
    }

    public function testCreateSessionIgnoresASpoofedCloudflareHeader(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.9']);
        $request->headers->set('CF-Connecting-IP', '203.0.113.42');

        $sessionRepo = $this->createStub(GuestSessionRepository::class);
        $sessionRepo->method('countActiveSessionsByIp')->willReturn(0);
        $sessionRepo->method('sumActiveMessageCountByIp')->willReturn(0);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('spoofed-uuid', $request);

        $this->assertSame('198.51.100.9', $session->getIpAddress());
        $this->assertSame(ClientAddress::resolve($request), $session->getIpAddress());
    }

    public function testCreateSessionWithoutCloudflareHeaders(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $sessionRepo = $this->createStub(GuestSessionRepository::class);
        $sessionRepo->method('countActiveSessionsByIp')->willReturn(0);
        $sessionRepo->method('sumActiveMessageCountByIp')->willReturn(0);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('fallback-uuid', $request);

        $this->assertSame('127.0.0.1', $session->getIpAddress());
        $this->assertNull($session->getCountry());
    }

    public function testCreateSessionFiltersTorCountry(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);
        $request->headers->set('CF-IPCountry', 'T1');

        $sessionRepo = $this->createStub(GuestSessionRepository::class);
        $sessionRepo->method('countActiveSessionsByIp')->willReturn(0);
        $sessionRepo->method('sumActiveMessageCountByIp')->willReturn(0);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('tor-uuid', $request);

        $this->assertNull($session->getCountry());
    }

    public function testCreateSessionThrowsLogicExceptionOnDuplicateId(): void
    {
        $existing = new GuestSession();
        $existing->setSessionId('duplicate-uuid');

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects($this->once())
            ->method('findBySessionId')
            ->with('duplicate-uuid')
            ->willReturn($existing);

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);

        $service = $this->createService(sessionRepo: $sessionRepo);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Session ID already exists');

        $service->createSession('duplicate-uuid', $request);
    }

    public function testCreateSessionThrowsOverflowWhenIpLimitExceeded(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects($this->once())
            ->method('countActiveSessionsByIp')
            ->with('1.2.3.4')
            ->willReturn(5);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('IP rate limit exceeded'),
                $this->callback(fn (array $ctx) => '1.2.3.4' === $ctx['ip'] && 5 === $ctx['active_sessions'])
            );

        $service = $this->createService(sessionRepo: $sessionRepo, logger: $logger);

        $this->expectException(\OverflowException::class);

        $service->createSession('rate-limited-uuid', $request);
    }

    public function testCreateSessionAllowsWhenUnderIpLimit(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects($this->once())
            ->method('countActiveSessionsByIp')
            ->with('1.2.3.4')
            ->willReturn(4);
        $sessionRepo->method('sumActiveMessageCountByIp')->willReturn(0);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('allowed-uuid', $request);

        $this->assertSame('allowed-uuid', $session->getSessionId());
    }

    public function testCreateSessionCapsMaxMessagesByIpBudget(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->method('countActiveSessionsByIp')->willReturn(1);
        $sessionRepo->expects(self::any())->method('sumActiveMessageCountByIp')
            ->with('1.2.3.4')
            ->willReturn(3);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('budget-capped', $request);

        // 5 (cap) - 3 (already spent on this IP) = 2
        $this->assertSame(2, $session->getMaxMessages());
    }

    public function testCreateSessionGivesZeroMaxMessagesWhenIpBudgetExhausted(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->method('countActiveSessionsByIp')->willReturn(2);
        $sessionRepo->expects(self::any())->method('sumActiveMessageCountByIp')
            ->with('1.2.3.4')
            ->willReturn(5);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo);
        $session = $service->createSession('budget-exhausted', $request);

        $this->assertSame(0, $session->getMaxMessages());
        $this->assertTrue($service->isLimitReached($session));
        $this->assertFalse($service->checkLimit($session));
    }

    public function testGetSessionDelegatesToRepository(): void
    {
        $expectedSession = new GuestSession();
        $expectedSession->setSessionId('find-me');

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects($this->once())
            ->method('findBySessionId')
            ->with('find-me')
            ->willReturn($expectedSession);

        $service = $this->createService(sessionRepo: $sessionRepo);
        $result = $service->getSession('find-me');

        $this->assertSame($expectedSession, $result);
    }

    public function testGetSessionReturnsNullWhenNotFound(): void
    {
        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects($this->once())
            ->method('findBySessionId')
            ->willReturn(null);

        $service = $this->createService(sessionRepo: $sessionRepo);
        $result = $service->getSession('nonexistent');

        $this->assertNull($result);
    }

    public function testCheckLimitReturnsTrueWhenUnderLimit(): void
    {
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(3);

        $service = $this->createService();

        $this->assertTrue($service->checkLimit($session));
    }

    public function testCheckLimitReturnsFalseWhenAtLimit(): void
    {
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(5);

        $service = $this->createService();

        $this->assertFalse($service->checkLimit($session));
    }

    public function testCheckLimitReturnsFalseWhenOverLimit(): void
    {
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(7);

        $service = $this->createService();

        $this->assertFalse($service->checkLimit($session));
    }

    public function testCheckLimitConsidersAggregatedIpUsage(): void
    {
        // Reproduces issue #998: a fresh-looking session (count=0) must still be
        // blocked when other active sessions on the same IP have already spent
        // the per-IP message budget (5).
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(0);
        $session->setIpAddress('1.2.3.4');

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::any())->method('sumActiveMessageCountByIp')
            ->with('1.2.3.4')
            ->willReturn(5);

        $service = $this->createService(sessionRepo: $sessionRepo);

        $this->assertFalse($service->checkLimit($session));
        $this->assertTrue($service->isLimitReached($session));
        $this->assertSame(0, $service->getRemainingMessages($session));
    }

    public function testGetRemainingMessagesUsesMinOfSessionAndIpBudget(): void
    {
        // Session itself has 4 left, but IP budget only 1 -> remaining = 1.
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(1);
        $session->setIpAddress('10.0.0.1');

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::any())->method('sumActiveMessageCountByIp')
            ->with('10.0.0.1')
            ->willReturn(3);

        $service = $this->createService(sessionRepo: $sessionRepo);

        // 5 - (3 + 1) = 1; min(4, 1) = 1
        $this->assertSame(1, $service->getRemainingMessages($session));
    }

    public function testGetRemainingMessagesIgnoresIpBudgetWhenIpMissing(): void
    {
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(2);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects($this->never())->method('sumActiveMessageCountByIp');

        $service = $this->createService(sessionRepo: $sessionRepo);

        $this->assertSame(3, $service->getRemainingMessages($session));
    }

    public function testIncrementCountFlushesEntityManager(): void
    {
        $session = new GuestSession();
        $session->setMessageCount(2);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em);
        $service->incrementCount($session);

        $this->assertSame(3, $session->getMessageCount());
    }

    public function testGetRemainingMessages(): void
    {
        $session = new GuestSession();
        $session->setMaxMessages(5);
        $session->setMessageCount(2);

        $sessionRepo = $this->createStub(GuestSessionRepository::class);
        $sessionRepo->method('sumActiveMessageCountByIp')->willReturn(0);

        $service = $this->createService(sessionRepo: $sessionRepo);

        $this->assertSame(3, $service->getRemainingMessages($session));
    }

    public function testGetProcessingUserReturnsExistingAnonymousUser(): void
    {
        $processor = $this->systemProcessor();

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->expects($this->once())
            ->method('findByEmail')
            ->with(GuestSessionService::PROCESSING_USER_EMAIL)
            ->willReturn($processor);
        $userRepo->expects($this->never())->method('createQueryBuilder');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $em->expects($this->never())->method('flush');

        $service = $this->createService(em: $em, userRepo: $userRepo);

        $result = $service->getProcessingUser();

        $this->assertSame($processor, $result);
        $this->assertSame('ANONYMOUS', $result->getUserLevel());
        $this->assertSame('ANONYMOUS', $result->getRateLimitLevel());
    }

    public function testGetProcessingUserCreatesAnonymousUserWhenMissing(): void
    {
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->expects($this->once())
            ->method('findByEmail')
            ->with(GuestSessionService::PROCESSING_USER_EMAIL)
            ->willReturn(null);
        $userRepo->expects($this->never())->method('createQueryBuilder');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())
            ->method('persist')
            ->with($this->callback(function (User $user): bool {
                $this->assertSame(GuestSessionService::PROCESSING_USER_EMAIL, $user->getMail());
                $this->assertSame('ANONYMOUS', $user->getUserLevel());
                $this->assertSame('ANONYMOUS', $user->getRateLimitLevel());
                $this->assertNull($user->getPw());
                $this->assertSame('guest', $user->getProviderId());
                $this->assertTrue($user->getUserDetails()['system'] ?? false);

                return true;
            }));
        $em->expects($this->once())->method('flush');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with($this->stringContains('Created anonymous guest processing user'));

        $service = $this->createService(em: $em, userRepo: $userRepo, logger: $logger);
        $result = $service->getProcessingUser();

        $this->assertInstanceOf(User::class, $result);
        $this->assertSame(GuestSessionService::PROCESSING_USER_EMAIL, $result->getMail());
        $this->assertSame('ANONYMOUS', $result->getUserLevel());
        $this->assertSame('ANONYMOUS', $result->getRateLimitLevel());
    }

    public function testGetProcessingUserCorrectsNonAnonymousSystemProcessor(): void
    {
        $admin = $this->systemProcessor('ADMIN');

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findByEmail')->willReturn($admin);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');
        $em->expects($this->never())->method('persist');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('was not ANONYMOUS'));

        $service = $this->createService(em: $em, userRepo: $userRepo, logger: $logger);
        $result = $service->getProcessingUser();

        $this->assertSame($admin, $result);
        $this->assertSame('ANONYMOUS', $result->getUserLevel());
        $this->assertSame('ANONYMOUS', $result->getRateLimitLevel());
    }

    public function testGetProcessingUserDoesNotDemoteACollidingHumanAccount(): void
    {
        $human = new User();
        $human->setMail(GuestSessionService::PROCESSING_USER_EMAIL);
        $human->setUserLevel('PRO');
        $human->setProviderId('local');

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findByEmail')->willReturn($human);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $em->expects($this->never())->method('persist');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('occupied by a non-system account'));

        $service = $this->createService(em: $em, userRepo: $userRepo, logger: $logger);

        $this->assertNull($service->getProcessingUser());
        $this->assertSame('PRO', $human->getUserLevel());
    }

    public function testGetProcessingUserReturnsNullWhenCreateFails(): void
    {
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('findByEmail')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())
            ->method('flush')
            ->willThrowException(new \RuntimeException('db down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Failed to create guest processing user'));

        $service = $this->createService(em: $em, userRepo: $userRepo, logger: $logger);

        $this->assertNull($service->getProcessingUser());
    }

    public function testGetProcessingUserCachesResult(): void
    {
        $processor = $this->systemProcessor();

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->expects($this->once())
            ->method('findByEmail')
            ->willReturn($processor);

        $service = $this->createService(userRepo: $userRepo);

        $first = $service->getProcessingUser();
        $second = $service->getProcessingUser();

        $this->assertSame($first, $second);
        $this->assertSame($processor, $first);
    }

    public function testAttachChatSetsId(): void
    {
        $session = new GuestSession();
        $this->assertNull($session->getChatId());

        $service = $this->createService();
        $service->attachChat($session, 42);

        $this->assertSame(42, $session->getChatId());
    }

    public function testAttachChatSkipsWhenAlreadyAttached(): void
    {
        $session = new GuestSession();
        $session->setChatId(42);

        $service = $this->createService();
        $service->attachChat($session, 42);

        $this->assertSame(42, $session->getChatId());
    }

    public function testSpendMessageCountsInTheDatabaseAndTiesTheChat(): void
    {
        $session = $this->storedSession(9);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::once())->method('spendMessage')->with(9)->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('refresh')->with($session);
        $em->expects(self::once())->method('flush');

        self::assertTrue($this->createService($em, $sessionRepo)->spendMessage($session, 42));
        self::assertSame(42, $session->getChatId());
    }

    public function testSpendMessageRefusesWhenNoMessageIsLeft(): void
    {
        $session = $this->storedSession(9);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::once())->method('spendMessage')->with(9)->willReturn(false);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('refresh');
        $em->expects(self::never())->method('flush');

        self::assertFalse($this->createService($em, $sessionRepo)->spendMessage($session, 42));
        self::assertNull($session->getChatId());
    }

    private function storedSession(int $id): GuestSession
    {
        $session = new GuestSession();
        (new \ReflectionProperty($session, 'id'))->setValue($session, $id);

        return $session;
    }

    public function testCustomMaxSessionsPerIpIsRespected(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::any())->method('countActiveSessionsByIp')
            ->with('10.0.0.1')
            ->willReturn(2);

        $service = $this->createService(sessionRepo: $sessionRepo, maxSessionsPerIp: 2);

        $this->expectException(\OverflowException::class);

        $service->createSession('cap-at-two', $request);
    }

    public function testHighMaxSessionsPerIpAllowsMoreSessions(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::any())->method('countActiveSessionsByIp')
            ->with('10.0.0.1')
            ->willReturn(50);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $service = $this->createService(em: $em, sessionRepo: $sessionRepo, maxSessionsPerIp: 100);
        $session = $service->createSession('high-cap-uuid', $request);

        $this->assertSame('high-cap-uuid', $session->getSessionId());
    }

    public function testDefaultMaxSessionsPerIpMatchesConstant(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']);

        $sessionRepo = $this->createMock(GuestSessionRepository::class);
        $sessionRepo->expects(self::any())->method('countActiveSessionsByIp')
            ->with('10.0.0.1')
            ->willReturn(GuestSessionService::MAX_SESSIONS_PER_IP);

        $service = $this->createService(sessionRepo: $sessionRepo);

        $this->expectException(\OverflowException::class);

        $service->createSession('default-cap', $request);
    }

    private function systemProcessor(string $level = 'ANONYMOUS'): User
    {
        $processor = new User();
        $processor->setMail(GuestSessionService::PROCESSING_USER_EMAIL);
        $processor->setProviderId('guest');
        $processor->setUserLevel($level);
        $processor->setUserDetails(['system' => true, 'created_via' => 'guest_chat']);
        $reflection = new \ReflectionProperty($processor, 'id');
        $reflection->setAccessible(true);
        $reflection->setValue($processor, 42);

        return $processor;
    }
}
