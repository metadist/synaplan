<?php

declare(strict_types=1);

namespace App\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\StructuredOutputSchema;

/**
 * JSON schema for the agent one sentence asks for
 * ({@see \App\Service\Agent\Describe\AgentDescriptionReader}). Every property
 * is required and the ones that may be missing are nullable: strict mode
 * takes no omittable key.
 */
final class AgentDescriptionSchema
{
    private const TEXT = ['type' => 'string'];
    private const TEXTS = ['type' => 'array', 'items' => self::TEXT];

    /**
     * @param list<string> $whens what an agent can be started by
     * @param list<string> $units how often a schedule can run
     */
    public static function build(array $whens, array $units): StructuredOutputSchema
    {
        $schedule = [
            'unit' => ['type' => 'string', 'enum' => $units],
            'on' => ['type' => ['string', 'null']],
            'at' => ['type' => ['string', 'null']],
        ];
        $properties = [
            'name' => self::TEXT,
            'description' => self::TEXT,
            'instructions' => self::TEXT,
            'greeting' => self::TEXT,
            'starters' => self::TEXTS,
            'when' => ['type' => 'string', 'enum' => $whens],
            'schedules' => ['type' => 'array', 'items' => self::object($schedule)],
            'exact' => ['type' => 'boolean'],
            'task' => ['type' => ['string', 'null']],
            'delivery' => ['type' => 'string', 'enum' => ['chat', 'email']],
            'internet' => ['type' => 'boolean'],
            'mail_from' => self::TEXTS,
            'mail_contains' => self::TEXTS,
        ];

        return new StructuredOutputSchema(name: 'agent_description', schema: self::object($properties));
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties,
            'required' => array_keys($properties),
        ];
    }
}
