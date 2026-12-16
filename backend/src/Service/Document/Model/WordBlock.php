<?php

declare(strict_types=1);

namespace App\Service\Document\Model;

final class WordBlock
{
    public const TYPE_HEADING = 'heading';
    public const TYPE_PARAGRAPH = 'paragraph';
    public const TYPE_TABLE = 'table';
    public const TYPE_IMAGE = 'image';
    public const TYPE_TOC = 'toc';
    public const TYPE_PAGE_BREAK = 'pagebreak';

    private const TABLE_CHARS = 4_000;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $id,
        public string $type,
        public array $payload = [],
    ) {
    }

    /**
     * What the model is shown of this block: the start of a text, or a table
     * with the number of each row, which {@see \App\Service\Document\Tool\SetTableCellTool}
     * takes. "…" says that there is more.
     */
    public function preview(int $textChars): string
    {
        $rows = $this->payload['rows'] ?? null;
        if (self::TYPE_TABLE !== $this->type || !is_array($rows)) {
            return mb_substr((string) ($this->payload['text'] ?? ''), 0, $textChars);
        }
        $lines = [];
        foreach ($rows as $number => $cells) {
            $lines[] = $number.': '.implode(' | ', array_map(static fn (mixed $cell): string => is_scalar($cell) ? str_replace("\n", ' ', (string) $cell) : '', is_array($cells) ? $cells : []));
        }

        return mb_strimwidth(implode("\n", $lines), 0, self::TABLE_CHARS, '…', 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'payload' => $this->payload,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            is_string($data['id'] ?? null) ? $data['id'] : uniqid('blk_', true),
            is_string($data['type'] ?? null) ? $data['type'] : self::TYPE_PARAGRAPH,
            isset($data['payload']) && is_array($data['payload']) ? $data['payload'] : [],
        );
    }
}
