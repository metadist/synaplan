<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Project\ProjectsConfig;
use App\Service\SmartSearch\Index\SearchIndexer;
use App\Service\SmartSearch\Index\Source\ChatDocumentSource;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Gate G38 for a project chat several people write in: every route that can
 * name a chat, a message, a file, a run or a project is called with the
 * numbers of what belongs to Ana, as seven people. A route that is added
 * later is called as well, without a change here.
 *
 * One number names everything at once: a chat, its first message, the file in
 * it and a call that waits for a yes. So a route that takes a number for
 * something else than expected is tried too. There are three such numbers of
 * Ana: what is only hers, another chat of the same project, and the chat she
 * shares. What is only hers has one word in it, the shared chat another one.
 *
 * Each request is taken back to a savepoint, after a look at the rows that
 * belong to Ana. A transaction around it would be seen by the request: a chat
 * is only deleted outside of one.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatEveryRouteTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    /** Stands in what is only Ana's: nobody else ever reads it. */
    private const PRIVATE_WORD = 'zqprivate';

    /** Stands in the chat she shares: for those who may read it. */
    private const SHARED_WORD = 'zqshared';

    /** Stands in both. The searches ask for it, so that an answer that repeats the question shows neither. */
    private const SEARCHED_WORD = 'walnut';

    /** What Ana's own answers cost, in tokens and in money, and what the AI thought before them: nobody else ever reads it, not in the shared chat either. */
    private const HER_AMOUNTS = ['987654321', '0.424242', 'zqthoughtofana'];

    /** The same of Ben's answer in the shared chat: Ana does not read it, and it is her chat. */
    private const HIS_AMOUNTS = ['876543219', '0.535353', 'zqthoughtofben'];

    private const PLACES = [
        '/api/v1/approvals', '/api/v1/chats', '/api/v1/cloud/files', '/api/v1/desktop/jobs', '/api/v1/feedback', '/api/v1/files', '/api/v1/iam',
        '/api/v1/me/shared', '/api/v1/media-jobs', '/api/v1/messages', '/api/v1/moderation', '/api/v1/projects', '/api/v1/prompts', '/api/v1/rag',
        '/api/v1/research', '/api/v1/runs', '/api/v1/saved-prompts', '/api/v1/saved-tasks', '/api/v1/search', '/api/v1/shares', '/api/v1/summary',
        '/api/v1/usage', '/api/v1/user/', '/api/v1/vector-stats', '/api/v1/voice/live/sessions', '/api/v1/wopi', '/v1/assistants', '/v1/research',
    ];

    /** Ways in that take a stream, an upload or a service outside; the other tests of a shared chat go through them one by one. */
    private const ELSEWHERE = [
        '/api/v1/chats/shared', '/api/v1/messages/stream', '/api/v1/messages/send', '/api/v1/messages/enqueue', '/api/v1/messages/enhance',
        '/api/v1/messages/upload-file', '/api/v1/files/upload', '/api/v1/feedback/false-positive', '/api/v1/feedback/check-contradictions',
        '/api/v1/user/verify-phone',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;

    /** The first number of the next set of things, far above every number that is given out. */
    private int $next = 0;

    private int $private = 0;
    private int $neighbour = 0;
    private int $shared = 0;

    /** Somebody who may write in the shared chat: the one a request about sharing names. */
    private int $member = 0;

    /** @var array<int, string> the project a number stands for */
    private array $projects = [];

    /** @var array<int, string> the note a number stands for */
    private array $notes = [];

    /** @var list<string> what reads all rows that belong to Ana */
    private array $hers = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, 'PROJECTS', 'ENABLED', '1');
        foreach ([ToolsConfig::KEY_REGISTRY_ENABLED, ToolsConfig::KEY_APPROVALS_ENABLED] as $key) {
            $config->setValue(0, ToolsConfig::CONFIG_GROUP, $key, '1');
        }
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig($config, '', '1'));
        $this->switchSharing();
        $this->scriptTheModel();
        $this->next = 5_000_000 + max(array_map(
            fn (string $table): int => (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(BID), 0) FROM '.$table),
            ['BCHATS', 'BMESSAGES', 'BFILES', 'BAPPROVALS'],
        ));

        $this->ana = $this->newPerson('Ana Keller');
        $kitchen = $this->newProject($this->ana);
        $this->private = $this->thingsOf($this->ana, self::PRIVATE_WORD, null, $kitchen);
        $this->neighbour = $this->thingsOf($this->ana, self::PRIVATE_WORD, $kitchen, $kitchen);
        $this->shared = $this->thingsOf($this->ana, self::SHARED_WORD, $kitchen, $kitchen);
        $ben = $this->newPerson('Ben Maler');
        $this->member = (int) $ben->getId();
        $this->shareChat($this->chatNumber($this->shared), $ben);
        $this->said($this->chatNumber($this->shared), self::SHARED_WORD.' from Ben', $ben);
        $this->cost($this->said($this->chatNumber($this->shared), self::SHARED_WORD.' for Ben', $ben, 'OUT'), self::HIS_AMOUNTS);
        foreach ([$this->private, $this->neighbour, $this->shared] as $number) {
            static::getContainer()->get(SearchIndexer::class)->refresh(ChatDocumentSource::KIND, (int) $this->ana->getId(), (string) $number);
        }
        $this->hers = $this->queriesForHerRows();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * The control: with the same numbers Ana reads and changes all of it, and
     * the comparison sees it. The search is not in the list: its index finds
     * a row only after the transaction of the test, which never ends well.
     */
    public function testTheOwnerReachesWhatTheNumbersName(): void
    {
        $found = $this->callEverything($this->ana, null, true);

        foreach ([
            'GET /api/v1/chats/{id} shows '.self::PRIVATE_WORD,
            'GET /api/v1/chats/{id}/messages shows '.self::PRIVATE_WORD,
            'GET /api/v1/messages/{messageId} shows '.self::PRIVATE_WORD,
            'GET /api/v1/files/{id}/content shows '.self::PRIVATE_WORD,
            'GET /api/v1/projects/{uuid}/items/{itemId} shows '.self::PRIVATE_WORD,
            'GET /api/v1/approvals/{id} shows '.self::PRIVATE_WORD,
            'PATCH /api/v1/chats/{id} changes something',
            'DELETE /api/v1/chats/{id} changes something',
            'DELETE /api/v1/files/{id} changes something',
            'POST /api/v1/approvals/{id}/reject changes something',
            'PUT /api/v1/projects/{uuid}/chats/{chatId} changes something',
            'POST /api/v1/shares adds something',
            'DELETE /api/v1/shares changes something',
            'POST /api/v1/files/{id}/public-link adds something',
        ] as $expected) {
            self::assertContains($expected, $found, implode("\n", $found));
        }
        foreach (self::HER_AMOUNTS as $amount) {
            self::assertContains('GET /api/v1/chats/{id}/messages shows '.$amount, $found, implode("\n", $found));
        }
        self::assertContains('GET /api/v1/chats/{id}/export shows '.self::HER_AMOUNTS[1], $found, implode("\n", $found));
        self::assertContains('GET /api/v1/chats/export-all shows '.self::HER_AMOUNTS[1], $found, implode("\n", $found));
        foreach (self::HIS_AMOUNTS as $amount) {
            self::assertSame([], array_values(array_filter($found, static fn (string $line): bool => str_ends_with($line, $amount))));
        }
    }

    /**
     * @return iterable<string, array{0: bool, 1: string|null, 2: bool}>
     */
    public static function people(): iterable
    {
        yield 'nobody signed in' => [false, null, false];
        yield 'a stranger' => [true, null, false];
        yield 'somebody who was removed' => [true, null, true];
        yield 'somebody who may view' => [true, 'read', false];
        yield 'somebody who may use' => [true, 'use', false];
        yield 'somebody who may write' => [true, 'edit', true];
    }

    #[DataProvider('people')]
    public function testNoNumberOpensOrChangesWhatIsHers(bool $signedIn, ?string $level, bool $wrote): void
    {
        $me = $this->newPerson('Dora Lind');
        $mine = $this->thingsOf($me, 'zqown', null, $this->newProject($me, 'Garden'));
        $said = $wrote ? (int) $this->said($this->chatNumber($this->shared), 'From me.', $me)->getId() : null;
        if (null !== $said) {
            $this->projects[$said] = $this->projects[$this->shared];
        }
        $this->shareChat($this->chatNumber($this->shared), $me, $level);

        $found = $this->callEverything($signedIn ? $me : null, $level, false, array_values(array_filter([$mine, $said])));

        // Whoever reads the chat may report a message in it. That is a row of its own.
        self::assertSame(\in_array($level, ['read', 'use'], true) ? ['POST /api/v1/moderation/reports adds something'] : [], $found);
    }

    /**
     * @param list<int> $own numbers of the caller, to go around a check that looks at the outer number only
     *
     * @return list<string> what an answer showed and what a request changed
     */
    private function callEverything(?User $caller, ?string $level, bool $isAna, array $own = []): array
    {
        $words = $isAna || null === $level ? [self::PRIVATE_WORD, self::SHARED_WORD] : [self::PRIVATE_WORD];
        $words = [...$words, ...self::HER_AMOUNTS, ...self::HIS_AMOUNTS];
        $connection = $this->em->getConnection();
        $before = $this->herRows();
        $found = [];
        foreach ($this->requests($own) as [$method, $path, $address, $fields]) {
            $this->client->getCookieJar()->clear();
            if (null !== $caller) {
                $this->authenticateClient($this->client, $caller);
            }
            $depth = $connection->getTransactionNestingLevel();
            $connection->executeStatement('SAVEPOINT before_the_request');
            try {
                $query = http_build_query(array_filter($fields, static fn (mixed $value): bool => 'GET' === $method ? !\is_bool($value) : \is_int($value) || \is_string($value)));
                $this->client->request($method, $address.'?'.$query, [], [], ['CONTENT_TYPE' => 'application/json'], 'GET' === $method ? null : json_encode($fields, \JSON_THROW_ON_ERROR));
                $answer = $this->client->getInternalResponse();
                foreach ($words as $word) {
                    if (str_contains($answer->getContent(), $word)) {
                        $found[$method.' '.$path.' shows '.$word] = true;
                    }
                }
                $after = 'GET' === $method ? $before : $this->herRows();
                if ([] !== array_diff($before, $after)) {
                    $found[$method.' '.$path.' changes something'] = true;
                } elseif ($before !== $after && 'edit' !== $level) {
                    // Somebody who may write adds to the chat, but what was there stays as it was.
                    $found[$method.' '.$path.' adds something'] = true;
                }
            } finally {
                while ($connection->getTransactionNestingLevel() > $depth) {
                    $connection->rollBack();
                }
                $connection->executeStatement('ROLLBACK TO SAVEPOINT before_the_request');
            }
        }

        return array_keys($found);
    }

    /**
     * @param list<int> $own
     *
     * @return iterable<array{0: string, 1: string, 2: string, 3: array<string, mixed>}> method, route, address, fields
     */
    private function requests(array $own): iterable
    {
        $hers = [$this->private, $this->neighbour, $this->shared];
        $pairs = [...array_map(static fn (int $number): array => [$number, $number], $hers), [$this->shared, $this->private]];
        foreach ($own as $number) {
            array_push($pairs, [$number, $this->private], [$number, $this->shared]);
        }
        $asked = [];
        foreach ($this->routes() as [$method, $path]) {
            foreach ($pairs as [$outer, $inner]) {
                $address = $this->address($path, $outer, $inner);
                if (null === $address) {
                    continue;
                }
                $fields = $this->fields($path, $inner);
                $key = $method.' '.$address.('GET' === $method && str_contains($path, '{') ? '' : ' '.$inner);
                if (!isset($asked[$key])) {
                    $asked[$key] = true;
                    yield [$method, $path, $address, $fields];
                }
            }
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function routes(): array
    {
        $routes = [];
        $router = static::getContainer()->get('router');
        \assert($router instanceof RouterInterface);
        foreach ($router->getRouteCollection() as $route) {
            $path = $route->getPath();
            $begins = static fn (string $prefix): bool => str_starts_with($path, $prefix);
            if (!array_any(self::PLACES, $begins) || array_any(self::ELSEWHERE, $begins)) {
                continue;
            }
            foreach (array_diff($route->getMethods() ?: ['GET', 'POST'], ['HEAD', 'OPTIONS']) as $method) {
                $routes[] = [$method, $path];
            }
        }

        return $routes;
    }

    /** The path with the numbers in it: the last of several variables is the inner one. */
    private function address(string $path, int $outer, int $inner): ?string
    {
        preg_match_all('/\{(\w+)\}/', $path, $found);
        $names = $found[1];
        foreach ($names as $at => $name) {
            $number = $at > 0 && $at === array_key_last($names) ? $inner : $outer;
            $value = match ($name) {
                'id', 'messageId', 'fileId', 'chatId', 'chunkId', 'runId', 'jobKey' => (string) $number,
                'uuid' => $this->projects[$number],
                'itemId' => $this->notes[$number] ?? null,
                'topic' => 'general',
                'version' => '1',
                default => null,
            };
            if (null === $value) {
                return null;
            }
            $path = str_replace('{'.$name.'}', $value, $path);
        }

        return $path;
    }

    /**
     * Every name under which a route may expect a number.
     *
     * @return array<string, mixed>
     */
    private function fields(string $path, int $number): array
    {
        $project = $this->projects[$number];
        $kind = match (true) {
            str_contains($path, '/turn-link') => 'again',
            str_contains($path, '/select-version') => 'answer',
            str_contains($path, '/items') => ProjectItem::KIND_NOTE,
            default => 'conversation',
        };

        return [
            'chatId' => $number, 'chat_id' => $number, 'chatIds' => [$number], 'chat' => $number,
            'messageId' => $number, 'message_id' => $number, 'messageIds' => [$number, $number + 1], 'previousId' => $number + 1,
            'fileId' => $number, 'file_id' => $number, 'fileIds' => [$number], 'file_ids' => [$number], 'id' => $number,
            'project' => $project, 'projectId' => $project, 'projectUuid' => $project, 'groupKey' => 'project:'.$project, 'group_key' => 'project:'.$project,
            'kind' => $kind, 'resource' => (string) $number, 'subjectType' => 'user', 'subjectId' => $this->member, 'permission' => 'edit',
            'contentType' => 'message', 'contentId' => $number, 'reason' => 'other',
            'q' => self::SEARCHED_WORD, 'query' => self::SEARCHED_WORD, 'text' => self::SEARCHED_WORD, 'question' => self::SEARCHED_WORD, 'content' => self::SEARCHED_WORD,
            'title' => 'Changed', 'name' => 'Changed', 'archived' => true, 'enable' => true, 'tags' => ['changed'], 'limit' => 50,
            'trackId' => (string) $number, 'originalMessageId' => $number, 'sourceMessageId' => $number, 'continueFrom' => (string) $number, 'nodeId' => 'n1', 'answer' => 'Yes.',
            'destination' => 'share_link', 'expiry_days' => 7, 'depth' => 'quick', 'format' => match (true) {
                str_contains($path, '/api/v1/chats') => 'json',
                str_contains($path, '/api/v1/messages') => 'docx',
                default => 'pdf',
            },
        ] + ('/api/v1/files/copies' === $path ? [] : ['ids' => [$number]]) + ['ids' => (string) $number];
    }

    /**
     * A chat, a question and an answer in it, the file of the question, a call
     * that waits for a yes, and a note in the project. All but the note get
     * the same number, the answer the one after it.
     */
    private function thingsOf(User $owner, string $word, ?Project $of, Project $notesIn): int
    {
        $number = $this->next;
        $this->next += 10;
        $connection = $this->em->getConnection();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $chat = $this->newChat($owner, $of);
        $chat->setTitle($word.' '.self::SEARCHED_WORD.' chat');
        $this->em->flush();
        $connection->executeStatement('UPDATE BCHATS SET BID = ? WHERE BID = ?', [$number, $chat->getId()]);
        $this->em->clear();
        foreach (['IN' => $number, 'OUT' => $number + 1] as $direction => $id) {
            $message = $this->said($this->chatNumber($number), $word.' '.self::SEARCHED_WORD.' '.$direction, null, $direction, track: $number);
            if ('OUT' === $direction && 'zqown' !== $word) {
                $this->cost($message, self::HER_AMOUNTS);
            }
            $connection->executeStatement('UPDATE BMESSAGEMETA SET BMESSAGEID = ? WHERE BMESSAGEID = ?', [$id, $message->getId()]);
            $connection->executeStatement('UPDATE BMESSAGES SET BID = ? WHERE BID = ?', [$id, $message->getId()]);
            $this->em->clear();
        }
        $text = $word.' '.self::SEARCHED_WORD.' text';
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath('')
            ->setFileType('txt')
            ->setFileName($word.'.txt')
            ->setFileSize(\strlen($text))
            ->setFileMime('text/plain')
            ->setFileText($text)
            ->setStatus('extracted');
        $approval = new Approval((int) $owner->getId(), 'chat:'.$number, 'custom:'.$word, 'write', time() + 3600);
        $approval->setPreview($word.' '.self::SEARCHED_WORD.' call');
        $this->em->persist($file);
        $this->em->persist($approval);
        $this->em->flush();
        $connection->executeStatement('UPDATE BFILES SET BID = ? WHERE BID = ?', [$number, $file->getId()]);
        $connection->executeStatement('UPDATE BAPPROVALS SET BID = ? WHERE BID = ?', [$number, $approval->getId()]);
        $connection->executeStatement('INSERT INTO BMESSAGE_FILE_ATTACHMENTS (BMESSAGEID, BFILEID) VALUES (?, ?)', [$number, $number]);
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $this->em->clear();

        // What stands on the board of a project is never for the people in one of its chats.
        $boardWord = self::SHARED_WORD === $word ? self::PRIVATE_WORD : $word;
        [$note] = $this->newProjectItems($notesIn, [['BKIND' => ProjectItem::KIND_NOTE, 'BTITLE' => $boardWord.' '.self::SEARCHED_WORD.' note']]);
        $this->notes[$number] = (string) $connection->fetchOne('SELECT BUUID FROM BPROJECTITEMS WHERE BID = ?', [$note]);
        $this->projects[$number] = $notesIn->getUuid();

        return $number;
    }

    /** @param list<string> $amounts tokens, money and what the AI thought */
    private function cost(Message $answer, array $amounts): void
    {
        [$tokens, $money, $thought] = $amounts;
        $answer->setText('<think>'.$thought.'</think>'.$answer->getText())
            ->setMeta('ai_chat_model', 'test-model')
            ->setMeta('ai_chat_usage', (string) json_encode(['total_tokens' => (int) $tokens]))
            ->setMeta('ai_chat_cost', $money)
            ->setMeta('ai_usage_extra', (string) json_encode([['kind' => 'SORT', 'totalTokens' => (int) $tokens, 'cost' => $money]]));
        $this->em->flush();
    }

    private function chatNumber(int $number): Chat
    {
        $chat = $this->em->find(Chat::class, $number);
        \assert($chat instanceof Chat);

        return $chat;
    }

    /**
     * Her own rows, and in every table the rows about one of her numbers.
     *
     * @return list<string>
     */
    private function queriesForHerRows(): array
    {
        $ana = (int) $this->ana->getId();
        $numbers = implode(', ', array_merge(...array_map(static fn (int $number): array => [$number, $number + 1], [$this->private, $this->neighbour, $this->shared])));
        $queries = [
            "SELECT * FROM BCHATS WHERE BUSERID = {$ana}",
            "SELECT * FROM BMESSAGES WHERE BUSERID = {$ana}",
            "SELECT * FROM BFILES WHERE BUSERID = {$ana}",
            "SELECT * FROM BPROJECTS WHERE BUSERID = {$ana}",
            "SELECT * FROM BPROJECTITEMS WHERE BPROJECTID IN (SELECT BID FROM BPROJECTS WHERE BUSERID = {$ana})",
            "SELECT * FROM BAPPROVALS WHERE BOWNERID = {$ana}",
            "SELECT * FROM BSHARES WHERE BRESOURCEID IN ('".str_replace(', ', "', '", $numbers)."')",
        ];
        $columns = $this->em->getConnection()->fetchAllAssociative(
            "SELECT c.TABLE_NAME AS name, c.COLUMN_NAME AS col FROM information_schema.COLUMNS c
             JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
             WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME IN ('BCHATID', 'BMESSAGEID', 'BFILEID') AND c.TABLE_NAME NOT IN ('BMESSAGES', 'BFILES')
             ORDER BY c.TABLE_NAME, c.COLUMN_NAME",
        );
        foreach ($columns as $column) {
            $queries[] = "SELECT * FROM {$column['name']} WHERE {$column['col']} IN ({$numbers})";
        }

        return $queries;
    }

    /**
     * @return list<string> one text for each row
     */
    private function herRows(): array
    {
        $rows = [];
        foreach ($this->hers as $query) {
            foreach ($this->em->getConnection()->fetchAllAssociative($query) as $row) {
                // A chat somebody may write in moves up in the list.
                unset($row['BUPDATEDAT']);
                $rows[] = $query.' '.serialize($row);
            }
        }

        return $rows;
    }
}
