<?php

declare(strict_types=1);

namespace App\Service\Memory;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\JsonResponseDecoder;
use App\AI\StructuredOutput\Schema\MemoryExtractionSchema;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\PromptRepository;
use App\Service\Message\GeneratedMediaTextRenderer;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for extracting memories from conversations using AI.
 *
 * Uses AI-based extraction with prompts from database.
 */
final readonly class MemoryExtractionService
{
    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private RateLimitService $rateLimitService,
        private PromptRepository $promptRepository,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private StructuredOutputConfig $structuredOutputConfig,
        private JsonResponseDecoder $jsonDecoder = new JsonResponseDecoder(),
        private ?GeneratedMediaTextRenderer $mediaTextRenderer = null,
    ) {
    }

    /**
     * Analyze conversation and extract memories using AI.
     *
     * AI decides what's memory-worthy and whether to create/update/skip memories.
     *
     * @param Message $message             Current user message
     * @param array   $conversationHistory Recent messages for context
     * @param array   $existingMemories    Already loaded memories (with IDs for updates)
     *
     * @return array Array of memory actions: [['action' => 'create'|'update'|'delete', 'memory_id' => int|null, 'category' => string|null, 'key' => string|null, 'value' => string|null], ...]
     */
    public function analyzeAndExtract(Message $message, array $conversationHistory, array $existingMemories = []): array
    {
        $this->logger->info('Memory extraction triggered (AI-based with update capability)', [
            'message_id' => $message->getId(),
            'user_id' => Message::personOf($message),
            'existing_memories_count' => count($existingMemories),
        ]);

        // Extract via AI (AI decides: create, update, or skip)
        return $this->extractMemoriesViaAi($message, $conversationHistory, $existingMemories);
    }

    /**
     * Extract memories using AI.
     *
     * @return array Array of memories
     */
    private function extractMemoriesViaAi(Message $message, array $conversationHistory, array $existingMemories = []): array
    {
        // Issue #438: filter the conversation history to USER turns only
        // BEFORE slicing. The extractor must never see the assistant's
        // own replies, otherwise the LLM occasionally lifts a memory out
        // of its own summary/recommendation instead of the user's actual
        // statement. The current user message is still delivered via
        // `Current Message:` below, so dropping assistant turns from
        // history costs no real signal: it removes a known leak source
        // (AI prose that reads like first-person facts) and keeps the
        // user's prior statements intact for topical context.
        //
        // Filter first, THEN slice the last 5 — slicing first would let
        // a chatty assistant push genuine user statements out of the
        // window even though the budget is for user history.
        $userOnlyHistory = [];
        foreach ($conversationHistory as $msg) {
            if ($msg instanceof Message) {
                if ('IN' !== $msg->getDirection()) {
                    continue;
                }
                $userOnlyHistory[] = ['role' => 'user', 'content' => null !== $this->mediaTextRenderer
                    ? $this->mediaTextRenderer->forModel($msg->getText())
                    : GeneratedMediaTextRenderer::renderModel((string) $msg->getText())];
                continue;
            }

            // Array form. Treat anything that is NOT 'user' as untrusted
            // (assistant / system / tool) and drop it. Use strict equality
            // so we never accidentally extract from a malformed entry
            // with a missing or unexpected role.
            $role = $msg['role'] ?? 'user';
            if ('user' !== $role) {
                continue;
            }
            $userOnlyHistory[] = ['role' => 'user', 'content' => (string) ($msg['content'] ?? '')];
        }

        $contextMessages = array_slice($userOnlyHistory, -5);
        $contextText = '';
        foreach ($contextMessages as $msg) {
            $contextText .= "user: {$msg['content']}\n";
        }

        $this->logger->debug('Memory extraction context filtered to user turns', [
            'message_id' => $message->getId(),
            'history_in' => count($conversationHistory),
            'user_turns_in_context' => count($contextMessages),
        ]);

        // System prompt for memory extraction (always English)
        $systemPrompt = $this->getExtractionPrompt();

        // Build existing memories context with category, key, and ID
        $existingMemoriesText = '';
        if (!empty($existingMemories)) {
            $existingMemoriesText = "\n\nExisting User Memories (with IDs for updates):\n";
            foreach ($existingMemories as $memory) {
                $id = $memory['id'] ?? 'unknown';
                $category = $memory['category'] ?? 'unknown';
                $key = $memory['key'] ?? 'unknown';
                $value = $memory['value'] ?? 'unknown';
                $existingMemoriesText .= sprintf(
                    "ID:%s [%s] %s: %s\n",
                    $id,
                    $category,
                    $key,
                    $value
                );
            }
            $existingMemoriesText .= "\nYOUR JOB: Decide for each new information:\n";
            $existingMemoriesText .= "- If it's TRULY NEW → action: 'create'\n";
            $existingMemoriesText .= "- If it UPDATES existing info → action: 'update' (include memory_id)\n";
            $existingMemoriesText .= "- If ALREADY COVERED → don't include it\n";
        } else {
            // 🎯 CRITICAL: When NO memories exist, explicitly tell AI to create new ones!
            $existingMemoriesText = "\n\n✨ NO EXISTING MEMORIES YET!\n";
            $existingMemoriesText .= "This is a FRESH START. Extract ALL relevant information you find.\n";
            $existingMemoriesText .= "Use action: 'create' for everything worth remembering.\n";
        }

        // AI call — the JSON format MUST be in the user prompt because the system prompt
        // in the database only says "Return JSON array or null" without specifying the schema.
        //
        // The `Conversation:` block contains USER-ONLY turns (issue #438):
        // the assistant's replies are deliberately excluded from the
        // prompt and we restate that contract inline so a non-compliant
        // model can't pretend it saw an "assistant:" line and lift facts
        // from it.
        $userPrompt = <<<PROMPT
Conversation (USER turns only — assistant replies have been removed):
{$contextText}

Current Message (from the user):
{$message->getText()}
{$existingMemoriesText}

RESPONSE FORMAT (strict JSON, no markdown):
[
  {"action": "create", "category": "personal", "key": "short_key", "value": "the fact"},
  {"action": "update", "memory_id": 123, "category": "personal", "key": "short_key", "value": "updated fact"},
  {"action": "delete", "memory_id": 456}
]
Return [] if nothing to save, or null.

RULES:
- Only save facts the user states about THEMSELVES (name, age, preferences, skills, etc.)
- The Conversation block is USER-only. Never invent or extract from anything you (the assistant) wrote in earlier replies — only the lines shown above are valid sources.
- Questions about topics are NOT memories ("Who is X?" → null, "Is Y true?" → null)
- One fact per memory, short keys (snake_case, <= 24 chars)
- category: personal, preferences, work, projects, or other relevant category
- create = new fact, update = changed fact (needs memory_id), delete = user asks to forget (needs memory_id)
- Already stored and unchanged → return []
PROMPT;

        try {
            $extractionConfig = $this->getExtractionModelConfig(Message::personOf($message));

            $aiOptions = [
                'temperature' => 0.3, // Low temperature for consistent extraction
                'model' => $extractionConfig['model'],
                'provider' => $extractionConfig['provider'], 'caller_meters' => true, 'usage_action' => 'MEMORY_EXTRACTION',
            ];

            if ($this->structuredOutputConfig->isEnabled(Message::personOf($message))) {
                $aiOptions['structured_output'] = MemoryExtractionSchema::build();
            }

            $response = $this->aiFacade->chat(
                [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                Message::personOf($message),
                $aiOptions
            );

            $content = $response['content'] ?? '';

            /** @var User $user */
            $user = $this->entityManager->getReference(User::class, Message::personOf($message));
            \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'MEMORY_EXTRACTION', [
                'provider' => $response['provider'] ?? 'unknown',
                'model' => $response['model'] ?? 'unknown',
                'model_id' => $extractionConfig['model_id'] ?? null,
                'usage' => $response['usage'] ?? [],
                'response_text' => $content,
                'input_text' => $userPrompt,
            ]);

            $this->logger->info('Memory extraction AI response received', [
                'message_id' => $message->getId(),
                'provider' => $extractionConfig['provider'],
                'model' => $extractionConfig['model'],
                'content_length' => strlen($content),
                'content_preview' => substr($content, 0, 300),
                'existing_memories_count' => count($existingMemories),
            ]);

            // Parse JSON response (now includes actions)
            $memoryActions = $this->parseMemoriesFromResponse($content);

            $actionTypes = array_count_values(array_map(
                static fn (array $action): string => (string) ($action['action'] ?? 'unknown'),
                $memoryActions
            ));

            $this->logger->info('Memory actions extracted', [
                'message_id' => $message->getId(),
                'count' => count($memoryActions),
                'action_types' => $actionTypes,
            ]);

            return $memoryActions;
        } catch (\Throwable $e) {
            $this->logger->error('Memory extraction failed', [
                'message_id' => $message->getId(),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return [];
        }
    }

    /**
     * Get system prompt for memory extraction from database.
     *
     * Always uses English prompt (language-agnostic AI instructions).
     */
    private function getExtractionPrompt(): string
    {
        // Load English prompt from database (new topic with tools: namespace)
        $prompt = $this->promptRepository->findOneBy([
            'topic' => 'tools:memory_extraction',
            'language' => 'en',
            'ownerId' => 0, // System prompt
        ]);

        if ($prompt) {
            return $prompt->getPrompt();
        }

        // Fallback: try the old topic name (before tools: namespace migration)
        $prompt = $this->promptRepository->findOneBy([
            'topic' => 'memory_extraction',
            'language' => 'en',
            'ownerId' => 0,
        ]);

        if ($prompt) {
            $this->logger->info('Memory extraction prompt found under legacy topic "memory_extraction"');

            return $prompt->getPrompt();
        }

        // Fallback if not in DB (should not happen after fixtures)
        $this->logger->warning('Memory extraction prompt not found in DB, using fallback');

        return <<<PROMPT
Extract important user preferences and information.

RESPONSE FORMAT (JSON):
[
  {
    "action": "create",
    "category": "personal",
    "key": "short_key",
    "value": "the information"
  },
  {
    "action": "update",
    "memory_id": 123,
    "category": "personal",
    "key": "short_key",
    "value": "updated information"
  }
]

RULES:
- action: "create" for new info, "update" for changes (needs memory_id), "delete" to remove
- Return [] if nothing to save
PROMPT;
    }

    /**
     * Parse memories from AI response.
     *
     * Handles both JSON array and null response.
     * Now supports action field for create/update/delete decisions.
     *
     * @return array Array of memory actions
     */
    private function parseMemoriesFromResponse(string $content): array
    {
        $content = trim($content);

        // Check for explicit null response
        if ('null' === strtolower($content) || '' === $content) {
            return [];
        }

        $decoded = $this->jsonDecoder->decode($content);
        if (!$decoded->success) {
            // A model that answers "nothing to save" in prose rather than as
            // `null` is not a parse problem worth alerting on.
            if (false === stripos($content, 'null')) {
                $this->logger->warning('Failed to parse memories JSON', [
                    'content' => $content,
                    'error' => $decoded->errorReason,
                ]);
            }

            return [];
        }

        // The schema path wraps the actions under `memories` (a bare array
        // root is not expressible in structured output); the prose-instruction
        // fallback still returns them bare.
        $memories = $decoded->data['memories'] ?? $decoded->data;
        if (!is_array($memories)) {
            return [];
        }

        // Validate structure and handle actions
        $validated = [];
        foreach ($memories as $memory) {
            if (!is_array($memory)) {
                continue;
            }

            $action = $memory['action'] ?? 'create';

            if ('delete' === $action) {
                $memoryId = $memory['memory_id'] ?? null;
                if (null === $memoryId) {
                    $this->logger->warning('Delete action missing memory_id, skipping', [
                        'memory' => $memory,
                    ]);
                    continue;
                }

                $validated[] = [
                    'action' => 'delete',
                    'memory_id' => (int) $memoryId,
                ];
                continue;
            }

            if (!isset($memory['category'], $memory['key'], $memory['value'])) {
                continue;
            }

            if (mb_strlen($memory['key']) < 3 || mb_strlen($memory['value']) < 3) {
                continue;
            }

            $validatedMemory = [
                'action' => $action,
                'category' => $memory['category'],
                'key' => $memory['key'],
                'value' => $memory['value'],
            ];

            // For updates, memory_id is required
            if ('update' === $action) {
                $memoryId = $memory['memory_id'] ?? null;
                if (null === $memoryId) {
                    $this->logger->warning('Update action missing memory_id, treating as create', [
                        'memory' => $memory,
                    ]);
                    $validatedMemory['action'] = 'create';
                } else {
                    $validatedMemory['memory_id'] = (int) $memoryId;
                }
            }

            $validated[] = $validatedMemory;
        }

        return $validated;
    }

    /**
     * Resolve which model runs the memory-extraction LLM call.
     *
     * Delegates to {@see ModelConfigService::getMemoryModelConfig()} so the
     * same MEM → CHAT fallback chain is shared with the synchronous
     * "New Memory" UI endpoint (UserMemoryController::parseMemory). See #973.
     *
     * @return array{model: string|null, provider: string|null, model_id: int|null}
     */
    private function getExtractionModelConfig(int $userId): array
    {
        $config = $this->modelConfigService->getMemoryModelConfig($userId);

        $this->logger->debug('Memory extraction model resolved', [
            'user_id' => $userId,
            'model_id' => $config['model_id'],
            'model' => $config['model'],
            'provider' => $config['provider'],
        ]);

        return $config;
    }
}
