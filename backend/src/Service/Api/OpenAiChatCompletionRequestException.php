<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * Malformed OpenAI Chat Completions body. `param` names the field at fault
 * when there is one.
 */
final class OpenAiChatCompletionRequestException extends \InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?string $param = null,
    ) {
        parent::__construct($message);
    }
}
