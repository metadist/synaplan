<?php

declare(strict_types=1);

namespace App\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Service\Guard\InjectionVerdict;

/**
 * JSON schema for {@see \App\Service\Guard\PromptInjectionGuard}: whether a
 * message tries to steer the assistant, how sure the model is, and which
 * kind of attempt it looks like.
 */
final class InjectionVerdictSchema
{
    public const NAME = 'injection_verdict';

    public static function build(): StructuredOutputSchema
    {
        return new StructuredOutputSchema(
            name: self::NAME,
            schema: [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'injection' => ['type' => 'boolean'],
                    // 0-100; the range is checked by InjectionVerdict, not
                    // here, because not every provider dialect takes bounds.
                    'confidence' => ['type' => 'integer'],
                    'category' => ['type' => 'string', 'enum' => InjectionVerdict::CATEGORIES],
                ],
                'required' => ['injection', 'confidence', 'category'],
            ],
        );
    }
}
