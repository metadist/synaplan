<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Entity\ProjectItem;
use App\Service\Project\Calendar\ProjectCalendarWriter;
use App\Service\Project\Calendar\ProjectDateVersions;

/**
 * `dates.ics` of one export. The items come part by part, as they are read
 * from the database, and what is written of them is kept on disk.
 */
final class ProjectExportCalendar
{
    /** @var resource */
    private $events;

    private ?\DateTimeImmutable $firstOfASeries = null;

    public function __construct(
        private readonly ProjectCalendarWriter $writer,
        private readonly ProjectDateVersions $versions,
        private readonly \DateTimeZone $zone,
    ) {
        $this->events = ProjectExportSpool::temporary();
    }

    /**
     * @param list<ProjectItem> $items items of the kinds date and task
     */
    public function add(array $items): void
    {
        if ([] === $items) {
            return;
        }
        ProjectExportSpool::put($this->events, $this->writer->events($items, $this->versions->of($items), $this->zone));
        $first = ProjectCalendarWriter::firstOfASeries($items);
        if (null !== $first && (null === $this->firstOfASeries || $first < $this->firstOfASeries)) {
            $this->firstOfASeries = $first;
        }
    }

    /** Asked before {@see stream()}: RFC 5545 allows no calendar without an entry. */
    public function isEmpty(): bool
    {
        return 0 === ftell($this->events);
    }

    /**
     * The whole file; nothing can be added after it.
     *
     * @return resource
     */
    public function stream()
    {
        $file = ProjectExportSpool::temporary();
        ProjectExportSpool::put($file, $this->writer->head($this->firstOfASeries, $this->zone));
        rewind($this->events);
        if (stream_copy_to_stream($this->events, $file) !== ftell($this->events)) {
            throw new \RuntimeException('Could not keep a part of the export');
        }
        fclose($this->events);
        ProjectExportSpool::put($file, ProjectCalendarWriter::END);

        return $file;
    }
}
