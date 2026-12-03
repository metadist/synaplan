<?php

declare(strict_types=1);

namespace App\Service\Hub;

/**
 * The connection or custom tool a hub tool belongs to: the unit a person
 * shares under Apps → Hub.
 */
final readonly class HubServiceRef
{
    public function __construct(
        public string $kind,
        public int $id,
        public string $name,
    ) {
    }

    /** This service's key in the person's sharing levels. */
    public function key(): string
    {
        return HubSharing::key($this->kind, $this->id);
    }

    /**
     * @return array{kind: string, id: int, name: string}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'id' => $this->id, 'name' => $this->name];
    }
}
