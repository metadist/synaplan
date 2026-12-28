<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectException;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * One date of a project as a calendar file, for a calendar that is not
 * subscribed to the project.
 */
final readonly class ProjectCalendarFiles
{
    private const EXTENSION = '.ics';
    private const NAME_MAX = 80;
    private const NAMELESS = 'date';

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectDateVersions $versions,
        private ProjectCalendarWriter $writer,
        private ProjectZone $zone,
    ) {
    }

    /**
     * @param string|null $screen the IANA zone of the person's screen, for a project without a zone of its own
     *
     * @throws ProjectException when the project has no such date for this person
     */
    public function ofDate(Project $project, string $itemUuid, int $viewerId, ?string $screen): ProjectCalendarFile
    {
        $item = $this->items->findVisible((int) $project->getId(), $itemUuid, $viewerId);
        if (null === $item || ProjectItem::KIND_DATE !== $item->getKind() || ProjectItem::STATE_DROPPED === $item->getState()) {
            throw ProjectException::notFound('Item');
        }

        return new ProjectCalendarFile(
            $this->writer->write([$item], $this->versions->of([$item]), $this->zone->of($project, $screen)),
            self::name($item->getTitle()).self::EXTENSION,
            self::asciiName($item->getTitle()).self::EXTENSION,
        );
    }

    /** The title without what a file system or a header would read as something else. */
    private static function name(string $title): string
    {
        $name = (string) preg_replace('/[\p{C}\/\\\\%:*?"<>|]+/u', ' ', mb_scrub($title, 'UTF-8'));
        $name = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $name), 0, self::NAME_MAX), ' .');

        return '' === $name ? self::NAMELESS : $name;
    }

    private static function asciiName(string $title): string
    {
        $name = (new AsciiSlugger())->slug(self::name($title))->toString();

        return '' === $name ? self::NAMELESS : $name;
    }
}
