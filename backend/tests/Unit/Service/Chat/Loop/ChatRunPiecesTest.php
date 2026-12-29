<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Run;
use App\Repository\ConfigRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatLoopPrompt;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunCostGuard;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunReader;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunWrapUp;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Run\RunNotFound;
use App\Tests\Support\ChatOfOnePerson;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChatRunPiecesTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function switches(): iterable
    {
        yield 'no row, no env' => ['', null, false];
        yield 'row on' => ['', '1', true];
        yield 'row off' => ['', '0', false];
        yield 'env pins on over the row' => ['1', '0', true];
        yield 'env pins off over the row' => ['0', '1', false];
        yield 'env garbage follows the row' => ['maybe', '1', true];
        yield 'row says admins: on for someone' => ['', 'admins', true];
        yield 'env says admins over the row' => ['admins', '0', true];
        yield 'env pins off over admins' => ['0', 'admins', false];
    }

    /**
     * @return iterable<string, array{string, ?string, ?bool, bool}>
     */
    public static function people(): iterable
    {
        yield 'off: not even an admin' => ['', '0', true, false];
        yield 'on: a member' => ['', '1', false, true];
        yield 'on: nobody is looked up' => ['1', null, null, true];
        yield 'admins by the row: an admin' => ['', 'admins', true, true];
        yield 'admins by the row: a member' => ['', 'admins', false, false];
        yield 'admins by the variable: a member' => ['admins', '1', false, false];
        yield 'admins by the variable, any casing: an admin' => [' Admins ', '0', true, true];
        yield 'admins: an account that is gone' => ['admins', null, null, false];
        yield 'a row that names nothing is off' => ['', 'everyone', true, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('people')]
    public function testWhileTheSwitchSaysAdminsOnlyAdminsGetTheLoop(string $env, ?string $row, ?bool $admin, bool $allowed): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn($row);
        $users = $this->createStub(\App\Repository\UserRepository::class);
        if (null !== $admin) {
            $user = $this->createStub(\App\Entity\User::class);
            $user->method('isAdmin')->willReturn($admin);
            $users->method('find')->willReturn($user);
        }

        self::assertSame($allowed, (new ChatLoopConfig($config, $env, $users))->allows(7));
    }

    public function testAdminsOnlyNeedsAnAccountToLookUp(): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('admins');

        self::assertFalse((new ChatLoopConfig($config, ''))->allows(7));
        self::assertFalse((new ChatLoopConfig($config, '', $this->createStub(\App\Repository\UserRepository::class)))->allows(null));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('switches')]
    public function testTheLoopIsOffUnlessSwitchedOn(string $env, ?string $row, bool $on): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn($row);

        self::assertSame($on, (new ChatLoopConfig($config, $env))->isEnabled());
    }

    public function testOnlyAChatRunPrefixWithAValidIdNamesARun(): void
    {
        self::assertSame(self::RUN_ID, ChatRunApprovals::runOf(ChatRunApprovals::requestedBy(self::RUN_ID)));
        self::assertNull(ChatRunApprovals::runOf('chat:12'));
        self::assertNull(ChatRunApprovals::runOf('chat_run:12'));
        self::assertNull(ChatRunApprovals::runOf('chat_run:'.self::RUN_ID.':x'));
    }

    public function testEveryEndWithoutAnAnswerHasASentenceInEveryLocale(): void
    {
        foreach (ChatRunEnd::cases() as $end) {
            if (\in_array($end, [ChatRunEnd::Answered, ChatRunEnd::Finished], true)) {
                self::assertSame('', $end->sentence('en'), 'An answered run shows its answer, no sentence.');
                continue;
            }
            if (\in_array($end, [ChatRunEnd::StoppedByUser, ChatRunEnd::AnsweredInChat], true)) {
                self::assertSame('', $end->sentence('en'), 'A run its person stopped or answered in the chat says nothing more.');
                continue;
            }
            foreach (['en', 'de', 'es', 'fr', 'tr'] as $locale) {
                self::assertNotSame('', $end->sentence($locale), $end->value.' '.$locale);
            }
        }
        self::assertSame(ChatRunEnd::BudgetUsed->sentence('en'), ChatRunEnd::BudgetUsed->sentence('xx'));
    }

    /** Everybody in the chat reads the answer, and the budget is a matter of the person who asked. */
    public function testAChatOfSeveralPeopleIsNotToldAboutTheBudgetOfOne(): void
    {
        foreach (['en' => 'budget', 'de' => 'budget', 'es' => 'presupuesto', 'fr' => 'budget', 'tr' => 'bütçe'] as $locale => $budget) {
            foreach ([ChatRunEnd::BudgetUsed, ChatRunEnd::PayerEmpty] as $end) {
                self::assertStringContainsStringIgnoringCase($budget, $end->sentence($locale));
                self::assertStringNotContainsStringIgnoringCase($budget, $end->sentence($locale, shared: true));
            }
            self::assertStringNotContainsStringIgnoringCase($budget, ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, $locale, shared: true));
            self::assertNotSame('', ChatRunWrapUp::opening(ChatRunEnd::PayerEmpty, $locale, shared: true));
            self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::Circling, $locale), ChatRunWrapUp::opening(ChatRunEnd::Circling, $locale, shared: true));
        }
        foreach ([ChatRunCostGuard::note(true), ChatLoopPrompt::LOW_BUDGET_SHARED, ChatRunWrapUp::instruction(ChatRunEnd::PayerEmpty, true)] as $told) {
            self::assertStringNotContainsStringIgnoringCase('budget', $told);
        }
        self::assertSame([], ChatRunCostGuard::withoutNote([['role' => 'user', 'content' => ChatRunCostGuard::note(true)], ['role' => 'user', 'content' => ChatRunCostGuard::note(false)]]));

        $stopped = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'de', '', [], 1);
        $stopped->shared = true;
        $stopped->finish(ChatRunEnd::BudgetUsed);
        self::assertSame('Ich habe aufgehört, weil ein Nutzungslimit erreicht ist.', ChatRunDelivery::text($stopped));
    }

    public function testTheDeliveredTextIsTheAnswerOrTheSentenceForWhyTheRunEnded(): void
    {
        $answered = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'de', '', [], 1);
        $answered->finish(ChatRunEnd::Answered, 'Die Antwort.');
        $stopped = new ChatRunState(self::RUN_ID, 7, 11, null, null, null, 'de', '', [], 1);
        $stopped->finish(ChatRunEnd::BudgetUsed);

        self::assertSame('Die Antwort.', ChatRunDelivery::text($answered));
        self::assertSame(ChatRunEnd::BudgetUsed->sentence('de'), ChatRunDelivery::text($stopped));
    }

    public function testTheEventsOfARunAreReadOnlyByWhoStartedIt(): void
    {
        $clock = new MockClock('2026-11-20 09:00:00');
        $run = new Run(self::RUN_ID, Run::KIND_CHAT, 7, ChatRunRecords::ORIGIN, 'job', 1);
        $run->setStartedBy(7);
        $runs = $this->createStub(RunRepository::class);
        $runs->method('findOneByUuid')->willReturnCallback(static fn (string $id): ?Run => self::RUN_ID === $id ? $run : null);
        $reader = new ChatRunReader(new ChatRunRecords($runs, $clock, new IncognitoSessions(new MemoryRunKeys($clock)), ChatOfOnePerson::writers()), new ChatRunEvents(new MemoryRunKeys($clock)));

        $reader->assertCaller(self::RUN_ID, 7);
        foreach ([[self::RUN_ID, 8], [self::RUN_ID, 0], ['01JD6Q3Z8Y9X7W6V5T4S3R2Q1Q', 7], ['../run', 7]] as [$id, $caller]) {
            try {
                $reader->events($id, $caller);
                self::fail('Another caller must not read the run.');
            } catch (RunNotFound) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** In a chat of somebody else a run is read by who started it, as long as they may read the chat. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhoWasTakenOutOfTheChatReachesNoRunInIt(bool $stillReads): void
    {
        $run = new Run(self::RUN_ID, Run::KIND_CHAT, 9, ChatRunRecords::ORIGIN, 'job', 1);
        $run->setStartedBy(9);
        $run->setChatId(5);
        $runs = $this->createStub(RunRepository::class);
        $runs->method('findOneByUuid')->willReturn($run);
        $runs->method('chatRunsStartedBy')->willReturn([$run]);
        $writers = $this->createStub(ChatWriters::class);
        $writers->method('stillReads')->willReturnCallback(static fn (int $person, ?int $chat): bool => $stillReads && [9, 5] === [$person, $chat]);
        $records = new ChatRunRecords($runs, new MockClock(), $this->createStub(IncognitoSessions::class), $writers);

        self::assertSame($stillReads ? $run : null, $records->forCaller(self::RUN_ID, 9));
        self::assertSame($stillReads ? [$run] : [], $records->startedBy(9, 5, 50));
    }

    public function testAResearchRowIsNotAChatRun(): void
    {
        $run = new Run(self::RUN_ID, Run::KIND_RESEARCH, 7, 'web_chat', 'job', 1);
        $runs = $this->createStub(RunRepository::class);
        $runs->method('findOneByUuid')->willReturn($run);

        self::assertNull((new ChatRunRecords($runs, new MockClock(), $this->createStub(IncognitoSessions::class), ChatOfOnePerson::writers()))->forCaller(self::RUN_ID, 7));
    }
}
