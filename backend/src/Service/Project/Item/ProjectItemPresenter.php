<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;
use App\Repository\ProjectItemRepository;
use App\Service\Chat\Shared\WriterNames;
use App\Service\Project\ProjectCurrencyCode;

/**
 * The JSON shape of project items. An all-day time is a calendar day
 * (`2026-11-30`); any other time is ISO 8601 in UTC. A task's due time is
 * `dueAt`; `startAt` and `endAt` belong to a date.
 */
final readonly class ProjectItemPresenter
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemSources $sources,
        private WriterNames $names,
    ) {
    }

    /**
     * @param list<ProjectItem> $items
     * @param int               $viewerId who reads them: a chat an item came from is named to its owner only
     *
     * @return list<array<string, mixed>>
     */
    public function items(int $projectId, array $items, int $viewerId): array
    {
        $parentIds = array_values(array_unique(array_filter(array_map(static fn (ProjectItem $i): ?int => $i->getParentId(), $items))));
        $parents = $this->items->uuidsByIds($projectId, $parentIds, $viewerId);

        $chats = $this->sources->chatsOf($projectId, $viewerId, $items);
        $files = $this->sources->filesOf($projectId, $items, $viewerId);
        $others = array_values(array_unique(array_filter(
            array_map(static fn (ProjectItem $item): int => $item->getCreatedBy(), $items),
            static fn (int $userId): bool => $userId !== $viewerId,
        )));
        $names = $this->names->ofExisting($others);

        // A message and a file can have the same number: the kind says which of the two is meant.
        return array_map(function (ProjectItem $item) use ($parents, $chats, $files, $names, $viewerId): array {
            $source = $item->getSourceId() ?? 0;
            $changedBy = $item->getProposedChange()['fileId'] ?? 0;

            return [...$this->shape(
                $item,
                $parents,
                ProjectItem::SOURCE_MESSAGE === $item->getSourceKind() ? ($chats[$source] ?? null) : null,
                ProjectItem::SOURCE_FILE === $item->getSourceKind() ? ($files[$source] ?? null) : null,
                $files[$changedBy] ?? null,
            ),
                'mine' => $item->getCreatedBy() === $viewerId,
                'addedBy' => $item->getCreatedBy() === $viewerId ? null : ['id' => $item->getCreatedBy(), 'name' => $names[$item->getCreatedBy()] ?? null],
                // Without a number it was read out of a text or a file inside a chat. One the person does not see is not gone.
                'sourceFileGone' => ProjectItem::SOURCE_FILE === $item->getSourceKind() && 0 !== $source && !\array_key_exists($source, $files),
                'proposedChangeFileGone' => 0 !== $changedBy && !\array_key_exists($changedBy, $files),
                'sourceFileHidden' => ProjectItem::SOURCE_FILE === $item->getSourceKind() && self::isHidden($files, $source),
                'proposedChangeFileHidden' => self::isHidden($files, $changedBy),
            ];
        }, $items);
    }

    /**
     * @return array<string, mixed>
     */
    public function item(ProjectItem $item, int $viewerId): array
    {
        return $this->items($item->getProjectId(), [$item], $viewerId)[0];
    }

    /**
     * @param array<int, string>                      $parents
     * @param array{id: int, title: string|null}|null $chat
     * @param array{id: int, name: string}|null       $file
     * @param array{id: int, name: string}|null       $changeFile
     *
     * @return array<string, mixed>
     */
    private function shape(ProjectItem $item, array $parents, ?array $chat, ?array $file, ?array $changeFile): array
    {
        $isTask = ProjectItem::KIND_TASK === $item->getKind();
        $parentId = $item->getParentId();

        return [
            'id' => $item->getUuid(),
            'kind' => $item->getKind(),
            'state' => $item->getState(),
            'parentId' => null === $parentId ? null : ($parents[$parentId] ?? null),
            'sort' => $item->getSort(),
            'visibility' => $item->getVisibility(),
            'waitingSince' => $item->getWaitingSince()?->format(\DateTimeInterface::ATOM),
            'title' => $item->getTitle(),
            'detail' => $item->getDetail(),
            'startAt' => $isTask ? null : $this->time($item->getStartAt(), $item->isAllDay()),
            'endAt' => $isTask ? null : $this->time($item->getEndAt(), $item->isAllDay()),
            'dueAt' => $isTask ? $this->time($item->getEndAt(), $item->isAllDay()) : null,
            'allDay' => $item->isAllDay(),
            'rrule' => $item->getRrule(),
            'place' => $item->getPlace(),
            'contact' => $item->getContact(),
            'amount' => $item->getAmount(),
            'currency' => ProjectItem::KIND_COST === $item->getKind() ? ProjectCurrencyCode::ofDetail($item->getDetail()) : null,
            'estimated' => $item->isEstimated(),
            'sourceKind' => $item->getSourceKind(),
            'sourceChat' => $chat,
            'sourceFile' => $file,
            'proposedChange' => $item->getProposedChange()['fields'] ?? null,
            'proposedChangeFile' => $changeFile,
            'createdAt' => $item->getCreated()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $item->getUpdated()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param array<int, array{id: int, name: string}|null> $files null for one the reader does not see
     */
    private static function isHidden(array $files, int $fileId): bool
    {
        return \array_key_exists($fileId, $files) && null === $files[$fileId];
    }

    private function time(?\DateTimeImmutable $at, bool $allDay): ?string
    {
        if (null === $at) {
            return null;
        }
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));

        return $allDay ? $utc->format('Y-m-d') : $utc->format(\DateTimeInterface::ATOM);
    }
}
