<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Entity\Message;
use App\Service\Document\DocumentKind;
use App\Service\Document\InFile\OfficeText;
use App\Service\Document\InFile\Workbook;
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

    /** The result is stored as a new file beside the one that is open, which stays as it is. */
    public bool $isCopy = false;

    /** Set by {@see inFile()}; the model is empty then and not used. */
    public private(set) ?OfficeText $text = null;

    /** An uploaded workbook: the tools change the model, and the difference goes into the file. */
    public ?Workbook $workbook = null;

    /** The change needs more than text: the file has to be built anew ({@see RebuildDocumentTool}). */
    public bool $needsRebuild = false;

    public function __construct(
        public SpreadsheetModel|WordModel|DeckModel $model,
        public ?int $fileId = null,
        public ?string $filename = null,
    ) {
    }

    /** Only the text of the file is changed, in a copy of it. */
    public static function inFile(OfficeText $text, ?int $fileId, string $filename): self
    {
        $session = new self(WordModel::empty(), $fileId, $filename);
        $session->text = $text;
        $session->isCopy = true;

        return $session;
    }

    /** The result is the file itself with changes in it, not one that our model built. */
    public function isInFile(): bool
    {
        return null !== $this->text || null !== $this->workbook;
    }

    public function kind(): string
    {
        return null !== $this->text ? DocumentKind::TEXT_IN_FILE : $this->model->kind();
    }

    /** The extension of the file that is stored. */
    public function format(): string
    {
        return null !== $this->text ? $this->text->format() : $this->model->kind();
    }

    public function spreadsheet(): ?SpreadsheetModel
    {
        return $this->model instanceof SpreadsheetModel ? $this->model : null;
    }

    public function word(): ?WordModel
    {
        return null === $this->text && $this->model instanceof WordModel ? $this->model : null;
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
