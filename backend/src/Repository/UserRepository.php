<?php

namespace App\Repository;

use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Model\AccountOrigin;
use App\Model\AdminUserSort;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

class UserRepository extends ServiceEntityRepository
{
    /** The collation of `BUSER.BMAIL`. */
    private const MAIL_COLLATION = 'utf8mb4_unicode_ci';

    /** An account's activity time is stored at most once in this many seconds. */
    public const LAST_ACTIVE_MIN_INTERVAL_SECONDS = 60;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Records that the account was active at $now, through $via.
     *
     * The write is a statement of its own, so it is stored even when the
     * request never flushes. An account already active in the last minute is
     * left alone: the loaded time answers that without a query, and the
     * condition on the stored time keeps two requests of the same minute, on
     * any node, to one write. The request that loses takes the stored time
     * over; a lock conflict is such a request too, and changes nothing.
     */
    public function touchLastActive(User $user, AccountActivityChannel $via, int $now): void
    {
        $id = $user->getId();
        $last = $user->getLastActiveAt();
        if (null === $id || (null !== $last && $now - $last < self::LAST_ACTIVE_MIN_INTERVAL_SECONDS)) {
            return;
        }

        $connection = $this->getEntityManager()->getConnection();
        $update = $connection->prepare(
            'UPDATE BUSER SET BLASTACTIVE = :now, BLASTACTIVEVIA = :via WHERE BID = :id AND BLASTACTIVE <= :before'
        );
        $update->bindValue('now', $now, ParameterType::INTEGER);
        $update->bindValue('via', $via->value);
        $update->bindValue('id', $id, ParameterType::INTEGER);
        $update->bindValue('before', $now - self::LAST_ACTIVE_MIN_INTERVAL_SECONDS, ParameterType::INTEGER);
        try {
            $written = $update->executeStatement();
        } catch (RetryableException) {
            return;
        }
        if ($written > 0) {
            $user->noteLastActive($now, $via);

            return;
        }

        $select = $connection->prepare('SELECT BLASTACTIVE, BLASTACTIVEVIA FROM BUSER WHERE BID = :id');
        $select->bindValue('id', $id, ParameterType::INTEGER);
        $stored = $select->executeQuery()->fetchAssociative();
        if (false === $stored) {
            return;
        }
        $storedVia = AccountActivityChannel::tryFrom((string) $stored['BLASTACTIVEVIA']);
        if (null !== $storedVia) {
            $user->noteLastActive((int) $stored['BLASTACTIVE'], $storedVia);
        }
    }

    /**
     * One page of Admin → People → Users: every account, or the accounts
     * whose email contains $search and, with $origin, that came through
     * that kind of door, in the order $sort names.
     *
     * @return array{users: list<User>, total: int}
     */
    public function findAdminPage(string $search, AdminUserSort $sort, int $offset, int $limit, ?AccountOrigin $origin = null): array
    {
        $qb = $this->createQueryBuilder('u');
        if ('' !== $search) {
            $qb->andWhere("u.mail LIKE :search ESCAPE '!'")
                ->setParameter('search', '%'.$this->escapeLike($search).'%');
        }
        if (null !== $origin) {
            $qb->andWhere('u.origin = :origin')->setParameter('origin', $origin->value);
        }
        $total = (int) (clone $qb)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();

        match ($sort) {
            AdminUserSort::Newest => $qb->orderBy('u.id', 'DESC'),
            AdminUserSort::LastActive => $qb->orderBy('u.lastActive', 'DESC')->addOrderBy('u.id', 'DESC'),
            AdminUserSort::Inactive => $qb->orderBy('u.lastActive', 'ASC')->addOrderBy('u.id', 'ASC'),
        };

        /** @var list<User> $users */
        $users = $qb->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['users' => $users, 'total' => $total];
    }

