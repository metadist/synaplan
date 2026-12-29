<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Run\ChatTurnJob;
use App\Service\Chat\Stream\StreamTurnRequest;
use Symfony\Component\Uid\Uuid;

/**
 * How a person asked for the answer their message waits for: the language,
 * the country and the time zone of their screen, the model and the other
 * choices of the composer. It stays with the message until its turn comes.
 * The words, the files and the quote stand in the message itself.
 */
final class WaitingTurn
{
    public const META = 'waiting_turn';

    private const KEPT = ['uiLanguage' => true, 'clientCountry' => true, 'clientTimezone' => true, 'editOf' => true, 'options' => true];

    public static function keep(Message $message, StreamTurnRequest $turn): void
    {
        $message->setMeta(self::META, json_encode(
            array_intersect_key(ChatTurnJob::payload($turn, ''), self::KEPT),
            \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    /** The turn as it was asked for. A message whose note is lost is answered with the usual choices. */
    public static function restore(Message $message, User $person): ?StreamTurnRequest
    {
        $kept = json_decode((string) $message->getMeta(self::META), true);
        $kept = \is_array($kept) ? array_intersect_key($kept, self::KEPT) : [];
        if (!\is_string($kept['uiLanguage'] ?? null)) {
            $kept['uiLanguage'] = $message->getLanguage();
        }

        return ChatTurnJob::restore([
            ...$kept,
            'runId' => Uuid::v4()->toRfc4122(),
            'message' => $message->getText(),
            'chatId' => $message->getChatId(),
            'trackId' => (string) $message->getTrackingId(),
            'quote' => ['text' => $message->getMeta('quoted_text'), 'messageId' => $message->getMeta('quoted_message_id')],
            'waitingMessageId' => $message->getId(),
        ], $person);
    }
}
