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
 * person started; it is not a new message of theirs. The assistant in the
 * office editor works the same way.
 */
final readonly class OpenAiChatCaller
{
    /** A client's session id is only used as part of a hash; longer ones are not ids. */
    private const MAX_SESSION_ID_LENGTH = 200;
    /** Whose messages say what is to be done; the rest is what came of it. */
    private const ASKING_ROLES = ['system', 'developer', 'user'];

    /**
     * @param string       $client        a client id of {@see ApiSessionClient}
     * @param string|null  $sessionId     the client's own id of the conversation
     * @param bool         $continuesTurn the last message is a tool result
     * @param list<string> $returnedCalls the ids of the tool calls the results at the end answer, each once; empty when
     *                                    one of them answers no call of the message before, or when the client names
     *                                    no session and is not the office editor
     * @param string       $conversation  the session, and the instructions and the words of the person in it, as a hash
     * @param bool         $gated         the Synaplan Demo gate already applied its own limits
     * @param bool         $modelsOnly    a coding client that signed in ({@see ModelsOnlyKey})
     * @param bool         $isEditor      the office editor, with the key Synaplan made for it; one that only names itself is not
     */
    private function __construct(
        public string $client,
        public ?string $sessionId,
        public bool $continuesTurn,
        public array $returnedCalls,
        public string $conversation,
        public bool $gated,
        public bool $modelsOnly,
        public bool $isEditor,
    ) {
    }

    /** @param list<array<string, mixed>> $messages */
    public static function of(Request $request, array $messages): self
    {
        $client = ApiSessionClient::ofOpenAiRequest($request);
        $sessionId = trim((string) $request->headers->get('X-Session-Id', ''));
        $sessionId = '' === $sessionId || \strlen($sessionId) > self::MAX_SESSION_ID_LENGTH ? null : $sessionId;

        return new self(
            $client,
            $sessionId,
            self::isToolResult(array_last($messages) ?? []),
            null === $sessionId && ApiSessionClient::COLLABORA !== $client ? [] : self::returnedCalls($messages),
            self::conversation($client, $sessionId, $messages),
            FreeApiGatewayGuard::isGated($request),
            ModelsOnlyKey::sentByCodingClient($request),
            ModelsOnlyKey::sentByEditor($request),
        );
    }

    /**
     * The tool calls the request returns the results of. They have to be calls
     * of the answer the results follow, as they are when a client goes on with
     * a turn. One that is not spoils the rest.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<string>
     */
    private static function returnedCalls(array $messages): array
    {
        $returned = [];
        $answer = [];
        foreach (array_reverse($messages) as $message) {
            if (!self::isToolResult($message)) {
                $answer = $message;
                break;
            }
            $returned[] = $message['tool_call_id'] ?? null;
        }
        $calls = 'assistant' === ($answer['role'] ?? null) ? $answer['tool_calls'] ?? null : null;
        $made = \is_array($calls) ? array_filter(array_column($calls, 'id'), static fn (mixed $id): bool => \is_string($id) && '' !== $id) : [];
        $known = array_filter($returned, static fn (mixed $id): bool => \in_array($id, $made, true));

        return \count($known) === \count($returned) ? array_values(array_unique($known)) : [];
    }

    /** @param array<string, mixed> $message */
    private static function isToolResult(array $message): bool
    {
        return 'tool' === ($message['role'] ?? null);
    }

    /**
     * Stays the same from a tool call to its result, and changes with the next
     * thing the person says or the client instructs. The answers and the tool
     * results in between are left out: clients shorten old ones to save room.
     * So are the reminders a client adds to a message.
     *
     * @param list<array<string, mixed>> $messages
     */
    private static function conversation(string $client, ?string $sessionId, array $messages): string
    {
        $asked = array_filter($messages, static fn (array $message): bool => \in_array($message['role'] ?? null, self::ASKING_ROLES, true));
        $said = array_map(static fn (array $message): array => [$message['role'], self::said($message['content'] ?? '')], array_values($asked));

        return self::fingerprint([$client, $sessionId, $said]);
    }

    /**
     * What one of these messages holds: its texts, and a fingerprint of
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
     * Whether nothing of it goes into a session chat. The assistant in the
     * office editor answers about the document that is open, next to it: a
     * copy of that in the person's chats is something nobody asked for.
     */
    public function keepsNoChat(): bool
    {
        return $this->isOfficeEditor();
    }

    public function isOfficeEditor(): bool
    {
        return ApiSessionClient::COLLABORA === $this->client;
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
