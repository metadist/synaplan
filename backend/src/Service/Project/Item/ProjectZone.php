<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\Project;
use App\Entity\User;
use App\Repository\UserRepository;

/**
 * The time zone a project's times are read and said in: the project's own
 * zone, else the owner's profile zone, else the zone of the screen the
 * person is at when the request names one, else UTC.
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
        $owner = $this->users->find($project->getUserId());
        $profile = $owner instanceof User ? ($owner->getUserDetails()['timezone'] ?? null) : null;

        if (\is_string($profile) && self::isValid($profile)) {
            return new \DateTimeZone($profile);
        }

        return new \DateTimeZone(null !== $screen && self::isValid($screen) ? $screen : self::FALLBACK);
    }

    public static function isValid(string $zone): bool
    {
        return \in_array($zone, \DateTimeZone::listIdentifiers(), true);
    }
}