    /**
     * Next page of numeric ids, ordered, for an everyone-share fan-out.
     * A short page means there are no further users.
     *
     * @return list<int>
     */
    public function findIdsAfter(int $afterId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $ids = $this->createQueryBuilder('u')
            ->select('u.id')
            ->andWhere('u.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (mixed $id): int => (int) $id, $ids);
    }

    /**
     * @return list<User>
     */
    public function findAfterId(int $afterId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->andWhere('u.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findByEmail(string $email): ?User
    {
        return $this->findOneBy(['mail' => $email]);
    }

    /**
     * One key for every spelling of an address that the sign-in lookup
     * treats as the same account.
     *
     * `BUSER.BMAIL` compares with {@see self::MAIL_COLLATION}, which ignores
     * case and accents, so `ada@…` and `Áda@…` find one account. The key is
     * the database's own sort weight for the address under that collation;
     * it needs no row, so it is the same for an address with and without an
     * account. Null when the database cannot answer.
     */
    public function mailCollationKey(string $email): ?string
    {
        try {
            $statement = $this->getEntityManager()->getConnection()->prepare(
                'SELECT HEX(WEIGHT_STRING(CAST(:mail AS CHAR(255)) COLLATE '.self::MAIL_COLLATION.'))'
            );
            $statement->bindValue('mail', $email);
            $key = $statement->executeQuery()->fetchOne();
        } catch (\Doctrine\DBAL\Exception) {
            return null;
        }

        return is_string($key) && '' !== $key ? $key : null;
    }

    /**
     * Another account that already uses this sign-in email, ignoring case.
     * The signed-in user's own row is excluded so an unchanged address is free.
     */
    public function findOtherByNormalizedEmail(string $email, int $userId): ?User
    {
        $normalized = mb_strtolower(trim($email));
        if ('' === $normalized) {
            return null;
        }

        return $this->createQueryBuilder('u')
            ->where('LOWER(u.mail) = :email')
            ->andWhere('u.id != :userId')
            ->setParameter('email', $normalized)
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Shortest query the people picker answers. Anything shorter matches too
     * many accounts to be a lookup and turns the endpoint into an enumerator.
     */
    public const SEARCH_MIN_LENGTH = 2;

    /** The words of a search that count; a name with titles and all has fewer. */
    private const SEARCH_MAX_WORDS = 8;

    /**
     * BUSERDETAILS keys that hold a person's name. Only these are searched:
     * the JSON also carries phone, address, provider subjects, Stripe ids and
     * the pending phone-verification code, none of which may be probed
     * through a substring match.
     */
    private const SEARCHABLE_NAME_KEYS = ['full_name', 'first_name', 'last_name', 'firstName', 'lastName', 'display_name'];

    /**
     * User picker: every word typed is in the email address or in one of the
     * name fields, in any case, so a first and a last name find the person
     * together. The JSON functions answer in a collation that tells cases
     * apart, unlike the one of the email column.
     *
     * @param list<int>|null $onlyUserIds when set, only these accounts can match.
     *                                    An empty list matches nobody.
     *
     * @return list<User>
     */
    public function searchByEmailOrName(string $query, int $limit = 20, ?array $onlyUserIds = null): array
    {
        $query = trim($query);
        $words = array_slice(array_unique(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [$query]), 0, self::SEARCH_MAX_WORDS);
        // Single letters with spaces between them are no lookup either.
        if (max(array_map(mb_strlen(...), $words)) < self::SEARCH_MIN_LENGTH) {
            return [];
        }
        if (null !== $onlyUserIds && [] === $onlyUserIds) {
            return [];
        }

        $wordMatches = [];
        foreach (array_keys($words) as $at) {
            $fields = ["BMAIL LIKE :q{$at} ESCAPE '!'"];
            foreach (self::SEARCHABLE_NAME_KEYS as $key) {
                $fields[] = sprintf("JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.%s')) COLLATE utf8mb4_unicode_ci LIKE :q%d ESCAPE '!'", $key, $at);
            }
            $wordMatches[] = '('.implode(' OR ', $fields).')';
        }
        $idClause = '';
        if (null !== $onlyUserIds) {
            $idClause = ' AND BID IN ('.implode(',', array_map(static fn (int $id): string => (string) $id, $onlyUserIds)).')';
        }
        $sql = sprintf(
            'SELECT BID FROM BUSER WHERE %s%s ORDER BY BMAIL ASC LIMIT %d',
            implode(' AND ', $wordMatches),
            $idClause,
            max(1, $limit),
        );

        $stmt = $this->getEntityManager()->getConnection()->prepare($sql);
        foreach ($words as $at => $word) {
            $stmt->bindValue('q'.$at, '%'.$this->escapeLike($word).'%');
        }
        $ids = array_map('intval', $stmt->executeQuery()->fetchFirstColumn());
        if ([] === $ids) {
            return [];
        }

        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('u.mail', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findByProviderId(string $providerId): ?User
    {
        return $this->findOneBy(['providerId' => $providerId]);
    }

    public function hasAdmin(): bool
    {
        return $this->count(['userLevel' => 'ADMIN']) > 0;
    }

    /**
     * @return list<User>
     */
    public function findAdministrators(): array
    {
        return $this->findBy(['userLevel' => 'ADMIN'], ['id' => 'ASC']);
    }

    /**
     * Every BUSER row, deliberately without a BUSERLEVEL filter — anonymous
     * channel users (email/WhatsApp webhooks, widget sessions) count too.
     *
     * Used by {@see \App\Service\Setup\SetupStateService} as the runtime proof
     * that an installation was already in use: a single row of any level closes
     * the first-run setup window.
     */
    public function countAll(): int
    {
        return $this->count([]);
    }

    /**
     * Whether the account is still there. Asks the table, not the entity this
     * process may hold: an account can be deleted in another request while a
     * long one works for it.
     */
    public function exists(int $userId): bool
    {
        return null !== $this->createQueryBuilder('u')
            ->select('u.id')
            ->where('u.id = :id')
            ->setParameter('id', $userId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Number of administrators, locking every admin row for update.
     *
     * MUST be called inside a transaction — the PESSIMISTIC_WRITE lock is what
     * stops two concurrent demotions from both observing a count of 2 and
     * together removing the last administrator (a second demotion blocks,
     * then sees the committed count and is refused).
     */
    public function countAdminsForUpdate(): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.userLevel = :level')
            ->setParameter('level', 'ADMIN')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleScalarResult();
    }

    /**
     * One page of pending-payment accounts by id after $afterId. Age is left to
     * the caller: BCREATED is a string in more than one format, so a text
     * comparison here would hide accounts written in the older ones.
     *
     * @return list<User>
     */
    public function findPendingPaymentAfterId(int $afterId, int $limit): array
    {
        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->where('u.accountStatus = :status')
            ->andWhere('u.id > :after')
            ->setParameter('status', User::ACCOUNT_STATUS_PENDING_PAYMENT)
            ->setParameter('after', $afterId)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $users;
    }

    /**
     * Find user by Stripe customer ID (searches in paymentDetails JSON).
     */
    public function findByStripeCustomerId(string $stripeCustomerId): ?User
    {
        return $this->createQueryBuilder('u')
            ->where("u.paymentDetails LIKE :customerId ESCAPE '!'")
            ->setParameter('customerId', '%"stripe_customer_id":"'.$this->escapeLike($stripeCustomerId).'"%')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * MOBILE-APP SEAM (Epic 5.4): find the user who owns an IAP purchase, by
     * its stable per-subscription id (Apple `original_transaction_id` or Google
     * `purchase_token`) stored inside `BPAYMENTDETAILS`: in the current
     * subscription record, or in the purchase history that outlives it
     * ({@see \App\Service\Iap\IapPurchaseHistory}).
     *
     * Migration-free, mirroring {@see findByStripeCustomerId()}: a LIKE over the
     * JSON column. Google purchase tokens can contain the SQL LIKE wildcard `_`
     * (and Apple ids could in theory too), so the id is wildcard-escaped before
     * being embedded — otherwise `_`/`%` would match the wrong user and weaken
     * replay protection. We match the quoted key:value pair to avoid accidental
     * substring hits. Powers replay protection (one receipt → one user) and
     * notification → user matching.
     */
    public function findByIapPurchaseId(string $purchaseId): ?User
    {
        $escaped = $this->escapeLike($purchaseId);

        return $this->createQueryBuilder('u')
            ->where("u.paymentDetails LIKE :appleId ESCAPE '!'")
            ->orWhere("u.paymentDetails LIKE :googleToken ESCAPE '!'")
            ->setParameter('appleId', '%"original_transaction_id":"'.$escaped.'"%')
            ->setParameter('googleToken', '%"purchase_token":"'.$escaped.'"%')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Find the user linked to a GitHub account by its numeric id (stored as the
     * top-level BUSERDETAILS.github_id, either a JSON number or a string).
     */
    public function findByGithubId(int|string $githubId): ?User
    {
        return $this->findByTopLevelDetail('github_id', (string) $githubId);
    }

    /**
     * Find the user linked to a Sign-in-with-Apple identity by its stable `sub`
     * (stored as the top-level BUSERDETAILS.apple_sub). Apple's `sub` is the
     * durable key even when the private-relay email changes.
     */
    public function findByAppleSub(string $appleSub): ?User
    {
        return $this->findByTopLevelDetail('apple_sub', $appleSub);
    }

    /**
     * The account whose legacy BUSERDETAILS.oidc_sub is exactly $sub.
     * Rows written before BEXTERNALIDENTITIES still store the subject there.
     * A LIKE would treat "_" and "%" as wildcards, so user_1 could match userA1.
     */
    public function findByLegacyOidcSub(string $sub): ?User
    {
        return $this->findByTopLevelDetail('oidc_sub', $sub);
    }

    /**
     * The accounts whose last sign-in through the install's own OIDC provider
     * stored this address (`oidc_email`) or user name (`oidc_username`),
     * compared without case. At most two are read: one is the account, two
     * mean the name does not say whose it is. Only a stored text counts: a
     * sign-in without a user name stores JSON null, which reads as the text
     * "null" once unquoted and would take one of the two places.
     *
     * @return list<User>
     */
    public function findByOidcSignInName(string $key, string $name): array
    {
        $sql = match ($key) {
            'oidc_email' => "SELECT BID FROM BUSER WHERE JSON_TYPE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_email')) = 'STRING' AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_email'))) = :value ORDER BY BID ASC LIMIT 2",
            'oidc_username' => "SELECT BID FROM BUSER WHERE JSON_TYPE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_username')) = 'STRING' AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_username'))) = :value ORDER BY BID ASC LIMIT 2",
            default => null,
        };
        if (null === $sql || '' === $name) {
            return [];
        }

        $statement = $this->getEntityManager()->getConnection()->prepare($sql);
        $statement->bindValue('value', mb_strtolower($name));
        $ids = array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());

        if ([] === $ids) {
            return [];
        }
        /** @var list<User> $accounts */
        $accounts = $this->findBy(['id' => $ids], ['id' => 'ASC']);

        return $accounts;
    }

    /**
     * Match a provider identity stored as one top-level BUSERDETAILS key.
     *
     * A text search over the JSON also matches the same text nested inside a
     * profile field such as the company name. The signup gate would then treat
     * a stranger as an existing account and skip the human check, while account
     * creation — which reads only the top-level key — would still create a user.
     */
    private function findByTopLevelDetail(string $key, string $value): ?User
    {
        if ('' === $value) {
            return null;
        }

        $sql = match ($key) {
            'github_id' => "SELECT BID FROM BUSER WHERE JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.github_id')) = :value LIMIT 1",
            'apple_sub' => "SELECT BID FROM BUSER WHERE JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.apple_sub')) = :value LIMIT 1",
            'oidc_sub' => "SELECT BID FROM BUSER WHERE JSON_UNQUOTE(JSON_EXTRACT(BUSERDETAILS, '$.oidc_sub')) = :value LIMIT 1",
            default => null,
        };
        if (null === $sql) {
            return null;
        }

        $id = $this->getEntityManager()->getConnection()->fetchOne($sql, ['value' => $value]);
        if (!is_numeric($id)) {
            return null;
        }

        return $this->find((int) $id);
    }

    /**
     * Escape SQL LIKE wildcards in a value that is embedded verbatim into a LIKE
     * pattern, using `!` as the escape character (paired with `ESCAPE '!'`).
     * Without this, `%` and `_` in store-issued ids would act as wildcards.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * The accounts one door made, by the origin and the reference it wrote:
     * `system` with `localtest` for the local test accounts.
     *
     * @return list<User>
     */
    public function findByOrigin(AccountOrigin $origin, string $originRef): array
    {
        return $this->findBy(['origin' => $origin->value, 'originRef' => $originRef], ['id' => 'ASC']);
    }

    public function save(User $user): void
    {
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /**
     * Stores one key of the account's BPAYMENTDETAILS and leaves every other
     * key as the database holds it at that moment. It is one statement, so
     * a request that loaded the account a while ago does not write its
     * older copy of the other keys over what a webhook stored since.
     * Afterwards $user holds the row as the database has it.
     *
     * The column stays in the compact form the entity manager writes,
     * `"key":"value"` without a space: {@see findByStripeCustomerId()} and
     * {@see findByIapPurchaseId()} search the text of the column for exactly
     * that, and JSON_SET alone would put a space after every colon.
     *
     * @param string                      $key   a top-level key, lower-case letters, digits and underscores
     * @param array<string, mixed>|string $value an array is stored as a JSON object, a string as a JSON string
     */
    public function storePaymentDetail(User $user, string $key, array|string $value): void
    {
        $em = $this->getEntityManager();
        // A column that holds no object yet (an empty list is what a new account has) starts as one.
        $statement = $em->getConnection()->prepare(
            "UPDATE BUSER
                SET BPAYMENTDETAILS = JSON_COMPACT(JSON_SET(
                        CASE WHEN JSON_TYPE(BPAYMENTDETAILS) = 'OBJECT' THEN BPAYMENTDETAILS ELSE '{}' END,
                        :path,
                        JSON_EXTRACT(:value, '$')
                    ))
              WHERE BID = :id"
        );
        $statement->bindValue('path', self::paymentDetailPath($key));
        $statement->bindValue('value', json_encode(is_array($value) ? (object) $value : $value, \JSON_THROW_ON_ERROR));
        $statement->bindValue('id', (int) $user->getId(), ParameterType::INTEGER);
        $statement->executeStatement();

        // Bring the loaded account in step with the row, so that nothing
        // later in this request writes an older copy of the column back.
        if ($em->contains($user)) {
            $em->refresh($user);

            return;
        }
        $user->setPaymentDetails([...$user->getPaymentDetails(), $key => $value]);
    }

    /**
     * Changes one key of the account's BPAYMENTDETAILS from its value as the
     * database holds it now, not from the copy $user was loaded with. In one
     * transaction the row is locked, the key is read and handed to $change,
     * and what $change returns is stored ({@see storePaymentDetail()}). A
     * second request that changes the key waits for the first and then reads
     * its result, so neither undoes the other. When $change throws, nothing
     * is stored.
     *
     * @param string                                $key    a top-level key, lower-case letters, digits and underscores
     * @param callable(mixed): array<string, mixed> $change gets the stored value ({@see lockedPaymentDetail()}) and returns the new one
     */
    public function changePaymentDetail(User $user, string $key, callable $change): void
    {
        $this->getEntityManager()->getConnection()->transactional(function () use ($user, $key, $change): void {
            $this->storePaymentDetail($user, $key, $change($this->lockedPaymentDetail((int) $user->getId(), $key)));
        });
    }

    /**
     * One key of the account's BPAYMENTDETAILS as the database holds it now,
     * with the row locked until the transaction around this call ends. Null
     * when the key is not stored. A write of the whole column that follows
     * in the same transaction can so carry the stored value of a key it did
     * not mean to change ({@see \App\Service\Billing\Reload\ReloadChoiceGuard}).
     */
    public function lockedPaymentDetail(int $userId, string $key): mixed
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT JSON_EXTRACT(BPAYMENTDETAILS, :path) FROM BUSER WHERE BID = :id FOR UPDATE'
        );
        $statement->bindValue('path', self::paymentDetailPath($key));
        $statement->bindValue('id', $userId, ParameterType::INTEGER);
        $stored = $statement->executeQuery()->fetchOne();

        return is_string($stored) ? json_decode($stored, true) : null;
    }

    /**
     * The ids of the accounts whose stored reload choice has the automatic
     * reload switched on, in id order, after $afterId. Whether a reload is
     * due is not read here ({@see \App\Service\Billing\Reload\AutoReload}).
     * A column that holds no JSON object counts as off.
     *
     * @return list<int>
     */
    public function idsWithAutoReloadOnAfter(int $afterId, int $limit): array
    {
        // A JSON true and the string "true" both compare equal to 'true', so the type is asked as well.
        $statement = $this->getEntityManager()->getConnection()->prepare(
            "SELECT BID FROM BUSER
              WHERE BID > :after
                AND JSON_TYPE(JSON_EXTRACT(BPAYMENTDETAILS, '$.reload.auto')) = 'BOOLEAN'
                AND JSON_EXTRACT(BPAYMENTDETAILS, '$.reload.auto') = 'true'
              ORDER BY BID ASC
              LIMIT :limit"
        );
        $statement->bindValue('after', $afterId, ParameterType::INTEGER);
        $statement->bindValue('limit', $limit, ParameterType::INTEGER);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /** The JSON path of a top-level key of BPAYMENTDETAILS. Anything but a plain key is refused. */
    private static function paymentDetailPath(string $key): string
    {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $key)) {
            throw new \InvalidArgumentException('A payment detail key is lower-case letters, digits and underscores.');
        }

        return '$.'.$key;
    }
}
