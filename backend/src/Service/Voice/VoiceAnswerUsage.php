<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\Service\Usage\FacadeMeteredChat;

/**
 * The token usage of one delegated answer, read from where the chat pipeline
 * puts it: `metadata.usage` of the handler result. The voice row and the chat
 * bubble both read it here, so they cannot disagree about the key.
 *
 * A plain spoken answer is billed by the live-voice row. A document, a file
 * analysis or a planned step already has its own usage row, written by the
 * facade ({@see FacadeMeteredChat}). The bubble shows it, the voice row does
 * not bill it again.
 */
final readonly class VoiceAnswerUsage
{
    /**
     * @param array<string, mixed> $billable    usage the voice row still has to bill
     * @param array<string, mixed> $displayed   usage the chat bubble shows
     * @param string|null          $chargedCost what the facade already charged, null when it billed nothing
     */
    private function __construct(
        public array $billable,
        public array $displayed,
        public bool $alreadyBilled,
        public ?string $chargedCost,
        public bool $priceKnown,
    ) {
    }

    /**
     * @param array<string, mixed> $response the handler result `process()` returns as `response`
     */
    public static function fromResponse(array $response): self
    {
        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $usage = is_array($metadata['usage'] ?? null) ? $metadata['usage'] : [];
        // A plan keeps the sum over all its steps here, billed ones included.
        $display = is_array($metadata['display_usage'] ?? null) ? $metadata['display_usage'] : [];
        $billed = FacadeMeteredChat::isMetered($metadata);

        return new self(
            billable: $billed ? [] : $usage,
            displayed: [] !== $display ? $display : $usage,
            alreadyBilled: $billed,
            chargedCost: $billed ? FacadeMeteredChat::chargedCost($metadata) : null,
            priceKnown: false !== ($metadata['facade_price_known'] ?? true),
        );
    }

    /**
     * @param array<string, mixed> $usage
     */
    public static function promptTokens(array $usage): int
    {
        return self::count($usage, 'prompt_tokens', 'input_tokens');
    }

    /**
     * @param array<string, mixed> $usage
     */
    public static function completionTokens(array $usage): int
    {
        return self::count($usage, 'completion_tokens', 'output_tokens');
    }

    public function billable(string $key): int
    {
        return self::count($this->billable, $key);
    }

    /**
     * @param array<string, mixed> $usage
     */
    private static function count(array $usage, string $key, ?string $fallback = null): int
    {
        $value = $usage[$key] ?? (null !== $fallback ? ($usage[$fallback] ?? 0) : 0);

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
