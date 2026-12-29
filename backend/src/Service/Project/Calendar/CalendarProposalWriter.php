<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardStage;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Item\ProjectItemChange;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemLimit;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Service\Project\ProjectException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Puts what a calendar file says on the board, and only ever as proposals
 * (`03` §21, Gate G35). A new date waits for a yes. A date the project
 * holds already never gets a second one beside it: a proposal takes the
 * newer times, a confirmed date keeps its own and is asked about, and one
 * that was turned down comes back only when the event itself changed. An
 * event that is a task of the project, written out with its due day, stays
 * that task and becomes no date.
 *
 * An event counts only when it is newer than what was last seen of it, so
 * an old invitation that arrives late changes nothing.
 */
final readonly class CalendarProposalWriter
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private ProjectItemService $service,
        private ProjectItemLimit $limit,
        private ProjectDateVersions $versions,
        private CalendarEventText $text,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<CalendarEventGroup> $groups
     * @param int|null                 $mailId the mail the file came in
     *
     * @return CalendarProposalResult what changed, and whether the project had room for all of it
     */
    public function propose(Project $project, int $userId, int $fileId, array $groups, ?int $mailId, \DateTimeZone $zone, string $locale): CalendarProposalResult
    {
        $projectId = (int) $project->getId();
        $tasks = $this->items->tasksAmong($projectId, $userId, self::uids($groups, false));
        $groups = array_values(array_filter($groups, static fn (CalendarEventGroup $group): bool => !\in_array(strtolower($group->uid), $tasks, true)));
        $room = $this->limit->room($projectId);
        $plan = new CalendarProposalPlan($this->clock->now(), $zone);
        $changes = [];
        $complete = true;
        $this->em->wrapInTransaction(function () use ($projectId, $userId, $fileId, $groups, $mailId, $zone, $locale, $room, $plan, &$changes, &$complete): void {
            // Everything it may touch is locked before anything else is read.
            $held = $this->items->lockDatesOfEvents($projectId, $userId, self::uids($groups, true), self::uids($groups, false), self::starts($groups));
            $this->items->lockChildren($projectId, array_map(static fn (ProjectItem $item): int => (int) $item->getId(), $held));
            $matches = new CalendarItemMatches($held, $mailId);
            $write = new CalendarWriting($projectId, $userId, $fileId, $zone, $locale, $room, $matches, $plan, $this->versions->of($held));
            foreach ($groups as $group) {
                foreach ($plan->of($group, $matches->of($group->uid)) as $proposal) {
                    try {
                        $action = $this->one($proposal, $write);
                    } catch (ProjectException) {
                        // The board cannot hold what this event says; the others still count.
                        continue;
                    }
                    if (null === $action) {
                        continue;
                    }
                    if (false === $action) {
                        $complete = false;
                        continue;
                    }
                    $changes[] = $action;
                }
            }
            // A new date has its number once it is stored, and the note that it was added needs it:
            // all of them are stored together, one write for each would look at every date again.
            $this->em->flush();
            foreach ($write->added as $item) {
                $this->em->persist(new ProjectItemLog($projectId, (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, $userId, ProjectBoardStage::TO_CONFIRM));
            }
            $this->em->flush();
        });

        return new CalendarProposalResult($changes, $complete);
    }

    /**
     * @return array{action: string, stage: int, item: string, kind: string}|false|null null when there is nothing to say, false when the project is full
     */
    private function one(CalendarProposal $proposal, CalendarWriting $write): array|false|null
    {
        $event = $proposal->event;
        $item = $proposal->item;
        if (null === $item) {
            if ($event->cancelled || $event->span->over || null === $event->span->startAt) {
                return null;
            }
            $item = $write->matches->sameDate($event, $this->text->title($event, $write->locale));
            if (null === $item) {
                return $this->add($proposal, $write);
            }
            if (null !== $item->getSourceUid()) {
                // Another calendar has the same date.
                return null;
            }
            if (ProjectItem::STATE_DROPPED === $item->getState()) {
                $item->setSourceEvent($event->uidHash(), $event->occurrence, $event->seenAs());

                return null;
            }
        } elseif (!$this->isNews($event, $item, $write)) {
            return null;
        }

        return $event->cancelled ? $this->cancel($event, $item, $write) : $this->change($proposal, $item, $write);
    }

    /** Whether the event is newer than what is known of it. */
    private function isNews(CalendarEvent $event, ProjectItem $item, CalendarWriting $write): bool
    {
        $known = (string) $item->getSourceVersion();
        if (strtolower($event->uid) === $item->getUuid()) {
            $own = \sprintf('%09d-%s', $write->versions[(int) $item->getId()] ?? 0, $item->getUpdated()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis'));
            $known = $item->getSourceUid() === $event->uidHash() ? max($known, $own) : $own;
        }

        return strcmp($event->seenAs(), $known) > 0;
    }

    /** @return array{action: string, stage: int, item: string, kind: string}|false */
    private function add(CalendarProposal $proposal, CalendarWriting $write): array|false
    {
        if (!$write->room->takes()) {
            return false;
        }
        $event = $proposal->event;
        $title = $this->text->title($event, $write->locale);
        $fields = $this->input->read([
            'title' => $title,
            'detail' => $this->text->detail($event, $proposal->replaces, $write->zone, $write->locale),
            ...CalendarEventDiff::times($event),
            'rrule' => $event->rrule,
            'place' => $event->words->place,
        ], ProjectItem::KIND_DATE, $write->zone, true);
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), $write->projectId, ProjectItem::KIND_DATE, ProjectItem::STATE_PROPOSED, $title, ProjectItem::SOURCE_FILE, $write->userId);
        $item->setSourceId($write->fileId);
        $item->setSourceEvent($event->uidHash(), $event->occurrence, $event->seenAs());
        $this->changer->apply($item, $fields);
        $this->changer->checkTimes($item);
        $this->em->persist($item);
        $write->added->append($item);
        $write->room->fill();
        $write->matches->add($item);

        return self::done(ProjectBoardWriter::PROPOSED, $item);
    }

    /** @return array{action: string, stage: int, item: string, kind: string}|null */
    private function cancel(CalendarEvent $event, ProjectItem $item, CalendarWriting $write): ?array
    {
        $before = ProjectItemSnapshot::of($item);
        $asks = !\in_array($item->getState(), [ProjectItem::STATE_DROPPED, ProjectItem::STATE_PROPOSED], true);
        $this->remember($event, $item, $write, !$asks);
        if (ProjectItem::STATE_DROPPED === $item->getState() || $write->plan->isOver($item)) {
            return null;
        }
        if ($asks) {
            return $this->suggest(['state' => ProjectItem::STATE_DROPPED], $item, $write);
        }
        $item->setState(ProjectItem::STATE_DROPPED);
        $this->service->log(new ProjectItemChange($item, ProjectItemLog::ACTION_DROPPED, $before, $item->getStartAt(), ProjectBoardStage::TO_CONFIRM), $write->userId, $write->zone);
        $write->room->free();

        return self::done(ProjectBoardWriter::UPDATED, $item);
    }

    /** @return array{action: string, stage: int, item: string, kind: string}|false|null */
    private function change(CalendarProposal $proposal, ProjectItem $item, CalendarWriting $write): array|false|null
    {
        $event = $proposal->event;
        $title = '' === $event->words->title ? $item->getTitle() : $event->words->title;
        $fields = CalendarEventDiff::of($event, $title, $item, $write->zone);
        $dropped = ProjectItem::STATE_DROPPED === $item->getState();
        if ([] === $fields) {
            $this->remember($event, $item, $write);
            if (0 === ($item->getProposedChange()['messageId'] ?? null)) {
                // The event is back to what the date says: the question about it is answered.
                $item->setProposedChange(null);
            }

            return null;
        }
        if ($event->span->over && ($dropped || $write->plan->isOver($item))) {
            return null;
        }
        if (\in_array($item->getState(), [ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE], true)) {
            $this->remember($event, $item, $write, false);

            return $this->suggest($fields, $item, $write);
        }
        if ($dropped && !$write->room->takes()) {
            return false;
        }
        $read = $this->tried([...$fields, 'detail' => $this->text->detail($event, $proposal->replaces, $write->zone, $write->locale)], $item, $write->zone);
        $before = ProjectItemSnapshot::of($item);
        $this->remember($event, $item, $write);
        $start = $item->getStartAt();
        $this->changer->apply($item, $read);
        if ($dropped) {
            $item->setState(ProjectItem::STATE_PROPOSED);
            $item->setProposedChange(null);
            $write->room->fill();
        }
        $this->service->log(new ProjectItemChange($item, $dropped ? ProjectItemLog::ACTION_RESTORED : ProjectItemLog::ACTION_UPDATED, $before, $start, ProjectBoardStage::TO_CONFIRM), $write->userId, $write->zone);

        return self::done($dropped ? ProjectBoardWriter::PROPOSED : ProjectBoardWriter::UPDATED, $item);
    }

    /**
     * Keeps a change on a confirmed date until the person decides; the
     * newest one replaces the one that waits.
     *
     * @param array<string, mixed> $fields
     *
     * @return array{action: string, stage: int, item: string, kind: string}|null
     */
    private function suggest(array $fields, ProjectItem $item, CalendarWriting $write): ?array
    {
        $this->tried($fields, $item, $write->zone);
        if ($fields === ($item->getProposedChange()['fields'] ?? null)) {
            return null;
        }
        $before = ProjectItemSnapshot::of($item);
        $item->setProposedChange(['fields' => $fields, 'stage' => ProjectBoardStage::TO_CONFIRM, 'messageId' => 0, 'fileId' => $write->fileId]);
        $this->em->persist(new ProjectItemLog($write->projectId, (int) $item->getId(), ProjectItemLog::ACTION_SUGGESTED, $before, $write->userId, ProjectBoardStage::TO_CONFIRM));

        return self::done(ProjectBoardWriter::SUGGESTED, $item);
    }

    /**
     * The fields as they would be stored, tried on a copy: what could never
     * be accepted is not offered.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function tried(array $fields, ProjectItem $item, \DateTimeZone $zone): array
    {
        $read = $this->input->read($fields, ProjectItem::KIND_DATE, $zone, false);
        $copy = clone $item;
        $this->changer->assertAllDayKeepsTimes($copy, $read);
        $this->changer->apply($copy, $read);
        $this->changer->checkTimes($copy);

        return $read;
    }

    /**
     * Which event the date stands for and the version seen last. A date
     * that went out under its own id and has another event behind it keeps
     * that one, or the next invitation would not find it.
     *
     * @param bool $says whether the date now says what the file says; a file that only asks for a change is not where it came from
     */
    private function remember(CalendarEvent $event, ProjectItem $item, CalendarWriting $write, bool $says = true): void
    {
        $known = $item->getSourceUid();
        if (null !== $known && $known !== $event->uidHash()) {
            return;
        }
        $item->setSourceEvent($event->uidHash(), $event->occurrence, $event->seenAs());
        if ($says && ProjectItem::SOURCE_FILE === $item->getSourceKind()) {
            $item->setSourceId($write->fileId);
        }
    }

    /** @return array{action: string, stage: int, item: string, kind: string} */
    private static function done(string $action, ProjectItem $item): array
    {
        return ['action' => $action, 'stage' => ProjectBoardStage::TO_CONFIRM, 'item' => $item->getUuid(), 'kind' => ProjectItem::KIND_DATE];
    }

    /**
     * @param list<CalendarEventGroup> $groups
     *
     * @return list<string> their UIDs hashed, or those that are written like the id of an item
     */
    private static function uids(array $groups, bool $hashed): array
    {
        $uids = array_map(static fn (CalendarEventGroup $group): string => $hashed ? hash('sha256', $group->uid) : strtolower($group->uid), $groups);

        return $hashed ? $uids : array_values(array_filter($uids, Uuid::isValid(...)));
    }

    /**
     * @param list<CalendarEventGroup> $groups
     *
     * @return list<\DateTimeImmutable>
     */
    private static function starts(array $groups): array
    {
        $starts = [];
        foreach ($groups as $group) {
            foreach ([$group->whole, $group->next, ...$group->moved] as $event) {
                if (null !== $start = $event?->span->startAt) {
                    $starts[$start->getTimestamp()] = $start;
                }
            }
        }

        return array_values($starts);
    }
}
