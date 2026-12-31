<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Entity\ProjectItem;
use App\Repository\ProjectExportQuery;
use App\Service\Chat\Shared\WriterNames;
use App\Service\Project\Calendar\ProjectCalendarWriter;
use App\Service\Project\Calendar\ProjectDateVersions;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\ProjectCurrency;

/**
 * The board in the export: `tasks.csv`, `costs.csv`, `decisions.csv` and
 * `notes.md` for people, `dates.ics` for a calendar, every item with every
 * field for `project.json`.
 * What was only proposed or was dropped stands in `project.json` alone.
 */
final readonly class ProjectExportItems
{
    private const NOTES_HEAD = "# Notes\n\n";
    /**
     * The fields of an item that name a file: the one it was read from and the
     * one that asks for a change. For a calendar file out of a mail that is the mail.
     */
    private const NAMED_FILES = ['sourceFile', 'proposedChangeFile'];

    public function __construct(
        private ProjectExportQuery $query,
        private ProjectItemPresenter $presenter,
        private WriterNames $people,
        private ProjectCalendarWriter $calendar,
        private ProjectDateVersions $versions,
        private ProjectCurrency $currency,
    ) {
    }

    public function write(ProjectExportScope $scope, ProjectExportSpool $spool, ProjectExportList $all): void
    {
        $tasks = new ProjectExportCsv(['title', 'state', 'due', 'person', 'belongs to', 'source', 'created', 'changed']);
        $costs = new ProjectExportCsv(['title', 'amount', 'currency', 'estimated', 'state', 'source', 'created', 'changed']);
        $decisions = new ProjectExportCsv(['title', 'detail', 'source', 'created', 'changed']);
        $dates = new ProjectExportCalendar($this->calendar, $this->versions, $scope->zone);
        $notes = ProjectExportSpool::temporary();
        ProjectExportSpool::put($notes, self::NOTES_HEAD);
        $currency = $this->currency->of($scope->project);

        foreach ($this->query->items($scope->projectId(), $scope->viewerId) as $items) {
            $parents = $this->query->seenItems($scope->projectId(), $scope->viewerId, array_values(array_unique(array_filter(
                array_map(static fn (ProjectItem $item): ?int => $item->getParentId(), $items),
            ))));
            $shapes = $this->shapes($scope, $items, $parents);
            $dates->add(array_values(array_filter($items, self::isInTheCalendar(...))));
            foreach ($items as $index => $item) {
                // Asked for each item: the person is loaded once, and a missing name is an answer too.
                $by = $this->people->inFile($item->getCreatedBy());
                $all->add([...$shapes[$index], 'createdBy' => $by]);
                if (!self::isOnTheBoard($item->getState())) {
                    continue;
                }
                $source = self::source($shapes[$index]);
                $parent = $parents[$item->getParentId() ?? 0] ?? null;
                $written = [$this->time($scope, $item->getCreated()), $this->time($scope, $item->getUpdated())];
                match ($item->getKind()) {
                    ProjectItem::KIND_TASK => $tasks->row([
                        $item->getTitle(), $item->getState(), $this->due($scope, $item), $item->getContact(),
                        null !== $parent && self::isOnTheBoard($parent['state']) ? $parent['title'] : null, $source, ...$written,
                    ]),
                    ProjectItem::KIND_COST => $costs->row([
                        $item->getTitle(), $item->getAmount(), ProjectCurrency::ofItem($item, $currency), $item->isEstimated() ? 'yes' : 'no',
                        $item->getState(), $source, ...$written,
                    ]),
                    ProjectItem::KIND_DECISION => $decisions->row([$item->getTitle(), $item->getDetail(), $source, ...$written]),
                    ProjectItem::KIND_NOTE => ProjectExportSpool::put($notes, self::note($item, $by, $written[0])),
                    default => null,
                };
            }
        }

        $spool->add('tasks.csv', $tasks->stream());
        foreach (['costs.csv' => $costs, 'decisions.csv' => $decisions] as $path => $table) {
            if (!$table->isEmpty()) {
                $spool->add($path, $table->stream());
            }
        }
        if (!$dates->isEmpty()) {
            $spool->add('dates.ics', $dates->stream());
        }
        $spool->add('notes.md', $notes);
    }

    /**
     * The shape the app gets, without a file or an item the person does not see.
     *
     * @param list<ProjectItem>                               $items
     * @param array<int, array{title: string, state: string}> $parents
     *
     * @return list<array<string, mixed>>
     */
    private function shapes(ProjectExportScope $scope, array $items, array $parents): array
    {
        $shapes = $this->presenter->items($scope->projectId(), $items, $scope->viewerId);
        $files = [];
        foreach ($shapes as $shape) {
            foreach (self::NAMED_FILES as $field) {
                if (isset($shape[$field]['id'])) {
                    $files[$shape[$field]['id']] = true;
                }
            }
        }
        $seen = $this->query->seenFiles($scope->project->getUserId(), $scope->project->getGroupKey(), $scope->viewerId, array_keys($files));

        return array_map(static function (array $shape, ProjectItem $item) use ($seen, $parents): array {
            foreach (self::NAMED_FILES as $field) {
                $shape[$field] = isset($seen[$shape[$field]['id'] ?? 0]) ? $shape[$field] : null;
            }
            // Who of the people in the project made it, and what the reader does not see, is for the app only.
            unset($shape['mine'], $shape['sourceFileHidden'], $shape['proposedChangeFileHidden']);
            $shape['parentId'] = isset($parents[$item->getParentId() ?? 0]) ? $shape['parentId'] : null;

            return $shape;
        }, $shapes, $items);
    }

    /** The dates of the board, and what is still to do by a day; the same rule as the subscription to the calendar. */
    private static function isInTheCalendar(ProjectItem $item): bool
    {
        return match ($item->getKind()) {
            ProjectItem::KIND_DATE => self::isOnTheBoard($item->getState()),
            ProjectItem::KIND_TASK => ProjectItem::STATE_OPEN === $item->getState() && null !== $item->getEndAt(),
            default => false,
        };
    }

    private static function isOnTheBoard(string $state): bool
    {
        return \in_array($state, [ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE], true);
    }

    private function due(ProjectExportScope $scope, ProjectItem $item): ?string
    {
        $due = $item->getEndAt();
        if (null === $due) {
            return null;
        }

        // An all-day time is a calendar day, not a moment that moves with the zone.
        return $item->isAllDay() ? $due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d') : $this->time($scope, $due);
    }

    private function time(ProjectExportScope $scope, \DateTimeImmutable $at): string
    {
        return $at->setTimezone($scope->zone)->format('Y-m-d H:i');
    }

    /**
     * @param array<string, mixed> $shape
     */
    private static function source(array $shape): string
    {
        return match ($shape['sourceKind']) {
            ProjectItem::SOURCE_MESSAGE => self::named('chat', $shape['sourceChat']['title'] ?? null),
            ProjectItem::SOURCE_FILE => self::named('file', $shape['sourceFile']['name'] ?? null),
            default => 'by hand',
        };
    }

    private static function named(string $kind, ?string $name): string
    {
        return null === $name || '' === $name ? $kind : $kind.': '.$name;
    }

    private static function note(ProjectItem $item, ?string $by, string $when): string
    {
        $text = trim($item->getTitle().' '.($item->getDetail() ?? '')).' ('.(null === $by ? '' : $by.', ').$when.')';

        // One line, whatever the note says: a line break would start a note nobody wrote.
        return '- '.trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')))."\n";
    }
}
