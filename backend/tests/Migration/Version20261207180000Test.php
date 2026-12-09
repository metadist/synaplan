<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261207180000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * WordPress wizard chunks were keyed by their BMESSAGES id. The migration
 * moves them to the BFILES id of the same account and path, once, and leaves
 * every chunk it cannot match without doubt where it is.
 */
final class Version20261207180000Test extends KernelTestCase
{
    private const GROUP = 'WORDPRESS_WIZARD';

    private Connection $connection;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testWordPressChunksMoveToTheirFileOnce(): void
    {
        $user = $this->newUser();
        $file = $this->newFile($user, 'wp/handbook.pdf');
        $message = $this->newWordPressMessage($user, 'wp/handbook.pdf');
        $this->chunk($user, (int) $message->getId());
        $this->chunk($user, (int) $message->getId());

        $this->runMigration();
        $this->runMigration();

        self::assertSame([(int) $file->getId(), (int) $file->getId()], $this->chunkIds($user));
    }

    public function testChunksThatCannotBeMatchedSafelyStay(): void
    {
        $user = $this->newUser();
        $other = $this->newUser();

        $deleted = $this->newWordPressMessage($user, 'wp/deleted.pdf');
        $this->chunk($user, (int) $deleted->getId());

        $this->newFile($user, 'wp/twice.pdf');
        $this->newFile($user, 'wp/twice.pdf');
        $twice = $this->newWordPressMessage($user, 'wp/twice.pdf');
        $this->chunk($user, (int) $twice->getId());

        $this->newFile($user, 'wp/case.pdf');
        $case = $this->newWordPressMessage($user, 'wp/CASE.pdf');
        $this->chunk($user, (int) $case->getId());

        $this->newFile($user, 'wp/foreign.pdf');
        $foreign = $this->newWordPressMessage($user, 'wp/foreign.pdf');
        $this->chunk($other, (int) $foreign->getId());

        $this->newFile($user, 'wp/regrouped.pdf');
        $regrouped = $this->newWordPressMessage($user, 'wp/regrouped.pdf');
        $this->chunk($user, (int) $regrouped->getId(), 'DEFAULT');

        $this->newFile($user, 'wp/ambiguous.pdf');
        $ambiguous = $this->newWordPressMessage($user, 'wp/ambiguous.pdf');
        $sameId = $this->newFile($user, 'notes.txt');
        // The next id free in both tables, so neither AUTO_INCREMENT jumps far.
        $sharedId = 1 + (int) $this->connection->fetchOne('SELECT GREATEST((SELECT MAX(BID) FROM BFILES), (SELECT MAX(BID) FROM BMESSAGES))');
        $this->connection->executeStatement('UPDATE BFILES SET BID = ? WHERE BID = ?', [$sharedId, $sameId->getId()]);
        $this->connection->executeStatement('UPDATE BMESSAGES SET BID = ? WHERE BID = ?', [$sharedId, $ambiguous->getId()]);
        $this->chunk($user, $sharedId);

        $before = [$this->chunkIds($user), $this->chunkIds($other)];
        $this->runMigration();

        self::assertSame($before, [$this->chunkIds($user), $this->chunkIds($other)]);
    }

    private function newUser(): User
    {
        $user = (new User())
            ->setMail('wp-chunks-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('wp-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function newFile(User $user, string $path): File
    {
        $file = (new File())
            ->setUserId((int) $user->getId())
            ->setFilePath($path)
            ->setFileType('pdf')
            ->setFileName(basename($path))
            ->setFileSize(1)
            ->setFileMime('application/pdf')
            ->setStatus('processed')
            ->setFileText('text');
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function newWordPressMessage(User $user, string $path): Message
    {
        $message = new Message();
        $message->setUserId((int) $user->getId());
        $message->setTrackingId(random_int(1, PHP_INT_MAX));
        $message->setProviderIndex('WORDPRESS');
        $message->setUnixTimestamp(time());
        $message->setDateTime(date('YmdHis'));
        $message->setMessageType('RAG');
        $message->setFile(1);
        $message->setFilePath($path);
        $message->setFileType('pdf');
        $message->setTopic('RAG');
        $message->setLanguage('en');
        $message->setText('RAG file: '.basename($path));
        $message->setDirection('IN');
        $message->setStatus('processed');
        $message->setFileText('text');
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function chunk(User $user, int $bmid, string $group = self::GROUP): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BRAG (BUID, BMID, BGROUPKEY, BTYPE, BSTART, BEND, BTEXT, BEMBED, BCREATED)
             VALUES (:uid, :mid, :gkey, 0, 1, 2, :text, VEC_FromText(:vec), :created)',
            [
                'uid' => $user->getId(),
                'mid' => $bmid,
                'gkey' => $group,
                'text' => 'chunk',
                'vec' => '['.implode(',', array_fill(0, 1024, 0.1)).']',
                'created' => time(),
            ],
        );
    }

    /**
     * @return list<int>
     */
    private function chunkIds(User $user): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn('SELECT BMID FROM BRAG WHERE BUID = ? ORDER BY BID', [$user->getId()]));
    }

    private function runMigration(): void
    {
        require_once \dirname(__DIR__, 2).'/migrations/Version20261207180000.php';
        $migration = new Version20261207180000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
