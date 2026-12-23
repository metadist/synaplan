<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\Run;
use App\Entity\User;
use App\Realtime\Notifier\ProjectItemNotifier;
use App\Repository\RunRepository;
use App\Service\Chat\Loop\ChatRunProjectPlan;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Project\Board\ProjectBoardExchange;
use App\Service\Project\Board\ProjectPlanWriter;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectTurnContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A run writes a plan onto the board of its chat's project: only there,
 * only for a person who has the board, and under the run's own answer.
 */
final class ChatRunProjectPlanTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const USER = 7;
    private const CHAT = 11;

    /** @return iterable<string, array{bool, bool, bool, bool}> */
    public static function scopes(): iterable
    {
        yield 'a project chat of a person with the board' => [true, true, false, true];
        yield 'a chat outside a project' => [false, true, false, false];
        yield 'the board is off for the person' => [true, false, false, false];
        yield 'an incognito chat' => [true, true, true, false];
    }

    #[DataProvider('scopes')]
    public function testItIsOfferedOnlyInAProjectChatOfAPersonWithTheBoard(bool $inProject, bool $board, bool $incognito, bool $offered): void
    {
        $scope = $incognito
            ? new ChatRunScope($this->user(), null, new ProjectTurnContext('proj-1', 'Kitchen', null), 'session-1')
            : $this->scope($inProject);

        self::assertSame($offered, $this->tool(board: $board)->offered($scope));
    }

    public function testTheModelNamesNoProjectAndNoState(): void
    {
        $tool = $this->tool()->declaration();

        self::assertSame(['steps'], array_keys($tool['function']['parameters']['properties']));
        self::assertSame(['kind', 'title', 'day', 'time', 'detail', 'amount'], array_keys($tool['function']['parameters']['properties']['steps']['items']['properties']));
        self::assertSame(ProjectPlanWriter::KINDS, $tool['function']['parameters']['properties']['steps']['items']['properties']['kind']['enum']);
        self::assertStringContainsString('as few questions as the plan needs, four at most', $tool['function']['description']);
        self::assertStringContainsString('A date is only what the person named as fixed', $tool['function']['description']);
    }

    public function testThePlanIsWrittenUnderTheRunsOwnAnswerAndTheRunIsTold(): void
    {
        $steps = [['kind' => 'task', 'title' => 'Measure the room'], ['kind' => 'date', 'title' => 'Fitter comes', 'day' => '2027-02-01']];
        $changes = [
            ['action' => 'added', 'stage' => 1, 'item' => 'uuid-1', 'kind' => 'task'],
            ['action' => 'added', 'stage' => 1, 'item' => 'uuid-2', 'kind' => 'task'],
            ['action' => 'added', 'stage' => 1, 'item' => 'uuid-3', 'kind' => 'date'],
        ];
        $writer = $this->createMock(ProjectPlanWriter::class);
        $writer->expects(self::once())->method('write')
            ->with(self::isInstanceOf(Project::class), self::USER, 501, 502, 77, $steps, self::callback(static fn (\DateTimeZone $zone): bool => 'Europe/Berlin' === $zone->getName()))
            ->willReturn(['changes' => $changes, 'skipped' => ['"Budget": amount is required for a cost']]);
        $notifier = $this->createMock(ProjectItemNotifier::class);
        $notifier->expects(self::once())->method('wrote')->with('project-uuid', self::USER, 502, $changes);

        $result = $this->tool(writer: $writer, notifier: $notifier)->run($this->scope(), $this->state(), ['steps' => $steps, 'project' => 'another']);

        self::assertFalse($result->failed);
        self::assertStringStartsWith('Added to the project: 2 tasks, 1 date. ', $result->text);
        self::assertStringContainsString("Not added:\n- \"Budget\": amount is required for a cost", $result->text);
        self::assertSame('Plan for the project', $result->title);
    }

    public function testWithoutAnAnswerRowYetThePlanStandsUnderThePersonsMessage(): void
    {
        $writer = $this->createMock(ProjectPlanWriter::class);
        $writer->expects(self::once())->method('write')
            ->with(self::anything(), self::USER, 501, 501, self::anything(), self::anything(), self::anything())
            ->willReturn(['changes' => [['action' => 'added', 'stage' => 1, 'item' => 'uuid-1', 'kind' => 'task']], 'skipped' => []]);

        $result = $this->tool(writer: $writer, reply: false)->run($this->scope(), $this->state(), ['steps' => [['kind' => 'task', 'title' => 'Measure']]]);

        self::assertStringStartsWith('Added to the project: 1 task. ', $result->text);
    }

    public function testAPlanThatAddedNothingIsNotReportedAsAdded(): void
    {
        $writer = $this->createStub(ProjectPlanWriter::class);
        $writer->method('write')->willReturn(['changes' => [], 'skipped' => ['"Measure": '.ProjectPlanWriter::ON_BOARD]]);

        $result = $this->tool(writer: $writer)->run($this->scope(), $this->state(), ['steps' => [['kind' => 'task', 'title' => 'Measure']]]);

        self::assertTrue($result->failed);
        self::assertStringStartsWith(ChatRunProjectPlan::NOTHING_NEW, $result->text);
        self::assertStringNotContainsString('Added to the project', $result->text);
    }

    /** @return iterable<string, array{mixed}> */
    public static function noSteps(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => [[]];
        yield 'a text' => ['Measure the room'];
    }

    #[DataProvider('noSteps')]
    public function testACallWithoutStepsWritesNothing(mixed $steps): void
    {
        $writer = $this->createMock(ProjectPlanWriter::class);
        $writer->expects(self::never())->method('write');

        $result = $this->tool(writer: $writer)->run($this->scope(), $this->state(), ['steps' => $steps]);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunProjectPlan::NO_STEPS, $result->text);
    }

    /** @return iterable<string, array{bool, bool, bool, bool}> in a project, board, the chat's project is found, the run's message is found */
    public static function closed(): iterable
    {
        yield 'a chat outside a project' => [false, true, true, true];
        yield 'the board is off for the person' => [true, false, true, true];
        yield 'the chat is in no project of the person any more' => [true, true, false, true];
        yield 'the person\'s message is not found' => [true, true, true, false];
    }

    #[DataProvider('closed')]
    public function testAModelThatNamesTheToolWhereItIsNotOfferedWritesNothing(bool $inProject, bool $board, bool $project, bool $exchange): void
    {
        $writer = $this->createMock(ProjectPlanWriter::class);
        $writer->expects(self::never())->method('write');

        $result = $this->tool(writer: $writer, board: $board, project: $project, exchange: $exchange)
            ->run($this->scope($inProject), $this->state(), ['steps' => [['kind' => 'task', 'title' => 'Measure']]]);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunProjectPlan::NOT_AVAILABLE, $result->text);
    }

    private function tool(?ProjectPlanWriter $writer = null, ?ProjectItemNotifier $notifier = null, bool $board = true, bool $project = true, bool $exchange = true, bool $reply = true): ChatRunProjectPlan
    {
        $access = $this->createStub(ProjectsAccess::class);
        $access->method('allowsBoardOwner')->willReturn($board);

        $found = $this->createStub(Project::class);
        $found->method('getUuid')->willReturn('project-uuid');
        $projects = $this->createStub(ProjectChatScope::class);
        $projects->method('projectOf')->willReturn($project ? $found : null);

        $question = $this->createStub(Message::class);
        $question->method('getId')->willReturn(501);
        $answer = $this->createStub(Message::class);
        $answer->method('getId')->willReturn(502);
        $exchanges = $this->createStub(ProjectBoardExchange::class);
        $exchanges->method('asking')->willReturnCallback(fn (int $chatId, int $userId, string $runId): ?array => [self::CHAT, self::USER, self::RUN_ID] === [$chatId, $userId, $runId] && $exchange ? [
            'chat' => $this->createStub(Chat::class),
            'user' => $this->createStub(User::class),
            'question' => $question,
            'reply' => $reply ? $answer : null,
        ] : null);

        $zone = $this->createStub(ProjectZone::class);
        $zone->method('of')->willReturn(new \DateTimeZone('Europe/Berlin'));
        $run = $this->createStub(Run::class);
        $run->method('getId')->willReturn(77);
        $runs = $this->createStub(RunRepository::class);
        $runs->method('findOneForUser')->willReturn($run);

        return new ChatRunProjectPlan(
            $access,
            $projects,
            $exchanges,
            $zone,
            $runs,
            $writer ?? $this->createStub(ProjectPlanWriter::class),
            $notifier ?? $this->createStub(ProjectItemNotifier::class),
        );
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);

        return $user;
    }

    private function scope(bool $inProject = true): ChatRunScope
    {
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT);

        return new ChatRunScope($this->user(), $chat, $inProject ? new ProjectTurnContext('proj-1', 'Kitchen', null) : null);
    }

    private function state(): ChatRunState
    {
        return new ChatRunState(self::RUN_ID, self::USER, self::CHAT, null, null, null, 'en', '', [], 1);
    }
}
