<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TaskPlanStoreTest extends TestCase
{
    private Connection&MockObject $connection;
    private TaskPlanStore $store;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        // Mirror DBAL semantics: transactional() invokes the closure with the
        // connection and returns its result; an exception inside propagates.
        $this->connection->method('transactional')
            ->willReturnCallback(fn (callable $fn): mixed => $fn($this->connection));
        $this->store = new TaskPlanStore($this->connection, $this->createMock(LoggerInterface::class));
    }

    public function testThePreviousTurnsReadsComeWithTheirConnectionToolAndArguments(): void
    {
        $bound = [];
        $result = $this->createMock(Result::class);
        $result->method('fetchFirstColumn')->willReturn([
            '{"query":"OpenCloud · search","connection":{"server_id":95,"tool":"search"},"step_input":"{\"arguments\":{\"type\":\"audio\"}}","text":"16 matches"}',
            '{"query":"OpenCloud · list_spaces","connection":{"server_id":95,"tool":"list_spaces"}}',
            '{"query":"OpenCloud · search","step_input":"{\"arguments\":{\"type\":\"video\"}}"}',
            'not json',
        ]);
        $statement = $this->createMock(Statement::class);
        $statement->method('bindValue')->willReturnCallback(static function (string $name, mixed $value) use (&$bound): void {
            $bound[$name] = $value;
        });
        $statement->method('executeQuery')->willReturn($result);
        $this->connection->expects(self::once())->method('prepare')->with(self::stringContains('BMESSAGE_TASKS'))->willReturn($statement);

        self::assertSame(
            [['serverId' => 95, 'tool' => 'search', 'input' => '{"arguments":{"type":"audio"}}']],
            $this->store->previousConnectionReads(31, 512),
            'a card label names no connection for certain: two can share a name',
        );
        self::assertSame(['chat' => 31, 'message' => 512, 'in' => 'IN', 'hidden' => 'hidden', 'fetch' => 'mcp_fetch', 'done' => 'done'], $bound);
    }

    public function testWhetherThePreviousTurnUsedAConnectionOrAFolder(): void
    {
        $used = $this->createMock(Result::class);
        $used->method('fetchFirstColumn')->willReturnOnConsecutiveCalls(['mcp_fetch', 'compose_reply'], ['folder_fetch'], ['folder_fetch'], ['mcp_action']);
        $statement = $this->createMock(Statement::class);
        $statement->method('executeQuery')->willReturn($used);
        $this->connection->method('prepare')->willReturn($statement);

        self::assertTrue($this->store->previousTurnUsedConnection(31, 512));
        self::assertFalse($this->store->previousTurnUsedConnection(31, 512));
        self::assertTrue($this->store->previousTurnReadFolder(31, 512));
        self::assertFalse($this->store->previousTurnReadFolder(31, 512));
    }

    public function testAFailedLookBackIsNoPreviousTurn(): void
    {
        $this->connection->method('prepare')->willThrowException(new \RuntimeException('db down'));

        self::assertFalse($this->store->previousTurnUsedConnection(31, 512));
        self::assertFalse($this->store->previousTurnReadFolder(31, 512));
        self::assertSame([], $this->store->previousConnectionReads(31, 512));
    }

    public function testPersistsOneRowPerNode(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
            ],
        ]);

        $captured = [];
        $this->connection->expects(self::exactly(2))
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$captured): int {
                self::assertSame('BMESSAGE_TASKS', $table);
                $captured[] = $data;

                return 1;
            });

        $written = $this->store->persist(555, $plan, 76);

        self::assertSame(2, $written);
        self::assertSame(555, $captured[0]['BMESSAGEID']);
        self::assertSame('n1', $captured[0]['BNODEID']);
        self::assertSame('extract_text', $captured[0]['BCAPABILITY']);
        self::assertSame('pending', $captured[0]['BSTATUS']);
        self::assertSame(76, $captured[0]['BMODELID']);
        self::assertSame('["n1"]', $captured[1]['BDEPENDSON']);
    }

    public function testPersistsJobKeyWhenProvided(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'video_generation'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1']],
            ],
        ]);

        $captured = [];
        $this->connection->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$captured): int {
                $captured[] = $data;

                return 1;
            });

        $written = $this->store->persistWithStatuses(
            555,
            $plan,
            76,
            ['n1' => 'running', 'n2' => 'pending'],
            'pending',
            ['n1' => 'job-key-xyz'],
        );

        self::assertSame(2, $written);
        self::assertSame('job-key-xyz', $captured[0]['BJOBKEY']);
        self::assertArrayNotHasKey('BJOBKEY', $captured[1]);
    }

    public function testReplacesExistingRowsForMessage(): void
    {
        $plan = TaskPlan::singleChatPlan('en');

        $calls = [];
        $this->connection->expects(self::once())
            ->method('delete')
            ->willReturnCallback(function (string $table, array $criteria) use (&$calls): int {
                self::assertSame('BMESSAGE_TASKS', $table);
                self::assertSame(['BMESSAGEID' => 99], $criteria);
                $calls[] = 'delete';

                return 1;
            });
        $this->connection->method('insert')
            ->willReturnCallback(function () use (&$calls): int {
                $calls[] = 'insert';

                return 1;
            });

        $this->store->persist(99, $plan);

        // Replace semantics: old rows go first, then the fresh plan rows.
        self::assertSame('delete', $calls[0]);
        self::assertContains('insert', $calls);
    }

    public function testSwallowsInsertFailures(): void
    {
        $plan = TaskPlan::singleChatPlan('en');
        $this->connection->method('insert')->willThrowException(new \RuntimeException('db down'));

        // Must not throw — persistence is best-effort.
        $written = $this->store->persist(1, $plan);

        self::assertSame(0, $written);
    }

    public function testUpdateNodeStatusTargetsSingleRow(): void
    {
        $captured = [];
        $this->connection->expects(self::once())
            ->method('update')
            ->willReturnCallback(function (string $table, array $data, array $criteria) use (&$captured): int {
                $captured = ['table' => $table, 'data' => $data, 'criteria' => $criteria];

                return 1;
            });

        $this->store->updateNodeStatus(42, 'n2', 'done');

        self::assertSame('BMESSAGE_TASKS', $captured['table']);
        self::assertSame(['BSTATUS' => 'done'], $captured['data']);
        self::assertSame(['BMESSAGEID' => 42, 'BNODEID' => 'n2'], $captured['criteria']);
    }

    public function testUpdateNodeStatusPersistsCardBodyFields(): void
    {
        $captured = [];
        $this->connection->expects(self::once())
            ->method('update')
            ->willReturnCallback(function (string $table, array $data, array $criteria) use (&$captured): int {
                $captured = ['table' => $table, 'data' => $data, 'criteria' => $criteria];

                return 1;
            });

        $this->store->updateNodeStatus(42, 'n2', 'done', [
            'text' => 'Docker explanation',
            'url' => '/uploads/a.mp3',
            'error' => 'boom',
        ]);

        self::assertSame('BMESSAGE_TASKS', $captured['table']);
        self::assertSame('done', $captured['data']['BSTATUS']);
        self::assertSame('boom', $captured['data']['BERROR']);
        $ref = json_decode((string) $captured['data']['BRESULTREF'], true);
        self::assertIsArray($ref);
        self::assertSame('Docker explanation', $ref['text']);
        self::assertSame('/uploads/a.mp3', $ref['url']);
    }

    public function testAFolderReadSummarySurvivesTheRoundTrip(): void
    {
        $stored = null;
        $this->connection->method('update')->willReturnCallback(function (string $table, array $data) use (&$stored): int {
            $stored = $data['BRESULTREF'];

            return 1;
        });
        $summary = ['outcome' => 'partial', 'read' => 1, 'total' => 2, 'skipped' => [['name' => 'big.pdf', 'reason' => 'too_large']]];

        $this->store->updateNodeStatus(42, 'n1', 'done', ['text' => 'Read 1 of 2 files', 'folder_read' => $summary]);
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['BNODEID' => 'n1', 'BCAPABILITY' => 'folder_fetch', 'BSTATUS' => 'done', 'BRESULTREF' => $stored, 'BERROR' => null],
        ]);
        $cards = $this->store->loadCards(42);

        self::assertSame($summary, $cards[0]['folder_read']);
        self::assertSame('Read 1 of 2 files', $cards[0]['text']);
    }

    public function testASearchRecoverySurvivesTheRoundTrip(): void
    {
        $stored = null;
        $this->connection->method('update')->willReturnCallback(function (string $table, array $data) use (&$stored): int {
            $stored = $data['BRESULTREF'];

            return 1;
        });
        $recovery = [
            'attempts' => [
                ['query' => 'Metadsit', 'hits' => 0],
                ['query' => 'Metadist', 'hits' => 1],
            ],
            'matched_query' => 'Metadist',
            'empty' => false,
        ];

        $this->store->updateNodeStatus(42, 'n1', 'done', ['query' => 'Notion · notion-search', 'recovery' => $recovery]);
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['BNODEID' => 'n1', 'BCAPABILITY' => 'mcp_fetch', 'BSTATUS' => 'done', 'BRESULTREF' => $stored, 'BERROR' => null],
        ]);

        self::assertSame($recovery, $this->store->loadCards(42)[0]['recovery']);
    }

    public function testUpdateNodeStatusKeepsTextWhenUtf8WasCutMidCharacter(): void
    {
        $captured = [];
        $this->connection->expects(self::once())
            ->method('update')
            ->willReturnCallback(function (string $table, array $data, array $criteria) use (&$captured): int {
                $captured = $data;

                return 1;
            });

        $this->store->updateNodeStatus(42, 'n2', 'done', [
            'text' => "cut off\xC3",
        ]);

        self::assertIsString($captured['BRESULTREF']);
        $ref = json_decode($captured['BRESULTREF'], true);
        self::assertIsArray($ref);
        self::assertArrayHasKey('text', $ref);
    }

    public function testUpdateNodeStatusIgnoresEmptyNodeId(): void
    {
        $this->connection->expects(self::never())->method('update');

        $this->store->updateNodeStatus(42, '', 'done');
    }

    /** A run can pause twice; a later step still needs what the first one wrote. */
    public function testAResumedRunWritesOnlyTheStepsThatRanSinceThePause(): void
    {
        $report = NodeResult::ok('The weekly report.');
        $before = ['n1' => $report, 'n2' => NodeResult::waitingApproval(41)];
        $context = new NodeContext($this->createStub(Message::class), [], 7, []);
        $context->setResult('n1', $report);
        $context->setResult('n2', NodeResult::ok('Page created', [['path' => 'a/b.pdf', 'type' => 'pdf']], ['query' => 'Wiki · create_page']));
        $context->setResult('n3', NodeResult::failed('No answer from https://mail.example.org/send?key=abc'));
        $context->setResult('n4', NodeResult::ok('Mail sent'));
        $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n3', 'tasks' => [
            ['id' => 'n1', 'capability' => 'chat'],
            ['id' => 'n2', 'capability' => 'mcp_action', 'depends_on' => ['n1']],
            ['id' => 'n3', 'capability' => 'email_me', 'depends_on' => ['n1']],
            ['id' => 'n4', 'capability' => 'email_me', 'depends_on' => ['n2']],
        ]]);
        $written = $added = [];
        $this->connection->method('fetchAllAssociative')->willReturn(array_map(
            static fn (string $id): array => ['BNODEID' => $id, 'BSTATUS' => 'done'],
            ['n1', 'n2', 'n3'],
        ));
        $this->connection->expects(self::never())->method('delete');
        $this->connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$added): int {
            $added[] = $data;

            return 1;
        });
        $this->connection->method('update')->willReturnCallback(function (string $table, array $data, array $criteria) use (&$written): int {
            $written[$criteria['BNODEID']] = $data;

            return 1;
        });

        $this->store->storeResumed(70, $plan, $context, $before);

        self::assertSame(['n2', 'n3'], array_keys($written));
        self::assertSame(['done', null], [$written['n2']['BSTATUS'], $written['n2']['BERROR']]);
        // The card of a tool shows its call; the answer is kept for the steps after a next pause.
        self::assertSame(
            ['url' => 'a/b.pdf', 'query' => 'Wiki · create_page', 'type' => 'pdf', 'output' => ['text' => 'Page created', 'files' => [['path' => 'a/b.pdf', 'type' => 'pdf']]]],
            json_decode((string) $written['n2']['BRESULTREF'], true),
        );
        self::assertSame(['failed', 'No answer from mail.example.org'], [$written['n3']['BSTATUS'], $written['n3']['BERROR']]);
        self::assertSame([[
            'BMESSAGEID' => 70,
            'BNODEID' => 'n4',
            'BCAPABILITY' => 'email_me',
            'BDEPENDSON' => '["n2"]',
            'BSTATUS' => 'done',
            'BMODELID' => null,
            'BRESULTREF' => '{"text":"Mail sent"}',
        ]], $added, 'A step added to the task during the pause must not run again after the next one.');
    }

    public function testUpdateNodeStatusSwallowsFailures(): void
    {
        $this->connection->method('update')->willThrowException(new \RuntimeException('db down'));

        // Best-effort — a live-progress miss must never break the turn.
        $this->store->updateNodeStatus(42, 'n1', 'failed');

        $this->expectNotToPerformAssertions();
    }

    public function testLoadCardsMapsRowsAndExcludesHiddenAssemblerNode(): void
    {
        $this->connection->expects(self::once())
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql, array $params): array {
                self::assertStringContainsString('BMESSAGE_TASKS', $sql);
                self::assertStringContainsString('BRESULTREF', $sql);
                self::assertSame([777], $params);

                return [
                    [
                        'BNODEID' => 'n1',
                        'BCAPABILITY' => 'image_generation',
                        'BSTATUS' => 'done',
                        'BRESULTREF' => '{"url":"/uploads/pic.png","type":"image"}',
                        'BERROR' => null,
                    ],
                    [
                        'BNODEID' => 'n2',
                        'BCAPABILITY' => 'chat',
                        'BSTATUS' => 'done',
                        'BRESULTREF' => '{"text":"Hello from n2"}',
                        'BERROR' => null,
                    ],
                    // compose_reply is the hidden assembler — never a user card.
                    [
                        'BNODEID' => 'n3',
                        'BCAPABILITY' => 'compose_reply',
                        'BSTATUS' => 'pending',
                        'BRESULTREF' => null,
                        'BERROR' => null,
                    ],
                ];
            });

        $cards = $this->store->loadCards(777);

        self::assertCount(2, $cards);
        self::assertSame('n1', $cards[0]['nodeId']);
        self::assertSame('image', $cards[0]['kind']);
        self::assertSame('done', $cards[0]['state']);
        self::assertSame('/uploads/pic.png', $cards[0]['url']);
        self::assertSame('image', $cards[0]['type']);
        self::assertSame('n2', $cards[1]['nodeId']);
        self::assertSame('Hello from n2', $cards[1]['text']);
    }

    public function testPersistWithStatusesWritesResultPayload(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'chat'],
            ],
        ]);

        $captured = [];
        $this->connection->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$captured): int {
                $captured[] = $data;

                return 1;
            });

        $this->store->persistWithStatuses(
            555,
            $plan,
            76,
            ['n1' => 'done'],
            'pending',
            [],
            ['n1' => ['text' => 'Settled answer', 'error' => null]],
        );

        self::assertCount(1, $captured);
        $ref = json_decode((string) $captured[0]['BRESULTREF'], true);
        self::assertSame('Settled answer', $ref['text']);
        self::assertArrayNotHasKey('BERROR', $captured[0]);
    }

    public function testLoadCardsReturnsEmptyOnFailure(): void
    {
        $this->connection->method('fetchAllAssociative')->willThrowException(new \RuntimeException('db down'));

        self::assertSame([], $this->store->loadCards(1));
    }
}
