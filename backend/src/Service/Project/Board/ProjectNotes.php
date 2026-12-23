<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Context\TokenEstimator;

/**
 * The confirmed notes of a project as the turns of its chats read them
 * (`05` §4): one line each, the newest first, inside a frame no note can
 * close.
 *
 * There is no fixed number. All notes go along word for word as long as they
 * fit into what the answering model holds: at most half of its context
 * window, and less in a small one, where the rules and the tools need their
 * room too. Only above that the older ones are left out and counted; a run
 * still finds and reads every one of them with the tool {@see TOOL}.
 */
final readonly class ProjectNotes
{
    public const OPEN = '<project_notes>';

    public const CLOSE = '</project_notes>';

    /** The run's lookup tool for the notes that are not shown. */
    public const TOOL = 'project_notes';

    /** Stands behind the notes, where a small model still minds it. */
    private const HIDDEN_RULE = '%d notes are missing above. When the answer is not word for word in the notes above, call the tool %s first, when it is listed. Never work a fact out from similar notes, and never make one up: without a note that says it, say that you do not have it.';

    /** The window of a model the catalog has no size for: careful, as the compaction of a run is. */
    public const FALLBACK_WINDOW = 32_000;

    /** What the rules, the tools and a short conversation take, in tokens. */
    private const RESERVED_TOKENS = 16_000;

    /** A window too small for that reserve still gives the notes one part in this many. */
    private const SMALLEST_SHARE = 8;

    /**
     * @param list<string> $lines     every confirmed note, the newest first
     * @param int|null     $maxTokens the operator's own limit; null when none is set
     * @param int          $shown     how many of the lines go along
     */
    private function __construct(
        private string $intro,
        public array $lines,
        private ?int $maxTokens,
        public int $shown,
    ) {
    }

    /**
     * @param list<ProjectItem> $notes every confirmed note, the newest first
     */
    public static function of(string $intro, array $notes, ?int $maxTokens = null): ?self
    {
        if ([] === $notes) {
            return null;
        }

        return (new self($intro, array_map(self::line(...), $notes), $maxTokens, 0))->within(null);
    }

    /** The same notes, as many as go along with a model of this context window in tokens. */
    public function within(?int $window): self
    {
        $room = self::room(null !== $window && $window > 0 ? $window : self::FALLBACK_WINDOW);
        if (null !== $this->maxTokens) {
            $room = min($room, $this->maxTokens);
        }
        $estimator = new TokenEstimator();
        $shown = 0;
        foreach ($this->lines as $line) {
            $room -= $estimator->estimate('- '.$line."\n");
            if ($room < 0) {
                break;
            }
            ++$shown;
        }

        return new self($this->intro, $this->lines, $this->maxTokens, $shown);
    }

    /** How many notes do not go along. */
    public function hidden(): int
    {
        return \count($this->lines) - $this->shown;
    }

    public function block(): string
    {
        $text = "\n\n".trim($this->intro)."\n".self::OPEN."\n";
        foreach (\array_slice($this->lines, 0, $this->shown) as $line) {
            $text .= '- '.$line."\n";
        }
        $hidden = $this->hidden();
        if ($hidden > 0) {
            $text .= \sprintf("(%d older notes, not shown here: numbers %d to %d)\n", $hidden, $this->shown + 1, \count($this->lines));
        }
        $text .= self::CLOSE."\n";

        return 0 === $hidden ? $text : $text.\sprintf(self::HIDDEN_RULE, $hidden, self::TOOL)."\n";
    }

    private static function room(int $window): int
    {
        return max(intdiv($window, self::SMALLEST_SHARE), intdiv($window - self::RESERVED_TOKENS, 2));
    }

    private static function line(ProjectItem $note): string
    {
        $detail = ProjectBoardItemLine::text((string) $note->getDetail());

        return '"'.ProjectBoardItemLine::text($note->getTitle()).'"'.('' === $detail ? '' : ' · "'.$detail.'"');
    }
}
