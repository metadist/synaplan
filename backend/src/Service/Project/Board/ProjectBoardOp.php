<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/**
 * One thing the extraction read out of a turn: a new item, news about an
 * item that exists, or an item the turn says is finished.
 *
 * `said`, `from` and `quote` are the model's own account of where the
 * statement comes from. They are a claim, not a fact: {@see ProjectBoardStage}
 * checks them against the person's message before anything is written.
 */
final readonly class ProjectBoardOp
{
    public const ADD = 'add';
    public const UPDATE = 'update';
    public const DONE = 'done';
    public const OPS = [self::ADD, self::UPDATE, self::DONE];

    /** The person said it plainly and bindingly. */
    public const SAID_STATED = 'stated';
    /** The person hedged: "probably", "should", "maybe". */
    public const SAID_HEDGED = 'hedged';
    /** Nobody said it: the assistant suggested or derived it. */
    public const SAID_DERIVED = 'derived';
    public const SAID = [self::SAID_STATED, self::SAID_HEDGED, self::SAID_DERIVED];

    public const FROM_MESSAGE = 'message';
    public const FROM_ANSWER = 'answer';
    public const FROM_FILE = 'file';
    public const FROM = [self::FROM_MESSAGE, self::FROM_ANSWER, self::FROM_FILE];

    /**
     * @param int|null             $ref      the number of the item in the list the model was given; never a database id
     * @param array<string, mixed> $fields   the body {@see \App\Service\Project\Item\ProjectItemInput} reads for this kind
     * @param int|null             $again    on an add: the number of the entry in the list "Turned down" that the model says means the same thing
     * @param string|null          $currency for a cost: the ISO 4217 code the amount was said or written in, null when none was
     */
    public function __construct(
        public string $op,
        public string $kind,
        public ?int $ref,
        public string $said,
        public string $from,
        public string $quote,
        public array $fields,
        public ?int $again = null,
        public ?string $currency = null,
    ) {
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function withFields(array $fields): self
    {
        return new self($this->op, $this->kind, $this->ref, $this->said, $this->from, $this->quote, $fields, $this->again, $this->currency);
    }
}
