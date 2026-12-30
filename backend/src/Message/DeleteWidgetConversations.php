<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Delete what the visitors of a deleted widget left behind. A widget can have
 * thousands of chats, so the request that deletes it does not wait for them.
 * The hourly `app:widget:reap-tests` does the same for every deleted widget:
 * a message that got lost costs an hour and no data stays.
 *
 * Queued in: async_index
 * Handled by: DeleteWidgetConversationsHandler
 */
final readonly class DeleteWidgetConversations
{
    /**
     * @param int $afterSessionId the last session row a previous message was done with
     */
    public function __construct(
        public string $widgetId,
        public int $afterSessionId = 0,
    ) {
    }
}
