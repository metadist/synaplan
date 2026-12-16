<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunState;

/**
 * The check before a chat run's answer is delivered (03 §3.2): a fixed rule
 * on the statements that cite a page the run read. A number or a date the
 * cited pages do not hold moves the statement's links to the pages of the run
 * that hold it, or costs the statement its links; the statement stays. No model is asked, nothing is rewritten and no note is added.
 */
final class ChatRunCheckTest extends ChatLoopCase
{
    private const SEARCH = "Web Search Results for: \"release\"\n\nFound 3 results:\n\n"
        ."[1] Changelog 4.2\nURL: https://example.com/changelog/\nDescription: Release 4.2 fixed the login on 3 March 2026.\n\n"
        ."[2] Sync notes\nURL: https://blog.example.org/sync\nDescription: The sync got faster. Oil the worktop for 10 to 15 minutes.\n\n"
        ."[3] Hob test\nURL: https://hobs.example.net/test\nDescription: The AEG hob costs £799. Let the oil soak in for 15 to 20 minutes.\n\n";

    private const BACKED = 'Release 4.2 fixed the login on 3 March 2026 ([Changelog](https://example.com/changelog)).';
    private const UNBACKED = 'The sync is now 70 times faster, says [the blog](https://blog.example.org/sync).';

    public function testAStatementItsPageBacksStaysAsItIs(): void
    {
        $state = $this->runAnswering(self::BACKED);

        $stored = $this->stored($state->runId);
        self::assertSame('', $stored->note);
        self::assertSame(self::BACKED, ChatRunDelivery::text($stored));
        self::assertSame(['statements' => 1, 'flagged' => 0, 'unlinked' => 0, 'relinked' => 0], $this->checked($state->runId));
    }

    public function testANumberThePageDoesNotHoldCostsTheStatementItsLink(): void
    {
        $answer = self::BACKED.' '.self::UNBACKED;
        $state = $this->runAnswering($answer);

        $stored = $this->stored($state->runId);
        $plain = self::BACKED.' The sync is now 70 times faster, says the blog.';
        self::assertSame($plain, $stored->answer);
        self::assertSame($plain, $stored->said, 'the delivered text changes with it');
        self::assertSame('', ChatRunDelivery::rest($stored));
        self::assertSame('', $stored->note, 'no note under the answer');
        self::assertSame(
            ['statements' => 2, 'flagged' => 1, 'unlinked' => 1, 'relinked' => 0, 'replaced' => ['from' => $answer, 'to' => $plain]],
            $this->checked($state->runId),
        );
    }

    public function testAPriceThePageGivesAnotherWayLosesItsLink(): void
    {
        $state = $this->runAnswering('The AEG hob costs £559 [hobs.example.net](https://hobs.example.net/test).');

        self::assertSame('The AEG hob costs £559.', ChatRunDelivery::text($this->stored($state->runId)));
    }

