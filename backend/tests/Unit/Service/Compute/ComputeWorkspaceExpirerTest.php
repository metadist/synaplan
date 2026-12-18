<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Compute;

use App\Entity\ComputeWorkspace;
use App\Entity\User;
use App\Repository\ComputeWorkspaceRepository;
use App\Repository\ConfigRepository;
use App\Repository\UserRepository;
use App\Service\Compute\ComputeClient;
use App\Service\Compute\ComputeConfig;
use App\Service\Compute\ComputeWorkspaceExpirer;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Email\InternalEmailService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class ComputeWorkspaceExpirerTest extends TestCase
{
    public function testIdleWithoutASidecar(): void
    {
        $workspaces = $this->createMock(ComputeWorkspaceRepository::class);
        $workspaces->expects(self::never())->method('findStaleActiveWorkspaces');
        $workspaces->expects(self::never())->method('findExpiringWorkspaces');
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturn('1');
        $expirer = new ComputeWorkspaceExpirer(
            new ComputeConfig($repo, '', ''),
            $this->client([]),
            $workspaces,
            $this->createStub(UserRepository::class),
            $this->mailer(),
            new NullLogger()
        );

        self::assertSame(['notified' => 0, 'deleted' => 0, 'skipped' => 0], $expirer->expire());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function switchedOff(): iterable
    {
        yield 'file work off' => [false, true];
        yield 'workspaces off' => [true, false];
    }

    #[DataProvider('switchedOff')]
    public function testSwitchedOffOwnerIsNeitherMailedNorDeleted(bool $enabled, bool $workspacesOn): void
    {
        $stale = new ComputeWorkspace(7, 'ws-stale', 256);
        $due = new ComputeWorkspace(7, 'ws-due', 256);
        $due->markExpiring(new \DateTimeImmutable('-1 day'));
        $inGrace = new ComputeWorkspace(7, 'ws-in-grace', 256);
        $inGrace->markExpiring(new \DateTimeImmutable('+3 days'));
        $workspaces = $this->createMock(ComputeWorkspaceRepository::class);
        $workspaces->method('findStaleActiveWorkspaces')->willReturn([$stale]);
        $workspaces->method('findExpiringWorkspaces')->willReturn([$due, $inGrace]);
        $workspaces->expects(self::exactly(2))->method('save');

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');

        $expirer = new ComputeWorkspaceExpirer(
            $this->config(enabled: $enabled, workspaces: $workspacesOn),
            $this->client([]),
            $workspaces,
            $this->userWithMail(),
            $this->mailer($transport),
            new NullLogger()
        );

        self::assertSame(['notified' => 0, 'deleted' => 0, 'skipped' => 0], $expirer->expire());
        self::assertSame(ComputeWorkspace::STATUS_ACTIVE, $stale->getStatus());
        // The owner could not open the folder: the warning is void, and a new
        // one with a full grace follows once the switch is back on.
        foreach ([$due, $inGrace] as $warned) {
            self::assertSame(ComputeWorkspace::STATUS_ACTIVE, $warned->getStatus());
            self::assertNull($warned->getExpiresAt());
        }
    }

    public function testChangesNothingWhileTheSidecarFailsTheTierGate(): void
    {
        $workspaces = $this->createMock(ComputeWorkspaceRepository::class);
        $workspaces->expects(self::never())->method('findStaleActiveWorkspaces');
        $workspaces->expects(self::never())->method('findExpiringWorkspaces');
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturn('1');
        $unreachable = new MockHttpClient(static function (): MockResponse {
            throw new \RuntimeException('Connection refused');
        });
        $config = new ComputeConfig($repo, 'http://compute:8080', 'token-token-token-token-token-32b', null, null, $unreachable, new ArrayAdapter());

        $expirer = new ComputeWorkspaceExpirer($config, $this->client([]), $workspaces, $this->userWithMail(), $this->mailer(), new NullLogger());

        self::assertSame(['notified' => 0, 'deleted' => 0, 'skipped' => 0], $expirer->expire());
    }

    /**
     * File work and workspaces on for one account only (its own row wins
     * over the global default): its workspaces expire, nobody else's do.
     */
    public function testFollowsEachOwnersSwitch(): void
    {
        $ownStale = new ComputeWorkspace(7, 'ws-own-stale', 256);
        $otherStale = new ComputeWorkspace(8, 'ws-other-stale', 256);
        $ownDue = new ComputeWorkspace(7, 'ws-own-due', 256);
        $ownDue->markExpiring(new \DateTimeImmutable('-1 day'));
        $otherDue = new ComputeWorkspace(8, 'ws-other-due', 256);
        $otherDue->markExpiring(new \DateTimeImmutable('-1 day'));
        $ownInGrace = new ComputeWorkspace(7, 'ws-own-in-grace', 256);
        $ownInGrace->markExpiring(new \DateTimeImmutable('+3 days'));

        $workspaces = $this->createStub(ComputeWorkspaceRepository::class);
        $workspaces->method('findStaleActiveWorkspaces')->willReturn([$ownStale, $otherStale]);
        $workspaces->method('findExpiringWorkspaces')->willReturn([$ownDue, $otherDue, $ownInGrace]);

        $layered = $this->createStub(LayeredConfigResolver::class);
        $layered->method('resolveBool')->willReturnCallback(
            static fn (?int $userId, string $group, string $setting, bool $default): bool => 7 === $userId
        );
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturn(null);
        $config = new ComputeConfig($repo, 'http://compute:8080', 'token-token-token-token-token-32b', $layered);

        $sent = 0;
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function () use (&$sent): void {
            ++$sent;
        });
        $deleted = [];
        $client = new ComputeClient(new MockHttpClient(static function (string $method, string $url) use (&$deleted): MockResponse {
            $deleted[] = $method.' '.$url;

            return new MockResponse('', ['http_code' => 204]);
        }), $config);

        $expirer = new ComputeWorkspaceExpirer($config, $client, $workspaces, $this->userWithMail(), $this->mailer($transport), new NullLogger());

        self::assertSame(['notified' => 1, 'deleted' => 1, 'skipped' => 0], $expirer->expire());
        self::assertSame(ComputeWorkspace::STATUS_EXPIRING, $ownStale->getStatus());
        self::assertSame(ComputeWorkspace::STATUS_DELETED, $ownDue->getStatus());
        self::assertSame(ComputeWorkspace::STATUS_EXPIRING, $ownInGrace->getStatus());
        self::assertSame(ComputeWorkspace::STATUS_ACTIVE, $otherStale->getStatus());
        self::assertSame(ComputeWorkspace::STATUS_ACTIVE, $otherDue->getStatus());
        self::assertSame(1, $sent);
        self::assertSame(['DELETE http://compute:8080/v1/workspaces/ws-own-due'], $deleted);
    }

    public function testNotifyThenDelete(): void
    {
        $stale = new ComputeWorkspace(7, 'ws-stale', 256);
        $due = new ComputeWorkspace(7, 'ws-due', 256);
        $due->markExpiring(new \DateTimeImmutable('-1 day'));

        $workspaces = $this->createMock(ComputeWorkspaceRepository::class);
        $workspaces->method('findStaleActiveWorkspaces')->willReturn([$stale]);
        $workspaces->method('findExpiringWorkspaces')->willReturn([$due]);

        $user = $this->createStub(User::class);
        $user->method('getMail')->willReturn('demo@synaplan.com');
        $user->method('getLocale')->willReturn('en');
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $sent = [];
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(
            static function (RawMessage $message) use (&$sent): void {
                $sent[] = $message;
            }
        );

        $seen = [];
        $client = new ComputeClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $method.' '.$url.' '.($options['normalized_headers']['x-compute-owner'][0] ?? 'no owner');

            return new MockResponse('', ['http_code' => 204]);
        }), $this->config(enabled: true));

        $expirer = new ComputeWorkspaceExpirer(
            $this->config(enabled: true),
            $client,
            $workspaces,
            $users,
            $this->mailer($transport),
            new NullLogger()
        );

        self::assertSame(['notified' => 1, 'deleted' => 1, 'skipped' => 0], $expirer->expire());
        self::assertSame(ComputeWorkspace::STATUS_EXPIRING, $stale->getStatus());
        self::assertNotNull($stale->getExpiresAt());
        self::assertSame(ComputeWorkspace::STATUS_DELETED, $due->getStatus());
        self::assertCount(1, $sent);
        self::assertContains('DELETE http://compute:8080/v1/workspaces/ws-due X-Compute-Owner: user:7', $seen);
    }

    public function testSkipsLocalPlaceholderAddresses(): void
    {
        $stale = new ComputeWorkspace(7, 'ws-stale', 256);
        $workspaces = $this->createMock(ComputeWorkspaceRepository::class);
        $workspaces->method('findStaleActiveWorkspaces')->willReturn([$stale]);
        $workspaces->method('findExpiringWorkspaces')->willReturn([]);

        $user = $this->createStub(User::class);
        $user->method('getMail')->willReturn('ghost@synaplan.local');
        $user->method('getLocale')->willReturn('en');
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');

        $expirer = new ComputeWorkspaceExpirer(
            $this->config(enabled: true),
            $this->client([]),
            $workspaces,
            $users,
            $this->mailer($transport),
            new NullLogger()
        );

        self::assertSame(['notified' => 1, 'deleted' => 0, 'skipped' => 0], $expirer->expire());
        self::assertSame(ComputeWorkspace::STATUS_EXPIRING, $stale->getStatus());
    }

    private function config(bool $enabled, bool $workspaces = true): ComputeConfig
    {
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturnCallback(
            static fn (int $ownerId, string $group, string $setting): ?string => match ($setting) {
                ComputeConfig::KEY_ENABLED => $enabled ? '1' : null,
                ComputeConfig::KEY_WORKSPACES_ENABLED => $workspaces ? '1' : null,
                default => null,
            }
        );

        return new ComputeConfig($repo, 'http://compute:8080', 'token-token-token-token-token-32b');
    }

    private function userWithMail(): UserRepository
    {
        $user = $this->createStub(User::class);
        $user->method('getMail')->willReturn('demo@synaplan.com');
        $user->method('getLocale')->willReturn('en');
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        return $users;
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function client(array $responses): ComputeClient
    {
        return new ComputeClient(new MockHttpClient($responses), $this->config(enabled: true));
    }

    private function mailer(?TransportInterface $transport = null): InternalEmailService
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $params = []): string => $id.'|'.json_encode($params)
        );

        return new InternalEmailService(
            new Mailer($transport ?? $this->createStub(TransportInterface::class)),
            $this->createStub(Environment::class),
            $translator,
            new NullLogger()
        );
    }
}
