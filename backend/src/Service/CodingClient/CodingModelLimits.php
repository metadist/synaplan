<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
use App\Model\ModelCatalog;

/**
 * How much of a model's context window a coding client fills before it
 * condenses the conversation.
 *
 * Every step of the loop sends the whole conversation again, so the size of
 * the conversation decides what a step costs. A model with a window of a
 * million tokens would condense at a million, where one step costs as much as
 * a whole small task. So a large window gets a working limit: the client still
 * knows the true window, and condenses at the limit.
 *
 * Some providers charge every token of a request more once its prompt passes
 * a size. There the working limit ends at that size, so a conversation does
 * not become dearer by growing on.
 *
 * With a working limit the clients keep 20,000 tokens free below it, however
 * long the answer may get. So the limit itself leaves room for the longest
 * answer they ask for, or a full conversation and its answer would not fit
 * into the window together.
 */
final readonly class CodingModelLimits
{
    /** Tokens of conversation a client works with before it condenses. */
    public const WORKING_WINDOW = 256_000;

    /** The longest answer the clients ask for in one step, whatever the model can write. */
    private const CLIENT_MAX_ANSWER = 32_000;

    /** For a catalog row that names no output ceiling. */
    private const DEFAULT_MAX_OUTPUT = 8_192;

    private function __construct(
        public int $context,
        public int $output,
        public ?int $input,
    ) {
    }

    public static function of(Model $model): self
    {
        $context = (int) $model->getContextWindowTokens();
        // Some rows name an output ceiling as large as the window itself.
        $output = min($model->getMaxOutputTokens() ?? self::DEFAULT_MAX_OUTPUT, intdiv($context, 2));

        $working = min(self::WORKING_WINDOW, ModelCatalog::contextPricing($model->getProviderId())['threshold_tokens'] ?? self::WORKING_WINDOW);

        return new self($context, $output, $context > $working ? min($working, $context - min($output, self::CLIENT_MAX_ANSWER)) : null);
    }

    /** The conversation size the client works with, for a page that names one number. */
    public function working(): int
    {
        return $this->input ?? $this->context;
    }

    /**
     * The `limit` of a model in a Kilo Code or OpenCode configuration.
     *
     * @return array{context: int, input?: int, output: int}
     */
    public function toConfig(): array
    {
        return null === $this->input
            ? ['context' => $this->context, 'output' => $this->output]
            : ['context' => $this->context, 'input' => $this->input, 'output' => $this->output];
    }
}
