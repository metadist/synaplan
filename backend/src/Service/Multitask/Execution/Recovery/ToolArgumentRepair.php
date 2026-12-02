<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\Service\Mcp\McpToolPrompt;

/**
 * Corrected arguments for an MCP tool call that went wrong.
 *
 * A model reads the question, the tool's description and input schema, the
 * arguments that were sent and what went wrong (the server's error, or the
 * fields the schema does not have), and writes the arguments again. One
 * answer, no loop. A suggestion that repeats what was sent is no suggestion.
 */
final readonly class ToolArgumentRepair
{
    public const PROMPT_TOPIC = 'tools:mcp_argument_repair';

    /** The model for tool work first; the planner's on an install without one. */
    private const PURPOSES = ['TOOLS', 'PLAN', 'SORT'];
    private const MAX_TOKENS = 1500;
    private const MAX_QUESTION_CHARS = 1000;
    private const MAX_DESCRIPTION_CHARS = 2000;
    private const MAX_PROBLEM_CHARS = 2000;
    /** The schema as the server wrote it, up to this size; above it, the compact form. */
    private const MAX_RAW_SCHEMA_CHARS = 16000;

    public function __construct(
        private RecoveryModelCall $model,
        private McpToolPrompt $toolPrompt = new McpToolPrompt(),
    ) {
    }

    /**
     * @param array{name: string, description: string, inputSchema: array<string, mixed>} $tool
     * @param array<string, mixed>                                                        $sent
     *
     * @return array<string, mixed>|null
     */
    public function correct(string $question, array $tool, array $sent, string $problem, ?int $userId): ?array
    {
        $payload = json_encode([
            'question' => mb_substr($question, 0, self::MAX_QUESTION_CHARS),
            'tool' => $tool['name'],
            'description' => McpToolPrompt::oneLine($tool['description'], self::MAX_DESCRIPTION_CHARS),
            'schema' => $this->schema($tool['inputSchema']),
            'sent' => [] === $sent ? new \stdClass() : $sent,
            'problem' => mb_substr($problem, 0, self::MAX_PROBLEM_CHARS),
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($payload)) {
            return null;
        }

        $answer = $this->model->json(self::PROMPT_TOPIC, self::PURPOSES, $payload, $userId, self::MAX_TOKENS);
        if (true === ($answer['give_up'] ?? false)) {
            return null;
        }
        $corrected = $answer['arguments'] ?? null;
        if (!is_array($corrected) || ([] !== $corrected && array_is_list($corrected))) {
            return null;
        }
        if (QueryRelaxer::signature($corrected) === QueryRelaxer::signature($sent)) {
            return null;
        }

        return $corrected;
    }

    /**
     * @param array<string, mixed> $inputSchema
     */
    private function schema(array $inputSchema): mixed
    {
        $raw = json_encode($inputSchema, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if (is_string($raw) && mb_strlen($raw) <= self::MAX_RAW_SCHEMA_CHARS) {
            return [] === $inputSchema ? new \stdClass() : $inputSchema;
        }
        $compact = $this->toolPrompt->schema($inputSchema);

        return null !== $compact ? json_decode($compact, true) : $this->toolPrompt->signature($inputSchema);
    }
}
