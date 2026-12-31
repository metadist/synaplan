<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Run;
use App\Message\RunChatUnit;
use App\Repository\ApprovalRepository;
use App\Repository\ChatRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatLoopPrompt;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunAsking;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunInvalidAnswers;
use App\Service\Chat\Loop\ChatRunMediaWake;
use App\Service\Chat\Loop\ChatRunMessageAnswer;
use App\Service\Chat\Loop\ChatRunNotAsking;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunReapPolicy;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunResume;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\MessengerChatRunUnitBus;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Run\RunNotFound;
use App\Service\Run\RunReaper;
use App\Tests\Support\ApprovalArgsFactory;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `ask_user`: the run asks, waits without a deadline, and goes on with what
 * its person answered. Only they may answer, and only once.
 */
final class ChatRunAskTest extends ChatLoopCase
{
    private const STRANGER_ID = 99;

    private const TWO = ['questions' => [
        ['id' => 'budget', 'text' => 'What is your budget?', 'options' => ['up to 500', '500 to 1,000', 'above 1,000'], 'recommended' => 1],
        ['id' => 'width', 'text' => 'How wide is the cut-out?'],
    ]];

    /** @var list<RunChatUnit> */
    private array $messages = [];

    public function testTheToolIsOfferedWithTheOtherTools(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Hello.')));
        $this->open();
        $this->drain();

        self::assertContains(ChatRunQuestions::NAME, $model->offered(0));
    }

    public function testAQuestionPutsTheRunToWaitingAndNothingRuns(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open('Find me a hob.');

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        self::assertSame(ChatRunState::WAIT_QUESTION, $stored->waitReason);
        self::assertSame([], $this->bus->queued);
        self::assertSame([], $this->tools->runs);
        self::assertCount(1, $model->calls);
        $asked = ChatRunAsking::open($stored);
        self::assertNotNull($asked);
        self::assertSame(['budget', 'width'], array_column($asked, 'id'));
        self::assertSame(1, $asked[0]['recommended']);
        self::assertTrue($asked[1]['allowText'], 'A question without options takes typed text.');
        self::assertSame(['running', 'waiting_for_you'], $this->synced);

        // A redelivered unit asks nothing twice and calls no model.
        $this->bus->dispatch($state->runId, ChatRunStep::UNIT, $stored->expectedSeq(), 0);
        $this->drain();
        self::assertCount(1, $model->calls);
        self::assertSame(1, \count(array_keys($this->eventNames($state->runId), ChatRunEvents::WAITING, true)));
    }

