<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\MessageMeta;
use App\Entity\ModerationBlock;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Message\RebuildProjectBriefCommand;
use App\Message\RefreshProjectStatusCommand;
use App\Realtime\Channel\ChannelInterface;
use App\Realtime\Notifier\ProjectItemNotifier;
use App\Realtime\Notifier\ProjectStatusNotifier;
use App\Realtime\Publisher\RealtimePublisherInterface;
use App\Repository\ConfigRepository;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectItemRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Repository\ProjectRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\Board\ProjectBoardCall;
use App\Service\Project\Board\ProjectBoardExtractor;
use App\Service\Project\Calendar\ProjectFeedToken;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectLive;
use App\Service\Project\Sharing\ProjectMembers;
use App\Service\Project\Sharing\ProjectSharedChats;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Gate G38 and gate G21: what came out of a private chat reaches nobody
 * else in a shared project, on no way out. Ana has worked in her project
 * for a while; everything her chat brought says "zebra", what she put in by
 * hand says "visible". Then she invites Ben.
 *
 * Fail closed: every GET route under `/api/v1/projects` is read as Ben,
 * found in the router. A new one fails here until its address can be filled.
 */
final class SharedProjectPrivacyTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const SECRET = 'zebra';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Project $project;
    private Chat $chat;
    private ProjectItem $privateItem;
    private ProjectItem $visibleDate;
    private File $privateFile;
    private File $visibleFile;
    private int $messageId;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->beginTransaction();
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', '1', '1', '1'));
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
        $this->workAlone();
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheFirstInvitationShowsNothingFromTheChatsBeforeIt(): void
    {
        // The crawl finds the word where it is: Ana reads it on these ways.
        $before = $this->crawl($this->ana);
        foreach (['api_projects_items_list', 'api_projects_sources_list', 'api_projects_chats_list', 'api_projects_search', 'api_projects_board_board', 'api_projects_export_download', 'api_projects_feed_read'] as $way) {
            self::assertStringContainsString(self::SECRET, $before[$way], 'The test looks for nothing on '.$way);
        }

        $this->shareProject($this->project, $this->ana, $this->ben);

        foreach ($this->crawl($this->ben) as $way => $said) {
            self::assertStringNotContainsString(self::SECRET, $said, 'A private chat of Ana reaches Ben through '.$way);
        }
    }

    /** The other way round: what a member says in a chat of their own fills the board for them alone. */
    public function testThePrivateChatOfAMemberReachesNobodyElse(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $dora = $this->newPerson('Dora Lang');
        $this->shareProject($this->project, $this->ana, $dora);
        $words = 'We keep the walrus in the garage and pay on Monday';
        $call = $this->createStub(ProjectBoardCall::class);
        $call->method('ask')->willReturn((string) json_encode(['items' => array_map(
            static fn (string $kind): array => ['op' => 'add', 'kind' => $kind, 'ref' => null, 'said' => 'stated', 'from' => 'message', 'quote' => $words, 'title' => 'Walrus '.$kind],
            [ProjectItem::KIND_TASK, ProjectItem::KIND_NOTE, ProjectItem::KIND_DECISION],
        )]));
        static::getContainer()->set(ProjectBoardCall::class, $call);
        $chat = $this->newChat($this->ben, $this->project);
        $said = $this->said($chat, $words, $this->ben)->setMeta(MessageMeta::KEY_AMONG_PEOPLE, '1');
        $this->em->flush();

        $changes = static::getContainer()->get(ProjectBoardExtractor::class)->afterTalk((int) $chat->getId(), (int) $this->ben->getId(), (int) $said->getId());

        self::assertCount(3, $changes);
        self::assertStringContainsString('walrus task', $this->crawl($this->ben)['api_projects_items_list']);
        foreach ([$this->ana, $dora] as $other) {
            foreach ($this->crawl($other) as $way => $told) {
                self::assertStringNotContainsString('walrus', $told, 'A private chat of Ben reaches others through '.$way);
            }
            $this->read('/api/v1/projects/'.$this->project->getUuid().'/search?q=walrus');
            self::assertStringNotContainsString('Walrus ', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testTheMemberSeesWhatWasPutInByHand(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);

        $said = $this->crawl($this->ben);
        foreach (['api_projects_items_list', 'api_projects_sources_list', 'api_projects_search', 'api_projects_export_download', 'api_projects_feed_read'] as $way) {
            self::assertStringContainsString('visible', $said[$way], $way);
        }
    }

    public function testWhatTheOwnerRemovedBeforeStaysTheirs(): void
    {
        $this->item(ProjectItem::KIND_TASK, 'Zebra present for Ben', ProjectItem::SOURCE_MANUAL, null)->setState(ProjectItem::STATE_DROPPED);
        $this->em->flush();
        $this->shareProject($this->project, $this->ana, $this->ben);

        foreach ([[$this->ben, []], [$this->ana, ['Zebra present for Ben']]] as [$reader, $expected]) {
            $this->authenticateClient($this->client, $reader);
            $this->client->request('GET', '/api/v1/projects/'.$this->project->getUuid().'/items?state=dropped');
            self::assertResponseIsSuccessful();
            self::assertSame($expected, array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['items'], 'title'));
        }
    }

    public function testTheOwnerKeepsWhatIsTheirs(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);

        $said = $this->crawl($this->ana);
        foreach (['api_projects_items_list', 'api_projects_sources_list', 'api_projects_chats_list', 'api_projects_search', 'api_projects_export_download', 'api_projects_feed_read'] as $way) {
            self::assertStringContainsString(self::SECRET, $said[$way], $way);
        }
    }

    public function testStatusAndBriefAreGoneAndTheStatusIsWrittenAnew(): void
    {
        $before = \count($this->jobsOf(RefreshProjectStatusCommand::class));
        $this->shareProject($this->project, $this->ana, $this->ben);

        $this->em->clear();
        $project = static::getContainer()->get(ProjectRepository::class)->findByUuid($this->project->getUuid());
        self::assertNull($project?->getStatusText());
        self::assertSame('', static::getContainer()->get(ProjectBriefRepository::class)->current((int) $this->project->getId())['text'] ?? null);
        self::assertCount($before + 1, $this->jobsOf(RefreshProjectStatusCommand::class));
    }

    public function testASecondInvitationHidesNothingAgain(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->patchChat($this->ana, true);
        self::assertResponseIsSuccessful();

        $cem = $this->newPerson('Cem Yilmaz');
        $this->shareProject($this->project, $this->ana, $cem);

        self::assertStringContainsString(self::SECRET, $this->crawl($cem)['api_projects_items_list']);
    }

    public function testInvitingAgainAfterEverybodyLeftHidesTheChatsAgain(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->patchChat($this->ana, true);
        $this->shareProject($this->project, $this->ana, $this->ben, false);

        $cem = $this->newPerson('Cem Yilmaz');
        $this->shareProject($this->project, $this->ana, $cem);

        foreach ($this->crawl($cem) as $way => $said) {
            self::assertStringNotContainsString(self::SECRET, $said, $way);
        }
    }

    public function testTheFilesOfAPrivateChatOpenForNobodyElse(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->authenticateClient($this->client, $this->ben);

        foreach (['content', 'download', 'thumb', 'revisions'] as $way) {
            $this->client->request('GET', '/api/v1/files/'.$this->privateFile->getId().'/'.$way);
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404], $way);
        }
        $this->client->request('GET', '/api/v1/files/'.$this->visibleFile->getId().'/content');
        self::assertResponseIsSuccessful();
    }

    public function testAPrivateItemIsNotThereForTheOthers(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->authenticateClient($this->client, $this->ben);
        $item = '/api/v1/projects/'.$this->project->getUuid().'/items/'.$this->privateItem->getUuid();

        foreach ([['GET', $item, null], ['PATCH', $item, ['title' => 'Mine now']], ['GET', $item.'.ics', null], ['POST', $item.'/share', null]] as [$method, $url, $body]) {
            $this->send($method, $url, $body);
            self::assertResponseStatusCodeSame(404, $method.' '.$url);
        }
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/messages');
        self::assertResponseStatusCodeSame(404);
        $this->send('POST', '/api/v1/search', ['query' => self::SECRET]);
        self::assertStringNotContainsString('stripes', strtolower((string) $this->client->getResponse()->getContent()));
    }

    /** What the model is told in a chat of Ben, and in one of Ana that everybody reads. */
    public function testTheModelIsToldNothingThatItsReadersDoNotSee(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $scope = static::getContainer()->get(ProjectChatScope::class);
        $bens = $this->newChat($this->ben, $this->project);
        $shared = $this->newChat($this->ana, $this->project)->shareWithProject(true);
        $anas = $this->newChat($this->ana, $this->project);
        $this->em->flush();

        foreach (['Ben' => $bens, 'everybody' => $shared] as $who => $chat) {
            $context = $scope->forChat($chat);
            self::assertNotNull($context, $who);
            self::assertStringNotContainsString(self::SECRET, strtolower($context->overview), $who);
            self::assertStringContainsString('visible', strtolower($context->overview), $who);
            self::assertSame((int) $this->ana->getId(), $context->folder?->ownerId, $who);
            self::assertNotContains((int) $this->privateFile->getId(), $context->folder->fileIds ?? [0], $who);
            self::assertContains((int) $this->visibleFile->getId(), $context->folder->fileIds ?? [], $who);
        }
        self::assertStringContainsString(self::SECRET, strtolower((string) $scope->forChat($anas)?->overview));
    }

    public function testSharingTheChatShowsWhatItBrought(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->patchChat($this->ana, true);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->answer()['chat']['shared']);
        self::assertNotSame([], $this->jobsOf(RebuildProjectBriefCommand::class));

        $said = $this->crawl($this->ben);
        foreach (['api_projects_items_list', 'api_projects_sources_list', 'api_projects_chats_list', 'api_projects_search', 'api_projects_feed_read'] as $way) {
            self::assertStringContainsString(self::SECRET, $said[$way], $way);
        }
        $this->client->request('GET', '/api/v1/files/'.$this->privateFile->getId().'/content');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/messages');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('stripes', (string) $this->client->getResponse()->getContent());

        $this->patchChat($this->ana, false);
        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/messages');
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString(self::SECRET, $this->crawl($this->ben)['api_projects_items_list'], 'What is on the board by then stays there.');
    }

    public function testShowingOneItemLeavesItsChatPrivate(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->em->refresh($this->privateItem);
        $this->authenticateClient($this->client, $this->ana);
        $this->send('POST', '/api/v1/projects/'.$this->project->getUuid().'/items/'.$this->privateItem->getUuid().'/share');
        self::assertResponseIsSuccessful();
        self::assertSame('project', $this->answer()['item']['visibility']);

        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('GET', '/api/v1/projects/'.$this->project->getUuid().'/items/'.$this->privateItem->getUuid());
        self::assertResponseIsSuccessful();
        self::assertSame('Zebra tasting', $this->answer()['item']['title']);
        self::assertNull($this->answer()['item']['sourceChat'], 'The title of a private chat is not named.');
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId());
        self::assertResponseStatusCodeSame(404);
    }

    /** The item of a private file that is shown to everybody: the page can say nothing instead of something wrong. */
    public function testAnItemSaysThatItsFileIsHiddenAndNamesNone(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $item = $this->item(ProjectItem::KIND_TASK, 'Taste it', ProjectItem::SOURCE_FILE, (int) $this->privateFile->getId());
        $item->setProposedChange(['fields' => ['title' => 'Taste it twice'], 'stage' => 1, 'messageId' => 1, 'fileId' => (int) $this->privateFile->getId()]);
        $pasted = $this->item(ProjectItem::KIND_TASK, 'Pasted', ProjectItem::SOURCE_FILE, null);
        $this->em->flush();
        $read = function (User $who, ProjectItem $item): array {
            $this->authenticateClient($this->client, $who);
            $this->client->request('GET', '/api/v1/projects/'.$this->project->getUuid().'/items/'.$item->getUuid());
            self::assertResponseIsSuccessful();
            $shape = $this->answer()['item'];

            return [$shape['sourceFileHidden'], $shape['proposedChangeFileHidden'], $shape['sourceFileGone'], $shape['proposedChangeFileGone'], $shape['sourceFile']['name'] ?? null, $shape['proposedChangeFile']['name'] ?? null];
        };

        self::assertSame([true, true, false, false, null, null], $read($this->ben, $item));
        self::assertSame([false, false, false, false, 'zebra-offer.txt', 'zebra-offer.txt'], $read($this->ana, $item));
        self::assertSame([false, false, false, false, null, null], $read($this->ben, $pasted), 'A text inside a chat is no hidden file.');
    }

    public function testNothingIsSharedInAProjectWithNobodyElse(): void
    {
        $this->patchChat($this->ana, true);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('project_not_shared', $this->answer()['code']);
        $this->send('POST', '/api/v1/projects/'.$this->project->getUuid().'/chats/share');
        self::assertResponseStatusCodeSame(422);
    }

    public function testEveryEarlierChatIsSharedAtOnceWhenTheOwnerSaysSo(): void
    {
        $this->newChat($this->ana, $this->project);
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->authenticateClient($this->client, $this->ana);
        $this->send('POST', '/api/v1/projects/'.$this->project->getUuid().'/chats/share');
        self::assertSame(2, $this->answer()['shared']);
        $this->send('POST', '/api/v1/projects/'.$this->project->getUuid().'/chats/share');
        self::assertSame(0, $this->answer()['shared']);

        self::assertStringContainsString(self::SECRET, $this->crawl($this->ben)['api_projects_items_list']);
    }

    /** Somebody else's shared chat can be written in, but only its author takes it back. */
    public function testOnlyTheAuthorSharesAChatOrTakesItBack(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->patchChat($this->ana, true);
        $this->patchChat($this->ben, false);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([(int) $this->chat->getId()], static::getContainer()->get(ProjectSharedChats::class)->idsFor((int) $this->ben->getId()));
    }

    /** A file that comes later is as open as the chat it came through. */
    public function testALaterFileFollowsItsChat(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $rows = static::getContainer()->get(ProjectFileRows::class);
        $ana = (int) $this->ana->getId();
        $file = fn (string $name, string $source = 'web_upload'): File => $this->newProjectFile($this->project, $name, $source, withRow: false);
        $openChat = $this->newChat($this->ana, $this->project)->shareWithProject(true);
        $this->em->flush();

        $private = $rows->record($this->project, $file('a.txt'), $ana, ProjectFile::ORIGIN_CHAT, $this->chat->getId());
        $open = $rows->record($this->project, $file('b.txt'), $ana, ProjectFile::ORIGIN_CHAT, $openChat->getId());
        $unknown = $rows->record($this->project, $file('c.txt'), $ana, ProjectFile::ORIGIN_MADE);
        $byHand = $rows->record($this->project, $file('d.txt', 'project_file'), $ana);

        self::assertSame(['private', 'project', 'private', 'project'], array_map(static fn (ProjectFile $row): string => $row->getVisibility(), [$private, $open, $unknown, $byHand]));
    }

    /** What moderation took out of sharing is not shared with a project either. */
    public function testAChatRemovedFromSharingStaysPrivate(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->em->persist(new ModerationBlock(ModerationBlock::CONTENT_TYPE_CHAT, (int) $this->chat->getId(), (int) $this->ana->getId(), null, 1, '20261230120000'));
        $this->em->flush();

        $this->patchChat($this->ana, true);
        self::assertResponseStatusCodeSame(422);
        $this->send('POST', '/api/v1/projects/'.$this->project->getUuid().'/chats/share');
        self::assertSame(0, $this->answer()['shared']);
    }

    /** The others hear of an item everybody sees, and nothing of the rest. */
    public function testLiveEventsNameNoPrivateItem(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $heard = [];
        $publisher = $this->createStub(RealtimePublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(static function (ChannelInterface $channel, string $type, array $data) use (&$heard): void {
            $heard[] = [$channel->name(), $data['itemUuid'], $data['messageId']];
        });
        $container = static::getContainer();
        $live = new ProjectLive(new ProjectItemNotifier($publisher, new NullLogger()), $container->get(ProjectStatusNotifier::class), $container->get(ProjectItemRepository::class), $container->get(ProjectMembers::class));
        $change = static fn (ProjectItem $item): array => ['action' => 'created', 'stage' => 0, 'item' => $item->getUuid(), 'kind' => $item->getKind()];

        $live->wrote($this->project, (int) $this->ana->getId(), 77, [$change($this->privateItem), $change($this->visibleDate)]);

        $ana = 'user:'.$this->ana->getId();
        self::assertSame([
            [$ana, $this->privateItem->getUuid(), 77],
            [$ana, $this->visibleDate->getUuid(), 77],
            ['user:'.$this->ben->getId(), $this->visibleDate->getUuid(), null],
        ], $heard);
    }

    /**
     * Every way out of the project that is read, by route.
     *
     * @return array<string, string> what each answers, in lower case
     */
    private function crawl(User $reader): array
    {
        $this->authenticateClient($this->client, $reader);
        $token = ProjectFeedToken::create();
        static::getContainer()->get(ProjectMemberFeedRepository::class)->put((int) $this->project->getId(), (int) $reader->getId(), ProjectFeedToken::hash($token), '', null, new \DateTimeImmutable(), true);
        $values = ['{uuid}' => $this->project->getUuid(), '{itemId}' => $this->visibleDate->getUuid(), '{token}' => $token];
        $router = static::getContainer()->get(RouterInterface::class);
        \assert($router instanceof RouterInterface);
        $said = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (!str_starts_with($route->getPath(), '/api/v1/projects') || !\in_array('GET', $route->getMethods(), true)) {
                continue;
            }
            $url = strtr($route->getPath(), $values);
            self::assertStringNotContainsString('{', $url, 'A new way out of a project: say here how to read it ('.$name.').');
            $url .= match ($name) {
                'api_projects_search' => '?q=ze',
                'api_projects_board_changes' => '?messageIds='.$this->messageId,
                default => '',
            };
            if ('api_projects_search' === $name) {
                $said[$name] = $this->read($url).$this->read(str_replace('q=ze', 'q=visible', $url)).$this->read(str_replace('q=ze', 'q=zebra', $url));
                // Both answers repeat what was asked for.
                $said[$name] = str_replace(['"query":"zebra"', '"query":"visible"'], '', $said[$name]);
                continue;
            }
            $said[$name] = $this->read($url);
        }
        self::assertNotSame([], $said);

        return $said;
    }

    private function read(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $response = $this->client->getResponse();
        $content = $response instanceof StreamedResponse ? $this->client->getInternalResponse()->getContent() : (string) $response->getContent();
        if (str_starts_with($content, 'PK')) {
            return strtolower($this->unzip($content));
        }

        return strtolower($content);
    }

    /** The names and texts of everything in the archive. */
    private function unzip(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'project-export');
        file_put_contents($path, $content);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $all = '';
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $all .= $zip->getNameIndex($i)."\n".$zip->getFromIndex($i)."\n";
        }
        $zip->close();
        unlink($path);

        return $all;
    }

    /** What stands in a project a person has worked in alone. */
    private function workAlone(): void
    {
        $projectId = (int) $this->project->getId();
        $anaId = (int) $this->ana->getId();
        $this->chat = $this->newChat($this->ana, $this->project)->setTitle('Zebra party');
        $question = $this->said($this->chat, 'The zebra has stripes.');
        $this->messageId = (int) $question->getId();
        $answer = $this->said($this->chat, 'Zebra it is.', null, 'OUT', 50);

        $this->visibleFile = $this->newProjectFile($this->project, 'visible-offer.txt', text: 'Visible price list');
        $this->onDisk($this->visibleFile);
        $this->privateFile = $this->newProjectFile($this->project, 'zebra-offer.txt', 'web_upload', text: 'Zebra price list', withRow: false);
        $this->onDisk($this->privateFile);
        $question->addFile($this->privateFile);
        $this->em->persist(new ProjectFile((int) $this->privateFile->getId(), $projectId, ProjectFile::ORIGIN_CHAT, $anaId));
        // One that joined before rows were kept, one the AI made, and a mail with a picture in it.
        $question->addFile($this->newProjectFile($this->project, 'zebra-old.txt', 'web_upload', withRow: false));
        $question->addFile($this->newProjectFile($this->project, 'zebra-upload.txt', 'web_upload'));
        $made = $this->newProjectFile($this->project, 'zebra-made.txt', 'generated', withRow: false);
        $made->setMessageId((int) $answer->getId());
        $this->em->persist(new ProjectFile((int) $made->getId(), $projectId, ProjectFile::ORIGIN_MADE, $anaId));
        $mail = $this->newProjectFile($this->project, 'zebra.eml', 'web_upload', type: 'eml', withRow: false);
        $question->addFile($mail);
        $this->em->persist(new ProjectFile((int) $mail->getId(), $projectId, ProjectFile::ORIGIN_CHAT, $anaId));
        $this->em->flush();
        $inner = $this->newProjectFile($this->project, 'zebra-inner.eml', MailFileIntake::SOURCE, (string) $mail->getId(), 'eml');
        $picture = $this->newProjectFile($this->project, 'zebra-picture.txt', MailFileIntake::SOURCE, (string) $inner->getId());

        $this->visibleDate = $this->item(ProjectItem::KIND_DATE, 'Visible tasting', ProjectItem::SOURCE_MANUAL, null);
        $this->privateItem = $this->item(ProjectItem::KIND_DATE, 'Zebra tasting', ProjectItem::SOURCE_MESSAGE, $this->messageId);
        $this->item(ProjectItem::KIND_NOTE, 'Zebra note', ProjectItem::SOURCE_MESSAGE, $this->messageId);
        $this->item(ProjectItem::KIND_NOTE, 'Visible note', ProjectItem::SOURCE_MANUAL, null);
        $this->item(ProjectItem::KIND_TASK, 'Zebra task', ProjectItem::SOURCE_FILE, (int) $picture->getId());
        $this->item(ProjectItem::KIND_TASK, 'Visible task', ProjectItem::SOURCE_FILE, (int) $this->visibleFile->getId());
        $this->item(ProjectItem::KIND_COST, 'Zebra cost', ProjectItem::SOURCE_FILE, null);
        // By hand, then changed by the chat: the change says what the chat said.
        $changed = $this->item(ProjectItem::KIND_TASK, 'Zebra by hand', ProjectItem::SOURCE_MANUAL, null);
        $log = new ProjectItemLog($projectId, (int) $changed->getId(), ProjectItemLog::ACTION_UPDATED, ['title' => 'By hand'], $anaId, 1);
        $log->setMessageId((int) $answer->getId());
        $this->em->persist($log);
        // By hand, with a change that still waits.
        $this->item(ProjectItem::KIND_TASK, 'Visible question', ProjectItem::SOURCE_MANUAL, null)
            ->setProposedChange(['fields' => ['title' => 'Zebra answer'], 'messageId' => $this->messageId, 'stage' => 1]);
        $this->project->writeStatus('The zebra comes on Monday.', new \DateTimeImmutable());
        $this->em->flush();
        static::getContainer()->get(ProjectBriefRepository::class)->replaceAll($projectId, 'Zebra party for ten people', time());
    }

    private function item(string $kind, string $title, string $source, ?int $sourceId): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $this->project->getId(), $kind, ProjectItem::STATE_OPEN, $title, $source, (int) $this->ana->getId());
        if (null !== $sourceId) {
            $item->setSourceId($sourceId);
        }
        if (ProjectItem::KIND_DATE === $kind) {
            $item->setStartAt(new \DateTimeImmutable('+10 days 17:00', new \DateTimeZone('UTC')));
        }
        $this->em->persist($item);
        $this->em->flush();
        $log = new ProjectItemLog((int) $this->project->getId(), (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, (int) $this->ana->getId());
        $log->setMessageId(ProjectItem::SOURCE_MESSAGE === $source ? $sourceId : null);
        $this->em->persist($log);
        $this->em->flush();

        return $item;
    }

    private function onDisk(File $file): void
    {
        $directory = (string) static::getContainer()->getParameter('kernel.project_dir').'/var/uploads';
        $path = 'shared-project-test/'.$file->getId().'.txt';
        if (!is_dir($directory.'/shared-project-test')) {
            mkdir($directory.'/shared-project-test', 0o777, true);
        }
        file_put_contents($directory.'/'.$path, $file->getFileText());
        $file->setFilePath($path);
        $this->em->flush();
    }

    private function patchChat(User $who, bool $shared): void
    {
        $this->authenticateClient($this->client, $who);
        $this->send('PATCH', '/api/v1/projects/'.$this->project->getUuid().'/chats/'.$this->chat->getId(), ['sharedWithProject' => $shared]);
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $url, ?array $body = null): void
    {
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /**
     * @param class-string $class
     *
     * @return list<object>
     */
    private function jobsOf(string $class): array
    {
        return $this->jobs($class);
    }
}
