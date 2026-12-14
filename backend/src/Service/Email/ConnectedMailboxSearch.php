<?php

declare(strict_types=1);

namespace App\Service\Email;

use App\Entity\Connection;
use App\Entity\InboundEmailHandler;
use App\Repository\ConnectionRepository;
use App\Repository\InboundEmailHandlerRepository;
use Psr\Log\LoggerInterface;

/**
 * A live, read-only search over every mailbox one account has connected:
 * its active IMAP accounts ({@see MailboxSearcher}) and its Microsoft 365
 * connections ({@see GraphMailboxSearcher}). Nothing is stored. A source
 * that fails is named in the errors and the others still answer.
 */
final readonly class ConnectedMailboxSearch
{
    /** Hits across all mailboxes, newest first. */
    public const MAX_RESULTS = 10;

    /** One dead mail server costs this long at most, not the whole turn. */
    private const PER_MAILBOX_TIMEOUT_SECONDS = 15;

    public function __construct(
        private InboundEmailHandlerRepository $handlers,
        private MailboxSearcher $searcher,
        private ConnectionRepository $connections,
        private GraphMailboxSearcher $graphSearcher,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The mailboxes of this account as the person named them.
     *
     * @return list<string>
     */
    public function names(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return [
            ...array_map(static fn (InboundEmailHandler $handler): string => $handler->getName(), $this->handlers->findActiveByUser($userId)),
            ...array_map(static fn (Connection $connection): string => $connection->getName().' (Microsoft 365)', $this->m365($userId)),
        ];
    }

    /**
     * @return array{
     *     sources: int,
     *     hits: list<array{from: string, subject: string, date: string, snippet: string, account: string}>,
     *     errors: list<string>
     * }
     */
    public function search(int $userId, string $query, ?string $from = null, ?string $since = null): array
    {
        $accounts = $userId > 0 ? $this->handlers->findActiveByUser($userId) : [];
        $m365 = $userId > 0 ? $this->m365($userId) : [];
        $sources = \count($accounts) + \count($m365);

        $hits = [];
        $errors = [];
        $deadline = time() + self::PER_MAILBOX_TIMEOUT_SECONDS * $sources;
        foreach ($accounts as $account) {
            if (time() > $deadline) {
                break;
            }
            try {
                foreach ($this->searcher->search($account, $query, $from, $since, self::MAX_RESULTS) as $hit) {
                    $hits[] = $hit + ['account' => $account->getName()];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Mailbox search failed', ['handler_id' => $account->getId(), 'error' => $e->getMessage()]);
                $errors[] = $account->getName().': '.$e->getMessage();
            }
        }
        foreach ($m365 as $connection) {
            if (time() > $deadline) {
                break;
            }
            try {
                foreach ($this->graphSearcher->search($connection, $query, $from, $since, self::MAX_RESULTS) as $hit) {
                    $hits[] = $hit + ['account' => $connection->getName()];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Microsoft 365 mailbox search failed', ['connection_id' => $connection->getId(), 'error' => $e->getMessage()]);
                $errors[] = $connection->getName().': '.$e->getMessage();
            }
        }

        usort($hits, static fn (array $a, array $b): int => strtotime($b['date'] ?: 'now') <=> strtotime($a['date'] ?: 'now'));

        return ['sources' => $sources, 'hits' => \array_slice($hits, 0, self::MAX_RESULTS), 'errors' => $errors];
    }

    /**
     * @param list<array{from: string, subject: string, date: string, snippet: string, account?: string}> $hits
     */
    public static function format(string $query, array $hits): string
    {
        $sections = [sprintf('## Email search results for "%s" (%d found, newest first)', $query, \count($hits))];
        foreach ($hits as $i => $hit) {
            $section = sprintf("--- Email %d ---\nFrom: %s\nDate: %s\nSubject: %s", $i + 1, $hit['from'], $hit['date'], $hit['subject']);
            if ('' !== trim($hit['snippet'])) {
                $section .= "\n".$hit['snippet'];
            }
            $sections[] = $section;
        }

        return implode("\n\n", $sections);
    }

    /**
     * A connection the person disconnected, or that needs a new consent,
     * is left out: the call would only fail.
     *
     * @return list<Connection>
     */
    private function m365(int $userId): array
    {
        $out = [];
        foreach ($this->connections->findByOwner($userId) as $connection) {
            if (Connection::TYPE_M365 === $connection->getType()
                && !\in_array($connection->getStatus(), [Connection::STATUS_DISCONNECTED, Connection::STATUS_REAUTH_REQUIRED], true)) {
                $out[] = $connection;
            }
        }

        return $out;
    }
}
