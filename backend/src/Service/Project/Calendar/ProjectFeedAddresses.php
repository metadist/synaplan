<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\Project;
use App\Entity\ProjectMemberFeed;
use App\Repository\ProjectMemberFeedRepository;
use App\Service\Calendar\TimeZoneName;
use App\Service\Iam\AuditLogWriter;
use App\Service\Security\EncryptionService;
use Psr\Clock\ClockInterface;

/**
 * Makes, shows, renews and switches off the address a person's calendar app
 * reads a project from: one per person and project, and only ever the
 * caller's own. A renewed or switched off address is gone from the table, so
 * it stops working with the click.
 */
final readonly class ProjectFeedAddresses
{
    public const PATH = '/api/v1/projects/feed/';
    public const EXTENSION = '.ics';

    private const AUDIT_KIND = 'project';

    public function __construct(
        private ProjectMemberFeedRepository $feeds,
        private EncryptionService $encryption,
        private AuditLogWriter $audit,
        private ClockInterface $clock,
        private string $frontendUrl,
        private string $appUrl,
    ) {
    }

    public function of(Project $project, int $userId): ?ProjectFeedAddress
    {
        $feed = $this->feeds->findOf((int) $project->getId(), $userId);
        if (null === $feed) {
            return null;
        }
        $token = $this->unsealed($feed);

        return new ProjectFeedAddress(null === $token ? null : $this->url($token), $feed->getCreated(), $feed->getLastReadAt());
    }

    /**
     * The address of the person, made now when there is none.
     *
     * @param string|null $zone the IANA zone of the person's screen; an unknown one is ignored
     */
    public function create(Project $project, int $userId, ?string $zone): ?ProjectFeedAddress
    {
        if (null === $this->feeds->findOf((int) $project->getId(), $userId)) {
            $this->put($project, $userId, $zone, false);
            $this->audit->record($userId, 'project.feed.created', self::AUDIT_KIND, $project->getUuid());
        }

        return $this->of($project, $userId);
    }

    /** A new address; the one before stops working at once. */
    public function renew(Project $project, int $userId, ?string $zone): ?ProjectFeedAddress
    {
        $this->put($project, $userId, $zone, true);
        $this->audit->record($userId, 'project.feed.renewed', self::AUDIT_KIND, $project->getUuid());

        return $this->of($project, $userId);
    }

    public function remove(Project $project, int $userId): void
    {
        if ($this->feeds->remove((int) $project->getId(), $userId)) {
            $this->audit->record($userId, 'project.feed.removed', self::AUDIT_KIND, $project->getUuid());
        }
    }

    private function put(Project $project, int $userId, ?string $zone, bool $replace): void
    {
        $token = ProjectFeedToken::create();
        $this->feeds->put(
            (int) $project->getId(),
            $userId,
            ProjectFeedToken::hash($token),
            $this->encryption->encrypt($token, ProjectMemberFeed::tokenPlace($userId)),
            null !== $zone && TimeZoneName::isKnown($zone) ? $zone : null,
            $this->clock->now(),
            $replace,
        );
    }

    /** Null when the key of the installation changed since, or the row holds another token. */
    private function unsealed(ProjectMemberFeed $feed): ?string
    {
        try {
            $token = $this->encryption->decrypt((string) $feed->getSealedToken(), ProjectMemberFeed::tokenPlace($feed->getUserId()));
        } catch (\RuntimeException) {
            return null;
        }

        return ProjectFeedToken::matches($token, $feed->getTokenHash()) ? $token : null;
    }

    /** The web address people open, like a public file link; the app address where none is set. */
    private function url(#[\SensitiveParameter] string $token): string
    {
        $base = '' !== trim($this->frontendUrl) ? $this->frontendUrl : $this->appUrl;

        return rtrim(trim($base), '/').self::PATH.$token.self::EXTENSION;
    }
}
