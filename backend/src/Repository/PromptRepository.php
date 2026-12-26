<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Prompt;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\AssistantKind;
use App\Service\Iam\SharedResourceIds;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Prompt>
 */
class PromptRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private SharedResourceIds $sharedResourceIds,
    ) {
        parent::__construct($registry, Prompt::class);
    }

    /**
     * Short descriptions of topics in one query: the owner's own prompt before
     * the system one, the newest of each. A topic without a description is left out.
     *
     * @param list<string> $topics
     *
     * @return array<string, string> topic => short description
     */
    public function findShortDescriptionsByTopics(int $ownerId, array $topics): array
    {
        if ([] === $topics) {
            return [];
        }

        /** @var list<array{topic: string, shortDescription: string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('p.topic AS topic', 'p.shortDescription AS shortDescription')
            ->where('p.topic IN (:topics)')
            ->andWhere('p.ownerId IN (:ownerIds)')
            ->setParameter('topics', $topics)
            ->setParameter('ownerIds', array_values(array_unique([$ownerId, 0])))
            ->orderBy('p.ownerId', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->getQuery()
            ->getArrayResult();

        $descriptions = [];
        foreach ($rows as $row) {
            $description = trim($row['shortDescription']);
            if ('' !== $description) {
                $descriptions[$row['topic']] ??= $description;
            }
        }

        return $descriptions;
    }

    /**
     * Get prompt by topic.
     *
     * @param string $topic   Topic identifier (e.g., 'tools:sort', 'general', 'mediamaker')
     * @param int    $ownerId Owner ID (0 for system, userId for user-specific)
     */
    public function findByTopic(string $topic, int $ownerId = 0): ?Prompt
    {
        return $this->createQueryBuilder('p')
            ->where('p.topic = :topic')
            ->andWhere('p.ownerId = :ownerId')
            ->setParameter('topic', $topic)
            ->setParameter('ownerId', $ownerId)
            ->orderBy('p.id', 'DESC') // Always get the newest prompt
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Get all available topics for sorting
     * Includes both system (ownerId=0) AND user-specific prompts.
     *
     * @param int      $ownerId      Owner ID (0 for system only)
     * @param int|null $userId       User ID for including user-specific prompts
     * @param bool     $excludeTools Exclude tool topics (tools:*) from result
     *
     * @return array Array of topic strings
     */
    public function getAllTopics(int $ownerId = 0, ?int $userId = null, bool $excludeTools = true): array
    {
        $qb = $this->createQueryBuilder('p')
            ->select('DISTINCT p.topic');

        if (null !== $userId && $userId > 0) {
            // Include both system prompts AND user-specific prompts
            $qb->where('p.ownerId = 0 OR p.ownerId = :userId')
                ->setParameter('userId', $userId);
        } else {
            // Only system prompts
            $qb->where('p.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId);
        }

        if ($excludeTools) {
            $qb->andWhere('p.topic NOT LIKE :toolsPrefix')
                ->setParameter('toolsPrefix', 'tools:%');
        }
        $this->excludeUnroutableAgentTopics($qb, $userId ?? 0);

        $results = $qb->getQuery()->getScalarResult();
        $topics = array_map(fn ($r) => $r['topic'], $results);

        if (null !== $userId && $userId > 0) {
            foreach ($this->findSharedPrompts($userId) as $prompt) {
                $topic = $prompt->getTopic();
                if ($excludeTools && str_starts_with($topic, 'tools:')) {
                    continue;
                }
                if (!in_array($topic, $topics, true)) {
                    $topics[] = $topic;
                }
            }
        }

        return $topics;
    }

    /**
     * Get all topics with their descriptions for sorting prompt.
     * Neither system nor user prompts are filtered by language.
     * The $lang parameter is kept for backward compatibility but ignored.
     *
     * @param int      $ownerId      Owner ID (0 for system)
     * @param string   $lang         Language code (kept for API compat, not used)
     * @param int|null $userId       User ID for including user-specific prompts
     * @param bool     $excludeTools Exclude tool topics (tools:*) from result
     *
     * @return array Array of ['topic' => string, 'description' => string, 'ownerId' => int]
     */
    public function getTopicsWithDescriptions(int $ownerId = 0, string $lang = 'en', ?int $userId = null, bool $excludeTools = true): array
    {
        $sysQb = $this->createQueryBuilder('p')
            ->select('p.topic', 'p.shortDescription', 'p.ownerId')
            ->where('p.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId);

        if ($excludeTools) {
            $sysQb->andWhere('p.topic NOT LIKE :toolsPrefix')
                ->setParameter('toolsPrefix', 'tools:%');
        }

        $systemPrompts = $sysQb->getQuery()->getResult();

        $userPrompts = [];
        if (null !== $userId && $userId > 0) {
            $userQb = $this->createQueryBuilder('p')
                ->select('p.topic', 'p.shortDescription', 'p.ownerId')
                ->where('p.ownerId = :userId')
                ->setParameter('userId', $userId);

            if ($excludeTools) {
                $userQb->andWhere('p.topic NOT LIKE :toolsPrefix')
                    ->setParameter('toolsPrefix', 'tools:%');
            }
            $this->excludeUnroutableAgentTopics($userQb, $userId);

            $userPrompts = $userQb->getQuery()->getResult();
        }

        // Merge: user prompts override system prompts for the same topic
        $seen = [];
        $result = [];

        foreach ($userPrompts as $p) {
            if (!isset($seen[$p['topic']])) {
                $result[] = [
                    'topic' => $p['topic'],
                    'description' => $p['shortDescription'],
                    'ownerId' => (int) $p['ownerId'],
                ];
                $seen[$p['topic']] = true;
            }
        }

        foreach ($systemPrompts as $p) {
            if (!isset($seen[$p['topic']])) {
                $result[] = [
                    'topic' => $p['topic'],
                    'description' => $p['shortDescription'],
                    'ownerId' => (int) $p['ownerId'],
                ];
                $seen[$p['topic']] = true;
            }
        }

        if (null !== $userId && $userId > 0) {
            foreach ($this->findSharedPrompts($userId) as $prompt) {
                $topic = $prompt->getTopic();
                if ($excludeTools && str_starts_with($topic, 'tools:')) {
                    continue;
                }
                if (isset($seen[$topic])) {
                    continue;
                }
                $result[] = [
                    'topic' => $topic,
                    'description' => $prompt->getShortDescription(),
                    'ownerId' => $prompt->getOwnerId(),
                ];
                $seen[$topic] = true;
            }
        }

        return $result;
    }

    /**
     * Get prompt by topic with user override support
     * Tries user-specific first, then falls back to global (ownerId=0)
     * Language is NOT used as a filter - it's just metadata in the DB.
     *
     * @param string $topic  Topic identifier
     * @param int    $userId User ID (0 = only global)
     */
    public function findByTopicAndUser(string $topic, int $userId = 0): ?Prompt
    {
        // Try user-specific first if userId > 0
        if ($userId > 0) {
            $userPrompt = $this->findByTopic($topic, $userId);
            if ($userPrompt) {
                return $userPrompt;
            }
        }

        // Global (ownerId = 0) wins over anything another user shared: a share
        // adds topics, it never replaces a system prompt for the recipient.
        $global = $this->findByTopic($topic, 0);
        if ($global instanceof Prompt) {
            return $global;
        }

        if ($userId > 0) {
            foreach ($this->findSharedPrompts($userId) as $shared) {
                if ($shared->getTopic() === $topic) {
                    return $shared;
                }
            }
        }

        return null;
    }

    /**
     * Get all user-accessible prompts (global + user-specific).
     * System prompts (ownerId=0) are always included.
     * User prompts are NOT filtered by language -- an override applies regardless of UI language.
     * The $lang parameter is kept for backward compatibility but ignored.
     *
     * @param int    $userId User ID
     * @param string $lang   Language code (kept for API compat, not used for filtering)
     *
     * @return Prompt[]
     */
    public function findAllForUser(int $userId, string $lang = 'en'): array
    {
        $systemPrompts = $this->createQueryBuilder('p')
            ->where('p.ownerId = 0')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->setParameter('toolsPrefix', 'tools:%')
            ->orderBy('p.topic', 'ASC')
            ->getQuery()
            ->getResult();

        $userPrompts = $this->findOwnedForListing($userId);

        // Merge: user prompts override system prompts for the same topic
        $map = [];
        foreach ($systemPrompts as $p) {
            $map[$p->getTopic()] = $p;
        }
        foreach ($userPrompts as $p) {
            $map[$p->getTopic()] = $p;
        }
        foreach ($this->findSharedPrompts($userId) as $prompt) {
            if (!isset($map[$prompt->getTopic()])) {
                $map[$prompt->getTopic()] = $prompt;
            }
        }

        return array_values($map);
    }

    /**
     * The system prompts as the prompt list shows them: without the internal
     * `tools:*` rows, in every language. A system prompt is visible whatever
     * language the UI speaks.
     *
     * @return list<Prompt>
     */
    public function findSystemForListing(): array
    {
        /** @var list<Prompt> $rows */
        $rows = $this->createQueryBuilder('p')
            ->where('p.ownerId = 0')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->setParameter('toolsPrefix', 'tools:%')
            ->orderBy('p.topic', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * A user's own instruction prompts as the UI, MCP and share pickers list
     * them: without internal `tools:*` rows and without the `agent:*` rows an
     * assistant owns (those are edited and shared through the assistant).
     *
     * @return list<Prompt>
     */
    public function findOwnedForListing(int $userId): array
    {
        /** @var list<Prompt> $rows */
        $rows = $this->createQueryBuilder('p')
            ->where('p.ownerId = :userId')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->andWhere('p.topic NOT LIKE :agentPrefix')
            ->setParameter('userId', $userId)
            ->setParameter('toolsPrefix', 'tools:%')
            ->setParameter('agentPrefix', Agent::TOPIC_PREFIX.'%')
            ->orderBy('p.topic', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * First instruction the user can actually run: one of theirs, otherwise
     * a system prompt. Used when a copied / imported task's assistant is not
     * readable so the row still has a prompt id (BPROMPTID is required).
     */
    public function findFirstUsableForUser(int $userId): ?Prompt
    {
        foreach ($this->findOwnedForListing($userId) as $prompt) {
            if ($prompt->isEnabled()) {
                return $prompt;
            }
        }

        /** @var list<Prompt> $system */
        $system = $this->createQueryBuilder('p')
            ->where('p.ownerId = 0')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->andWhere('p.enabled = :on')
            ->setParameter('toolsPrefix', 'tools:%')
            ->setParameter('on', true)
            ->orderBy('p.topic', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $system[0] ?? null;
    }

    /**
     * Get prompts with selection rules for automatic routing during sorting.
     * Neither system nor user prompts are filtered by language.
     * The $lang parameter is kept for backward compatibility but ignored.
     *
     * @param int    $userId User ID
     * @param string $lang   Language code (kept for API compat, not used)
     *
     * @return Prompt[]
     */
    public function findPromptsWithSelectionRules(int $userId, string $lang = 'en'): array
    {
        $systemPrompts = $this->createQueryBuilder('p')
            ->where('p.ownerId = 0')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->andWhere('p.selectionRules IS NOT NULL')
            ->andWhere('p.selectionRules != :empty')
            ->setParameter('toolsPrefix', 'tools:%')
            ->setParameter('empty', '')
            ->getQuery()
            ->getResult();

        $userQb = $this->createQueryBuilder('p')
            ->where('p.ownerId = :userId')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->andWhere('p.selectionRules IS NOT NULL')
            ->andWhere('p.selectionRules != :empty')
            ->setParameter('userId', $userId)
            ->setParameter('toolsPrefix', 'tools:%')
            ->setParameter('empty', '');
        $this->excludeUnroutableAgentTopics($userQb, $userId);
        $userPrompts = $userQb->getQuery()->getResult();

        // Merge: user prompts override system prompts for the same topic
        $map = [];
        foreach ($systemPrompts as $p) {
            $map[$p->getTopic()] = $p;
        }
        foreach ($userPrompts as $p) {
            $map[$p->getTopic()] = $p;
        }
        foreach ($this->findSharedPrompts($userId) as $prompt) {
            if (null === $prompt->getSelectionRules() || '' === $prompt->getSelectionRules()) {
                continue;
            }
            if (!isset($map[$prompt->getTopic()])) {
                $map[$prompt->getTopic()] = $prompt;
            }
        }

        return array_values($map);
    }

    /**
     * Keep assistant instruction prompts (`agent:*`) out of the classifier
     * unless their assistant is published and marked routable. A pinned chat
     * resolves the assistant directly and never goes through these lists, so
     * an unrouted assistant stays invisible to the unpinned sorter path.
     */
    private function excludeUnroutableAgentTopics(QueryBuilder $qb, int $userId): void
    {
        $qb->andWhere(
            'p.topic NOT LIKE :agentPrefix OR p.id IN ('
            .'SELECT a.promptId FROM App\Entity\Agent a '
            .'WHERE a.ownerId = :agentOwner AND a.routable = true AND a.status = :agentPublished)'
        )
            ->setParameter('agentPrefix', Agent::TOPIC_PREFIX.'%')
            ->setParameter('agentOwner', $userId)
            ->setParameter('agentPublished', Agent::STATUS_PUBLISHED);
    }

    /**
     * Prompts other users shared with this one at `use` or higher.
     *
     * A share can only add topics the recipient does not already get from
     * the system: `tools:*` topics and topics that exist as a system prompt
     * are dropped here, so a shared prompt can never stand in for the
     * classifier, memory or default-chat prompt of the person it was shared
     * with.
     *
     * @return list<Prompt>
     */
    private function findSharedPrompts(int $userId): array
    {
        $ids = $this->sharedResourceIds->forUser($userId, AssistantKind::KEY, Permission::Use);
        if ([] === $ids) {
            return [];
        }

        /** @var list<Prompt> $rows */
        $rows = $this->createQueryBuilder('p')
            ->where('p.id IN (:ids)')
            ->andWhere('p.topic NOT LIKE :toolsPrefix')
            ->andWhere('p.topic NOT IN (SELECT s.topic FROM App\Entity\Prompt s WHERE s.ownerId = 0)')
            ->setParameter('ids', $ids)
            ->setParameter('toolsPrefix', 'tools:%')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function save(Prompt $prompt): void
    {
        $this->getEntityManager()->persist($prompt);
        $this->getEntityManager()->flush();
    }

    public function remove(Prompt $prompt): void
    {
        $this->getEntityManager()->remove($prompt);
        $this->getEntityManager()->flush();
    }
}
