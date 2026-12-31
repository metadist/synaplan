<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Chat;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Chat\ChatDeletionService;
use App\Service\Chat\EmptyChatTidying;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\ProjectService;
use App\Service\Widget\DeletedWidgetCleanup;
use App\Service\Widget\VisitorChatDeletion;
use App\Service\Widget\WidgetDeletion;
use App\Service\Widget\WidgetTestSessionCleanup;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A chat is deleted, whichever way, and no text column of any table holds a
 * word of it. Every table that goes with a chat gets a row with one word in
 * all of its text columns, so a column that is added later is asked too. A
 * second chat of the same person keeps every row as it was.
 */
final class ChatErasureLeavesNothingTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    private EntityManagerInterface $em;
    private Connection $db;
    private User $owner;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->owner = $this->newUser('chat-erasure');
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testEveryTableThatGoesWithAChatIsTried(): void
    {
        $covered = array_diff($this->coveredTables(), [ChatTables::CHATS]);
        $tried = array_keys($this->rowsOf(1, 2, 'word', false));
        sort($covered);
        sort($tried);

        self::assertSame($covered, $tried, 'A table that goes with a chat needs a row in rowsOf(), or nobody sees whether it really goes.');
    }

    /**
     * @param \Closure(self): array{Chat, \Closure(): void} $path makes the chat, and says how it is deleted
     */
    #[DataProvider('paths')]
    public function testNothingOfTheChatIsLeft(\Closure $path, bool $isEmpty = false, bool $deletesTheAccount = false): void
    {
        [$chat, $delete] = $path($this);
        $gone = $this->word();
        $this->fill($chat, $gone, $isEmpty);
        $kept = $this->word();
        $this->fill($this->chat($deletesTheAccount ? $this->newUser('chat-erasure-other') : $this->owner), $kept, $isEmpty);
        $before = $this->rowsWith($kept);
        self::assertSame($this->filledTables($gone, $isEmpty), $this->tablesWith($gone), 'Every table is tried with the word.');

        $delete();

        self::assertSame([], array_keys($this->rowsWith($gone)), 'These columns still hold what was said in the deleted chat.');
        self::assertSame($before, $this->rowsWith($kept), 'Another chat keeps everything.');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BCHATID IS NULL'), 'No message lost its chat instead of being deleted.');
    }

    /**
     * @return iterable<string, array{0: \Closure(self): array{Chat, \Closure(): void}, 1?: bool, 2?: bool}>
     */
    public static function paths(): iterable
    {
        yield 'in the chat list' => [static function (self $test): array {
            $chat = $test->chat($test->owner);

            return [$chat, fn () => self::assertTrue($test->service(ChatDeletionService::class)->deleteOwnedChat((int) $test->owner->getId(), $chat))];
        }];
        yield 'in the chat list, a chat of a visitor' => [static function (self $test): array {
            [, $chat] = $test->visitorChat('sess_list');

            return [$chat, fn () => $test->service(VisitorChatDeletion::class)->deleteChat((int) $test->owner->getId(), $chat)];
        }];
        yield 'an empty chat the app tidies away' => [static function (self $test): array {
            $chat = $test->chat($test->owner);

            return [$chat, fn () => self::assertTrue($test->service(EmptyChatTidying::class)->deleteIfEmpty((int) $test->owner->getId(), $chat))];
        }, true];
        yield 'with its project' => [static function (self $test): array {
            $project = $test->newProject($test->owner);
            $chat = $test->chat($test->owner)->setProjectId((int) $project->getId());
            $test->em->flush();

            return [$chat, fn () => $test->service(ProjectService::class)->delete($project, ProjectService::CHATS_DELETE)];
        }];
        yield 'in the inbox of a widget' => [static function (self $test): array {
            [$widget, $chat] = $test->visitorChat('sess_inbox');

            return [$chat, fn () => self::assertSame(1, $test->service(VisitorChatDeletion::class)->delete($widget, ['sess_inbox']))];
        }];
        yield 'with a widget test that is closed' => [static function (self $test): array {
            [$widget, $chat] = $test->visitorChat('test_sess_closed');

            return [$chat, fn () => self::assertTrue($test->service(WidgetTestSessionCleanup::class)->end($widget->getWidgetId(), 'sess_closed'))];
        }];
        yield 'with its widget' => [static function (self $test): array {
            [$widget, $chat] = $test->visitorChat('sess_widget');

            return [$chat, function () use ($test, $widget): void {
                $widgetId = $widget->getWidgetId();
                $test->service(WidgetDeletion::class)->delete($widget);
                self::assertSame(1, $test->service(DeletedWidgetCleanup::class)->ofWidget($widgetId, 0, time() + 60)->sessions);
            }];
        }];
        yield 'with the account' => [static function (self $test): array {
            return [$test->chat($test->owner), fn () => $test->service(UserDeletionService::class)->deleteUser($test->owner)];
        }, false, true];
    }

    private function word(): string
    {
        return 'gone'.bin2hex(random_bytes(4));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        return static::getContainer()->get($class);
    }

    private function chat(User $owner, string $source = 'web'): Chat
    {
        $chat = (new Chat())->setUserId((int) $owner->getId())->setTitle('New Chat')->setSource($source);
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    /**
     * @return array{Widget, Chat}
     */
    private function visitorChat(string $sessionId): array
    {
        $widget = (new Widget())
            ->setOwnerId((int) $this->owner->getId())
            ->setOwner($this->owner)
            ->setName('Shop')
            ->setTaskPromptTopic('general')
            ->setConfig([]);
        $chat = $this->chat($this->owner, 'widget');
        $this->em->persist($widget);
        $this->em->persist((new WidgetSession())
            ->setWidgetId($widget->getWidgetId())
            ->setSessionId($sessionId)
            ->setChatId((int) $chat->getId())
            ->setLastMessage(time())
            ->setCreated(time()));
        $this->em->flush();

        return [$widget, $chat];
    }

    /**
     * One row in every table that goes with a chat.
     */
    private function fill(Chat $chat, string $word, bool $isEmpty): void
    {
        $chatId = (int) $chat->getId();
        // An empty chat is tidied away only while nobody has named or shared it.
        $this->db->update('BCHATS', ['BTAGS' => json_encode([$word], \JSON_THROW_ON_ERROR)] + ($isEmpty ? [] : ['BTITLE' => $word]), ['BID' => $chatId]);
        foreach ($this->rowsOf($chatId, $chat->getUserId(), $word, $isEmpty) as $table => $row) {
            if (null !== $row) {
                $this->insert($table, $row(), $word);
            }
        }
    }

    /**
     * @return list<string> the tables fill() writes the word into
     */
    private function filledTables(string $word, bool $isEmpty): array
    {
        $tables = array_keys(array_filter($this->rowsOf(1, 1, $word, $isEmpty)));
        // An attachment is two ids, see ChatErasureOutsideTheDatabaseTest.
        $tables = array_diff([ChatTables::CHATS, ...$tables], ['BMESSAGE_FILE_ATTACHMENTS']);
        sort($tables);

        return $tables;
    }

    /**
     * How a row of each table hangs on the chat. The columns that are not
     * named here get the word, or a value that means nothing. An approval and
     * the session of a visitor stay as rows: of those the tool, how it ended,
     * and the ids of widget and visitor are named, because they may stay too.
     *
     * @return array<string, (\Closure(): array<string, int|string>)|null> null: an empty chat has none
     */
    private function rowsOf(int $chatId, int $ownerId, string $word, bool $isEmpty): array
    {
        $runId = strtoupper(substr(hash('sha256', $word), 0, 26));
        $messageId = fn (): int => (int) $this->db->fetchOne('SELECT MAX(BID) FROM BMESSAGES WHERE BCHATID = ?', [$chatId]);
        $onMessage = static fn (): array => ['BMESSAGEID' => $messageId()];

        return [
            'BMESSAGES' => $isEmpty ? null : static fn (): array => ['BUSERID' => $ownerId, 'BCHATID' => $chatId, 'BDIRECT' => 'IN', 'BSTATUS' => 'complete', 'BUNIXTIMES' => time()],
            'BMESSAGEMETA' => $isEmpty ? null : $onMessage,
            'BMESSAGE_TASKS' => $isEmpty ? null : $onMessage,
            'BSEARCHRESULTS' => $isEmpty ? null : $onMessage,
            'BMESSAGE_FILE_ATTACHMENTS' => $isEmpty ? null : function () use ($messageId, $onMessage, $ownerId): array {
                $this->insert('BFILES', ['BUSERID' => $ownerId, 'BMESSAGEID' => $messageId(), 'BSTATUS' => 'extracted', 'BFILENAME' => 'plan.pdf'], '');

                return ['BFILEID' => (int) $this->db->lastInsertId()] + $onMessage();
            },
            'BCHATSUMMARIES' => static fn (): array => ['BCHATID' => $chatId, 'BUSERID' => $ownerId],
            'BRUNS' => static fn (): array => ['BCHATID' => $chatId, 'BUSERID' => $ownerId, 'BKIND' => 'chat', 'BUUID' => $runId, 'BSTATUS' => 'completed'],
            'BRUNSTEPS' => static fn (): array => ['BRUNID' => $runId],
            'BSHARES' => $isEmpty ? null : static fn (): array => ['BRESOURCEKIND' => 'conversation', 'BRESOURCEID' => (string) $chatId, 'BSUBJECTTYPE' => 'user', 'BSUBJECTID' => 1],
            'BAPPROVALS' => static fn (): array => ['BOWNERID' => $ownerId, 'BREQUESTEDBY' => $isEmpty ? 'chat_run:'.$runId : 'chat:'.$messageId(), 'BTOOL' => 'custom:mail', 'BSIDEEFFECT' => 'external', 'BSTATUS' => 'executed', 'BRESULTREF' => 'http_200'],
            'BDESKTOPJOBS' => static fn (): array => ['BOWNERID' => $ownerId, 'BCHATID' => $chatId, 'BSTATUS' => 'succeeded'],
            'BMESSAGEDIGESTS' => $isEmpty ? null : static fn (): array => ['BID' => $chatId, 'BUSERID' => $ownerId, 'BCHATID' => $chatId, 'BMESSAGEID' => $messageId(), 'BCHANNEL' => 'web'],
            'BWIDGET_SESSIONS' => function () use ($chatId): array {
                // The visitor's own session, when there is one: a second one would keep the chat.
                $session = $this->db->fetchAssociative('SELECT BID, BWIDGETID, BSESSIONID, BLASTMESSAGE, BCREATED FROM BWIDGET_SESSIONS WHERE BCHATID = ?', [$chatId]);
                $this->db->delete('BWIDGET_SESSIONS', ['BCHATID' => $chatId]);

                return (false !== $session ? $session : ['BWIDGETID' => 'wdg_deleted', 'BSESSIONID' => 'sess_'.$chatId]) + ['BCHATID' => $chatId];
            },
            'BSEARCHINDEX' => static fn (): array => ['BUSERID' => $ownerId, 'BKIND' => 'chat', 'BREFID' => (string) $chatId],
        ];
    }

    /**
     * @param array<string, int|string> $row
     */
    private function insert(string $table, array $row, string $word): void
    {
        foreach ($this->db->fetchAllAssociative(
            'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH AS LENGTH, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        ) as $column) {
            $name = (string) $column['COLUMN_NAME'];
            if (isset($row[$name]) || str_contains((string) $column['EXTRA'], 'auto_increment')) {
                continue;
            }
            $isText = \in_array($column['DATA_TYPE'], self::TEXT_TYPES, true);
            if ($isText && (int) $column['LENGTH'] >= \strlen($word)) {
                // A list with the word is a text and JSON at once.
                $row[$name] = 'longtext' === $column['DATA_TYPE'] ? json_encode([$word], \JSON_THROW_ON_ERROR) : $word;
            } elseif ('YES' !== $column['IS_NULLABLE'] && null === $column['COLUMN_DEFAULT']) {
                $row[$name] = $isText ? '' : ('datetime' === $column['DATA_TYPE'] ? '2026-01-01 00:00:00' : 0);
            }
        }
        $this->db->insert($table, $row);
    }

    /**
     * @return array<string, list<array<string, mixed>>> the rows that hold the word, by `table.column`
     */
    private function rowsWith(string $word): array
    {
        $found = [];
        foreach ($this->db->fetchAllNumeric(
            'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS JOIN information_schema.TABLES USING (TABLE_SCHEMA, TABLE_NAME)'
            ." WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND DATA_TYPE IN ('".implode("', '", self::TEXT_TYPES)."') ORDER BY TABLE_NAME, COLUMN_NAME",
        ) as [$table, $column]) {
            $rows = $this->db->fetchAllAssociative(sprintf('SELECT * FROM `%s` WHERE `%s` LIKE ?', $table, $column), ['%'.$word.'%']);
            if ([] !== $rows) {
                $found[$table.'.'.$column] = $rows;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function tablesWith(string $word): array
    {
        $tables = array_unique(array_map(static fn (string $column): string => (string) strstr($column, '.', true), array_keys($this->rowsWith($word))));
        sort($tables);

        return $tables;
    }

    /**
     * @return list<string>
     */
    private function coveredTables(): array
    {
        return ChatTables::covered(static::getContainer());
    }
}
