<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Entity\Message;
use App\Service\Document\DocumentKind;
use App\Service\Document\Model\DeckModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\WordModel;

/**
 * In-memory document for one tool turn. Persist only after the loop ends.
 */
final class DocumentSession
{
    /** @var list<DocumentToolResult> */
    public array $operations = [];

    /** Whose stored files the tools may open, see {@see DocumentFileAccess}. Null opens none. */
    public ?int $filesOwnerId = null;

    /** The message this turn answers. In a chat several people write in it decides which files count. */
    public ?Message $message = null;

    /** The stored bytes this was read from. When others are stored in the end, somebody changed the file meanwhile. */
    public ?string $openedSha = null;

    public function __construct(
        public SpreadsheetModel|WordModel|DeckModel $model,
        public ?int $fileId = null,
        public ?string $filename = null,
    ) {
    }

    public function kind(): string
    {
        return $this->model->kind();
    }

    public function spreadsheet(): ?SpreadsheetModel
    {
        return $this->model instanceof SpreadsheetModel ? $this->model : null;
    }

    public function word(): ?WordModel
    {
        return $this->model instanceof WordModel ? $this->model : null;
    }

    public function deck(): ?DeckModel
    {
        return $this->model instanceof DeckModel ? $this->model : null;
    }

    public function record(DocumentToolResult $result): void
    {
        $this->operations[] = $result;
    }

    public function hasMutations(): bool
    {
        foreach ($this->operations as $op) {
            if ($op->ok && $op->mutates) {
                return true;
            }
        }

        return false;
    }

    public static function empty(string $kind, ?string $filename = null): self
    {
        $model = match ($kind) {
            DocumentKind::DOCX => WordModel::empty(),
            DocumentKind::PPTX => DeckModel::empty(),
            default => SpreadsheetModel::empty(),
        };

        return new self($model, null, $filename);
    }
}
