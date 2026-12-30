<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One domain's share of deleting a chat, whichever path deletes it. Erasers
 * run inside the deletion's transaction, in descending
 * `#[AsTaggedItem(priority: …)]` order, while the chats' rows are locked.
 *
 * The whole transaction runs again after a deadlock, so an eraser writes SQL
 * or bulk DQL and never flushes: a flush that fails closes the entity manager,
 * and what a listener does on a flush would happen before the commit.
 */
#[AutoconfigureTag(self::TAG)]
interface ChatDataEraserInterface
{
    public const TAG = 'app.chat_data_eraser';

    /**
     * Remove this domain's rows of the chats. Work outside the database
     * (Redis, vector stores, files, queues) is queued with
     * {@see ChatErasure::afterCommit()}.
     */
    public function erase(ChatErasure $erasure): void;

    /**
     * The tables that hold nothing of a chat once this eraser is done; read by
     * the coverage test, so a new table cannot be forgotten silently.
     *
     * @return list<string>
     */
    public static function covers(): array;
}
