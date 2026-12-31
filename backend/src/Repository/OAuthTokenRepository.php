<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OAuthToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthToken>
 */
class OAuthTokenRepository extends ServiceEntityRepository
{
    private const PURGE_BATCH = 1000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthToken::class);
    }

    public function save(OAuthToken $token): void
    {
        $this->getEntityManager()->persist($token);
        $this->getEntityManager()->flush();
    }

    public function isRevoked(string $id): bool
    {
        $token = $this->find($id);

        return !$token instanceof OAuthToken || $token->isRevoked() || $token->getExpires() < time();
    }

    /**
     * Whether a token is revoked as it is stored now, not as this request
     * loaded it. A retired token is not: it only runs out sooner.
     */
    public function isRevokedByNow(string $id): bool
    {
        return 0 === (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.id = :id')
            ->andWhere('t.revoked = :no')
            ->setParameter('id', $id)
            ->setParameter('no', false)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function revoke(string $id): void
    {
        $token = $this->find($id);
        if ($token instanceof OAuthToken && !$token->isRevoked()) {
            $token->revoke();
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Lets a live token end at $until instead of when it was going to; it
     * never lives longer. Unlike revoke(), the token still counts as live
     * until then, so revoking it or its grant ends it at once.
     */
    public function retire(string $id, int $until): void
    {
        $token = $this->find($id);
        if ($token instanceof OAuthToken && !$token->isRevoked() && $token->getExpires() > $until) {
            $token->expireAt($until);
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Revokes every token a client holds for a person, or for nobody in
     * particular when $userId is null. With $externalId, only the grant for
     * that one cloud account. Returns how many were live.
     */
    public function revokeAll(string $clientId, ?int $userId, ?string $externalId = null): int
    {
        $qb = $this->createQueryBuilder('t')
            ->update()
            ->set('t.revoked', ':yes')
            ->where('t.clientId = :client')
            ->andWhere('t.revoked = :no')
            ->andWhere('t.kind IN (:kinds)')
            ->setParameter('yes', true)
            ->setParameter('no', false)
            ->setParameter('client', $clientId)
            ->setParameter('kinds', [OAuthToken::KIND_ACCESS, OAuthToken::KIND_REFRESH, OAuthToken::KIND_CODE]);
        if (null !== $userId) {
            $qb->andWhere('t.userId = :user')->setParameter('user', $userId);
        }
        if (null !== $externalId) {
            $qb->andWhere('t.externalId = :external')->setParameter('external', $externalId);
        }

        return (int) $qb->getQuery()->execute();
    }

    /**
     * Ends every grant a person holds with any cloud. Signing out everywhere
     * and changing the password both come through here, so a cloud that was
     * allowed before cannot keep acting afterwards.
     */
    public function revokeAllForUser(int $userId): int
    {
        return (int) $this->createQueryBuilder('t')
            ->update()
            ->set('t.revoked', ':yes')
            ->where('t.userId = :user')
            ->andWhere('t.revoked = :no')
            ->andWhere('t.kind IN (:kinds)')
            ->setParameter('yes', true)
            ->setParameter('no', false)
            ->setParameter('user', $userId)
            ->setParameter('kinds', [OAuthToken::KIND_ACCESS, OAuthToken::KIND_REFRESH, OAuthToken::KIND_CODE])
            ->getQuery()
            ->execute();
    }

    public function revokeForAccount(string $clientId, int $userId, string $externalId): int
    {
        return $this->revokeAll($clientId, $userId, $externalId);
    }

    /**
     * Ends what one authorization code gave a client for a person: the tokens
     * issued for it and all that came from them by refreshing. Returns how
     * many were live.
     */
    public function revokeGrant(string $clientId, int $userId, string $grantId): int
    {
        return (int) $this->createQueryBuilder('t')
            ->update()
            ->set('t.revoked', ':yes')
            ->where('t.clientId = :client')
            ->andWhere('t.userId = :user')
            ->andWhere('t.parentId = :grant')
            ->andWhere('t.revoked = :no')
            ->andWhere('t.kind IN (:kinds)')
            ->setParameter('yes', true)
            ->setParameter('no', false)
            ->setParameter('client', $clientId)
            ->setParameter('user', $userId)
            ->setParameter('grant', $grantId)
            ->setParameter('kinds', [OAuthToken::KIND_ACCESS, OAuthToken::KIND_REFRESH])
            ->getQuery()
            ->execute();
    }

    /**
     * Spends an authorization code. False when it was spent before: of two
     * redemptions at the same moment, one gets it.
     */
    public function spendCode(string $id): bool
    {
        $spent = (int) $this->createQueryBuilder('t')
            ->update()
            ->set('t.revoked', ':yes')
            ->where('t.id = :id')
            ->andWhere('t.kind = :kind')
            ->andWhere('t.revoked = :no')
            ->setParameter('yes', true)
            ->setParameter('no', false)
            ->setParameter('id', $id)
            ->setParameter('kind', OAuthToken::KIND_CODE)
            ->getQuery()
            ->execute();
        // The update goes past the row that is already loaded.
        $row = $this->find($id);
        if ($row instanceof OAuthToken) {
            $this->getEntityManager()->refresh($row);
        }

        return 1 === $spent;
    }

    /**
     * Records a client assertion's jti. False when it was seen before, so a
     * replayed assertion is refused; the primary key makes this atomic.
     */
    public function claimAssertion(string $clientId, string $jti, int $expires): bool
    {
        $id = 'a:'.hash('sha256', $clientId."\0".$jti);
        $connection = $this->getEntityManager()->getConnection();
        try {
            $connection->insert('BOAUTHTOKENS', [
                'BID' => $id,
                'BKIND' => OAuthToken::KIND_ASSERTION,
                'BCLIENTID' => $clientId,
                'BUSERID' => null,
                'BSCOPES' => '[]',
                'BPARENTID' => null,
                'BEXPIRES' => $expires,
                'BREVOKED' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Records that this initial access token has approved a client. A second
     * call with the same token returns false. The row does not expire: the
     * token stands in for an administrator only once.
     */
    public function claimRegistrationToken(string $token): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        try {
            $connection->insert('BOAUTHTOKENS', [
                'BID' => 'r:'.hash('sha256', $token),
                'BKIND' => OAuthToken::KIND_REGISTRATION,
                'BCLIENTID' => 'registration',
                'BUSERID' => null,
                'BSCOPES' => '[]',
                'BPARENTID' => null,
                'BEXPIRES' => 4_102_444_800,
                'BREVOKED' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Forgets that this initial access token was used, so a test can register
     * another client with the same value.
     */
    public function forgetRegistrationToken(string $token): void
    {
        $this->getEntityManager()->getConnection()->delete('BOAUTHTOKENS', [
            'BID' => 'r:'.hash('sha256', $token),
        ]);
    }

    /**
     * Deletes rows that expired before $before, at most PURGE_BATCH per call
     * so one call never holds the table for long.
     */
    public function purgeExpired(int $before): int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'DELETE FROM BOAUTHTOKENS WHERE BEXPIRES < :before LIMIT '.self::PURGE_BATCH,
        );
        $statement->bindValue('before', $before, ParameterType::INTEGER);

        return (int) $statement->executeStatement();
    }
}
