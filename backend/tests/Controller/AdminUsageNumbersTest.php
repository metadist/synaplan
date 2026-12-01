<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The numbers an admin reads on the dashboard and the Usage board, and the
 * ones a member reads on their own usage page, are the sums of the calls that
 * were logged: known calls are seeded and every figure is compared exactly.
 */
final class AdminUsageNumbersTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    private const CHAT_PROVIDER = 'admin-numbers-chat';
    private const MEDIA_PROVIDER = 'admin-numbers-media';
    private const CHAT_MODEL = 'admin-numbers-chat-model';
    private const IMAGE_MODEL = 'admin-numbers-image-model';
    private const EMBED_MODEL = 'admin-numbers-embed-model';

    private KernelBrowser $client;
    private User $admin;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->admin = $this->user('ADMIN');
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM BUSELOG WHERE BPROVIDER IN (?, ?)',
            [self::CHAT_PROVIDER, self::MEDIA_PROVIDER],
        );
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testDashboardTotalsAndBreakdownsAreTheSumsOfTheLoggedCalls(): void
    {
        $before = $this->dashboard();
        $pro = $this->user('PRO');
        $member = $this->user('NEW');
        $this->seedCalls($pro, $member);

        $after = $this->dashboard();

        self::assertSame(4, $after['total_requests'] - $before['total_requests']);
        self::assertSame(380, $after['total_tokens'] - $before['total_tokens']);
        self::assertSame(0.0552, round($after['total_cost'] - $before['total_cost'], 6));
        self::assertSame(['count' => 2, 'tokens' => 180, 'cost' => 0.015], $after['byProvider'][self::CHAT_PROVIDER]);
        self::assertSame(['count' => 2, 'tokens' => 200, 'cost' => 0.0402], $after['byProvider'][self::MEDIA_PROVIDER]);
        self::assertSame(['count' => 2, 'tokens' => 180, 'cost' => 0.015], $after['byModel'][self::CHAT_MODEL]);
        self::assertSame(['count' => 1, 'tokens' => 0, 'cost' => 0.04], $after['byModel'][self::IMAGE_MODEL]);
        self::assertSame(['count' => 1, 'tokens' => 200, 'cost' => 0.0002], $after['byModel'][self::EMBED_MODEL]);
        self::assertSame(
            ['email' => $pro->getMail(), 'level' => 'PRO', 'requests' => 3, 'tokens' => 180, 'cost' => 0.055],
            $this->only($this->topUser($after, $pro), ['email', 'level', 'requests', 'tokens', 'cost']),
        );
        self::assertSame(
            ['email' => $member->getMail(), 'level' => 'NEW', 'requests' => 1, 'tokens' => 200, 'cost' => 0.0002],
            $this->only($this->topUser($after, $member), ['email', 'level', 'requests', 'tokens', 'cost']),
        );
    }

    public function testAverageLatencyLeavesOutCallsNobodyTimed(): void
    {
        $user = $this->user('PRO');
        $this->log($user, 'MESSAGES', self::CHAT_PROVIDER, self::CHAT_MODEL, latency: 400);
        $this->log($user, 'MESSAGES', self::CHAT_PROVIDER, self::CHAT_MODEL, latency: 600);
        $timed = $this->dashboard()['avg_latency'];

        $this->log($user, 'IMAGES', self::MEDIA_PROVIDER, self::IMAGE_MODEL, latency: 0);
        $this->log($user, 'chat', self::CHAT_PROVIDER, self::CHAT_MODEL, latency: 0, status: 'error');

        self::assertGreaterThan(0.0, $timed);
        self::assertSame($timed, $this->dashboard()['avg_latency']);
    }

    public function testUsageBoardRowsAreTheSumsOfEachMembersCalls(): void
    {
        $pro = $this->user('PRO');
        $member = $this->user('NEW');
        $lastCall = $this->seedCalls($pro, $member);

        $this->authenticateClient($this->client, $this->admin);
        $this->client->request('GET', '/api/v1/admin/usage/users?period=all&sort=cost&perPage=50');
        self::assertResponseIsSuccessful();
        $rows = array_column($this->json()['users'], null, 'userId');

        $fields = ['requests', 'tokens', 'promptTokens', 'completionTokens', 'cost', 'lastActiveAt', 'byKind'];
        self::assertSame([
            'requests' => 3,
            'tokens' => 180,
            'promptTokens' => 150,
            'completionTokens' => 30,
            'cost' => 0.055,
            'lastActiveAt' => $lastCall,
            'byKind' => [
                ['kind' => 'image', 'requests' => 1, 'tokens' => 0, 'cost' => 0.04],
                ['kind' => 'chat', 'requests' => 2, 'tokens' => 180, 'cost' => 0.015],
            ],
        ], $this->only($rows[$pro->getId()], $fields));
        self::assertSame([
            'requests' => 1,
            'tokens' => 200,
            'promptTokens' => 200,
            'completionTokens' => 0,
            'cost' => 0.0002,
            'lastActiveAt' => $lastCall - 10,
            'byKind' => [['kind' => 'embedding', 'requests' => 1, 'tokens' => 200, 'cost' => 0.0002]],
        ], $this->only($rows[$member->getId()], $fields));
    }

    public function testOwnUsageCountsTodayThisWeekAndThisMonthFromMidnight(): void
    {
        $member = $this->user('PRO');
        $monthStart = mktime(0, 0, 0, (int) date('n'), 1, (int) date('Y'));
        $calls = [
            $monthStart - 30 => '0.010000',
            $monthStart + 30 => '0.001000',
            time() - 5 => '0.100000',
        ];
        foreach ($calls as $at => $cost) {
            $this->log($member, 'MESSAGES', self::CHAT_PROVIDER, self::CHAT_MODEL, at: $at, cost: $cost);
        }

        $this->authenticateClient($this->client, $member);
        $this->client->request('GET', '/api/v1/usage/stats');
        self::assertResponseIsSuccessful();
        $stats = $this->json()['data'];

        $todayStart = mktime(0, 0, 0, (int) date('n'), (int) date('j'), (int) date('Y'));
        $starts = [
            'today' => $todayStart,
            'this_week' => $todayStart - ((int) date('N') - 1) * 86_400,
            'this_month' => $monthStart,
        ];
        foreach ($starts as $period => $start) {
            $since = array_filter($calls, static fn (int $at): bool => $at >= $start, \ARRAY_FILTER_USE_KEY);
            self::assertSame(round(array_sum(array_map('floatval', $since)), 6), round($stats['cost_summary'][$period], 6), $period.' cost');
            self::assertSame(\count($since), $stats['breakdown']['by_time'][$period]['total'], $period.' calls');
        }
    }

    public function testWeeklySignupsLandInTheirIsoWeek(): void
    {
        $this->user('NEW', '2025-12-29 09:00:00');
        $this->user('NEW', '2021-01-01 09:00:00');

        $this->authenticateClient($this->client, $this->admin);
        $this->client->request('GET', '/api/v1/admin/analytics/registrations?period=all&groupBy=week');
        self::assertResponseIsSuccessful();
        $weeks = array_column($this->json()['timeline'], 'count', 'date');

        self::assertSame(1, $weeks['2026-W01'] ?? null);
        self::assertSame(1, $weeks['2020-W53'] ?? null);
    }

    public function testOverviewCountsEveryAccountByLevel(): void
    {
        $before = $this->overview();
        $this->user('PRO');
        $this->user('PRO');
        $this->user('NEW');

        $after = $this->overview();

        self::assertSame(3, $after['totalUsers'] - $before['totalUsers']);
        self::assertSame(2, $after['usersByLevel']['PRO'] - ($before['usersByLevel']['PRO'] ?? 0));
        self::assertSame(1, $after['usersByLevel']['NEW'] - ($before['usersByLevel']['NEW'] ?? 0));
    }

    /**
     * Three calls of a PRO member (two timed chat replies and one untimed
     * image) and one embedding call of another member, ten seconds earlier.
     *
     * @return int when the last call was logged
     */
    private function seedCalls(User $pro, User $member): int
    {
        $now = time();
        $this->log($pro, 'MESSAGES', self::CHAT_PROVIDER, self::CHAT_MODEL, 120, 100, 20, '0.010000', 400, at: $now - 30);
        $this->log($pro, 'MESSAGES', self::CHAT_PROVIDER, self::CHAT_MODEL, 60, 50, 10, '0.005000', 600, at: $now - 20);
        $this->log($pro, 'IMAGES', self::MEDIA_PROVIDER, self::IMAGE_MODEL, 0, 0, 0, '0.040000', 0, at: $now);
        $this->log($member, 'EMBEDDINGS', self::MEDIA_PROVIDER, self::EMBED_MODEL, 200, 200, 0, '0.000200', 0, at: $now - 10);

        return $now;
    }

    private function log(
        User $user,
        string $action,
        string $provider,
        string $model,
        int $tokens = 10,
        int $promptTokens = 0,
        int $completionTokens = 0,
        string $cost = '0.001000',
        int $latency = 0,
        string $status = 'success',
        ?int $at = null,
    ): void {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?)',
            [$user->getId(), $at ?? time(), $action, $provider, $model, $tokens, $promptTokens, $completionTokens, $cost, $latency, $status, '', '{}'],
        );
    }

    private function user(string $level, ?string $created = null): User
    {
        $user = (new User())
            ->setMail('admin-numbers-'.strtolower($level).'-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('admin-numbers')
            ->setUserLevel($level)
            ->setCreated($created ?? date('Y-m-d H:i:s'));
        $user->setEmailVerified(true);

        return $this->persistEntity($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboard(): array
    {
        $this->authenticateClient($this->client, $this->admin);
        $this->client->request('GET', '/api/v1/admin/usage-stats?period=all');
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $this->authenticateClient($this->client, $this->admin);
        $this->client->request('GET', '/api/v1/admin/overview');
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /**
     * @param array<string, mixed> $stats
     *
     * @return array<string, mixed>
     */
    private function topUser(array $stats, User $user): array
    {
        $row = array_column($stats['topUsers'], null, 'id')[$user->getId()] ?? null;
        self::assertIsArray($row, $user->getMail().' is missing from the top users');

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     *
     * @return array<string, mixed>
     */
    private function only(array $row, array $keys): array
    {
        $picked = [];
        foreach ($keys as $key) {
            $picked[$key] = $row[$key] ?? null;
        }

        return $picked;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
