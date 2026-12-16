<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Research\Run\Ledger\CanonicalUrl;
use App\Service\Research\Run\Stage\DraftSentences;

/**
 * The check before a chat run's answer is delivered (03 §3.2). It runs when
 * the answer links to pages this run read, and looks only at the statements
 * that cite one.
 *
 * It is a fixed rule and asks no model ({@see ChatRunFigures}): the numbers
 * and dates of a statement must stand in the text the run saw of the pages
 * it cites, the search result or the page it opened. A statement that fails
 * names the pages of this run that do hold its figures instead; when a figure
 * stands on none of them it loses its links ({@see ChatRunUnbackedLinks}): it
 * stays, but the answer names no page for a figure that page does not hold. Names and wording are not
 * judged: a page writes a name another way, and a rule cannot tell.
 *
 * Nothing is rewritten and no note is added under the answer. An answer whose
 * links changed replaces the streamed one in the chat. It runs once per run.
 */
final readonly class ChatRunCheck
{
    /** Runs that end with an answer of the model. */
    private const CHECKED = [ChatRunEnd::Answered, ChatRunEnd::Finished, ChatRunEnd::FinishFallback, ChatRunEnd::NoProgress, ChatRunEnd::CostLimit, ChatRunEnd::PayerEmpty, ChatRunEnd::Circling];

    /** A statement whose words outside its links are fewer than this only names a source. */
    private const MIN_OWN_CHARS = 12;

    public function __construct(
        private ChatRunEvents $events,
    ) {
    }

    public function apply(ChatRunState $state): void
    {
        if (!$state->isTerminal() || null !== $state->note) {
            return;
        }
        $state->note = '';
        $answer = $state->answer;
        if (null === $answer || '' === trim($answer) || !\in_array($state->end, self::CHECKED, true)) {
            return;
        }
        $sources = ChatRunSources::read($state->messages);
        $cited = ChatRunSources::cite($answer, $sources);
        $statements = $this->statements($cited['report']);
        if ([] === $statements) {
            return;
        }
        $failed = [];
        $moved = [];
        foreach ($statements as $sentence) {
            $own = [];
            foreach (ChatRunSources::markerIds($sentence) as $id) {
                $own[CanonicalUrl::key($cited['urls'][$id] ?? '') ?? $id] = $cited['passages'][$id] ?? '';
            }
            if ([] === ChatRunFigures::missing($sentence, implode("\n", $own))) {
                continue;
            }
            // The pages it cites first: one that holds a figure stays its source.
            $pages = ChatRunFigures::covering($sentence, $own + $sources);
            if (null === $pages) {
                $failed[] = $sentence;
            } else {
                $moved[$sentence] = $pages;
            }
        }
        $changed = $this->relink($state, $answer, $cited, $failed, $moved);
        $checked = [
            'statements' => \count($statements),
            'flagged' => \count($failed) + \count($moved),
            'unlinked' => $changed ? \count($failed) : 0,
            'relinked' => $changed ? \count($moved) : 0,
        ];
        if ($changed) {
            // A stream that showed the answer as it came swaps it for the checked one.
            $checked['replaced'] = ['from' => $answer, 'to' => (string) $state->answer];
        }
        $this->events->append($state->runId, ChatRunEvents::CHECKED, $checked);
    }

    /**
     * The answer changes only where the delivered text ends with it.
     *
     * @param array{report: string, passages: array<string, string>, urls: array<string, string>, labels: list<string>} $cited
     * @param list<string>                                                                                                $failed the statements that lose their links
     * @param array<string, list<string>>                                                                                 $moved  the statements that name other pages instead, each with those pages
     */
    private function relink(ChatRunState $state, string $answer, array $cited, array $failed, array $moved): bool
    {
        $said = rtrim($state->said);
        if (([] === $failed && [] === $moved) || ('' !== $said && !str_ends_with($said, rtrim($answer)))) {
            return false;
        }
        $checked = ChatRunUnbackedLinks::strip($answer, $cited, $failed, $moved);
        if ($checked === $answer) {
            return false;
        }
        if ('' !== $said) {
            $state->said = ChatRunSpeaker::cap(substr($said, 0, \strlen($said) - \strlen(rtrim($answer))).$checked);
        }
        $state->answer = $checked;

        return true;
    }

    /**
     * The statements that cite a page of this run, without the text of their
     * links: a link's text names the source and is no claim.
     *
     * @return list<string>
     */
    private function statements(string $report): array
    {
        $out = [];
        foreach (ChatRunSources::sentences($report) as $written) {
            $sentence = ChatRunSources::withoutLabels($written);
            if ([] !== ChatRunSources::markerIds($sentence) && self::saysSomething(DraftSentences::bare($sentence))) {
                $out[] = $sentence;
            }
        }

        return $out;
    }

    /** A line that only lists a source ("Source: [Title](url)") states nothing to check. */
    private static function saysSomething(string $bare): bool
    {
        $own = (string) preg_replace(DraftSentences::MARKER, '', $bare);

        return mb_strlen((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $own)) >= self::MIN_OWN_CHARS;
    }
}
