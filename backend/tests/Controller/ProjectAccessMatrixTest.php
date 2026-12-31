<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\Share;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\ConfigRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\StripePriceMap;
use App\Service\Project\Calendar\ProjectFeedToken;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectSourceService;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * G28, fail closed: every route under `/api/v1/projects` has a row, and
 * every row answers as written for the owner, a member, a removed member,
 * another signed-in account, nobody signed in, the feature switched off, the feature on for admins
 * only (a member gets what "off" gives, an admin what the owner gets), and
 * the feature on for paid plans (a free account gets what "off" gives, an
 * account on a plan what the owner gets). A route without a row fails the
 * build, so a new route cannot ship without saying who reaches it.
 */
final class ProjectAccessMatrixTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const PREFIX = '/api/v1/projects';

    /**
     * Route name => method, path, JSON body, the owner's status, a stranger's
     * status, the status of a member the project is shared with. Whoever was
     * a member is a stranger again. Signed out is always 401, the feature off always 404, and so is
     * a member while the feature is for admins only and a free account while
     * it is for paid plans.
     *
     * @var array<string, array{0: string, 1: string, 2: array<string, mixed>|null, 3: int, 4: int, 5: int}>
     */
    private const MATRIX = [
        'api_projects_list' => ['GET', '', null, 200, 200, 200],
        'api_projects_create' => ['POST', '', ['name' => 'Garden'], 201, 201, 201],
        'api_projects_get' => ['GET', '/{uuid}', null, 200, 404, 200],
        'api_projects_update' => ['PATCH', '/{uuid}', ['name' => 'Kitchen 2'], 200, 404, 403],
        'api_projects_delete' => ['DELETE', '/{uuid}?chats=keep', null, 200, 404, 403],
        'api_projects_sources_list' => ['GET', '/{uuid}/sources', null, 200, 404, 200],
        'api_projects_sources_add' => ['POST', '/{uuid}/sources', ['type' => 'text', 'title' => 'Note', 'text' => 'The niche is 560 mm'], 201, 404, 201],
        'api_projects_sources_refresh' => ['POST', '/{uuid}/sources/{linkId}/refresh', null, 200, 404, 403],
        'api_projects_sources_read' => ['POST', '/{uuid}/sources/read', null, 202, 404, 202],
        'api_projects_sources_remove' => ['DELETE', '/{uuid}/sources/{fileId}', null, 200, 404, 403],
        'api_projects_sources_move' => ['PATCH', '/{uuid}/sources/{fileId}', ['group' => 'Plans'], 200, 404, 403],
        'api_projects_groups_rename' => ['POST', '/{uuid}/groups/rename', ['from' => 'Offers', 'to' => 'Quotes'], 200, 404, 403],
        'api_projects_chats_list' => ['GET', '/{uuid}/chats', null, 200, 404, 200],
        'api_projects_chats_create' => ['POST', '/{uuid}/chats', ['title' => 'Tiles'], 201, 404, 201],
        'api_projects_chats_join' => ['PUT', '/{uuid}/chats/{freeChatId}', null, 200, 404, 404],
        'api_projects_chats_leave' => ['DELETE', '/{uuid}/chats/{chatId}', null, 200, 404, 404],
        'api_projects_items_list' => ['GET', '/{uuid}/items', null, 200, 404, 200],
        'api_projects_items_create' => ['POST', '/{uuid}/items', ['kind' => 'task', 'title' => 'Measure'], 201, 404, 201],
        'api_projects_items_quick' => ['POST', '/{uuid}/items/quick', ['kind' => 'task', 'text' => 'Measure'], 201, 404, 201],
        'api_projects_items_answer' => ['POST', '/{uuid}/items/answer', ['items' => ['{itemId}'], 'answer' => 'accept'], 200, 404, 200],
        'api_projects_items_get' => ['GET', '/{uuid}/items/{itemId}', null, 200, 404, 200],
        'api_projects_calendar_date' => ['GET', '/{uuid}/items/{dateId}.ics', null, 200, 404, 200],
        'api_projects_calendar_feed_get' => ['GET', '/{uuid}/calendar-feed', null, 200, 404, 200],
        'api_projects_calendar_feed_create' => ['POST', '/{uuid}/calendar-feed', null, 200, 404, 200],
        'api_projects_calendar_feed_renew' => ['POST', '/{uuid}/calendar-feed/renew', null, 200, 404, 200],
        'api_projects_calendar_feed_remove' => ['DELETE', '/{uuid}/calendar-feed', null, 200, 404, 200],
        'api_projects_feed_read' => ['GET', '/feed/{feedToken}.ics', null, 200, 200, 200],
        'api_projects_items_update' => ['PATCH', '/{uuid}/items/{itemId}', ['title' => 'Measure twice'], 200, 404, 200],
        'api_projects_export_plan' => ['GET', '/{uuid}/export/plan', null, 200, 404, 200],
        'api_projects_export_download' => ['GET', '/{uuid}/export', null, 200, 404, 200],
        'api_projects_search' => ['GET', '/{uuid}/search?q=tiles', null, 200, 404, 200],
        'api_projects_board_board' => ['GET', '/{uuid}/board', null, 200, 404, 200],
        'api_projects_board_opened' => ['POST', '/{uuid}/board/opened', null, 200, 404, 200],
        'api_projects_board_refresh' => ['POST', '/{uuid}/board/refresh', null, 200, 404, 200],
        'api_projects_board_files' => ['POST', '/{uuid}/board/files', null, 200, 404, 200],
        'api_projects_board_changes' => ['GET', '/{uuid}/changes?messageIds=1', null, 200, 404, 200],
        'api_projects_sharing_members' => ['GET', '/{uuid}/members', null, 200, 404, 200],
        'api_projects_sharing_leave' => ['DELETE', '/{uuid}/members/me', null, 403, 404, 200],
        'api_projects_sharing_chat' => ['PATCH', '/{uuid}/chats/{chatId}', ['sharedWithProject' => true], 200, 404, 404],
        'api_projects_sharing_chats' => ['POST', '/{uuid}/chats/share', null, 200, 404, 200],
        'api_projects_sharing_item' => ['POST', '/{uuid}/items/{itemId}/share', null, 200, 404, 200],
        'api_projects_sharing_source' => ['POST', '/{uuid}/sources/{fileId}/share', null, 200, 404, 200],
        'api_projects_board_undo' => ['POST', '/{uuid}/undo', ['messageId' => 1], 200, 404, 200],
    ];

    /**
     * The secret in the address is the key, not who asks: whoever has it
     * reads, signed in or not, and where the feature is off for its owner
     * the answer says no more than for a wrong address.
     */
    private const KEY_IN_THE_ADDRESS = ['api_projects_feed_read'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return array_keys(self::MATRIX);
    }

    public function testEveryProjectRouteHasARow(): void
    {
        /** @var list<string> $routes */
        $routes = [];
        $router = static::getContainer()->get(RouterInterface::class);
        \assert($router instanceof RouterInterface);
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (str_starts_with($route->getPath(), self::PREFIX)) {
                $routes[] = (string) $name;
            }
        }
        sort($routes);
        $rows = array_keys(self::MATRIX);
        sort($rows);

        self::assertSame([], array_values(array_diff($routes, $rows)), 'A project route has no row in the access matrix (G28).');
        self::assertSame([], array_values(array_diff($rows, $routes)), 'The access matrix names a route that no longer exists.');
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function cells(): iterable
    {
        foreach (array_keys(self::MATRIX) as $route) {
            foreach (['owner', 'stranger', 'signed out', 'feature off', 'admins only: member', 'admins only: admin', 'paid plans: free account', 'paid plans: paid account', 'writes in a chat', 'wrote in a chat', 'member', 'member by group', 'removed member', 'member while sharing is off'] as $who) {
                yield $route.' / '.$who => [$route, $who];
            }
        }
    }

    #[DataProvider('cells')]
    public function testEachCellAnswersAsWritten(string $route, string $who): void
    {
        [$method, $path, $body, $ownerStatus, $strangerStatus, $memberStatus] = self::MATRIX[$route];
        $this->switchFeature(match (true) {
            'feature off' === $who => '0',
            str_starts_with($who, 'admins only') => 'admins',
            str_starts_with($who, 'paid plans') => 'paid',
            default => '1',
        });
        $owner = $this->newUser('project-matrix');
        $level = match ($who) {
            'admins only: admin' => AccountLevel::ADMIN,
            'paid plans: free account' => AccountLevel::FREE,
            'paid plans: paid account' => AccountLevel::LEGACY_PRO,
            default => null,
        };
        if (null !== $level) {
            $owner->setUserLevel($level);
            $this->em->flush();
        }
        $fixture = $this->fixture($owner);
        $this->shareWhenTheRouteNeedsIt($route, $fixture, $owner);
        $url = self::PREFIX.strtr($path, $fixture);

        $expected = match ($who) {
            'owner', 'admins only: admin', 'paid plans: paid account' => $ownerStatus,
            // Writing in one chat of the project opens nothing else of it (G38).
            'stranger', 'writes in a chat', 'wrote in a chat', 'removed member', 'member while sharing is off' => $strangerStatus,
            'member', 'member by group' => 'member by group' === $who && 'api_projects_sharing_leave' === $route ? 409 : $memberStatus,
            'signed out' => \in_array($route, self::KEY_IN_THE_ADDRESS, true) ? $ownerStatus : 401,
            default => 404,
        };
        if ('stranger' === $who) {
            $this->authenticateClient($this->client, $this->newUser('project-matrix-stranger'));
        } elseif (str_ends_with($who, 'in a chat')) {
            $this->authenticateClient($this->client, $this->writer((int) $fixture['{chatId}'], 'writes in a chat' === $who));
        } elseif (str_contains($who, 'member') && !str_starts_with($who, 'admins only')) {
            $this->authenticateClient($this->client, $this->member($owner, $fixture, $who));
        } elseif ('signed out' !== $who) {
            $this->authenticateClient($this->client, $owner);
        }

        $this->send($route, $url);

        self::assertSame($expected, $this->client->getResponse()->getStatusCode(), $method.' '.$url.' as '.$who.': '.$this->client->getResponse()->getContent());
        if (404 === $expected && \in_array($route, self::KEY_IN_THE_ADDRESS, true)) {
            self::assertSame('{"error":"Not found"}', $this->client->getResponse()->getContent());
        } elseif (\in_array($who, ['feature off', 'admins only: member', 'paid plans: free account'], true)) {
            // The body the app reads to hide projects: the module gate's own.
            self::assertSame(
                ['error' => 'feature_not_configured', 'module' => 'projects', 'docs' => 'modules/projects'],
                json_decode((string) $this->client->getResponse()->getContent(), true),
                $method.' '.$url.' as '.$who,
            );
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rowsWithARecordInsideTheProject(): iterable
    {
        foreach (self::MATRIX as $route => [, $path]) {
            if (!\in_array($route, self::KEY_IN_THE_ADDRESS, true) && 1 === preg_match('/\{(?!uuid\})\w+\}/', $path)) {
                yield $route => [$route];
            }
        }
    }

    /**
     * The stranger's own project with the owner's file, chat or item: the
     * project check passes, so only the check on the inner record refuses.
     * The stranger's own record in the same call then succeeds.
     */
    #[DataProvider('rowsWithARecordInsideTheProject')]
    public function testAStrangersOwnProjectDoesNotReachTheOwnersRecord(string $route): void
    {
        [, $path, , $ownerStatus] = self::MATRIX[$route];
        $this->switchFeature('1');
        $stranger = $this->newUser('project-matrix-stranger');
        $theirs = $this->fixture($stranger);
        $this->shareWhenTheRouteNeedsIt($route, $theirs, $stranger);
        $mixed = ['{uuid}' => $theirs['{uuid}']] + $this->fixture($this->newUser('project-matrix'));
        $this->authenticateClient($this->client, $stranger);

        $this->send($route, self::PREFIX.strtr($path, $mixed));
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'The owner\'s record answered inside the stranger\'s project: '.$this->client->getResponse()->getContent());

        $this->send($route, self::PREFIX.strtr($path, $theirs));
        self::assertSame($ownerStatus, $this->client->getResponse()->getStatusCode(), 'The stranger\'s own record failed, so the refusal proves nothing: '.$this->client->getResponse()->getContent());
    }

    /** Somebody who writes in the owner's chat, or did until the share was taken back. */
    private function writer(int $chatId, bool $still): User
    {
        $chat = $this->em->find(Chat::class, $chatId);
        self::assertInstanceOf(Chat::class, $chat);
        $writer = $this->newUser('project-matrix-writer');
        $this->switchSharing();
        $this->shareChat($chat, $writer);
        $this->said($chat, 'I measured the niche.', $writer);
        if (!$still) {
            $this->shareChat($chat, $writer, null);
        }

        return $writer;
    }

    /**
     * Somebody the project is shared with, as the dialog does it.
     *
     * @param array<string, string> $fixture
     */
    private function member(User $owner, array $fixture, string $who): User
    {
        $member = $this->newUser('project-matrix-member');
        $this->switchSharing();
        $with = 'member by group' === $who ? $this->newGroup($owner, $member) : $member;
        $this->shareProject($fixture['{uuid}'], $owner, $with);
        if ('removed member' === $who) {
            $this->shareProject($fixture['{uuid}'], $owner, $with, false);
        }
        if ('member while sharing is off' === $who) {
            $this->switchSharing(writingTogether: false);
        }

        return $member;
    }

    /**
     * What is only there once somebody was invited; the private chat of the
     * fixture stays private.
     *
     * @param array<string, string> $fixture
     */
    private function shareWhenTheRouteNeedsIt(string $route, array $fixture, User $owner): void
    {
        if (str_starts_with($route, 'api_projects_sharing_')) {
            $this->switchSharing();
            // As a row: in some of the cells the owner may not share any more.
            $this->em->persist((new Share())->setResourceKind('project')->setResourceId($fixture['{uuid}'])->setSubjectType(Share::SUBJECT_USER)
                ->setSubjectId((int) $this->newUser('project-matrix-other')->getId())->setPermission('edit')->setGrantedBy((int) $owner->getId()));
            $this->em->flush();
        }
    }

    private function send(string $route, string $url): void
    {
        [$method, , $body] = self::MATRIX[$route];
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), $method.' '.$url.' reached another route than its row.');
    }

    /**
     * @return array<string, string>
     */
    private function fixture(User $owner): array
    {
        $project = $this->newProject($owner);
        $file = $this->newProjectFile($project, 'offer.pdf');
        $row = static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), (int) $file->getId());
        $row?->placeByPerson('Offers');
        $link = $this->link($project);
        $chat = $this->newChat($owner, $project);
        $free = $this->newChat($owner);
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Measure', ProjectItem::SOURCE_MANUAL, (int) $owner->getId());
        $this->em->persist($item);
        $date = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), ProjectItem::KIND_DATE, ProjectItem::STATE_OPEN, 'Tasting', ProjectItem::SOURCE_MANUAL, (int) $owner->getId());
        $date->setStartAt(new \DateTimeImmutable('2027-01-14 17:00', new \DateTimeZone('UTC')));
        $this->em->persist($date);
        $this->em->flush();
        $token = ProjectFeedToken::create();
        static::getContainer()->get(ProjectMemberFeedRepository::class)->put((int) $project->getId(), (int) $owner->getId(), ProjectFeedToken::hash($token), '', null, new \DateTimeImmutable(), true);

        return [
            '{uuid}' => $project->getUuid(),
            '{fileId}' => (string) $file->getId(),
            '{linkId}' => (string) $link->getId(),
            '{chatId}' => (string) $chat->getId(),
            '{freeChatId}' => (string) $free->getId(),
            '{itemId}' => $item->getUuid(),
            '{dateId}' => $date->getUuid(),
            '{feedToken}' => $token,
        ];
    }

    /**
     * A link whose first read failed: a refresh reads it again and answers
     * with the row, failed again, without leaving the test network.
     */
    private function link(Project $project): File
    {
        $link = $this->newProjectFile($project, 'https://synaplan-matrix.invalid/', ProjectSourceService::SOURCE_LINK, 'https://synaplan-matrix.invalid/');
        $link->setStatus('failed')->setVectorState(File::VECTOR_STATE_FAILED)->setFileText('not read');
        $this->em->flush();

        return $link;
    }

    /**
     * Stripe billing is set up here, so "paid" tells a free account from
     * one on a plan whatever the test environment holds.
     *
     * @param '0'|'1'|'admins'|'paid' $flag the board follows: on unless projects are off
     */
    private function switchFeature(string $flag): void
    {
        static::getContainer()->set(BillingService::class, new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro'])));
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), $flag, '0' === $flag ? '0' : '1', '0' === $flag ? '0' : '1', '0' === $flag ? '0' : '1'));
    }
}
