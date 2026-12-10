<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * One read of a source's model list.
 *
 * `ok = false` means this read failed. It never means the source lists
 * nothing (rule C7): its models are then the last good listing younger than
 * 24 hours, with that listing's `fetchedAt`, or none. A price refresh reads
 * `ok` and changes nothing on a failed read; the Library shows the models
 * with their age.
 */
final readonly class SourceListing
{
    /**
     * @param list<ListedModel> $models
     */
    private function __construct(
        public bool $ok,
        public array $models,
        public ?\DateTimeImmutable $fetchedAt,
        public ?string $error,
    ) {
    }

    /**
     * @param list<ListedModel> $models
     */
    public static function read(array $models, \DateTimeImmutable $fetchedAt): self
    {
        return new self(true, $models, $fetchedAt, null);
    }

    public static function failed(string $error, ?self $lastGood = null): self
    {
        return new self(false, $lastGood->models ?? [], $lastGood?->fetchedAt, $error);
    }

    public function find(string $providerId): ?ListedModel
    {
        foreach ($this->models as $model) {
            if ($model->providerId === $providerId) {
                return $model;
            }
        }

        return null;
    }
}
