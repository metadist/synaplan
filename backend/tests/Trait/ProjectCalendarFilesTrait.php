<?php

declare(strict_types=1);

namespace App\Tests\Trait;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectItemRepository;
use App\Service\File\FileStorageService;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\Board\ProjectBoardFileReader;
use App\Service\Project\Board\ProjectBoardFileReading;
use App\Service\Project\Calendar\ProjectCalendarFiles;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Item\ProjectItemService;

/**
 * Calendar files read into a project and written out of it, as the
 * background and the page do it. Needs {@see ProjectFixturesTrait}.
 */
trait ProjectCalendarFilesTrait
{
    /** @var list<string> */
    private array $written = [];

    /** Reads a calendar file as the background does after it was added. */
    private function read(Project $project, string $content, ?File $mail = null, ProjectBoardFileReading $expect = ProjectBoardFileReading::Done): ProjectFile
    {
        $file = null === $mail
            ? $this->newProjectFile($project, 'dates.ics', type: 'ics')
            : $this->newProjectFile($project, 'invite.ics', MailFileIntake::SOURCE, (string) $mail->getId(), 'ics');
        // Not by the file's id: every test process has a database of its own, so ids repeat, and all share this folder.
        $name = 'project-calendar-test-'.bin2hex(random_bytes(8)).'.ics';
        $path = static::getContainer()->get(FileStorageService::class)->getAbsolutePath($name);
        file_put_contents($path, str_contains($content, "\r\n") ? $content : str_replace("\n", "\r\n", $content));
        $this->written[] = $path;
        $file->setFilePath($name);
        $this->entityManager()->flush();

        $reading = static::getContainer()->get(ProjectBoardFileReader::class)->read((int) $project->getId(), (int) $file->getId(), static fn () => null);

        self::assertSame($expect, $reading);
        $row = static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), (int) $file->getId());
        self::assertInstanceOf(ProjectFile::class, $row);

        return $row;
    }

    /** @param array<string, mixed> $body */
    private function own(Project $project, array $body): ProjectItem
    {
        return static::getContainer()->get(ProjectItemService::class)->create($project, $project->getUserId(), ['kind' => 'date', ...$body]);
    }

    private function writtenOut(Project $project, ProjectItem $date): string
    {
        return static::getContainer()->get(ProjectCalendarFiles::class)->ofDate($project, $date->getUuid(), $project->getUserId(), null)->content;
    }

    /** `dates.ics` out of the ZIP of the project. */
    private function exported(Project $project): string
    {
        return $this->exportedFile($project, 'dates.ics');
    }

    private function exportedJson(Project $project): string
    {
        return $this->exportedFile($project, 'project.json');
    }

    private function exportedFile(Project $project, string $name): string
    {
        $owner = $this->entityManager()->find(User::class, $project->getUserId()) ?? throw new \LogicException('The account is gone.');
        $spool = static::getContainer()->get(ProjectExport::class)->collect($project, $owner, null, null);
        foreach ($spool->entries() as $entry) {
            if ($name === $entry['path']) {
                return (string) stream_get_contents($spool->open($entry));
            }
        }
        self::fail('There is no '.$name.'.');
    }

    /** @param array<string, mixed> $step */
    private function answer(Project $project, array $step): void
    {
        $service = static::getContainer()->get(ProjectItemService::class);
        foreach ($this->items($project) as $item) {
            if (isset($step['change']) && null !== $item->getProposedChange()) {
                $service->update($project, $item->getUuid(), $project->getUserId(), ['proposedChange' => 'yes' === $step['change'] ? 'accept' : 'reject']);
            } elseif (isset($step['answer']) && ProjectItem::STATE_PROPOSED === $item->getState()) {
                $service->update($project, $item->getUuid(), $project->getUserId(), ['state' => 'yes' === $step['answer'] ? 'open' : 'dropped']);
            }
        }
    }

    /** @return list<ProjectItem> every date that is not removed, by time */
    private function items(Project $project): array
    {
        $this->entityManager()->flush();
        $items = array_filter(
            static::getContainer()->get(ProjectItemRepository::class)->findBy(['projectId' => $project->getId(), 'kind' => ProjectItem::KIND_DATE]),
            static fn (ProjectItem $item): bool => ProjectItem::STATE_DROPPED !== $item->getState(),
        );
        usort($items, static fn (ProjectItem $a, ProjectItem $b): int => [$a->getStartAt(), $a->getId()] <=> [$b->getStartAt(), $b->getId()]);

        return $items;
    }

    private static function calendar(string ...$events): string
    {
        return "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Example//Calendar 1.0//EN\nBEGIN:VEVENT\n".implode("\nEND:VEVENT\nBEGIN:VEVENT\n", $events)."\nEND:VEVENT\nEND:VCALENDAR\n";
    }
}
