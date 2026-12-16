<?php

declare(strict_types=1);

namespace App\Service\Document\Model;

use App\Service\Document\DocumentKind;

final class WordModel
{
    /** Version 1 kept the text of an imported file escaped ("&amp;"). */
    public const SCHEMA_VERSION = 2;

    /**
     * @param list<WordBlock> $blocks
     */
    public function __construct(
        public array $blocks = [],
    ) {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function kind(): string
    {
        return DocumentKind::DOCX;
    }

    public function findBlock(string $id): ?WordBlock
    {
        foreach ($this->blocks as $block) {
            if ($block->id === $id) {
                return $block;
            }
        }

        return null;
    }

    public function findBlockIndex(string $id): ?int
    {
        foreach ($this->blocks as $i => $block) {
            if ($block->id === $id) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'kind' => DocumentKind::DOCX,
            'blocks' => array_map(static fn (WordBlock $b): array => $b->toArray(), $this->blocks),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $blocks = [];
        $escaped = (int) ($data['schemaVersion'] ?? 1) < 2;
        if (isset($data['blocks']) && is_array($data['blocks'])) {
            foreach ($data['blocks'] as $blockData) {
                if (is_array($blockData)) {
                    if ($escaped) {
                        array_walk_recursive($blockData, static function (mixed &$value): void {
                            $value = is_string($value) ? htmlspecialchars_decode($value, ENT_QUOTES) : $value;
                        });
                    }
                    $blocks[] = WordBlock::fromArray($blockData);
                }
            }
        }

        return new self($blocks);
    }
}