    public function testTheBoardIsToldOnceWhenTheRunAsksAndNotAgainWhenItGoesOn(): void
    {
        $this->projectBoard = $this->createMock(ProjectBoardDispatcher::class);
        $told = [];
        $this->projectBoard->expects(self::once())->method('whileAsking')->willReturnCallback(static function (int $chatId, int $userId, string $runId, string $asked) use (&$told): void {
            $told = [$chatId, $userId, $runId, $asked];
        });
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('Here are three hobs.'),
        ));
        $state = $this->open('Find me a hob.');
        $this->drain();

        self::assertSame([self::CHAT_ID, self::USER_ID, $state->runId, "What is your budget?\nHow wide is the cut-out?"], $told, 'the answer may wait for days: what the person said is read now');

        $this->asking()->answer($state->runId, self::USER_ID, [['id' => 'budget', 'option' => 1], ['id' => 'width', 'text' => '78 cm']]);
        $this->forward();
        $this->drain();

        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testARunThatAsksASecondTimeTellsTheBoardWhatWasAnswered(): void
    {
        $this->projectBoard = $this->createMock(ProjectBoardDispatcher::class);
        $told = [];
        $this->projectBoard->expects(self::exactly(2))->method('whileAsking')->willReturnCallback(static function (int $chatId, int $userId, string $runId, string $asked, string $answered = '') use (&$told): void {
            $told[] = [$asked, $answered];
        });
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('Here are three hobs.'),
        ));
        $state = $this->open('Find me a hob.');
        $this->drain();
        $this->asking()->answer($state->runId, self::USER_ID, [['id' => 'budget', 'option' => 1], ['id' => 'width', 'text' => '78 cm']]);
        $this->forward();
        $this->drain();

        self::assertCount(2, $told);
        self::assertSame('', $told[0][1]);
        self::assertStringContainsString('(How wide is the cut-out?): 78 cm', $told[1][1], 'the second card may wait for days: what was answered is read now');
    }

    public function testAnIncognitoRunThatAsksTellsTheBoardNothing(): void
    {
        $this->projectBoard = $this->createMock(ProjectBoardDispatcher::class);
        $this->projectBoard->expects(self::never())->method('whileAsking');
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open('Find me a hob.', str_repeat('a', 64));
        $this->drain();

        self::assertSame(ChatRunState::WAIT_QUESTION, $this->stored($state->runId)->waitReason);
    }

    public function testWhatThePersonAnsweredIsReadBackWithoutWhatTheyLeftToTheRun(): void
    {
        $questions = ChatRunQuestions::parse(self::TWO);
        self::assertNotNull($questions);
        $answers = ChatRunQuestions::accept($questions, [['id' => 'budget', 'option' => 1], ['id' => 'width', 'skipped' => true]]);
        self::assertNotNull($answers);
        $messages = [
            ['role' => 'user', 'content' => 'The person answered: nothing of the kind'],
            ['role' => 'tool', 'name' => 'web_search', 'content' => "The person answered:\n- not a card"],
            ['role' => 'tool', 'name' => ChatRunQuestions::NAME, 'content' => ChatRunQuestions::result($questions, $answers)],
            ['role' => 'tool', 'name' => ChatRunQuestions::NAME, 'content' => ChatRunQuestions::INVALID],
        ];

        self::assertSame('- budget (What is your budget?): 500 to 1,000', ChatRunQuestions::answeredIn($messages));
        self::assertSame('', ChatRunQuestions::answeredIn([]));
    }

    public function testTheRepliesAloneAreReadWithoutTheQuestions(): void
    {
        $answered = "- time (What time on Friday?): 9\n- place (Where (office or home): which one?): At home (the office is closed): yes\n- empty (Anything else?): ";

        self::assertSame(['9', 'yes'], ChatRunQuestions::repliesIn($answered), 'what stands after the last mark of a line; never a word of the question');
        self::assertSame([], ChatRunQuestions::repliesIn(''));
        self::assertSame([], ChatRunQuestions::repliesIn('At 3 pm.'));
        self::assertSame(['time: 9', 'place: yes'], ChatRunQuestions::namedRepliesIn($answered), 'the way a reader of the lines may name a reply');
        self::assertSame([], ChatRunQuestions::namedRepliesIn('At 3 pm.'));
    }

    public function testTheAnswersResumeTheRunAndTheModelReadsThem(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('Here are three hobs.'),
        ));
        $state = $this->open('Find me a hob.');
        $this->drain();

        $this->asking()->answer($state->runId, self::USER_ID, [
            ['id' => 'budget', 'option' => 1],
            ['id' => 'width', 'text' => ' 78 cm '],
        ]);
        $this->forward();
        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        $tool = $model->calls[1]['messages'][3];
        self::assertSame('tool', $tool['role']);
        self::assertSame(ChatRunQuestions::NAME, $tool['name']);
        self::assertStringContainsString('budget (What is your budget?): 500 to 1,000', $tool['content']);
        self::assertStringContainsString('width (How wide is the cut-out?): 78 cm', $tool['content']);
        self::assertContains(ChatRunEvents::RESUMED, $this->eventNames($state->runId));
    }

    /** An option is the assistant's text, so an address in it is not one the person typed. */
    public function testTheRunKeepsAnAddressTypedOnACardAndNoneOfAnOption(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, ['questions' => [
                ['id' => 'logo', 'text' => 'Which logo?'],
                ['id' => 'photo', 'text' => 'Which photo?', 'options' => ['https://example.com/offered.png', 'none']],
                ['id' => 'title', 'text' => 'Which title?'],
            ]]),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open('Write the offer.');
        $this->drain();

        $this->asking()->answer($state->runId, self::USER_ID, [
            ['id' => 'logo', 'text' => 'https://example.com/typed.png'],
            ['id' => 'photo', 'option' => 0],
            ['id' => 'title', 'text' => 'Offer'],
        ]);
        $this->forward();
        $this->drain();

        self::assertSame(['https://example.com/typed.png'], $this->stored($state->runId)->typed);
    }

    public function testASkippedQuestionIsLeftToTheRun(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('I chose the middle range.'),
        ));
        $state = $this->open();
        $this->drain();

        $this->asking()->answer($state->runId, self::USER_ID, [['id' => 'budget', 'skipped' => true]]);
        $this->forward();
        $this->drain();

        $content = $model->calls[1]['messages'][3]['content'];
        self::assertStringContainsString('budget (What is your budget?): left to you', $content);
        self::assertStringContainsString('width (How wide is the cut-out?): left to you', $content, 'A question without an entry counts as skipped.');
    }

    public function testASecondAnswerIsRefused(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();
        $this->drain();
        $answers = [['id' => 'budget', 'option' => 0], ['id' => 'width', 'text' => '60']];
        $this->asking()->answer($state->runId, self::USER_ID, $answers);

        $this->expectException(ChatRunNotAsking::class);
        $this->asking()->answer($state->runId, self::USER_ID, $answers);
    }

    public function testAStrangerCannotAnswerAndTheRunKeepsWaiting(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open();
        $this->drain();

        try {
            $this->asking()->answer($state->runId, self::STRANGER_ID, [['id' => 'budget', 'option' => 0]]);
            self::fail('A stranger answered.');
        } catch (RunNotFound) {
        }

        self::assertNotNull(ChatRunAsking::open($this->stored($state->runId)));
        self::assertSame([], $this->messages);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function badAnswers(): iterable
    {
        yield 'no list' => ['B'];
        yield 'an option the question does not have' => [[['id' => 'budget', 'option' => 7]]];
        yield 'an option for a question without options' => [[['id' => 'width', 'option' => 0]]];
        yield 'a question that was not asked' => [[['id' => 'colour', 'text' => 'black']]];
        yield 'the same question twice' => [[['id' => 'budget', 'option' => 0], ['id' => 'budget', 'option' => 1]]];
        yield 'neither option nor text' => [[['id' => 'budget']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAnswers')]
    public function testAnswersThatDoNotFitAreRefusedAndTheRunKeepsWaiting(mixed $answers): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open();
        $this->drain();

        try {
            $this->asking()->answer($state->runId, self::USER_ID, $answers);
            self::fail('Answers that do not fit were taken.');
        } catch (ChatRunInvalidAnswers) {
        }

        self::assertSame(ChatRunStatus::Waiting, $this->stored($state->runId)->status);
    }

    public function testARunThatAsksNothingTakesNoAnswer(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Hello.')));
        $state = $this->open();
        $this->drain();

        $this->expectException(ChatRunNotAsking::class);
        $this->asking()->answer($state->runId, self::USER_ID, []);
    }

    public function testACallTheCardCannotShowIsToldToTheModelAndTheRunGoesOn(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, ['questions' => []]),
            ScriptedChatRunModel::says('I will go on without asking.'),
        ));
        $state = $this->open();

        $this->drain();

        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
        self::assertSame(ChatRunQuestions::INVALID, $model->calls[1]['messages'][3]['content']);
    }

    public function testAQuestionWaitsWithoutADeadlineAndItsCheckpointIsKeptAlive(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();
        $this->drain();

        // Ten days, read by the reaper once a day: far past the lifetime of an idle checkpoint.
        for ($day = 0; $day < 10; ++$day) {
            $this->clock->modify('+'.ChatRunReapPolicy::KEEP_ALIVE_SECONDS.' seconds');
            $this->reaper()->reap();
        }

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        self::assertNotNull(ChatRunAsking::open($stored));
        self::assertSame([], $this->bus->queued);

        $this->asking()->answer($state->runId, self::USER_ID, [['id' => 'budget', 'option' => 2], ['id' => 'width', 'text' => '90']]);
        $this->forward();
        $this->drain();
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testAQuestionInADeletedChatIsNotKeptAlive(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open();
        $this->drain();

        for ($day = 0; $day < 4; ++$day) {
            $this->clock->modify('+'.ChatRunReapPolicy::KEEP_ALIVE_SECONDS.' seconds');
            $this->reaper(chatExists: false)->reap();
        }

        self::assertNull($this->store->load($state->runId));
    }

    public function testAStoppedRunThatAsksEndsAsStopped(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open();
        $this->drain();
        $this->store->runs()->requestCancel($state->runId);

        self::assertSame(1, $this->reaper()->reap()['waited']);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::StoppedByUser, $stored->end);
        self::assertNull(ChatRunAsking::open($stored));
    }

    public function testQuestionsAreCutToWhatTheCardShows(): void
    {
        self::assertNull(ChatRunQuestions::parse(['questions' => array_fill(0, 5, ['id' => 'a', 'text' => 'A?'])]), 'Five questions are one too many.');
        self::assertNull(ChatRunQuestions::parse(['questions' => [['id' => 'a', 'text' => 'A?', 'options' => ['1', '2', '3', '4', '5', '6']]]]), 'Six options are one too many.');
        self::assertNull(ChatRunQuestions::parse(['questions' => [['id' => 'a', 'text' => ' ']]]));

        $parsed = ChatRunQuestions::parse(['questions' => [
            ['id' => 'Same Id!', 'text' => str_repeat('x', 400), 'options' => ['yes', 'no'], 'recommended' => 5, 'allow_text' => false],
            ['id' => 'sameid', 'text' => 'Again?', 'allow_text' => false],
        ]]);

        self::assertNotNull($parsed);
        self::assertSame(['sameid', 'sameid-2'], array_column($parsed, 'id'));
        self::assertSame(ChatRunQuestions::MAX_QUESTION_CHARS, mb_strlen($parsed[0]['text']));
        self::assertNull($parsed[0]['recommended'], 'A recommendation that names no option is dropped.');
        self::assertFalse($parsed[0]['allowText']);
        self::assertTrue($parsed[1]['allowText']);
    }

    public function testAQuestionCanTakeSeveralAnswers(): void
    {
        $several = ['questions' => [
            ['id' => 'first', 'text' => 'Which matter most?', 'options' => ['Desk', 'Chair', 'Lamp'], 'multiple' => true, 'recommended' => 0],
            ['id' => 'one', 'text' => 'Only one option?', 'options' => ['Yes'], 'multiple' => true],
        ]];
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, $several),
            ScriptedChatRunModel::says('Start with the chair.'),
        ));
        $state = $this->open('I want a desk, a chair and a lamp.');
        $this->drain();

        $asked = ChatRunAsking::open($this->stored($state->runId));
        self::assertNotNull($asked);
        self::assertTrue($asked[0]['multiple'] ?? false);
        self::assertNull($asked[0]['recommended'], 'Nothing is recommended where several may be ticked.');
        self::assertFalse($asked[1]['multiple'] ?? true, 'One option is nothing to tick several of.');

        $this->asking()->answer($state->runId, self::USER_ID, [
            ['id' => 'first', 'options' => [2, 0, 2], 'text' => ' a rug '],
            ['id' => 'one', 'option' => 0],
        ]);
        $this->forward();
        $this->drain();

        $content = $model->calls[1]['messages'][3]['content'];
        self::assertStringContainsString('first (Which matter most?): Desk; Lamp; a rug', $content, 'Each ticked option once, in the order of the question, then what was typed.');
        self::assertStringContainsString('one (Only one option?): Yes', $content);
    }

    public function testSeveralAnswersMustNameOptionsOfTheQuestion(): void
    {
        $questions = ChatRunQuestions::parse(['questions' => [
            ['id' => 'first', 'text' => 'Which matter most?', 'options' => ['Desk', 'Chair'], 'multiple' => true, 'allow_text' => false],
        ]]);
        self::assertNotNull($questions);

        self::assertNull(ChatRunQuestions::accept($questions, [['id' => 'first', 'options' => []]]), 'Nothing ticked is no answer.');
        self::assertNull(ChatRunQuestions::accept($questions, [['id' => 'first', 'options' => [0, 5]]]), 'An index outside the options is refused.');
        self::assertNull(ChatRunQuestions::accept($questions, [['id' => 'first', 'options' => ['0']]]), 'An index is a number.');
        self::assertNull(ChatRunQuestions::accept($questions, [['id' => 'first', 'options' => [], 'text' => 'a rug']]), 'Typed text counts only where the question takes it.');
        self::assertNull(ChatRunQuestions::accept($questions, [['id' => 'first', 'option' => 1]]), 'A single option is not the shape of several.');
        $accepted = ChatRunQuestions::accept($questions, [['id' => 'first', 'options' => [1, 0]]]);
        self::assertNotNull($accepted);
        self::assertSame([0, 1], $accepted[0]['options'] ?? null);
        self::assertSame('Desk; Chair', ChatRunQuestions::pairs($questions, $accepted)[0]['answer']);
    }

    public function testAChatMessageAnswersTheQuestionsAndEndsTheRunWithoutAWord(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open('Find me a hob.');
        $this->drain();

        $asked = $this->messageAnswer($state->runId, Run::STATUS_WAITING)->take(self::CHAT_ID, self::USER_ID);

        self::assertNotNull($asked);
        self::assertSame(['budget', 'width'], array_column($asked, 'id'));
        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::AnsweredInChat, $stored->end);
        self::assertSame(ChatRunStatus::Completed, $stored->status);
        self::assertSame([], $stored->pending);
        self::assertSame('', ChatRunDelivery::text($stored), 'The run adds no word: the message gets its own answer.');
        self::assertCount(1, $model->calls, 'The run calls no model again.');
        self::assertSame([], $this->bus->queued);
        self::assertSame([ChatRunEvents::RESUMED, ChatRunEvents::ENDED], \array_slice($this->eventNames($state->runId), -2));
        self::assertNotContains(ChatRunEnd::AnsweredInChat, ChatRunContinuation::ENDS, 'Nothing is left to keep going with.');

        // The card's answers come too late, and a second message finds nothing to close.
        self::assertNull($this->messageAnswer($state->runId, Run::STATUS_WAITING)->take(self::CHAT_ID, self::USER_ID));
        $this->expectException(ChatRunNotAsking::class);
        $this->asking()->answer($state->runId, self::USER_ID, [['id' => 'budget', 'option' => 0]]);
    }

    public function testAMessageClosesOnlyAWaitingQuestionOfItsOwnChat(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $state = $this->open('Find me a hob.');
        $this->drain();

        self::assertNull($this->messageAnswer($state->runId, Run::STATUS_COMPLETED)->take(self::CHAT_ID, self::USER_ID), 'A run whose row has ended is not looked at.');
        self::assertNull($this->messageAnswer($state->runId, Run::STATUS_WAITING)->take(self::CHAT_ID + 1, self::USER_ID), 'A run of another chat stays open.');
        self::assertNull($this->messageAnswer($state->runId, Run::STATUS_WAITING)->take(self::CHAT_ID, self::STRANGER_ID), 'Another person starts no run here.');
        self::assertNotNull(ChatRunAsking::open($this->stored($state->runId)));
    }

    public function testAMessageDoesNotOverrideAnswersTheCardAlreadySent(): void
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO),
            ScriptedChatRunModel::says('Done.'),
        ));
        $state = $this->open();
        $this->drain();
        $this->asking()->answer($state->runId, self::USER_ID, [['id' => 'budget', 'option' => 0], ['id' => 'width', 'text' => '60']]);

        self::assertNull($this->messageAnswer($state->runId, Run::STATUS_WAITING)->take(self::CHAT_ID, self::USER_ID));
        self::assertNull($this->stored($state->runId)->end, 'The run goes on with the card\'s answers.');
    }

    public function testAMessageOfAnIncognitoSessionAnswersItsWaitingRun(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls(ChatRunQuestions::NAME, self::TWO)));
        $session = IncognitoSecret::fromHeader(str_repeat('a', 43))?->hash;
        self::assertNotNull($session);
        $sessions = $this->sessions();
        self::assertTrue($sessions->keepAlive(self::USER_ID, $session));
        $state = $this->open('Find me a hob.', $session);
        $sessions->addRun($session, $state->runId);
        $this->drain();
        $answer = $this->messageAnswer($state->runId, Run::STATUS_WAITING);

        self::assertNull($answer->takeIncognito($session, self::STRANGER_ID), 'Another account owns no part of the session.');
        self::assertNull($answer->takeIncognito(hash('sha256', 'another tab'), self::USER_ID), 'Another tab of the same person is another session.');
        self::assertNull($answer->take(0, self::USER_ID), 'A run without a chat is never a chat\'s run.');
        self::assertNotNull(ChatRunAsking::open($this->stored($state->runId)));

        $asked = $answer->takeIncognito($session, self::USER_ID);

        self::assertSame(['budget', 'width'], array_column($asked ?? [], 'id'));
        self::assertSame(ChatRunEnd::AnsweredInChat, $this->stored($state->runId)->end);
        self::assertNull($answer->takeIncognito($session, self::USER_ID), 'A second message finds nothing to close.');
    }

    /** The rows a person's chat holds: the run under test, in the given status, for its starter only. */
    private function messageAnswer(string $runId, string $status): ChatRunMessageAnswer
    {
        $rows = $this->createStub(RunRepository::class);
        $rows->method('chatRunsStartedBy')->willReturnCallback(static function (int $userId, int $chatId) use ($runId, $status): array {
            if (self::USER_ID !== $userId) {
                return [];
            }
            $run = new Run($runId, Run::KIND_CHAT, self::USER_ID, ChatRunRecords::ORIGIN, 'Question', 0);
            $run->progress($status, null, 0, 0, null, 0);

            return [$run];
        });

        return new ChatRunMessageAnswer($rows, $this->store, $this->handler, $this->events, $this->sessions());
    }

    private function sessions(): IncognitoSessions
    {
        return new IncognitoSessions($this->keys);
    }

    private function asking(): ChatRunAsking
    {
        $records = $this->createStub(ChatRunRecords::class);
        $records->method('forCaller')->willReturnCallback(static fn (string $runId, int $userId): ?Run => self::USER_ID === $userId ? new Run($runId, Run::KIND_CHAT, self::USER_ID, ChatRunRecords::ORIGIN, 'Question', 0) : null);

        return new ChatRunAsking($records, $this->store, $this->handler, new MessengerChatRunUnitBus($this->messenger()), $this->events);
    }

    private function reaper(bool $chatExists = true): RunReaper
    {
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('count')->willReturn($chatExists ? 1 : 0);
        $rows = $this->createStub(ApprovalRepository::class);
        $resume = new ChatRunResume($rows, new ChatRunApprovals($rows, $this->clock, ApprovalArgsFactory::create()), $this->store, $this->handler, new MessengerChatRunUnitBus($this->messenger()), $this->events);
        $policy = new ChatRunReapPolicy($this->store, $rows, new ChatRunApprovals($rows, $this->clock, ApprovalArgsFactory::create()), $resume, $this->step, $this->handler, $this->createStub(ChatRunMediaWake::class), $chats);

        return new RunReaper($this->store->runs(), $policy, $this->bus, $this->clock, new NullLogger(), ChatRunUnitHandler::LEASE_MS);
    }

    private function messenger(): MessageBusInterface
    {
        $messenger = $this->createStub(MessageBusInterface::class);
        $messenger->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($message instanceof RunChatUnit) {
                $this->messages[] = $message;
            }

            return new Envelope($message);
        });

        return $messenger;
    }

    /** Hands the units the answer queued to the test's bus. */
    private function forward(): void
    {
        foreach ($this->messages as $message) {
            $this->bus->dispatch($message->runId(), $message->unit(), $message->seq(), 0);
        }
        $this->messages = [];
    }

    public function testTheLoopRulesSendAQuestionBackThroughTheCard(): void
    {
        $rules = ChatLoopPrompt::rules();

        self::assertStringContainsString(ChatRunQuestions::NAME, $rules);
        self::assertStringContainsString('never into the text of your answer', $rules);
    }

    public function testTheLoopRulesAskForIndependentCallsInOneReply(): void
    {
        $rules = ChatLoopPrompt::rules();

        self::assertStringContainsString("do not need each other's results, make them in the same reply", $rules);
        self::assertStringContainsString('only when it needs the result of an earlier one', $rules);
    }
}
