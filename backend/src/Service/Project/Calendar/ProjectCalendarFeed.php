<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Repository\ProjectItemRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Service\Project\Item\ProjectZone;
use Psr\Clock\ClockInterface;

/**
 * What a calendar subscription address gives: the open and done dates of a
 * project and its open tasks with a due day, as the person of the address
 * sees them, while {@see ProjectFeedGate} lets them.
 */
final readonly class ProjectCalendarFeed
{
    /** A date that ended longer ago is left out. */
    private const BACK = '-90 days';
    private const READ_NOTED_EVERY = 60;
    /** Goes up when the same items are written another way, so a calendar reads them again. */
    private const FORMAT = 1;

    public function __construct(
        private ProjectMemberFeedRepository $feeds,
        private ProjectFeedGate $gate,
        private ProjectItemRepository $items,
        private ProjectDateVersions $versions,
        private ProjectCalendarWriter $writer,
        private ProjectZone $zone,
        private ClockInterface $clock,
    ) {
    }

    /** Null whatever the reason: the caller learns no more than that it is not there. */
    public function open(#[\SensitiveParameter] string $token): ?ProjectFeedSource
    {
        $feed = ProjectFeedToken::isToken($token) ? $this->feeds->findByHash(ProjectFeedToken::hash($token)) : null;
        if (null === $feed || !ProjectFeedToken::matches($token, $feed->getTokenHash())) {
            return null;
        }
        $project = $this->gate->project($feed);
        if (null === $project) {
            return null;
        }

        return new ProjectFeedSource(
            $feed,
            $project,
            $this->zone->of($project, $feed->getTimezone()),
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)->modify(self::BACK),
        );
    }

    /** What the answer depends on, read without building it. */
    public function etag(ProjectFeedSource $source): string
    {
        $state = [
            self::FORMAT,
            $source->project->getName(),
            $source->zone->getName(),
            // The file describes the zone, and a country may change its clocks.
            timezone_version_get(),
            $this->items->feedState((int) $source->project->getId(), $source->feed->getUserId(), $source->since),
        ];

        return hash('sha256', serialize($state));
    }

    public function write(ProjectFeedSource $source): string
    {
        $items = $this->items->forFeed((int) $source->project->getId(), $source->feed->getUserId(), $source->since);

        return $this->writer->feed($source->project->getName(), $items, $this->versions->of($items), $source->zone);
    }

    /** For the line in the dialog that says when a calendar last asked. */
    public function noteRead(ProjectFeedSource $source): void
    {
        $now = $this->clock->now();
        $last = $source->feed->getLastReadAt();
        if (null === $last || $now->getTimestamp() - $last->getTimestamp() >= self::READ_NOTED_EVERY) {
            $this->feeds->markRead($source->feed, $now);
        }
    }
}
