<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DesktopJob;
use App\Entity\Run;
use App\Entity\VoiceSession;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;

/**
 * Whether a chat is really empty, asked right before it is tidied away.
 */
final readonly class EmptyChatQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Lock the chat's row until the transaction ends. A message is stored
     * with a foreign key to the chat, so storing one holds this row: a
     * message on its way in makes the lock fail at once (NOWAIT), and one
     * that comes later waits until the chat is kept or gone. Has to be the
     * first query of the transaction, so that what it reads afterwards is
     * not older than the lock.
     *
     * @return bool false when the person has no such chat, or somebody is writing into it
     */
    public function lock(int $userId, int $chatId): bool
    {
        try {
            return false !== $this->connection->fetchOne(
                'SELECT BID FROM BCHATS WHERE BID = :chat AND BUSERID = :user FOR UPDATE NOWAIT',
                ['chat' => $chatId, 'user' => $userId],
            );
        } catch (LockWaitTimeoutException) {
            return false;
        }
    }

    /**
     * A message (a hidden one counts), a project file that came from the
     * chat, or work that will still write into it: a chat run or a voice
     * call, whoever asked for it, and a run on the owner's computer. A run
     * on somebody else's computer never writes into this chat, and whoever
     * starts one can name any chat.
     */
    public function hasContent(int $userId, int $chatId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM BMESSAGES WHERE BCHATID = :chat)'
            .' OR EXISTS (SELECT 1 FROM BPROJECTFILES WHERE BCHATID = :chat)'
            .' OR EXISTS (SELECT 1 FROM BRUNS WHERE BCHATID = :chat AND BSTATUS NOT IN (:runEnded))'
            .' OR EXISTS (SELECT 1 FROM BVOICESESSIONS WHERE BCHATID = :chat AND BSTATUS IN (:callOpen))'
            .' OR EXISTS (SELECT 1 FROM BDESKTOPJOBS WHERE BOWNERID = :user AND BCHATID = :chat AND BSTATUS NOT IN (:jobEnded))',
            [
                'chat' => $chatId,
                'user' => $userId,
                'runEnded' => Run::TERMINAL,
                'callOpen' => VoiceSession::OPEN_STATUSES,
                'jobEnded' => DesktopJob::TERMINAL_STATUSES,
            ],
            [
                'runEnded' => ArrayParameterType::STRING,
                'callOpen' => ArrayParameterType::STRING,
                'jobEnded' => ArrayParameterType::STRING,
            ],
        );
    }

    /**
     * The chat's title as it is stored now. The list in the browser may show
     * an older one: the person can have named the chat on another device.
     */
    public function title(int $chatId): string
    {
        return trim((string) $this->connection->fetchOne(
            'SELECT BTITLE FROM BCHATS WHERE BID = :chat',
            ['chat' => $chatId],
        ));
    }

    /**
     * The person pinned the chat, made a public link for it or shared it
     * with people: such a chat is kept on purpose, also while it is empty,
     * and somebody else may have it open.
     *
     * @param string $shareKind the resource kind of a chat in BSHARES
     */
    public function isKeptOnPurpose(int $chatId, string $shareKind): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM BCHATS WHERE BID = :chat AND (BPINNED = 1 OR BISPUBLIC = 1))'
            .' OR EXISTS (SELECT 1 FROM BSHARES WHERE BRESOURCEKIND = :kind AND BRESOURCEID = :resource)',
            ['chat' => $chatId, 'kind' => $shareKind, 'resource' => (string) $chatId],
        );
    }
}
