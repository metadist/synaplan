<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\GuestSession;
use App\Entity\User;
use App\Model\AccountOrigin;
use App\Repository\GuestSessionRepository;
use App\Repository\UserRepository;
use App\Service\Http\AddressBucket;
use App\Service\Http\ClientAddress;
use App\Service\Http\LimitWindow;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

final class GuestSessionService
{
    public const DEFAULT_MAX_MESSAGES = 5;
    public const SESSION_EXPIRY_HOURS = 24;
    public const MAX_SESSIONS_PER_IP = 5;

    /**
     * Hard cap on guest messages per connection across all active sessions
     * (`GUEST_IP_MESSAGE_LIMIT`; this is its shipped value).
     *
     * Prevents incognito-window resets from granting a fresh quota: the
     * counter is aggregated over every non-expired session from the same
     * connection. Aligns with DEFAULT_MAX_MESSAGES so a single guest user
     * gets the same effective trial whether they reuse one session or spread
     * requests across many. A connection is an IPv4 address or an IPv6 /64
     * ({@see AddressBucket}).
     */
    public const MAX_MESSAGES_PER_IP = 5;

    /** The one key of the installation-wide window: every guest message counts there. */
    private const EVERY_GUEST = 'all';

    /**
     * Dedicated processing identity for browser guest chat (issue #1879).
     * Must stay `ANONYMOUS` so `RATELIMITS_ANONYMOUS` and BUSELOG attribution
     * apply instead of the lowest-id ADMIN account.
     */
    public const PROCESSING_USER_EMAIL = 'guest-processor@synaplan.internal';

    public static function isReservedProcessorEmail(string $email): bool
    {
        return 0 === strcasecmp(trim($email), self::PROCESSING_USER_EMAIL);
    }

    /**
     * True only for the runtime-created guest processor, not a human who
     * happened to register the reserved address.
     */
    public static function isSystemProcessor(User $user): bool
    {
        if (!self::isReservedProcessorEmail($user->getMail())) {
            return false;
        }
        if ('guest' !== $user->getProviderId()) {
            return false;
        }
        $details = $user->getUserDetails();

        return true === ($details['system'] ?? false);
    }

    private ?User $cachedProcessingUser = null;

    /**
     * @param int              $maxSessionsPerIp    anti-abuse cap on concurrent active guest
     *                                              sessions per IP. Defaults to
     *                                              self::MAX_SESSIONS_PER_IP in production; the
     *                                              E2E suite raises it via GUEST_MAX_SESSIONS_PER_IP
     *                                              because every test hits the server from the
     *                                              same client IP and would otherwise 429.
     * @param int              $maxMessagesPerIp    guest messages one connection gets over all
     *                                              its sessions in 24 hours
     *                                              (`GUEST_IP_MESSAGE_LIMIT`). 0 or less: no
     *                                              budget per connection, each session keeps
     *                                              its own.
     * @param LimitWindow|null $installationCeiling guest messages for the whole
     *                                              installation per hour
     *                                              (`GUEST_MESSAGE_GLOBAL_LIMIT`). While it is
     *                                              full no guest has a message left.
     */
    public function __construct(
        private EntityManagerInterface $em,
        private GuestSessionRepository $sessionRepository,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
        private GuestChatConfig $guestChatConfig,
        private int $maxSessionsPerIp = self::MAX_SESSIONS_PER_IP,
        private int $maxMessagesPerIp = self::MAX_MESSAGES_PER_IP,
        #[Autowire(service: 'app.limit_window.guest_messages')]
        private ?LimitWindow $installationCeiling = null,
    ) {
    }

    public function resolveClientIp(Request $request): ?string
    {
        return ClientAddress::resolve($request);
    }

    /**
     * What the limits per connection count a guest by: an IPv4 address, or
     * the /64 of an IPv6 address, because one subscriber holds a whole /64
     * and a budget per full address would be 2^64 budgets.
     */
    private function connectionOf(Request $request): ?string
    {
        $address = $this->resolveClientIp($request);

        return null === $address || '' === $address ? null : AddressBucket::of($address);
    }

