<?php

declare(strict_types=1);

namespace App\Tests\Trait;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectSourceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Accounts, projects and project files written straight into the test
 * database, so a test of the files list does not depend on reading or
 * indexing a file.
 */
trait ProjectFixturesTrait
{
    abstract protected function entityManager(): EntityManagerInterface;

    protected function newUser(string $prefix = 'project-files'): User
    {
        $user = (new User())
            ->setMail($prefix.'-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('pf-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    protected function newProject(User $owner, string $name = 'Kitchen'): Project
    {
        $uuid = Uuid::v4()->toRfc4122();
        $project = new Project((int) $owner->getId(), $name, $uuid, 'project:'.$uuid);
        $this->entityManager()->persist($project);
        $this->entityManager()->flush();

        return $project;
    }

    /**
     * A ready file in the project's folder, with its project row unless
     * `$withRow` is false (a file that reached the folder another way). It
     * lies in the account of the owner, or of the member `$by`.
     */
    protected function newProjectFile(
        Project $project,
        string $name,
        string $source = ProjectSourceService::SOURCE_FILE,
        ?string $sourceId = null,
        string $type = 'txt',
        string $text = 'Some text',
        bool $withRow = true,
        ?User $by = null,
        string $visibility = ProjectFile::VISIBILITY_PROJECT,
    ): File {
        $account = null === $by ? $project->getUserId() : (int) $by->getId();
        $file = (new File())
            ->setUserId($account)
            ->setFilePath('')
            ->setFileType($type)
            ->setFileName($name)
            ->setFileSize(\strlen($text))
            ->setFileMime('text/plain')
            ->setFileText($text)
            ->setGroupKey($project->getGroupKey())
            ->setSource($source)
            ->setSourceId($sourceId)
            ->setStatus('extracted');
        $file->markVectorized();
        $this->entityManager()->persist($file);
        $this->entityManager()->flush();

        if ($withRow) {
            $origin = MailFileIntake::SOURCE === $source ? ProjectFile::ORIGIN_MAIL : ProjectFile::ORIGIN_UPLOAD;
            $parent = MailFileIntake::SOURCE === $source && null !== $sourceId ? (int) $sourceId : null;
            $this->entityManager()->persist((new ProjectFile((int) $file->getId(), (int) $project->getId(), $origin, $account, $parent))->showTo($visibility));
            $this->entityManager()->flush();
        }

        return $file;
    }

    /** Many small files in the project's folder, without a project row: a folder has no limit. */
    protected function newProjectFiles(Project $project, int $count): void
    {
        $row = '(?, \'\', \'pdf\', \'a.pdf\', 1, \'application/pdf\', \'x\', ?, \'project_file\', \'extracted\', \'vectorized\', 1, 0, 0, 0, 0, 0, 1, 1)';
        foreach (array_chunk(range(1, $count), 200) as $part) {
            $this->entityManager()->getConnection()->executeStatement(
                'INSERT INTO BFILES (BUSERID, BFILEPATH, BFILETYPE, BFILENAME, BFILESIZE, BFILEMIME, BFILETEXT, BGROUPKEY, BSOURCE,
                                     BSTATUS, BVECTORSTATE, BCHUNKCOUNT, BKEEPSYNCED, BSTALE, BINCOMING, BEPHEMERAL, BGENERATED, BCREATEDAT, BUPDATEDAT)
                 VALUES '.implode(', ', array_fill(0, \count($part), $row)),
                array_merge(...array_fill(0, \count($part), [$project->getUserId(), $project->getGroupKey()])),
            );
        }
    }

    /**
     * Many items at once, in the order given: a project has no limit.
     *
     * @param list<array<string, string|int|null>> $items what differs from an open task of the owner, by column
     *
     * @return list<int> the ID of each
     */
    protected function newProjectItems(Project $project, array $items): array
    {
        $connection = $this->entityManager()->getConnection();
        $last = (int) $connection->fetchOne('SELECT COALESCE(MAX(BID), 0) FROM BPROJECTITEMS WHERE BPROJECTID = ?', [$project->getId()]);
        $plain = [
            'BPROJECTID' => $project->getId(),
            'BKIND' => ProjectItem::KIND_TASK,
            'BSTATE' => ProjectItem::STATE_OPEN,
            'BVISIBILITY' => ProjectItem::VISIBILITY_PROJECT,
            'BTITLE' => 'Measure the niche',
            'BDETAIL' => null,
            'BPARENTID' => null,
            'BCONTACT' => null,
            'BAMOUNT' => null,
            'BSOURCEID' => null,
            'BSTARTAT' => null,
            'BENDAT' => null,
            'BRRULE' => null,
            'BWAITINGSINCE' => null,
            'BPROPOSAL' => null,
            'BSOURCEKIND' => ProjectItem::SOURCE_MANUAL,
            'BALLDAY' => 0,
            'BESTIMATED' => 0,
            'BCREATEDBY' => $project->getUserId(),
            'BCREATED' => '2026-12-01 09:00:00',
            'BUPDATED' => '2026-12-01 09:00:00',
        ];
        $columns = ['BUUID', ...array_keys($plain)];
        $row = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
        foreach (array_chunk($items, 200) as $part) {
            $connection->executeStatement(
                'INSERT INTO BPROJECTITEMS ('.implode(', ', $columns).') VALUES '.implode(', ', array_fill(0, \count($part), $row)),
                array_merge(...array_map(static fn (array $item): array => [Uuid::v4()->toRfc4122(), ...array_values(array_replace($plain, $item))], $part)),
            );
        }

        return array_map(\intval(...), $connection->fetchFirstColumn('SELECT BID FROM BPROJECTITEMS WHERE BPROJECTID = ? AND BID > ? ORDER BY BID', [$project->getId(), $last]));
    }

    protected function newChat(User $owner, ?Project $project = null): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $owner->getId());
        $chat->setTitle('Project probe');
        if ($project instanceof Project) {
            $chat->setProjectId((int) $project->getId());
        }
        $this->entityManager()->persist($chat);
        $this->entityManager()->flush();

        return $chat;
    }
}
