<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Repository\MessageRepository;
use App\Service\Multitask\TaskPlanStore;
use App\Tests\Support\PausedRunDoubles;
use PHPUnit\Framework\TestCase;

/** The reply that asked for the approval keeps a copy of the steps, and so does the run. */
final class SavedTaskStepCardsTest extends TestCase
{
    use PausedRunDoubles;

    private const AT_THE_PAUSE = [
        ['nodeId' => 'n1', 'state' => 'done', 'text' => 'The draft.', 'depends_on' => []],
        ['nodeId' => 'n2', 'state' => 'waiting_approval', 'depends_on' => ['n1'], 'error' => 'Waiting'],
        ['nodeId' => 'n3', 'state' => 'pending', 'depends_on' => ['n2']],
    ];

    public function testTheCardsFollowTheStepsAndKeepWhatOnlyTheyKnow(): void
    {
        $chat = $this->chat(31);
        $question = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('IN');
        $waiting = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('OUT')->setText('Waiting for your approval.');
        $waiting->setMeta('task_plan', (string) json_encode(['reply_node' => 'n3', 'cards' => self::AT_THE_PAUSE]));
        $result = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('OUT')->setText('The summary.');
        $elsewhere = (new Message())->setTrackingId(5)->setChat($this->chat(32))->setDirection('OUT')->setText('Another chat');
        $elsewhere->setMeta('task_plan', $before = (string) json_encode(['cards' => self::AT_THE_PAUSE]));
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturn($question);
        $messages->method('findByTrackingId')->willReturn([$question, $waiting, $result, $elsewhere]);
        $plans = $this->createStub(TaskPlanStore::class);
        $plans->method('loadCards')->willReturn([
            ['nodeId' => 'n1', 'capability' => 'chat', 'kind' => 'text', 'state' => 'done', 'text' => 'The draft.'],
            ['nodeId' => 'n2', 'capability' => 'tool_call', 'kind' => 'search', 'state' => 'done', 'query' => 'crm · create'],
            ['nodeId' => 'n3', 'capability' => 'chat', 'kind' => 'text', 'state' => 'done', 'text' => 'The summary.'],
        ]);
        $run = (new SavedTaskRun(9, 'manual'))->markWaitingApproval('n2', 70, ['cards' => self::AT_THE_PAUSE, 'trigger_payload' => ['a' => 1]]);
        $steps = $this->stepCardsOn($plans, $messages);

        $steps->show($run);

        $after = [
            self::AT_THE_PAUSE[0],
            ['nodeId' => 'n2', 'state' => 'done', 'depends_on' => ['n1'], 'capability' => 'tool_call', 'kind' => 'search', 'query' => 'crm · create'],
            ['nodeId' => 'n3', 'state' => 'done', 'depends_on' => ['n2'], 'capability' => 'chat', 'kind' => 'text', 'text' => 'The summary.'],
        ];
        $drawn = json_decode((string) $waiting->getMeta('task_plan'), true);
        self::assertSame('n3', $drawn['reply_node']);
        self::assertSame([$after[0], $after[1], [...$after[2], 'redundant' => true]], $drawn['cards'], 'a reply shows the text of n3, so its card folds it');
        self::assertSame($before, $elsewhere->getMeta('task_plan'));
        self::assertNull($result->getMeta('task_plan'));
        self::assertSame(['cards' => $after, 'trigger_payload' => ['a' => 1]], $steps->snapshot($run));
    }

    public function testStepsThatCannotBeReadLeaveTheHistoryAsItIs(): void
    {
        $run = (new SavedTaskRun(9, 'manual'))->markWaitingApproval('n2', 70, $snapshot = ['cards' => self::AT_THE_PAUSE]);

        self::assertSame($snapshot, $this->stepCardsOn($this->createStub(TaskPlanStore::class))->snapshot($run));
    }

    private function chat(int $id): Chat
    {
        $chat = new Chat();
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, $id);

        return $chat;
    }
}