    /**
     * Create a new guest session with the given (server-generated) session ID.
     *
     * The new session's `maxMessages` is capped to the IP's remaining budget
     * (MAX_MESSAGES_PER_IP minus messages already spent across other active
     * sessions). When the budget is exhausted, the session is created with
     * `maxMessages = 0` so the client immediately sees `limitReached = true`.
     *
     * @throws \OverflowException when the IP has exceeded its concurrent session limit
     * @throws \LogicException    when the sessionId already exists (should never happen with server UUIDs)
     */
    public function createSession(string $sessionId, Request $request): GuestSession
    {
        $existing = $this->sessionRepository->findBySessionId($sessionId);
        if ($existing) {
            throw new \LogicException(sprintf('Session ID already exists: %s', substr($sessionId, 0, 12)));
        }

        $ip = $this->connectionOf($request);

        if ($ip) {
            $activeCount = $this->sessionRepository->countActiveSessionsByIp($ip);
            if ($activeCount >= $this->maxSessionsPerIp) {
                $this->logger->warning('Guest session IP rate limit exceeded', [
                    'ip' => $ip,
                    'active_sessions' => $activeCount,
                ]);

                throw new \OverflowException('Too many guest sessions from this IP');
            }
        }

        $session = new GuestSession();
        $session->setSessionId($sessionId);
        $session->setIpAddress($ip);

        $maxMessages = self::DEFAULT_MAX_MESSAGES;
        if ($ip && $this->maxMessagesPerIp > 0) {
            $alreadySpent = $this->sessionRepository->sumActiveMessageCountByIp($ip);
            $ipRemaining = max(0, $this->maxMessagesPerIp - $alreadySpent);
            $maxMessages = min(self::DEFAULT_MAX_MESSAGES, $ipRemaining);

            if (0 === $maxMessages) {
                $this->logger->info('Guest IP message budget exhausted', [
                    'ip' => $ip,
                    'already_spent' => $alreadySpent,
                ]);
            }
        }
        $session->setMaxMessages($maxMessages);

        $country = $request->headers->get('CF-IPCountry');
        $session->setCountry($country);

        $this->em->persist($session);
        $this->em->flush();

        $this->logger->info('New guest session created', [
            'session_id' => substr($sessionId, 0, 12).'...',
            'country' => $session->getCountry(),
            'max_messages' => $maxMessages,
        ]);

        return $session;
    }

    public function getSession(string $sessionId): ?GuestSession
    {
        // GUEST_CHAT_ENABLED=false (issue #1517): resolve no session for ANY
        // consumer - guest turns also flow through StreamController's
        // guestSession parameter, not only through GuestChatController's own
        // (separately gated) endpoints. A stale stored session must not keep
        // consuming AI after the operator turns the trial off.
        if (!$this->guestChatConfig->isEnabled()) {
            return null;
        }

        return $this->sessionRepository->findBySessionId($sessionId);
    }

    /**
     * May the session send a message now? This is asked where a turn is
     * admitted, so a refusal for the installation's window is written to the
     * log here. {@see getRemainingMessages()} and {@see isLimitReached()}
     * only report, and log nothing.
     */
    public function checkLimit(GuestSession $session): bool
    {
        if ($this->installationIsFull()) {
            $this->warnInstallationFull();

            return false;
        }

        return $this->getRemainingMessages($session) > 0;
    }

    public function isLimitReached(GuestSession $session): bool
    {
        return 0 === $this->getRemainingMessages($session);
    }

    /**
     * Counts a message that {@see checkLimit()} admitted, for the one caller
     * that cannot use {@see spendMessage()}: "Keep going" learns only from
     * the run it opens whether this press costs a message, and a press that
     * opens nothing costs nothing. The installation's window cannot give a
     * place back, so the place is taken after the run is open and not
     * before. A guest could otherwise fill the window for everybody by
     * pressing again and again. Presses that arrive at the same moment can
     * therefore run over the window by those few; each of them costs its
     * session a message.
     */
    public function incrementCount(GuestSession $session): void
    {
        $session->incrementMessageCount();
        $this->em->flush();
        $this->installationCeiling?->take(self::EVERY_GUEST);
    }

    /**
     * Spends one trial message of the session, unless none is left. Unlike
     * {@see checkLimit()} followed by {@see incrementCount()}, two turns that
     * start at the same time cannot both take the last message: neither the
     * session's last one nor the last place in the installation's window.
     * The session is tied to the turn's chat, so the guest Stop finds the
     * turn.
     *
     * @return bool false when the session had no message left, or the installation's window no place
     */
    public function spendMessage(GuestSession $session, ?int $chatId = null): bool
    {
        $id = $session->getId();
        if (null === $id) {
            return false;
        }
        // A look that counts nothing: while the window is full, nothing is
        // written at all.
        if ($this->installationIsFull()) {
            $this->warnInstallationFull();

            return false;
        }
        // The session first: one with nothing left never reaches the
        // installation's window, so it cannot fill that by asking.
        if (!$this->sessionRepository->spendMessage($id)) {
            return false;
        }
        // The window decides under its lock. A turn that arrived in the same
        // moment may have taken the last place since the look above: then
        // this one is refused, and its session gets the message back.
        if (null !== $this->installationCeiling?->take(self::EVERY_GUEST)) {
            $this->sessionRepository->returnMessage($id);
            $this->warnInstallationFull();

            return false;
        }
        // The count changed in the database only: read it back.
        $this->em->refresh($session);
        if (null !== $chatId && $session->getChatId() !== $chatId) {
            $session->setChatId($chatId);
            $this->em->flush();
        }

        return true;
    }

