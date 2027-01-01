<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\Messages\ApiSessionClient;
use App\AI\Messages\ClaudeCodeTurnText;
use App\Security\FreeApiGatewayGuard;
use App\Security\ModelsOnlyKey;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who sent a chat completion, and where in a conversation it stands.
 *
 * A coding client answers a tool call by sending the whole conversation again
 * with the tool's result at the end. Such a request continues the turn the
 * person started; it is not a new message of theirs.
 */
final readonly class OpenAiChatCaller
{
    /** A client's session id is only used as part of a hash; longer ones are not ids. */
    private const MAX_SESSION_ID_LENGTH = 200;

    /**
     * @param string      $client        a client id of {@see ApiSessionClient}
     * @param string|null $sessionId     the client's own id of the conversation
     * @param bool        $continuesTurn the last message is a tool result
     * @param string|null $returnedCall  the id of the tool call that result answers, one the assistant made right before;
     *                                   the results of one answer come together, so the last stands for all
     * @param string      $conversation  the session and everything the person said in it, as a hash
     * @param bool        $gated         the Synaplan Demo gate already applied its own limits
     * @param bool        $modelsOnly    a coding client that signed in ({@see ModelsOnlyKey})
     */
    private function __construct(
        public string $client,
        public ?string $sessionId,
        public bool $continuesTurn,
        public ?string $returnedCall,
        public string $conversation,
        public bool $gated,
        public bool $modelsOnly,
    ) {
    }

    /** @param list<array<string, mixed>> $messages */
    public static function of(Request $request, array $messages): self
    {
        $client = ApiSessionClient::ofChatCompletion($request);
        $sessionId = trim((string) $request->headers->get('X-Session-Id', ''));
        $sessionId = '' === $sessionId || \strlen($sessionId) > self::MAX_SESSION_ID_LENGTH ? null : $sessionId;

        return new self(
            $client,
            $sessionId,
            self::isToolResult(array_last($messages) ?? []),
            self::returnedCall($messages),
            self::conversation($client, $sessionId, $messages),
            FreeApiGatewayGuard::isGated($request),
            ModelsOnlyKey::sent($request),
        );
    }

    /**
     * The tool call the request returns a result of. It has to be one of the
     * answer the results follow, as it is when a client goes on with a turn.
     *
     * @param list<array<string, mixed>> $messages
     */
    private static function returnedCall(array $messages): ?string
    {
        $last = array_last($messages) ?? [];
        $call = $last['tool_call_id'] ?? null;
        if (!self::isToolResult($last) || !\is_string($call) || '' === $call) {
            return null;
        }

        $answer = array_find(array_reverse($messages), static fn (array $message): bool => !self::isToolResult($message)) ?? [];
        $calls = 'assistant' === ($answer['role'] ?? null) ? $answer['tool_calls'] ?? null : null;

        return \is_array($calls) && \in_array($call, array_column($calls, 'id'), true) ? $call : null;
    }

    /** @param array<string, mixed> $message */
    private static function isToolResult(array $message): bool
    {
        return 'tool' === ($message['role'] ?? null);
    }

    /**
     * Stays the same from a tool call to its result, and changes with the next
     * thing the person says. The answers and the tool results in between are
     * left out: clients shorten old ones to save room. So are the reminders a
     * client adds to a message.
     *
     * @param list<array<string, mixed>> $messages
     */
    private static function conversation(string $client, ?string $sessionId, array $messages): string
    {
        $fromPerson = array_filter($messages, static fn (array $message): bool => 'user' === ($message['role'] ?? null));
        $said = array_map(static fn (array $message): array => self::said($message['content'] ?? ''), array_values($fromPerson));

        return self::fingerprint([$client, $sessionId, $said]);
    }

    /**
     * What one message of the person holds: its texts, and a fingerprint of
     * each picture, recording or file. Marks for the prompt cache stand next
     * to those and move from message to message, so they are not part of it.
     *
     * @return list<string>
     */
    private static function said(mixed $content): array
    {
        $said = [];
        foreach (\is_array($content) ? $content : [$content] as $part) {
            $type = \is_array($part) ? $part['type'] ?? null : null;
            $said[] = \is_array($part) && \is_string($type) && 'text' !== $type
                ? self::fingerprint([$type, $part[$type] ?? $part])
                : ClaudeCodeTurnText::stripReminders(OpenAiMessageText::of([$part]));
        }

        return array_values(array_filter($said, static fn (string $part): bool => '' !== $part));
    }

    /** @param list<mixed> $of */
    private static function fingerprint(array $of): string
    {
        return hash('sha256', (string) json_encode($of, \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Whether the person chose the model in a coding client. That choice also
     * says which provider reads their code, so the same model writes the
     * summary of the session.
     */
    public function keepsToItsModel(): bool
    {
        return $this->modelsOnly || ApiSessionClient::isCodingClient($this->client);
    }

    /**
     * What identifies the conversation in the session chats. Without an id the
     * first message stands in: clients send the whole history each time.
     */
    public function sessionKey(int $userId, string $firstUserMessage): string
    {
        return hash('sha256', $userId.'|'.(null === $this->sessionId ? $firstUserMessage : $this->client.'|'.$this->sessionId));
    }
}
