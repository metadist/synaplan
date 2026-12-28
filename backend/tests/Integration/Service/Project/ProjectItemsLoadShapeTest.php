<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\ProjectService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Uid\Uuid;

/**
 * Gate G37 for `GET /projects/{uuid}/items`, the list the whole board is
 * drawn from: with 1,000 items and 500 files it makes at most eight
 * queries, counted like G31 from reading the project to the finished list,
 * and is under 150 KB as sent, after compression (§0 #218). The status on
 * top of the Overview has its own count in ProjectStatusTest.
 */
final class ProjectItemsLoadShapeTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const ITEMS = 1000;
    private const DROPPED = 40;
    private const FILES = 500;
    private const MESSAGES = 300;
    private const MAX_QUERIES = 8;
    private const MAX_SENT_BYTES = 150 * 1024;
    /** What Caddy's `encode gzip` uses (`_docker/backend/Caddyfile`). */
    private const GZIP_LEVEL = 5;

    private const SYLLABLES = ['ab', 'an', 'auf', 'bau', 'be', 'bel', 'ben', 'che', 'da', 'de', 'der', 'ein', 'en', 'er', 'fen', 'ge', 'gen', 'hal', 'heim', 'in', 'ka', 'ken', 'kos', 'la', 'len', 'lich', 'ma', 'mit', 'mo', 'nach', 'ne', 'nung', 'ob', 'pla', 'rat', 're', 'ren', 'ri', 'sa', 'schau', 'se', 'sol', 'ste', 'ta', 'te', 'ter', 'tig', 'tor', 'um', 'und', 'ver', 'vor', 'wer', 'wo', 'zei', 'zen', 'zu', 'zug'];

    private EntityManagerInterface $em;
    private Randomizer $random;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->random = new Randomizer(new Mt19937(37));
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheListOf1000ItemsMakesAtMostEightQueriesAndIsSentInUnder150Kb(): void
    {
        $project = $this->newProject($this->newUser('project-items-load'));
        $this->fill($project);
        $this->em->clear();

        $holder = static::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();
        $items = $this->listOf($project);
        $queries = \count($holder->getData()['default'] ?? []);

        self::assertCount(self::ITEMS, $items, 'Every item is listed, and none that was dropped.');
        // The names behind an item are what a query per item would be spent on.
        self::assertCount(self::ITEMS / 2, array_filter(array_column($items, 'sourceChat')));
        self::assertCount(self::ITEMS / 4, array_filter(array_column($items, 'sourceFile')));
        self::assertNotEmpty(array_filter(array_column($items, 'parentId')));
        self::assertLessThanOrEqual(self::MAX_QUERIES, $queries, 'The list must not query per item.');

        $sent = gzencode((string) (new JsonResponse(['success' => true, 'items' => $items]))->getContent(), self::GZIP_LEVEL);
        self::assertIsString($sent);
        self::assertLessThan(self::MAX_SENT_BYTES, \strlen($sent), 'An item carries what the board shows, not whole texts.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listOf(Project $project): array
    {
        $viewer = $project->getUserId();
        $read = static::getContainer()->get(ProjectService::class)->get($project->getUuid(), $viewer);
        $items = static::getContainer()->get(ProjectItemService::class)->list($read, $viewer, null, null, false);

        return static::getContainer()->get(ProjectItemPresenter::class)->items((int) $read->getId(), $items, $viewer);
    }

    private function fill(Project $project): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $messages = $this->fillMessages($connection, $project);
        $files = $this->fillFiles($connection, $project);
        $parent = null;
        for ($i = 0; $i < self::ITEMS + self::DROPPED; ++$i) {
            // Half of the items come from the chat, a quarter from a file, a quarter from a person.
            [$source, $sourceId] = match ($i % 4) {
                0, 1 => [ProjectItem::SOURCE_MESSAGE, $messages[$i % self::MESSAGES]],
                2 => [ProjectItem::SOURCE_FILE, $files[$i % self::FILES]],
                default => [ProjectItem::SOURCE_MANUAL, null],
            };
            $connection->insert('BPROJECTITEMS', $this->item($project, $i) + [
                'BPARENTID' => 0 === $i % 8 ? $parent : null,
                'BSOURCEKIND' => $source,
                'BSOURCEID' => $sourceId,
            ]);
            $parent ??= (int) $connection->lastInsertId();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function item(Project $project, int $i): array
    {
        $kind = ProjectItem::KINDS[$i % \count(ProjectItem::KINDS)];
        $day = new \DateTimeImmutable(\sprintf('2026-01-05 09:00:00 +%d hours', $i));

        return [
            'BUUID' => Uuid::v4()->toRfc4122(),
            'BPROJECTID' => $project->getId(),
            'BKIND' => $kind,
            'BSTATE' => $i >= self::ITEMS ? ProjectItem::STATE_DROPPED : [ProjectItem::STATE_OPEN, ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE, ProjectItem::STATE_PROPOSED][intdiv($i, 5) % 4],
            'BVISIBILITY' => ProjectItem::VISIBILITY_PROJECT,
            'BTITLE' => $this->words($this->random->getInt(22, 60)),
            'BDETAIL' => 0 === $i % 2 ? $this->words($this->random->getInt(80, 250)) : null,
            'BSTARTAT' => ProjectItem::KIND_DATE === $kind ? $day->format('Y-m-d H:i:s') : null,
            'BCONTACT' => 0 === $i % 6 ? $this->words(18) : null,
            'BAMOUNT' => ProjectItem::KIND_COST === $kind ? $this->random->getInt(1000, 900000) / 100 : null,
            'BALLDAY' => 0,
            'BESTIMATED' => 0,
            'BCREATEDBY' => $project->getUserId(),
            'BCREATED' => $day->format('Y-m-d H:i:s'),
            'BUPDATED' => $day->modify('+7 minutes')->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return list<int>
     */
    private function fillMessages(Connection $connection, Project $project): array
    {
        $owner = $this->em->find(User::class, $project->getUserId());
        self::assertNotNull($owner);
        $chat = $this->newChat($owner, $project);
        $ids = [];
        for ($i = 0; $i < self::MESSAGES; ++$i) {
            $connection->insert('BMESSAGES', [
                'BUSERID' => $project->getUserId(),
                'BCHATID' => $chat->getId(),
                'BTRACKID' => $i + 1,
                'BPROVIDX' => '',
                'BUNIXTIMES' => time(),
                'BDATETIME' => date('YmdHis'),
                'BMESSTYPE' => 'WEB',
                'BFILE' => 0,
                'BFILEPATH' => '',
                'BFILETYPE' => '',
                'BTOPIC' => 'CHAT',
                'BLANG' => 'en',
                'BTEXT' => 'Answer '.$i,
                'BDIRECT' => 'OUT',
                'BSTATUS' => 'complete',
                'BFILETEXT' => '',
            ]);
            $ids[] = (int) $connection->lastInsertId();
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function fillFiles(Connection $connection, Project $project): array
    {
        $ids = [];
        for ($i = 0; $i < self::FILES; ++$i) {
            $connection->insert('BFILES', [
                'BUSERID' => $project->getUserId(),
                'BFILEPATH' => '',
                'BFILETYPE' => 'pdf',
                'BFILENAME' => $this->words($this->random->getInt(12, 40)).'.pdf',
                'BFILESIZE' => 10,
                'BFILEMIME' => 'application/pdf',
                'BFILETEXT' => 'Text '.$i,
                'BGROUPKEY' => $project->getGroupKey(),
                'BSOURCE' => 'project_file',
                'BSTATUS' => 'extracted',
                'BVECTORSTATE' => File::VECTOR_STATE_VECTORIZED,
                'BCHUNKCOUNT' => 1,
                'BKEEPSYNCED' => 0,
                'BSTALE' => 0,
                'BINCOMING' => 0,
                'BEPHEMERAL' => 0,
                'BGENERATED' => 0,
                'BCREATEDAT' => time(),
                'BUPDATEDAT' => time(),
            ]);
            $ids[] = $fileId = (int) $connection->lastInsertId();
            $connection->insert('BPROJECTFILES', [
                'BFILEID' => $fileId,
                'BPROJECTID' => $project->getId(),
                'BGROUPBY' => ProjectFile::BY_AI,
                'BORIGIN' => ProjectFile::ORIGIN_UPLOAD,
                'BVISIBILITY' => ProjectFile::VISIBILITY_PROJECT,
                'BADDEDBY' => $project->getUserId(),
                'BCREATED' => date('Y-m-d H:i:s'),
            ]);
        }

        return $ids;
    }

    /**
     * Made-up words of the given length. They compress a little worse than
     * real sentences, so the size measured here is not flattered by texts
     * that are nearly alike.
     */
    private function words(int $length): string
    {
        $text = '';
        while (\strlen($text) < $length) {
            for ($n = $this->random->getInt(1, 4); $n > 0; --$n) {
                $text .= self::SYLLABLES[$this->random->getInt(0, \count(self::SYLLABLES) - 1)];
            }
            $text .= ' ';
        }

        return ucfirst(rtrim(substr($text, 0, $length)));
    }
}
