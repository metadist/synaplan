<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\Project;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Calendar\TimeZoneName;

/**
 * The time zone a project's times are read and said in: the project's own
 * zone, else the zone of the screen the person is at when the request names
 * one, else the owner's profile zone, else UTC. The board shows a time in
 * the zone of the screen, so a time typed there is the time shown there;
 * the profile zone is for a turn without a screen (API, mail, a messenger).
 * The chat and the typed line both resolve it here.
 */
final readonly class ProjectZone
{
    public const FALLBACK = 'UTC';

    /** The message meta a chat turn keeps the zone of the person's screen under. */
    public const TURN_META = 'client_timezone';

    public function __construct(private UserRepository $users)
    {
    }

    /**
     * @param string|null $screen the IANA zone of the person's screen; an unknown one is ignored
     */
    public function of(Project $project, ?string $screen = null): \DateTimeZone
    {
        $stored = $project->getTimezone();
        if (null !== $stored && self::isValid($stored)) {
            return new \DateTimeZone($stored);
        }
        if (null !== $screen && self::isValid($screen)) {
            return new \DateTimeZone($screen);
        }
        $owner = $this->users->find($project->getUserId());
        $profile = $owner instanceof User ? ($owner->getUserDetails()['timezone'] ?? null) : null;

        return new \DateTimeZone(\is_string($profile) && self::isValid($profile) ? $profile : self::FALLBACK);
    }

    /** Older names count: browsers still give them ({@see TimeZoneName}). */
    public static function isValid(string $zone): bool
    {
        return TimeZoneName::isKnown($zone);
    }
}
