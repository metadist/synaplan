<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Model\SearchFold;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Word-for-word search in all chats of a project, for one person.
 *
 * Who may see what is decided here and nowhere else ({@see VISIBLE}): the
 * person's own chats and the ones their author shared with the project. The
 * private chat of another member finds nothing, neither by its words, its
 * title nor by the id of one of its messages. Hidden rows (the request
 * behind "Continue response") are left out as in every transcript.
 *
 * With `$sharedOnly` the person's own private chats are left out too: for an
 * answer that is written into a chat the whole project reads.
 *
 * @extends ServiceEntityRepository<Message>
 */
final class ProjectChatSearchRepository extends ServiceEntityRepository
{
    private const VISIBLE = '(c.BPROJECTSHARED = 1 OR (:sharedOnly = 0 AND c.BUSERID = :viewer))';

    private const FROM = ' FROM BMESSAGES m INNER JOIN BCHATS c ON c.BID = m.BCHATID'
        .' WHERE c.BPROJECTID = :project AND '.self::VISIBLE.' AND m.BSTATUS <> :hidden AND m.BID NOT IN (:except)';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Message::class);
    }

    /**
     * How many messages the person may search, and how many of them contain
     * each of the words.
     *
     * @param non-empty-list<string> $words
     * @param list<int>              $except
     *
     * @return array{messages: int, found: list<int>}
     */
    public function wordCounts(int $projectId, int $viewerId, array $words, array $except = [], bool $sharedOnly = false): array
    {
        $params = $this->params($projectId, $viewerId, $except, $sharedOnly);
        $sums = '';
        foreach ($words as $index => $word) {
            $sums .= ', COALESCE(SUM(LOWER(m.BTEXT) LIKE :word'.$index.'), 0)';
            $params['word'.$index] = self::pattern($word);
        }
        $row = $this->getEntityManager()->getConnection()
            ->executeQuery('SELECT COUNT(*)'.$sums.self::FROM, $params, ['except' => ArrayParameterType::INTEGER])
            ->fetchNumeric() ?: [];
        $numbers = array_map(static fn (mixed $value): int => (int) $value, $row);

        return ['messages' => $numbers[0] ?? 0, 'found' => \array_slice($numbers, 1)];
    }

    /**
     * The messages with the highest sum of weights, the newest first among
     * equals. One that reaches less than half of the best is no hit.
     *
     * @param non-empty-array<int|string, int> $weights word => weight
     * @param list<int>                        $except
     *
     * @return list<Message>
     */
    public function best(int $projectId, int $viewerId, array $weights, int $offset, int $limit, array $except = [], bool $sharedOnly = false): array
    {
        $params = $this->params($projectId, $viewerId, $except, $sharedOnly);
        $score = [];
        foreach (array_keys($weights) as $index => $word) {
            $score[] = '(LOWER(m.BTEXT) LIKE :word'.$index.') * '.$weights[$word];
            $params['word'.$index] = self::pattern((string) $word);
        }
        $sql = 'SELECT r.id FROM (SELECT s.id, s.score, MAX(s.score) OVER () AS best FROM ('
            .'SELECT m.BID AS id, '.implode(' + ', $score).' AS score'.self::FROM
            .') s WHERE s.score > 0) r WHERE r.score * 2 >= r.best ORDER BY r.score DESC, r.id DESC'
            .' LIMIT '.max(0, $limit).' OFFSET '.max(0, $offset);
        $ids = array_map(static fn (mixed $id): int => (int) $id, $this->getEntityManager()->getConnection()
            ->executeQuery($sql, $params, ['except' => ArrayParameterType::INTEGER])->fetchFirstColumn());
        if ([] === $ids) {
            return [];
        }

        $byId = [];
        /** @var Message $message */
        foreach ($this->createQueryBuilder('m')->addSelect('c')->join('m.chat', 'c')->where('m.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult() as $message) {
            $byId[(int) $message->getId()] = $message;
        }

        return array_values(array_filter(array_map(static fn (int $id): ?Message => $byId[$id] ?? null, $ids)));
    }

    /**
     * The chat of a message, when the person may search it.
     */
    public function chatOf(int $projectId, int $viewerId, int $messageId, bool $sharedOnly = false): ?Chat
    {
        $id = $this->getEntityManager()->getConnection()
            ->executeQuery('SELECT m.BID'.self::FROM.' AND m.BID = :message', [...$this->params($projectId, $viewerId, [], $sharedOnly), 'message' => $messageId], ['except' => ArrayParameterType::INTEGER])
            ->fetchOne();

        return false === $id ? null : $this->find((int) $id)?->getChat();
    }

    /**
     * @return list<Chat> the chats of the project the person may see, the latest first
     */
    public function chats(int $projectId, int $viewerId): array
    {
        /** @var list<Chat> $chats */
        $chats = $this->getEntityManager()->createQueryBuilder()
            ->select('c')
            ->from(Chat::class, 'c')
            ->where('c.projectId = :project')
            ->andWhere('(c.userId = :viewer OR c.projectShared = true)')
            ->setParameter('project', $projectId)
            ->setParameter('viewer', $viewerId)
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $chats;
    }

    /**
     * @param list<int> $except
     *
     * @return array<string, mixed>
     */
    private function params(int $projectId, int $viewerId, array $except, bool $sharedOnly): array
    {
        return [
            'project' => $projectId,
            'viewer' => $viewerId,
            'sharedOnly' => $sharedOnly ? 1 : 0,
            'hidden' => Message::STATUS_HIDDEN,
            // No message has the id 0; an empty list is no valid IN ().
            'except' => [0, ...$except],
        ];
    }

    private static function pattern(string $word): string
    {
        return '%'.addcslashes(SearchFold::fold($word), '%_\\').'%';
    }
}
