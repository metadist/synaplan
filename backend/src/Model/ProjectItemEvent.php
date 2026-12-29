<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Which version of which calendar event a project date holds or is asked to
 * take (`03` §21). Of the UID and of the organizer only the SHA-256 is
 * known here, never what the file said.
 */
final readonly class ProjectItemEvent
{
    /**
     * @param \DateTimeImmutable|null $occurrence the original start of the one occurrence of a series, null for a whole event
     * @param string                  $version    written so that a later one sorts after it
     * @param string|null             $organizer  null when the event names none
     */
    public function __construct(
        public string $uid,
        public ?\DateTimeImmutable $occurrence,
        public string $version,
        public ?string $organizer,
    ) {
    }

    /** @return array{uid: string, occurrence: string|null, version: string, organizer: string|null} */
    public function toArray(): array
    {
        return [
            'uid' => $this->uid,
            'occurrence' => $this->occurrence?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            'version' => $this->version,
            'organizer' => $this->organizer,
        ];
    }

    /** Null for anything that is not such an event, as in a question from before versions were kept with it. */
    public static function fromArray(mixed $event): ?self
    {
        if (!\is_array($event) || !\is_string($event['uid'] ?? null) || !\is_string($event['version'] ?? null)) {
            return null;
        }
        $occurrence = $event['occurrence'] ?? null;
        $organizer = $event['organizer'] ?? null;

        return new self($event['uid'], \is_string($occurrence) ? new \DateTimeImmutable($occurrence) : null, $event['version'], \is_string($organizer) ? $organizer : null);
    }
}
