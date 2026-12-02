<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Repository\ProjectFileRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * A project file's row goes with its file, wherever the file is deleted:
 * the project page, the Files page, a chat, the account. Listening on the
 * entity covers every path without each one knowing about projects.
 *
 * `preRemove`, because Doctrine has cleared the file's ID by `postRemove`.
 */
#[AsEntityListener(event: Events::preRemove, method: 'forget', entity: File::class)]
final readonly class ProjectFileRowRemoval
{
    public function __construct(private ProjectFileRepository $rows)
    {
    }

    public function forget(File $file): void
    {
        $id = $file->getId();
        if (null !== $id) {
            $this->rows->deleteByFile($id);
        }
    }
}
