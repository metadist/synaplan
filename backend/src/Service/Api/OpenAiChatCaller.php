<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\Messages\ApiSessionClient;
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
     * @param string|null $returnedCall  the id of the tool call that result answers; the results of one answer come
     *                                   together, so the last stands for all
     * @param bool        $gated         the Synaplan Demo gate already applied its own limits
     * @param bool        $modelsOnly    a coding client that signed in ({@see ModelsOnlyKey})
     */
    private function __construct(
        public string $client,
        public ?string $sessionId,
        public bool $continuesTurn,
        public ?string $returnedCall,
        public bool $gated,
        public bool $modelsOnly,
    ) {
    }

    /** @param list<array<string, mixed>> $messages */
    public static function of(Request $request, array $messages): self
    {
        $sessionId = trim((string) $request->headers->get('X-Session-Id', ''));
        $last = [] === $messages ? [] : $messages[array_key_last($messages)];
        $continuesTurn = 'tool' === ($last['role'] ?? null);
        $call = $last['tool_call_id'] ?? null;

        return new self(
            ApiSessionClient::ofChatCompletion($request),
            '' === $sessionId || \strlen($sessionId) > self::MAX_SESSION_ID_LENGTH ? null : $sessionId,
            $continuesTurn,
            $continuesTurn && \is_string($call) && '' !== $call ? $call : null,
            FreeApiGatewayGuard::isGated($request),
            ModelsOnlyKey::sent($request),
        );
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
