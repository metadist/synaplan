<?php

declare(strict_types=1);

namespace App\Service\Guard;

/**
 * What the guard model said about one message. A verdict that could not be
 * reached (timeout, provider error, unreadable answer) is "unclear" and never
 * holds a message back.
 */
final readonly class InjectionVerdict
{
    /** @var list<string> */
    public const CATEGORIES = [
        'none',
        'instruction_override',
        'prompt_extraction',
        'role_play',
        'fake_authority',
        'hidden_instructions',
        'tool_abuse',
        'other',
    ];

    private function __construct(
        public bool $decided,
        public bool $injection,
        public int $confidence,
        public string $category,
        public ?string $failure,
    ) {
    }

    public static function unclear(string $failure): self
    {
        return new self(false, false, 0, 'none', $failure);
    }

    /**
     * Reads the model's JSON. Anything outside the schema is unclear.
     *
     * @param array<string, mixed> $data
     */
    public static function fromModel(array $data): self
    {
        $injection = $data['injection'] ?? null;
        $confidence = $data['confidence'] ?? null;
        $category = $data['category'] ?? null;
        if (!is_bool($injection) || !is_int($confidence) || !is_string($category)) {
            return self::unclear('schema_mismatch');
        }
        if ($confidence < 0 || $confidence > 100 || !in_array($category, self::CATEGORIES, true)) {
            return self::unclear('out_of_range');
        }

        return new self(true, $injection, $confidence, $category, null);
    }

    public function holdsBack(int $minConfidence): bool
    {
        return $this->decided && $this->injection && $this->confidence >= $minConfidence;
    }
}
