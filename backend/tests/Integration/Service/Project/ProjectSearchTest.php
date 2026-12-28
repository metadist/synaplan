<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatRunConversationSearch;
use App\Service\Chat\Loop\ChatRunProjectChats;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectTurnContext;
use App\Service\Project\Search\ProjectSearch;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The search of a project against the real database (PJ34): a person finds
 * their own chats and the shared ones, and nothing of a member's private
 * chat, by any way in. The lookup of an answer follows the same rule.
 */
final class ProjectSearchTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private User $owner;
    private User $member;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->newUser('search-owner');
        $this->member = $this->newUser('search-member');
        $this->project = $this->newProject($this->owner);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testAMembersPrivateChatIsNeverFound(): void
    {
        $private = $this->chat($this->member, 'Tiles for the surprise');
        $secret = $this->message($private, 'IN', 'The tiles are a surprise for the owner.');
        $mine = $this->message($this->chat($this->owner, 'Bathroom'), 'IN', 'Which tiles fit?');

        $found = $this->search('tiles');

        self::assertSame([$mine->getId()], array_column($found['messages'], 'id'));
        self::assertSame([], $found['chats'], 'nor by its title');
        self::assertStringNotContainsString('surprise', (string) json_encode($found));
        self::assertSame([$secret->getId()], array_column($this->search('tiles', $this->member)['messages'], 'id'), 'and the member finds only their own');
        self::assertSame([], $this->search('surprise')['messages'], 'a word that only the private chat contains');
    }

    public function testASharedChatOfAMemberIsFound(): void
    {
        $shared = $this->chat($this->member, 'Tiles and grout', shared: true);
        $hit = $this->message($shared, 'OUT', 'The grey tiles are in stock.');

        $found = $this->search('tiles');

        self::assertSame([$hit->getId()], array_column($found['messages'], 'id'));
        self::assertSame($shared->getId(), $found['messages'][0]['chatId']);
        self::assertSame('Tiles and grout', $found['messages'][0]['chatTitle']);
        self::assertSame('assistant', $found['messages'][0]['from']);
        $this->message($shared, 'IN', 'Which tiles?');
        self::assertSame('member', $this->search('tiles')['messages'][0]['from']);
        self::assertSame('me', $this->search('tiles', $this->member)['messages'][0]['from']);
        self::assertSame([$shared->getId()], array_column($found['chats'], 'id'));
    }

    public function testWhoWroteAMessageIsItsAuthorNotTheAccountOfItsChat(): void
    {
        $shared = $this->chat($this->member, 'Tiles and grout', shared: true);
        $this->message($shared, 'IN', 'Which tiles?')->setAuthorId((int) $this->owner->getId());
        $this->em->flush();

        self::assertSame('me', $this->search('tiles')['messages'][0]['from'], 'the owner wrote it, into the chat of the member');
        self::assertSame('member', $this->search('tiles', $this->member)['messages'][0]['from']);
    }

    public function testOtherProjectsPlainChatsAndHiddenRowsStayOut(): void
    {
        $other = $this->newProject($this->owner, 'Garden');
        $this->message($this->chat($this->owner, 'Tiles', $other), 'IN', 'tiles for the terrace');
        $this->message($this->newChat($this->owner), 'IN', 'tiles outside of any project');
        $hidden = $this->message($this->chat($this->owner, 'Bathroom'), 'IN', 'tiles, please continue');
        $hidden->setStatus(Message::STATUS_HIDDEN);
        $this->em->flush();

        $found = $this->search('tiles');

        self::assertSame([], $found['messages']);
        self::assertSame([], $found['chats']);
    }

    public function testAWholeQuestionFindsThePlaceAndCommonWordsDoNotBuryIt(): void
    {
        $chat = $this->chat($this->owner, 'Bad');
        $place = $this->message($chat, 'IN', 'Die **Fliesen** kommen von Müller & Söhne.');
        for ($i = 0; $i < 25; ++$i) {
            $this->message($chat, 'OUT', 'Wir haben über die Farbe gesprochen, Runde '.$i);
        }

        $found = $this->search('Wo haben wir über die Fliesen gesprochen?');

        self::assertSame([$place->getId()], array_column($found['messages'], 'id'));
        self::assertSame(
            [['text' => 'Die ', 'match' => false], ['text' => 'Fliesen', 'match' => true], ['text' => ' kommen von Müller & Söhne.', 'match' => false]],
            $found['messages'][0]['passage'],
        );
        self::assertSame([$place->getId()], array_column($this->search('muller sohne')['messages'], 'id'), 'accents do not matter');
        self::assertSame([], $this->search('100%')['messages'], 'a percent sign is no wildcard');
    }

    public function testEveryHitIsReachedPageByPage(): void
    {
        $chat = $this->chat($this->owner, 'Bath');
        $ids = [];
        for ($i = 0; $i < 45; ++$i) {
            $ids[] = $this->message($chat, 'IN', 'tiles number '.$i)->getId();
        }

        $seen = [];
        $offset = 0;
        for ($page = 0; $page < 3; ++$page) {
            self::assertNotNull($offset);
            $found = $this->search('tiles', offset: $offset);
            array_push($seen, ...array_column($found['messages'], 'id'));
            $offset = $found['next'];
        }

        self::assertNull($offset);
        self::assertSame(array_reverse($ids), $seen, 'every one once, the newest first');
    }

    public function testWhatAnAnswerOnlyThoughtIsNotFound(): void
    {
        $chat = $this->chat($this->owner, 'Bath');
        $this->message($chat, 'OUT', '<think>maybe marble</think>Take the tiles.');

        self::assertSame([], $this->search('marble')['messages']);
        self::assertCount(1, $this->search('tiles')['messages']);
        self::assertStringNotContainsString('marble', (string) json_encode($this->search('tiles')));
    }

    public function testFilesAreFoundByNameAndNothingWithoutWords(): void
    {
        $file = $this->newProjectFile($this->project, 'Angebot Fliesen.pdf', text: 'Grout');

        self::assertSame([$file->getId()], array_column($this->search('fliesen')['files'], 'id'));
        self::assertSame([], $this->search('grout')['files'], 'the contents are not searched');
        self::assertSame(['chats' => [], 'messages' => [], 'next' => null, 'items' => [], 'files' => []], $this->search(' ?! '));
    }

    public function testItemsAreFoundWithoutThePrivateOnesOfAMemberAndTheDroppedOnes(): void
    {
        $task = $this->item($this->owner, 'Order tiles', ProjectItem::STATE_DONE);
        $detail = $this->item($this->owner, 'Call the shop');
        $detail->setDetail('Ask for the grey tiles.');
        $proposal = $this->item($this->owner, 'Tiles arrive', ProjectItem::STATE_PROPOSED);
        $this->item($this->owner, 'Dropped tiles', ProjectItem::STATE_DROPPED);
        $this->item($this->member, 'Secret tiles')->setVisibility(ProjectItem::VISIBILITY_PRIVATE);
        $this->em->flush();
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, ProjectsConfig::BOARD_ENABLED, '1');

        $items = array_column($this->search('tiles')['items'], null, 'id');

        self::assertEqualsCanonicalizing([$task->getUuid(), $detail->getUuid(), $proposal->getUuid()], array_keys($items));
        self::assertSame(ProjectItem::STATE_PROPOSED, $items[$proposal->getUuid()]['state']);
        self::assertNull($items[$task->getUuid()]['detail']);
        self::assertSame('Ask for the grey tiles.', implode('', array_column($items[$detail->getUuid()]['detail'], 'text')));
    }

    public function testAnItemIsFoundByItsPlace(): void
    {
        $date = $this->item($this->owner, 'Handover');
        $date->setPlace('Harbour Street 4');
        $this->em->flush();
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, ProjectsConfig::BOARD_ENABLED, '1');

        $items = $this->search('harbour')['items'];

        self::assertSame([$date->getUuid()], array_column($items, 'id'));
        self::assertSame('Harbour Street 4', implode('', array_column($items[0]['detail'], 'text')));
    }

    public function testWithTheBoardOffNoItemIsFound(): void
    {
        $this->item($this->owner, 'Order tiles');
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', '0'));

        self::assertSame([], $this->search('tiles')['items']);
    }

    public function testTheLookupOfAnAnswerSearchesTheProjectAndNamesTheChat(): void
    {
        $here = $this->chat($this->owner, 'Here');
        $earlier = $this->message($this->chat($this->owner, 'Bathroom "plan"'), 'IN', 'The tiles cost 48 euros.');
        $theirs = $this->message($this->chat($this->member, 'Private'), 'IN', 'The tiles are a surprise.');
        $question = $this->message($here, 'IN', 'What did we say about the tiles?');

        $result = $this->lookup($here, ['query' => 'tiles'], [(int) $question->getId()]);

        self::assertFalse($result->failed);
        self::assertStringContainsString('message '.$earlier->getId().' · chat "', $result->text);
        self::assertStringContainsString('The tiles cost 48 euros.', $result->text);
        self::assertStringNotContainsString('surprise', $result->text);
        self::assertStringNotContainsString('message '.$question->getId().' ', $result->text, 'the question itself is no answer');

        self::assertStringContainsString('48 euros', $this->lookup($here, ['around' => $earlier->getId()])->text);
        $denied = $this->lookup($here, ['around' => $theirs->getId()]);
        self::assertTrue($denied->failed);
        self::assertSame(ChatRunProjectChats::NOT_IN_PROJECT, $denied->text);
    }

    public function testAnAnswerInASharedChatDrawsOnSharedChatsOnly(): void
    {
        $here = $this->chat($this->owner, 'Here', shared: true);
        $private = $this->message($this->chat($this->owner, 'My notes'), 'IN', 'The tiles are too expensive for me.');
        $this->message($this->chat($this->member, 'Shop', shared: true), 'IN', 'The tiles are in stock.');

        $result = $this->lookup($here, ['query' => 'tiles']);

        self::assertStringContainsString('in stock', $result->text);
        self::assertStringNotContainsString('expensive', $result->text);
        self::assertTrue($this->lookup($here, ['around' => $private->getId()])->failed);
    }

    public function testTheLookupPagesThroughEveryHitAndNamesAMissingWord(): void
    {
        $here = $this->chat($this->owner, 'Here');
        for ($i = 0; $i < 10; ++$i) {
            $this->message($here, 'IN', 'tiles number '.$i);
        }

        $first = $this->lookup($here, ['query' => 'tiles marble'])->text;
        $second = $this->lookup($here, ['query' => 'tiles marble', 'page' => 2])->text;

        self::assertStringContainsString('call again with page 2', $first);
        self::assertStringContainsString('No message at all contains: marble.', $first);
        self::assertStringContainsString('tiles number 0', $second);
        self::assertStringNotContainsString('call again', $second);
        self::assertSame(ChatRunProjectChats::NO_MORE, $this->lookup($here, ['query' => 'tiles', 'page' => 3])->text);
        self::assertSame(ChatRunProjectChats::NOTHING, $this->lookup($here, ['query' => 'marble'])->text);
    }

    /** @return array<string, mixed> */
    private function search(string $query, ?User $viewer = null, int $offset = 0): array
    {
        return static::getContainer()->get(ProjectSearch::class)->search($this->project, $viewer ?? $this->owner, $query, $offset);
    }

    /**
     * @param array<string, mixed> $args
     * @param list<int>            $except
     */
    private function lookup(Chat $chat, array $args, array $except = []): ChatToolResult
    {
        $context = new ProjectTurnContext($this->project->getGroupKey(), 'Kitchen', null, projectId: (int) $this->project->getId());

        return static::getContainer()->get(ChatRunConversationSearch::class)->run(new ChatRunScope($this->owner, $chat, $context), $args, $except);
    }

    private function chat(User $owner, string $title, ?Project $project = null, bool $shared = false): Chat
    {
        $chat = $this->newChat($owner, $project ?? $this->project);
        $chat->setTitle($title);
        $this->em->flush();
        if ($shared) {
            $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BPROJECTSHARED = 1 WHERE BID = '.(int) $chat->getId());
            $this->em->refresh($chat);
        }

        return $chat;
    }

    private function item(User $author, string $title, string $state = ProjectItem::STATE_OPEN): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $this->project->getId(), ProjectItem::KIND_TASK, $state, $title, ProjectItem::SOURCE_MANUAL, (int) $author->getId());
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }

    private function message(Chat $chat, string $direction, string $text): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setChatId($chat->getId())
            ->setText($text)
            ->setDirection($direction)
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setDateTime(date('Y-m-d H:i:s'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
