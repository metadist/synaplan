<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Realtime\Notifier\ProjectItemNotifier;
use App\Service\File\FileStorageService;
use App\Service\Project\Board\ProjectBoardFileReading;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads a calendar file of a project, one that was uploaded or the
 * invitation of a mail, and proposes its dates (`03` §21). No model is
 * asked and it costs nothing. What came of it stays on the file's row, so
 * the page can say why a file brought no dates.
 */
final readonly class ProjectCalendarIntake
{
    public const EXTENSION = 'ics';

    public function __construct(
        private ProjectsAccess $access,
        private ProjectsConfig $config,
        private FileStorageService $storage,
        private CalendarFileReader $reader,
        private CalendarProposalWriter $writer,
        private ProjectZone $zone,
        private ProjectItemNotifier $notifier,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /** Whether the file is read here: a calendar file of someone who has calendar files. */
    public function takes(File $file, ProjectFile $row): bool
    {
        return self::EXTENSION === strtolower($file->getFileType()) && $this->access->allowsCalendarOwner($row->getAddedBy());
    }

    /**
     * @throws CalendarFileNotStored
     */
    public function read(Project $project, User $user, File $file, ProjectFile $row): ProjectBoardFileReading
    {
        // The same file again is read again: it costs nothing, what the project knows stays, and a series may have a next date by now.
        $text = $this->text($file);
        $hash = hash('sha256', $text);
        $zone = $this->zone->of($project);
        try {
            $groups = $this->reader->read($text, $zone, $this->config->calendarFileMaxEvents());
        } catch (CalendarFileRefused $e) {
            $this->logger->info('ProjectCalendarIntake: a calendar file was refused', ['file' => $file->getId(), 'reason' => $e->reason->value]);

            return $this->finish($row, $hash, $e->reason->value);
        }
        $result = $this->writer->propose($project, (int) $user->getId(), (int) $file->getId(), $groups, $row->getParentFileId(), $zone, $user->getLocale());
        $this->notifier->wrote($project->getUuid(), (int) $user->getId(), null, $result->changes);

        if (!$result->complete) {
            $row->setCalendarOutcome(ProjectFile::CALENDAR_FULL);
            $this->em->flush();

            return ProjectBoardFileReading::Full;
        }

        return $this->finish($row, $hash, match (true) {
            [] !== $result->changes => ProjectFile::CALENDAR_READ,
            $result->older => ProjectFile::CALENDAR_OLDER,
            default => ProjectFile::CALENDAR_NOTHING_NEW,
        });
    }

    private function finish(ProjectFile $row, string $hash, string $outcome): ProjectBoardFileReading
    {
        $row->finishBoardRead($hash)->setCalendarOutcome($outcome);
        $this->em->flush();

        return ProjectBoardFileReading::Done;
    }

    /**
     * One byte more than a file may have, so a larger one is refused and never read whole.
     *
     * @throws CalendarFileNotStored when the storage does not give the file; it is not called unreadable for that
     */
    private function text(File $file): string
    {
        $path = $this->storage->getAbsolutePath($file->getFilePath());
        $text = is_file($path) ? file_get_contents($path, length: CalendarFileText::MAX_BYTES + 1) : false;
        if (false === $text) {
            throw new CalendarFileNotStored(\sprintf('calendar file %d is not in the storage', (int) $file->getId()));
        }

        return $text;
    }
}
