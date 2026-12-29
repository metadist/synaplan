<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\MessageMeta;

/**
 * An answer that stopped at the model's output limit. The mark is stored
 * with the answer, so "Continue response" is offered after a reload too,
 * and goes once a continuation reaches the end. A continuation that was
 * stopped or failed records nothing: the answer is as unfinished as before.
 */
final class AnswerCutOff
{
    private const FINISH_REASON = 'length';
    private const MARK = '1';

    public static function endedAtLimit(mixed $finishReason): bool
    {
        return self::FINISH_REASON === $finishReason;
    }

    /**
     * Notes how the stream of this answer ended. The caller flushes.
     *
     * @return bool whether the stored mark changed
     */
    public static function record(Message $answer, mixed $finishReason): bool
    {
        $cutOff = self::endedAtLimit($finishReason);
        if ($cutOff === self::saidOn($answer)) {
            return false;
        }

        if ($cutOff) {
            $answer->setMeta(MessageMeta::KEY_TRUNCATED, self::MARK);
        } else {
            $answer->removeMeta(MessageMeta::KEY_TRUNCATED);
        }

        return true;
    }

    /**
     * Whether "Continue response" may write into this answer: it answered
     * the caller, in the chat the request names, and is still marked as cut
     * off. Without the mark a request would append to an answer that ended.
     */
    public static function mayBeContinuedBy(Message $answer, ?int $userId, int $chatId): bool
    {
        return null !== $userId
            && Message::personOf($answer) === $userId
            && $answer->getChatId() === $chatId
            && self::saidOn($answer);
    }

    public static function saidOn(Message $answer): bool
    {
        return 'OUT' === $answer->getDirection() && self::MARK === $answer->getMeta(MessageMeta::KEY_TRUNCATED);
    }
}
