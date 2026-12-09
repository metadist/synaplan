<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\UseLogRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UseLogRepositoryAgentAggregateTest extends KernelTestCase
{
    private const array RESULT_KEYS = ['byVersion', 'byDay'];
    private const array VERSION_ROW_KEYS = ['agentVersionId', 'version', 'messages', 'tokens', 'cost', 'distinctUsers'];
    private const array DAY_ROW_KEYS = ['day', 'messages', 'tokens', 'cost'];

    /** userId, userIds, user_id, BUSERID, uid, ownerId — but not distinctUsers. */
    private const string USER_ID_KEY_PATTERN = '/^(b?user_?ids?|uids?|owner_?ids?)$/i';

    public function testAggregateCountsUsersWithoutReturningIds(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);

        $userA = $this->user($em, 'agent-usage-a@synaplan.internal');
        $userB = $this->user($em, 'agent-usage-b@synaplan.internal');
        $now = time();

        $em->getConnection()->executeStatement(
            'INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (:uid, :ts, :action, :provider, :model, :tokens, 0, 0, 0, 0, 0, :cost, 0, :status, :error, :meta)',
            [
                'uid' => $userA->getId(),
                'ts' => $now,
                'action' => 'MESSAGES',
                'provider' => 'test',
                'model' => 'test',
                'tokens' => 10,
                'cost' => '0.010000',
                'status' => 'success',
                'error' => '',
                'meta' => json_encode(['agentId' => 4242, 'agentVersionId' => 7]),
            ]
        );
        $em->getConnection()->executeStatement(
            'INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (:uid, :ts, :action, :provider, :model, :tokens, 0, 0, 0, 0, 0, :cost, 0, :status, :error, :meta)',
            [
                'uid' => $userB->getId(),
                'ts' => $now,
                'action' => 'MESSAGES',
                'provider' => 'test',
                'model' => 'test',
                'tokens' => 5,
                'cost' => '0.005000',
                'status' => 'success',
                'error' => '',
                'meta' => json_encode(['agentId' => 4242, 'agentVersionId' => 7]),
            ]
        );

        $repo = static::getContainer()->get(UseLogRepository::class);
        $out = $repo->aggregateForAgent(4242, $now - 10, $now + 10);

        self::assertNotEmpty($out['byVersion']);
        self::assertSame(2, $out['byVersion'][0]['distinctUsers']);
        self::assertSame(15, $out['byVersion'][0]['messages'] > 0 ? $out['byVersion'][0]['tokens'] : 0);

        // The aggregate says how many users there were, never who. Check the
        // shape, not the encoded text: a user ID is a small integer and can
        // show up inside any other number (ID 500 inside cost "0.015000").
        self::assertSame(self::RESULT_KEYS, array_keys($out));
        self::assertNotEmpty($out['byDay']);
        foreach ($out['byVersion'] as $row) {
            self::assertSame(self::VERSION_ROW_KEYS, array_keys($row));
        }
        foreach ($out['byDay'] as $row) {
            self::assertSame(self::DAY_ROW_KEYS, array_keys($row));
        }
        self::assertSame([], $this->userIdKeys($out));
    }

    /**
     * Every key, at any depth, whose name marks a user-ID field.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private function userIdKeys(array $data, string $path = ''): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            $here = '' === $path ? (string) $key : $path.'.'.$key;
            if (\is_string($key) && 1 === preg_match(self::USER_ID_KEY_PATTERN, $key)) {
                $found[] = $here;
            }
            if (\is_array($value)) {
                $found = [...$found, ...$this->userIdKeys($value, $here)];
            }
        }

        return $found;
    }

    private function user(EntityManagerInterface $em, string $email): User
    {
        $existing = $em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if ($existing instanceof User) {
            return $existing;
        }
        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('agent-usage-'.uniqid())
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
