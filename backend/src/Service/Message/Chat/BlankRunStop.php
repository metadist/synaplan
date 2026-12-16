<?php

declare(strict_types=1);

namespace App\Service\Message\Chat;

use App\AI\Exception\StructuredOutputViolationException;
use App\AI\Stream\StreamChunk;

/**
 * Under a JSON schema some models write blank space after the answer until
 * the token limit, for minutes. Real JSON never has this much in a row, so
 * the stream is stopped there and the answer taken as it stands.
 *
 * The stop is a {@see StructuredOutputViolationException}: providers and the
 * facade pass it on as it is, and it does not count against the model.
 */
final class BlankRunStop
{
    private const MAX_RUN = 1_000;

    private const REASON = 'the answer went on as blank space';

    private int $run = 0;

    public function __construct(private readonly string $provider)
    {
    }

    /**
     * @param callable(string|array<string, mixed>): void $callback
     *
     * @return callable(string|array<string, mixed>): void
     */
    public function guard(callable $callback): callable
    {
        return function (string|array $chunk) use ($callback): void {
            $callback($chunk);
            $visible = StreamChunk::visibleText($chunk);
            if ('' === $visible) {
                return;
            }
            $this->run = '' === trim($visible) ? $this->run + strlen($visible) : strlen($visible) - strlen(rtrim($visible));
            if ($this->run > self::MAX_RUN) {
                throw new StructuredOutputViolationException($this->provider, self::REASON);
            }
        };
    }

    public static function stopped(\Throwable $error): bool
    {
        return $error instanceof StructuredOutputViolationException && self::REASON === $error->getValidationError();
    }

    /** "stop" when what came before the blank space is a whole JSON answer. */
    public static function finishReason(string $answer): string
    {
        return json_validate(rtrim($answer)) ? 'stop' : 'length';
    }
}
