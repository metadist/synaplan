<?php

declare(strict_types=1);

namespace App\Service\Document\Model;

/** The look a tool gave a cell. Null says nothing about it: an uploaded file keeps what it has. */
final class StyleModel
{
    public function __construct(
        public ?bool $bold = null,
        public ?bool $italic = null,
        public ?string $fill = null,
        public ?string $color = null,
        public ?string $align = null,
    ) {
    }

    /** What the other one says, and what this one says where the other is silent. */
    public function with(self $other): self
    {
        return new self($other->bold ?? $this->bold, $other->italic ?? $this->italic, $other->fill ?? $this->fill, $other->color ?? $this->color, $other->align ?? $this->align);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bold' => $this->bold,
            'italic' => $this->italic,
            'fill' => $this->fill,
            'color' => $this->color,
            'align' => $this->align,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            isset($data['bold']) ? (bool) $data['bold'] : null,
            isset($data['italic']) ? (bool) $data['italic'] : null,
            isset($data['fill']) && is_string($data['fill']) ? $data['fill'] : null,
            isset($data['color']) && is_string($data['color']) ? $data['color'] : null,
            isset($data['align']) && is_string($data['align']) ? $data['align'] : null,
        );
    }
}