    /**
     * Compute the messages a guest session may still send.
     *
     * Combines the session's own remaining budget with the cap per
     * connection so spinning up new incognito sessions cannot bypass the
     * trial quota:
     * `min(session_remaining, GUEST_IP_MESSAGE_LIMIT - sum(active sessions on the same connection))`.
     * While the installation-wide window is full, nobody has a message left.
     */
    public function getRemainingMessages(GuestSession $session): int
    {
        if ($this->installationIsFull()) {
            return 0;
        }
        $sessionRemaining = $session->getRemainingMessages();

        $ip = $session->getIpAddress();
        if (!$ip || $this->maxMessagesPerIp < 1) {
            return $sessionRemaining;
        }

        $aggregated = $this->sessionRepository->sumActiveMessageCountByIp($ip, $session->getId());
        $ipRemaining = max(0, $this->maxMessagesPerIp - $aggregated - $session->getMessageCount());

        return min($sessionRemaining, $ipRemaining);
    }

    private function installationIsFull(): bool
    {
        return true === $this->installationCeiling?->isFull(self::EVERY_GUEST);
    }

    private function warnInstallationFull(): void
    {
        $this->logger->warning('Guest message refused: installation-wide limit reached', ['setting' => 'GUEST_MESSAGE_GLOBAL_LIMIT']);
    }

    /**
     * Resolve the system user used as processing context for guest messages.
     *
     * Issue #1879: this used to be the lowest-id ADMIN, which bypassed every
     * rate limit and booked guest token cost onto a real person's ledger.
     * A dedicated `ANONYMOUS` account is found or created at runtime so
     * existing installs pick it up on the first guest turn without a seeder.
     * The result is cached for the lifetime of the service instance.
     */
    public function getProcessingUser(): ?User
    {
        if ($this->cachedProcessingUser) {
            return $this->cachedProcessingUser;
        }

        $user = $this->userRepository->findByEmail(self::PROCESSING_USER_EMAIL);
        if ($user) {
            if (!self::isSystemProcessor($user)) {
                $this->logger->error('Guest processing email is occupied by a non-system account; refusing to mutate it', [
                    'user_id' => $user->getId(),
                    'level' => $user->getUserLevel(),
                ]);

                return null;
            }
            $this->cachedProcessingUser = $this->ensureAnonymousLevel($user);

            return $this->cachedProcessingUser;
        }

        $created = $this->createProcessingUser();
        if (null === $created) {
            return null;
        }

        $this->cachedProcessingUser = $created;

        return $created;
    }

    /**
     * Guest traffic must never inherit ADMIN (unlimited) limits.
     */
    private function ensureAnonymousLevel(User $user): User
    {
        if ('ANONYMOUS' === $user->getUserLevel()) {
            return $user;
        }

        $this->logger->warning('Guest processing user was not ANONYMOUS; correcting level', [
            'user_id' => $user->getId(),
            'previous_level' => $user->getUserLevel(),
        ]);
        $user->setUserLevel('ANONYMOUS');
        $this->em->flush();

        return $user;
    }

    private function createProcessingUser(): ?User
    {
        $user = new User();
        $user->setMail(self::PROCESSING_USER_EMAIL);
        $user->setPw(null);
        $user->setType('WEB');
        $user->setProviderId('guest');
        $user->setOrigin(AccountOrigin::Channel, 'guest');
        $user->setUserLevel('ANONYMOUS');
        $user->setCreated(date('Y-m-d\TH:i:s'));
        $user->setUserDetails([
            'firstName' => 'Guest',
            'lastName' => 'Processor',
            'created_via' => 'guest_chat',
            'system' => true,
        ]);

        try {
            $this->em->persist($user);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            $existing = $this->userRepository->findByEmail(self::PROCESSING_USER_EMAIL);
            if ($existing && self::isSystemProcessor($existing)) {
                return $this->ensureAnonymousLevel($existing);
            }

            $this->logger->error('Guest processing user create raced and could not be re-loaded');

            return null;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create guest processing user', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $this->logger->info('Created anonymous guest processing user', [
            'user_id' => $user->getId(),
        ]);

        return $user;
    }

    /**
     * Link a chat to the session. Does NOT flush — caller is responsible.
     */
    public function attachChat(GuestSession $session, int $chatId): void
    {
        if ($session->getChatId() !== $chatId) {
            $session->setChatId($chatId);
        }
    }
}
