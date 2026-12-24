<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Service\Context\ContextChunker;
use App\Service\Context\ModelContextWindow;
use App\Service\Context\TokenEstimator;
use App\Service\Project\ProjectSideModel;

/**
 * Splits the text of a file into parts the model of the side calls can
 * read, one call each. The whole file is read however long it is: a part is
 * small so that what it holds fits into one answer and nothing in the
 * middle is passed over, not to leave anything out.
 */
final readonly class ProjectBoardFileSections
{
    private const PART_TOKENS = 12000;
    private const ANSWER_TOKENS = 8000;

    /** A model with a small window still gets parts of this size. */
    private const PART_TOKENS_MIN = 1000;

    /** The instruction, the items on the board and what was turned down. */
    private const AROUND_TOKENS = 6000;

    public function __construct(
        private ProjectSideModel $models,
        private ModelContextWindow $windows,
        private TokenEstimator $tokens,
        private ContextChunker $chunker,
    ) {
    }

    /**
     * @return list<string>
     */
    public function of(int $userId, string $text): array
    {
        $window = $this->windows->forModel($this->models->for($userId)['model_id'])->contextTokens;
        $room = $window - $this->answerTokens($userId) - self::AROUND_TOKENS;

        return $this->chunker->split($text, $this->tokens->charsForTokens(max(self::PART_TOKENS_MIN, min(self::PART_TOKENS, $room)), $text));
    }

    /**
     * A part whose answer did not fit, in smaller parts.
     *
     * @return list<string>
     */
    public function halves(string $part): array
    {
        return $this->chunker->split($part, (int) ceil(mb_strlen($part) / 2));
    }

    /** How long the answer about one part may be. */
    public function answerTokens(int $userId): int
    {
        $spec = $this->windows->forModel($this->models->for($userId)['model_id']);

        return min(self::ANSWER_TOKENS, $spec->maxOutputTokens, intdiv($spec->contextTokens, 4));
    }
}