    public function testADateThePageDoesNotHoldLosesItsLink(): void
    {
        $state = $this->runAnswering('Release 4.2 fixed the login on 5 March 2026 [Changelog](https://example.com/changelog).');

        self::assertSame('Release 4.2 fixed the login on 5 March 2026.', ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(1, $this->checked($state->runId)['unlinked'] ?? null);
    }

    /** A page writes a name another way, and a rule cannot tell: names and wording are not judged. */
    public function testANameOrAClaimWithoutAFigureIsNotJudged(): void
    {
        $answer = 'The fix came from Ada Lovelace and made every login safer [Changelog](https://example.com/changelog).';
        $state = $this->runAnswering($answer);

        self::assertSame($answer, ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(['statements' => 1, 'flagged' => 0, 'unlinked' => 0, 'relinked' => 0], $this->checked($state->runId));
    }

    public function testFiguresFromTwoCitedPagesAreReadTogether(): void
    {
        $answer = 'Let the oil soak in for 10 to 20 minutes ([Sync notes](https://blog.example.org/sync), [Hob test](https://hobs.example.net/test)).';
        $state = $this->runAnswering($answer);

        self::assertSame($answer, ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(0, $this->checked($state->runId)['flagged'] ?? null);
    }

    /** The model often names the official page for a figure another result showed: the link goes where the figure is. */
    public function testAFigureOnAnotherPageOfTheRunMovesTheLinkThere(): void
    {
        $answer = 'The AEG hob costs £799 [example.com](https://example.com/changelog).';
        $state = $this->runAnswering($answer);

        $moved = 'The AEG hob costs £799 [hobs.example.net](https://hobs.example.net/test).';
        $stored = $this->stored($state->runId);
        self::assertSame($moved, $stored->answer);
        self::assertSame($moved, $stored->said);
        self::assertSame(
            ['statements' => 1, 'flagged' => 1, 'unlinked' => 0, 'relinked' => 1, 'replaced' => ['from' => $answer, 'to' => $moved]],
            $this->checked($state->runId),
        );
    }

    public function testAPageThatHoldsOneOfTheFiguresStaysBesideTheOneThatHoldsTheRest(): void
    {
        $state = $this->runAnswering('Release 4.2 came while the AEG hob cost £799 ([Changelog](https://example.com/changelog)).');

        self::assertSame(
            'Release 4.2 came while the AEG hob cost £799 [example.com](https://example.com/changelog), [hobs.example.net](https://hobs.example.net/test).',
            ChatRunDelivery::text($this->stored($state->runId)),
        );
    }

    public function testAFigureOnNoPageOfTheRunStillCostsTheLink(): void
    {
        $state = $this->runAnswering('The AEG hob costs £799 and weighs 43 kg [Hob test](https://hobs.example.net/test).');

        self::assertSame('The AEG hob costs £799 and weighs 43 kg.', ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(['unlinked' => 1, 'relinked' => 0], array_intersect_key((array) $this->checked($state->runId), ['unlinked' => 1, 'relinked' => 1]));
    }

    public function testEveryOtherStatementKeepsItsLinks(): void
    {
        $state = $this->runAnswering("- The AEG hob costs £799 [Hob test](https://hobs.example.net/test).\n- The sync is 70 times faster [Sync notes](https://blog.example.org/sync).\n- Release 4.2 fixed the login [Changelog](https://example.com/changelog).");

        self::assertSame(
            "- The AEG hob costs £799 [Hob test](https://hobs.example.net/test).\n- The sync is 70 times faster.\n- Release 4.2 fixed the login [Changelog](https://example.com/changelog).",
            ChatRunDelivery::text($this->stored($state->runId)),
        );
    }

    public function testAnAnswerThatLinksNoPageOfThisRunIsNotChecked(): void
    {
        $answer = 'Release 4.2 shipped 9 fixes, see [the tracker](https://tracker.example.net/42). Without a link: it has 12 new options.';
        $state = $this->runAnswering($answer);

        $stored = $this->stored($state->runId);
        self::assertSame('', $stored->note);
        self::assertSame($answer, ChatRunDelivery::text($stored));
        self::assertNotContains(ChatRunEvents::CHECKED, $this->eventNames($state->runId));
    }

    public function testALineThatOnlyNamesASourceIsNotAStatement(): void
    {
        $state = $this->runAnswering("Release 4.2 fixed the login.\n\nSource: [Changelog 4.2](https://example.com/changelog/)");

        self::assertNotContains(ChatRunEvents::CHECKED, $this->eventNames($state->runId));
    }

    public function testTheTextOfALinkIsNotCheckedAsAClaim(): void
    {
        $answer = 'Release 4.2 fixed the login, as the [Changelog of 2019, part 7](https://example.com/changelog) reports.';
        $state = $this->runAnswering($answer);

        self::assertSame($answer, ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(['statements' => 1, 'flagged' => 0, 'unlinked' => 0, 'relinked' => 0], $this->checked($state->runId));
    }

    public function testAPageInBracketsAfterTheSentenceIsChecked(): void
    {
        $state = $this->runAnswering('Release 4.2 fixed the login on 3 March 2026. (https://example.com/changelog) The sync is now 70 times faster. (https://blog.example.org/sync)');

        self::assertSame(2, $this->checked($state->runId)['statements'] ?? null);
        self::assertSame(1, $this->checked($state->runId)['flagged'] ?? null);
    }

    /** A named link after the full stop cites the sentence before it, so that sentence is the one judged. */
    public function testANamedLinkAfterTheFullStopLosesItsLinkWhenUnbacked(): void
    {
        $state = $this->runAnswering('The login fix is in release 4.2. [Changelog](https://example.com/changelog) The sync got 70 times faster. [blog.example.org](https://blog.example.org/sync)');

        self::assertSame(1, $this->checked($state->runId)['unlinked'] ?? null);
        self::assertSame('The login fix is in release 4.2. [Changelog](https://example.com/changelog) The sync got 70 times faster.', ChatRunDelivery::text($this->stored($state->runId)));
    }

    public function testAStatementWhoseLinkTextHasAPeriodIsChecked(): void
    {
        $state = $this->runAnswering('The sync is now 70 times faster, says [Example Inc. Engineering Blog](https://blog.example.org/sync).');

        self::assertSame(1, $this->checked($state->runId)['flagged'] ?? null);
    }

    public function testAStoppedRunIsNotChecked(): void
    {
        $model = $this->model(new ScriptedChatRunModel());
        $state = $this->open();
        $this->store->runs()->requestCancel($state->runId);

        $this->drain();

        self::assertSame(ChatRunEnd::StoppedByUser, $this->stored($state->runId)->end);
        self::assertNotContains(ChatRunEvents::CHECKED, $this->eventNames($state->runId));
        self::assertSame([], $model->calls);
    }

    private function runAnswering(string $answer, bool $search = true): ChatRunState
    {
        $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'release']),
            ScriptedChatRunModel::says($answer),
        ));
        if ($search) {
            $this->tools->results['web_search'] = self::SEARCH;
        }
        $state = $this->open();
        $this->drain();
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);

        return $state;
    }

    /** @return array<string, mixed>|null */
    private function checked(string $runId): ?array
    {
        foreach ($this->events->replay($runId, 0) as $event) {
            if (ChatRunEvents::CHECKED === $event['event']) {
                return $event['data'];
            }
        }

        return null;
    }
}
