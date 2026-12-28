<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Widget\WidgetRequestRefused;
use App\Service\Widget\WidgetSessionResolver;
use App\Service\Widget\WidgetSessionService;
use App\Service\Widget\WidgetTestAccess;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final class WidgetSessionResolverTest extends TestCase
{
    /** @var list<bool> the test mode each session lookup asked for */
    private array $modes = [];

    public function testTheOwnerAndPeopleTheWidgetIsSharedWithOpenATestSession(): void
    {
        self::assertSame([true], $this->testModes(7, ['HTTP_X_WIDGET_TEST_MODE' => 'true']));
        self::assertSame([true], $this->testModes(9, ['HTTP_X_WIDGET_TEST_MODE' => 'true']));
        self::assertSame([false], $this->testModes(7, []));
    }

    /**
     * It would be kept, and the test tab says it is deleted.
     */
    public function testARefusedTestNeverBecomesAVisitorsSession(): void
    {
        foreach ([[null, 401], [8, 403]] as [$userId, $status]) {
            try {
                $this->testModes($userId, ['HTTP_X_WIDGET_TEST_MODE' => 'true']);
                self::fail('The test was not refused.');
            } catch (WidgetRequestRefused $refused) {
                self::assertSame($status, $refused->httpStatus);
            }
            self::assertSame([], $this->modes, 'A session was looked up.');
        }
    }

    public function testTheOwnersInternalModeTurnsAnAiSessionInternalAtOnce(): void
    {
        $session = new WidgetSession();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->resolver(7, $session, $em)->resolve($this->request(['HTTP_X_WIDGET_INTERNAL_MODE' => 'true']), $this->widget(), 'sess');

        self::assertSame(WidgetSession::MODE_INTERNAL, $session->getMode());
    }

    public function testASessionAPersonRunsKeepsItsMode(): void
    {
        $session = (new WidgetSession())->setMode(WidgetSession::MODE_HUMAN);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $this->resolver(7, $session, $em)->resolve($this->request(['HTTP_X_WIDGET_INTERNAL_MODE' => 'true']), $this->widget(), 'sess');

        self::assertSame(WidgetSession::MODE_HUMAN, $session->getMode());
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<bool> the test mode each session lookup asked for
     */
    private function testModes(?int $userId, array $headers): array
    {
        $this->modes = [];
        $sessions = $this->createStub(WidgetSessionService::class);
        $sessions->method('getOrCreateSession')->willReturnCallback(function (string $widgetId, string $sessionId, bool $isTestMode): WidgetSession {
            $this->modes[] = $isTestMode;

            return new WidgetSession();
        });

        $security = $this->security($userId);
        (new WidgetSessionResolver($sessions, $security, $this->createStub(EntityManagerInterface::class), $this->testAccess($security)))
            ->resolve($this->request($headers), $this->widget(), 'sess');

        return $this->modes;
    }

    private function resolver(int $userId, WidgetSession $session, EntityManagerInterface $em): WidgetSessionResolver
    {
        $sessions = $this->createStub(WidgetSessionService::class);
        $sessions->method('getOrCreateSession')->willReturn($session);

        $security = $this->security($userId);

        return new WidgetSessionResolver($sessions, $security, $em, $this->testAccess($security));
    }

    /** The widget is shared with user 9, for reading. */
    private function testAccess(Security $security): WidgetTestAccess
    {
        $gate = $this->createStub(AccessGate::class);
        $gate->method('decide')->willReturnCallback(static fn (User $user, string $kind, string $id, Permission $wanted): bool => 9 === $user->getId() && Permission::Read === $wanted);

        return new WidgetTestAccess($security, $gate);
    }

    private function security(?int $userId): Security
    {
        $user = null;
        if (null !== $userId) {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn($userId);
        }
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return $security;
    }

    private function widget(): Widget
    {
        return (new Widget())->setWidgetId('wdg_1')->setOwnerId(7);
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(array $headers): Request
    {
        return Request::create('/', 'POST', [], [], [], $headers);
    }
}
