<?php

declare(strict_types=1);

namespace App\Tests\Trait;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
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
     * `$withRow` is false (a file that reached the folder another way).
     */
    protected function newProjectFile(
        Project $project,
        string $name,
        string $source = ProjectSourceService::SOURCE_FILE,
        ?string $sourceId = null,
        string $type = 'txt',
        string $text = 'Some text',
        bool $withRow = true,
    ): File {
        $file = (new File())
            ->setUserId($project->getUserId())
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
            $this->entityManager()->persist(new ProjectFile((int) $file->getId(), (int) $project->getId(), $origin, $project->getUserId(), $parent));
            $this->entityManager()->flush();
        }

        return $file;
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
