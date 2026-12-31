<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\Service\Research\Run\Ledger\EvidenceCard;
use App\Service\Research\Run\Ledger\PassageText;
use App\Service\Research\Run\ResearchDepth;
use App\Service\Research\Run\ResearchFollowUp;
use App\Service\Research\Run\ResearchStatus;

/**
 * Checks the report. The free check runs first and costs nothing. The
 * checker model then judges every cited statement that passed it, a few per
 * call. A statement that is not supported is deleted, not written back under
 * Not confirmed, and the report ends with the count.
 *
 * When a thorough run has a partial statement, it tries one revision that
 * keeps the supported part, and the checker reads what changed. If that
 * revision adds a fact, keeps a rejected statement or is not supported, the
 * removal stands. Without a partial statement a revision could only remove,
 * so no call is made.
 *
 * A statement the checker did not get to (the budget ran out, the person
 * stopped the run, or no answer came) is removed the same way, and the paid
 * report is still delivered. When the checker does not answer at all,
 * sentences the draft check rejects against the passages or the quotes leave
 * and the rest stay.
 *
 * When the checker is the same model family as the writer, there is no
 * second opinion: a sentence stays only when a source quote inside the
 * brief's dates supports it.
 */
final readonly class CheckStage implements ResearchStage
{
    /** One call writes the revision, one reads what it changed. */
    private const REVISION_CALLS = 2;

    public function __construct(
        private StageCall $calls,
        private DraftCheck $draft,
        private CheckJudge $judge,
        private CheckRevision $revision = new CheckRevision(new DraftCheck()),
    ) {
    }

    public function run(StageContext $ctx): StageResult
    {
        $stored = $ctx->state->ledger->report();
        if (null === $stored || '' === trim($stored)) {
            return new StageResult('deliver');
        }
        $prepared = CitationMarks::prepare($stored);
        $original = $prepared['report'];
        $ctx->state->ledger->setReport($original);
        $ctx->state->advance(ResearchStatus::Checking);
        $ctx->events->append($ctx->state->ref->id, 'checking', []);

        if ($ctx->roles->checkerSameFamily) {
            return $this->quoteOnly($ctx, $original, $prepared['plan']);
        }

        $passages = $this->passages($ctx);
        $sorted = $this->withoutPlan(
            $this->sort(CheckReport::withoutNotConfirmed($original), $passages, EvidenceWindow::freshIds($ctx->state->ledger), $this->hints($ctx)),
            $prepared['plan'],
            $original,
        );
        $ask = $sorted['ask'];
        $carried = [];
        if (ResearchFollowUp::REVISE === $ctx->state->followUp && $ctx->state->priorChecked) {
            [$ask, $carried] = ChangedSentences::split($ctx->state->priorReport ?? '', $sorted['ask']);
        }
        if ([] !== $ask && !$ctx->state->budget->canCall()) {
            $ctx->state->noteLimitHit();
        }
        $verdicts = $this->judge->verdicts($ctx, $ask);
        if ($verdicts instanceof StageResult) {
            return $verdicts;
        }
        foreach ($carried as $item) {
            $verdicts[$item['id']] = ['verdict' => 'supported', 'part' => ''];
        }
        if ([] === $verdicts && [] !== $sorted['ask']) {
            return $this->deliverUnchecked($ctx, $original, $prepared['plan']);
        }

        $verdicts = CheckVerdicts::onePerStatement($sorted['ask'], $verdicts);
        CheckVerdictEvents::announce($ctx, $sorted, $verdicts);
        $counts = $this->counts($sorted, $verdicts);
        $brief = $ctx->state->ledger->brief();
        $language = null !== $brief ? $brief->language : 'en';
        $sameProvider = $ctx->roles->checkerSameFamily;
        $report = CheckReport::apply($original, $sorted['drop'], $this->labels($verdicts), $sorted['ask'], $language, $counts, $sameProvider);
        $revised = $this->revise($ctx, $original, $passages, $sorted, $verdicts, $language, $report);
        if ($revised instanceof StageResult) {
            $this->record($ctx, $counts, $counts['supported'], 0);

            return $revised;
        }
        if (is_string($revised)) {
            $revised = CheckReport::excise($revised, $this->rejectedText($sorted, $verdicts));
            $tally = $this->tally($sorted, $verdicts);
            $counts = [
                'statements' => $tally['statements'],
                'supported' => $tally['supported'] + $tally['softened'],
                'removed' => $tally['removed'],
            ];
            $report = CheckReport::close($revised, $language, $counts, $sameProvider, $tally['softened']);
            $this->record($ctx, $counts, $tally['supported'], $tally['softened']);
            $ctx->state->ledger->setReport($report);

            return new StageResult('deliver');
        }
        $this->record($ctx, $counts, $counts['supported'], 0);
        $ctx->state->ledger->setReport($report);

        return new StageResult('deliver');
    }

    /**
     * One model family cannot check its own overview. A sentence stays only
     * when a verified quote from inside the brief's dates supports it.
     * Everything else is deleted.
     *
     * @param array<string, true> $plan
     */
    private function quoteOnly(StageContext $ctx, string $original, array $plan): StageResult
    {
        $passages = $this->quotePassages($ctx);
        $sorted = $this->withoutPlan(
            $this->sort(CheckReport::withoutNotConfirmed($original), $passages, EvidenceWindow::freshIds($ctx->state->ledger)),
            $plan,
            $original,
        );
        $verdicts = [];
        foreach ($sorted['ask'] as $item) {
            $verdicts[$item['id']] = ['verdict' => 'supported', 'part' => ''];
        }
        $counts = $this->counts($sorted, $verdicts);
        $brief = $ctx->state->ledger->brief();
        $language = null !== $brief ? $brief->language : 'en';
        $report = CheckReport::apply($original, $sorted['drop'], $this->labels($verdicts), $sorted['ask'], $language, $counts, true);
        $this->record($ctx, $counts, $counts['supported'], 0);
        $ctx->state->ledger->setReport($report);

        return new StageResult('deliver');
    }

    /**
     * The checker did not answer. A sentence stays when the cited words cover
     * it and the quote does too, or the reader's own sentence where there is
     * no quote: nobody read whether another figure of the passage belongs to
     * it. The lines above the passage do not count, for the same reason. What
     * stays is not counted as backed.
     *
     * @param array<string, true> $plan
     */
    private function deliverUnchecked(StageContext $ctx, string $original, array $plan): StageResult
    {
        $draft = CheckReport::withoutNotConfirmed($original);
        $freshIds = EvidenceWindow::freshIds($ctx->state->ledger);
        $known = array_column($this->sort($draft, $this->passages($ctx, above: false), $freshIds)['drop'], null, 'sentence');
        $sorted = $this->withoutPlan($this->sort($draft, $this->passages($ctx, cited: false), $freshIds), $plan, $original);
        foreach ($sorted['ask'] as $index => $item) {
            if (isset($known[$item['sentence']])) {
                $sorted['drop'][] = $known[$item['sentence']];
                unset($sorted['ask'][$index]);
            }
        }
        $counts = [
            'statements' => count($sorted['drop']) + count($sorted['ask']),
            'supported' => 0,
            'removed' => count($sorted['drop']),
        ];
        $brief = $ctx->state->ledger->brief();
        $language = null !== $brief ? $brief->language : 'en';
        $report = CheckReport::apply($original, $sorted['drop'], [], [], $language, $counts, $ctx->roles->checkerSameFamily);
        $this->record($ctx, $counts, 0, 0);
        $ctx->state->ledger->setReport($report);

        return new StageResult('deliver');
    }

    /**
     * @param array<string, string> $passages
     * @param list<string>|null     $freshIds evidence that counts for the question, or null when the brief sets no dates
     * @param array<string, string> $hints    what the checker is told beside the passages; the draft check never sees it
     *
     * @return array{drop: list<array{sentence: string, text: string, reason: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>}
     */
    private function sort(string $report, array $passages, ?array $freshIds = null, array $hints = []): array
    {
        $flagged = [];
        foreach ($this->draft->check($report, $passages) as $issue) {
            $flagged[PassageText::normalise($issue['statement'])] = $issue['reason'];
        }
        $drop = [];
        $ask = [];
        $number = 0;
        foreach (DraftSentences::placed($report) as ['sentence' => $sentence, 'context' => $context]) {
            $key = PassageText::normalise(DraftSentences::withoutMarkers($sentence));
            $bare = DraftSentences::bare($sentence);
            $reason = $flagged[$key] ?? null;
            if (null !== $reason) {
                $drop[] = ['sentence' => $sentence, 'text' => $bare, 'reason' => $reason];
                continue;
            }
            if (null !== $freshIds && [] !== $this->ids($sentence) && [] !== array_diff($this->ids($sentence), $freshIds)) {
                $drop[] = ['sentence' => $sentence, 'text' => $bare, 'reason' => 'stale'];
                continue;
            }
            if ([] === $this->ids($sentence)) {
                continue;
            }
            ++$number;
            $ask[] = [
                'id' => 'c'.$number,
                'sentence' => $sentence,
                'bare' => $bare,
                'context' => $context,
                'passages' => $this->citedText($this->ids($sentence), $passages, $hints),
            ];
        }

        return ['drop' => $drop, 'ask' => $ask];
    }

    /**
     * A sentence cited only as a plan point is not evidence. It leaves,
     * even when it names no number the draft check would catch.
     *
     * @param array{drop: list<array{sentence: string, text: string, reason: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, true>                                                                                                                                                       $plan
     *
     * @return array{drop: list<array{sentence: string, text: string, reason: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>}
     */
    private function withoutPlan(array $sorted, array $plan, string $report): array
    {
        $dropped = [];
        foreach ($sorted['drop'] as $item) {
            $dropped[PassageText::normalise($item['text'])] = true;
        }
        $ask = [];
        foreach ($sorted['ask'] as $item) {
            $key = PassageText::normalise($item['bare']);
            if (isset($plan[$key])) {
                if (!isset($dropped[$key])) {
                    $sorted['drop'][] = ['sentence' => $item['sentence'], 'text' => $item['bare'], 'reason' => 'plan_point'];
                    $dropped[$key] = true;
                }
                continue;
            }
            $ask[] = $item;
        }
        $sorted['ask'] = $ask;
        foreach (DraftSentences::split($report) as $sentence) {
            $bare = DraftSentences::bare($sentence);
            $key = PassageText::normalise($bare);
            if (!isset($plan[$key]) || isset($dropped[$key])) {
                continue;
            }
            $sorted['drop'][] = ['sentence' => $sentence, 'text' => $bare, 'reason' => 'plan_point'];
            $dropped[$key] = true;
        }

        return $sorted;
    }

    /**
     * @param array{drop: list<array{sentence: string, text: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, array{verdict: string, part: string}>                                                                                                       $verdicts
     *
     * @return list<string>
     */
    private function rejectedText(array $sorted, array $verdicts): array
    {
        $text = [];
        foreach ($sorted['drop'] as $item) {
            $text[] = $item['sentence'];
        }
        foreach ($sorted['ask'] as $item) {
            if ('supported' === ($verdicts[$item['id']]['verdict'] ?? 'unsupported')) {
                continue;
            }
            $text[] = $item['sentence'];
        }

        return $text;
    }

    /**
     * @param array{drop: list<array{sentence: string, text: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, array{verdict: string, part: string}>                                                                                                       $verdicts
     *
     * @return array{statements: int, supported: int, removed: int}
     */
    private function counts(array $sorted, array $verdicts): array
    {
        $supported = 0;
        foreach ($sorted['ask'] as $item) {
            if ('supported' === ($verdicts[$item['id']]['verdict'] ?? 'unsupported')) {
                ++$supported;
            }
        }
        $statements = count($sorted['drop']) + count($sorted['ask']);

        return [
            'statements' => $statements,
            'supported' => $supported,
            'removed' => $statements - $supported,
        ];
    }

    /**
     * @param array<string, array{verdict: string, part: string}> $verdicts
     *
     * @return array<string, string>
     */
    private function labels(array $verdicts): array
    {
        $flat = [];
        foreach ($verdicts as $id => $row) {
            $flat[$id] = $row['verdict'];
        }

        return $flat;
    }

    /**
     * @param array{drop: list<array{sentence: string, text: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, array{verdict: string, part: string}>                                                                                                       $verdicts
     *
     * @return array{statements: int, supported: int, softened: int, removed: int}
     */
    private function tally(array $sorted, array $verdicts): array
    {
        $supported = 0;
        $softened = 0;
        $removed = count($sorted['drop']);
        foreach ($sorted['ask'] as $item) {
            $verdict = $verdicts[$item['id']]['verdict'] ?? 'unsupported';
            if ('supported' === $verdict) {
                ++$supported;
            } elseif ('partial' === $verdict) {
                ++$softened;
            } else {
                ++$removed;
            }
        }

        return [
            'statements' => $supported + $softened + $removed,
            'supported' => $supported,
            'softened' => $softened,
            'removed' => $removed,
        ];
    }

    /**
     * @param array{statements: int, supported: int, removed: int} $counts
     */
    private function record(StageContext $ctx, array $counts, int $supported, int $softened): void
    {
        $ctx->state->ledger->setCheck($counts['statements'], $counts['supported'], $counts['removed']);
        $ctx->events->append($ctx->state->ref->id, 'check', [
            'statements' => $counts['statements'],
            'supported' => $supported,
            'softened' => $softened,
            'removed' => $counts['removed'],
            'same_provider' => $ctx->roles->checkerSameFamily,
        ]);
    }

    /**
     * @param array<string, string>                                                                                                                                     $passages
     * @param array{drop: list<array{sentence: string, text: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, array{verdict: string, part: string}>                                                                                                       $verdicts
     */
    private function revise(StageContext $ctx, string $original, array $passages, array $sorted, array $verdicts, string $language, string $fallback): string|StageResult|null
    {
        if (!$this->wantsRevision($ctx, $sorted, $verdicts)) {
            return null;
        }
        $ctx->state->ledger->setReport($fallback);
        $called = $this->calls->prose(
            $ctx,
            'writing',
            $ctx->roles->writer,
            ResearchPrompts::fill('tools:research_revise', [
                'NOT_CONFIRMED_TITLE' => CheckReport::notConfirmedTitle($language),
                'REPORT' => ResearchPrompts::data($original),
                'VERDICTS' => ResearchPrompts::data($this->verdictBlock($sorted, $verdicts)),
            ]),
            'Revise the report.',
        );
        if ($called instanceof StageResult) {
            return $called;
        }
        if (!$called instanceof ResearchModelReply || !$this->revision->acceptable($original, $called->text, $passages, $sorted, $verdicts)) {
            return null;
        }

        return $this->changedPartsHold($ctx, $original, $called->text, $passages);
    }

    /**
     * The revised text, or null when the checker does not support a cited
     * sentence the writer changed. The free comparison alone would let a figure pass
     * that the passage states about something else.
     *
     * @param array<string, string> $passages
     */
    private function changedPartsHold(StageContext $ctx, string $original, string $revised, array $passages): string|StageResult|null
    {
        [$changed] = ChangedSentences::split($original, $this->sort(CheckReport::withoutNotConfirmed($revised), $passages, null, $this->hints($ctx))['ask']);
        $verdicts = $this->judge->verdicts($ctx, $changed);
        if ($verdicts instanceof StageResult) {
            return $verdicts;
        }
        foreach ($changed as $item) {
            if (CheckVerdicts::SUPPORTED !== ($verdicts[$item['id']]['verdict'] ?? null)) {
                return null;
            }
        }

        return $revised;
    }

    /**
     * @param array{drop: list<array{sentence: string, text: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, array{verdict: string, part: string}>                                                                                                       $verdicts
     */
    private function wantsRevision(StageContext $ctx, array $sorted, array $verdicts): bool
    {
        if (ResearchDepth::Thorough !== $ctx->state->ref->depth
            || !$ctx->state->budget->canCall()
            || $ctx->state->budget->callsLeft() < self::REVISION_CALLS
            || $ctx->stop->requested()) {
            return false;
        }
        foreach ($sorted['ask'] as $item) {
            if ('partial' === ($verdicts[$item['id']]['verdict'] ?? 'unsupported')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{drop: list<array{sentence: string, text: string}>, ask: list<array{id: string, sentence: string, bare: string, context: string, passages: string}>} $sorted
     * @param array<string, array{verdict: string, part: string}>                                                                                                       $verdicts
     */
    private function verdictBlock(array $sorted, array $verdicts): string
    {
        $lines = [];
        foreach ($sorted['drop'] as $item) {
            $lines[] = 'remove: '.$item['text'];
        }
        foreach ($sorted['ask'] as $item) {
            $row = $verdicts[$item['id']] ?? ['verdict' => 'unsupported', 'part' => ''];
            $line = $item['id'].' '.$row['verdict'].': '.$item['bare'];
            if ('partial' === $row['verdict'] && '' !== trim($row['part'])) {
                $line .= ' | unsupported part: '.$row['part'];
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Verified quotes of cards inside the brief's dates. A card with no
     * quote cannot support a sentence when there is no second model family.
     *
     * @return array<string, string>
     */
    private function quotePassages(StageContext $ctx): array
    {
        $out = [];
        foreach (EvidenceWindow::cards($ctx->state->ledger, true) as $cards) {
            foreach ($cards as $card) {
                $parts = [];
                foreach (is_array($card['quotes'] ?? null) ? $card['quotes'] : [] as $quote) {
                    if (is_array($quote) && is_string($quote['text'] ?? null) && '' !== $quote['text']) {
                        $parts[] = $quote['text'];
                    }
                }
                if ([] !== $parts) {
                    $out[(string) $card['id']] = implode(EvidenceCard::GAP, $parts);
                }
            }
        }

        return $out;
    }

    /**
     * What each piece of evidence rests on: its quote and the words of the
     * passages it cites. Without either, the reader's own sentence stands in.
     *
     * @param bool $cited false leaves the passages out: a whole passage holds figures of other
     *                    things too, so it only counts when the checker reads the statement as well
     * @param bool $above false leaves out the lines above the passages
     *
     * @return array<string, string>
     */
    private function passages(StageContext $ctx, bool $cited = true, bool $above = true): array
    {
        $out = [];
        foreach ($ctx->state->ledger->evidenceForWriter() as $cards) {
            foreach ($cards as $card) {
                $parts = [];
                foreach (is_array($card['quotes'] ?? null) ? $card['quotes'] : [] as $quote) {
                    if (is_array($quote) && is_string($quote['text'] ?? null) && '' !== $quote['text']) {
                        $parts[] = $quote['text'];
                    }
                }
                if ($cited && is_string($card['cited'] ?? null) && '' !== $card['cited']) {
                    $parts[] = $above ? $card['cited'] : EvidenceCard::withoutLinesAbove($card['cited']);
                }
                if ([] === $parts && is_string($card['fact'] ?? null)) {
                    $parts[] = $card['fact'];
                }
                $out[(string) $card['id']] = implode(EvidenceCard::GAP, $parts);
            }
        }

        return $out;
    }

    /**
     * What the checker is told beside the passages. The reader's sentence
     * helps to find the place in a long one; the prompt says that it proves
     * nothing. Evidence that has only that sentence gets none: there it is
     * the passage. A page without a date is named.
     *
     * @return array<string, string>
     */
    private function hints(StageContext $ctx): array
    {
        $ledger = $ctx->state->ledger;
        $out = [];
        foreach ($ledger->evidenceForWriter() as $cards) {
            foreach ($cards as $card) {
                $fact = $card['fact'] ?? null;
                $hint = is_string($fact) && '' !== $fact && ([] !== $card['quotes'] || '' !== $card['cited']) ? "\nREADER'S NOTE: ".$fact : '';
                $out[(string) $card['id']] = $hint.(EvidenceWindow::undated($ledger, $card) ? "\nPAGE DATE: none" : '');
            }
        }

        return $out;
    }

    /**
     * @param list<string>          $ids
     * @param array<string, string> $passages
     * @param array<string, string> $hints
     */
    private function citedText(array $ids, array $passages, array $hints): string
    {
        $parts = [];
        foreach ($ids as $id) {
            $parts[] = $id.': '.($passages[$id] ?? '').($hints[$id] ?? '');
        }

        return implode("\n", $parts);
    }

    /**
     * @return list<string>
     */
    private function ids(string $sentence): array
    {
        preg_match_all('/e\d+/i', implode(' ', $this->markers($sentence)), $ids);

        return array_values(array_unique(array_map('strtolower', $ids[0])));
    }

    /**
     * @return list<string>
     */
    private function markers(string $sentence): array
    {
        preg_match_all(DraftSentences::MARKER, $sentence, $markers);

        return $markers[0];
    }
}
