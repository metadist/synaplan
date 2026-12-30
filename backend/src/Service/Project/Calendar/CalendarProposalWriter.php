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
use App\Service\Project\Item\ProjectItemQuestions;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectPrivacy;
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
 * An event counts only when it is newer than what the date holds, so an old
 * invitation that arrives late changes nothing. The date holds a version by
 * a yes, or while it is a proposal itself; one that is only asked or was
 * refused is kept apart ({@see CalendarVersions}).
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
        private ProjectPrivacy $privacy,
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
        $older = false;
        $this->em->wrapInTransaction(function () use ($project, $projectId, $userId, $fileId, $groups, $mailId, $zone, $locale, $room, $plan, &$changes, &$complete, &$older): void {
            // Everything it may touch is locked before anything else is read.
            $place = $this->privacy->ofFile($this->privacy->hold($project), $fileId, $userId);
            $held = $this->items->lockDatesOfEvents($projectId, $place->readerId, self::uids($groups, true), self::uids($groups, false), self::starts($groups));
            $this->items->lockChildren($projectId, array_map(static fn (ProjectItem $item): int => (int) $item->getId(), $held));
            $matches = new CalendarItemMatches($held, $mailId);
            $write = new CalendarWriting($projectId, $userId, $fileId, $zone, $locale, $room, $matches, $plan, new CalendarVersions($this->versions->of($held)), $place);
            foreach ($groups as $group) {
                foreach ($plan->of($group, $matches->of($group)) as $proposal) {
                    if (null !== $proposal->item && !$place->mayChange($proposal->item)) {
                        // The project has the date already, for everybody: a private file says nothing about it.
                        continue;
                    }
                    if (null !== $proposal->item && !$write->versions->isNews($proposal->event, $proposal->item)) {
                        $older = $older || $this->isLeftOutAsOlder($proposal->event, $proposal->item, $write);
                        continue;
                    }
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

        return new CalendarProposalResult($changes, $complete, $older);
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
            if (!$write->place->mayChange($item)) {
                return null;
            }
            if (null !== $item->getSourceUid()) {
                // Another calendar has the same date.
                return null;
            }
            if (ProjectItem::STATE_DROPPED === $item->getState()) {
                // It stays turned down until the event changes.
                $item->bindSourceEvent($event->asSource());
                $item->refuseSourceVersion($event->seenAs());

                return null;
            }
        }

        return $event->cancelled ? $this->cancel($event, $item, $write) : $this->change($proposal, $item, $write);
    }

    /** Whether the date holds a later version than an event that says something else. */
    private function isLeftOutAsOlder(CalendarEvent $event, ProjectItem $item, CalendarWriting $write): bool
    {
        return ProjectItem::STATE_DROPPED !== $item->getState()
            && $write->versions->isOlder($event, $item)
            && ($event->cancelled || [] !== self::saysDifferently($event, $item, $write));
    }

    /** @return array<string, mixed> the fields the event would change */
    private static function saysDifferently(CalendarEvent $event, ProjectItem $item, CalendarWriting $write): array
    {
        return CalendarEventDiff::of($event, '' === $event->words->title ? $item->getTitle() : $event->words->title, $item, $write->zone);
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
        $item->setVisibility($write->place->visibility);
        $item->holdSourceEvent($event->asSource());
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
        if (ProjectItem::STATE_DROPPED === $item->getState() || $write->plan->isOver($item)) {
            return null;
        }
        if (ProjectItem::STATE_PROPOSED !== $item->getState()) {
            return $this->suggest($event, ['state' => ProjectItem::STATE_DROPPED], $item, $write);
        }
        // Nobody is asked, so the proposal does not hold that version: the event comes back when it changes again.
        $before = ProjectItemSnapshot::of($item);
        $item->setState(ProjectItem::STATE_DROPPED);
        $this->service->log(new ProjectItemChange($item, ProjectItemLog::ACTION_DROPPED, $before, $item->getStartAt(), ProjectBoardStage::TO_CONFIRM), $write->userId, $write->zone);
        $write->room->free();

        return self::done(ProjectBoardWriter::UPDATED, $item);
    }

    /** @return array{action: string, stage: int, item: string, kind: string}|false|null */
    private function change(CalendarProposal $proposal, ProjectItem $item, CalendarWriting $write): array|false|null
    {
        $event = $proposal->event;
        $fields = self::saysDifferently($event, $item, $write);
        $dropped = ProjectItem::STATE_DROPPED === $item->getState();
        if ([] === $fields) {
            // A number alone is no news: the date keeps its version, its organizer and the file it came from.
            $item->bindSourceEvent($event->asSource());
            $asked = ProjectItemQuestions::of($item);
            $left = array_values(array_filter($asked, static fn (array $question): bool => strcmp(ProjectItemQuestions::versionOf($question), $event->seenAs()) >= 0));
            if ($left !== $asked) {
                // The event is back to what the date says: what an earlier version asked is answered.
                ProjectItemQuestions::put($item, $left);
            }

            return null;
        }
        if ($event->span->over && ($dropped || $write->plan->isOver($item))) {
            return null;
        }
        if (\in_array($item->getState(), [ProjectItem::STATE_OPEN, ProjectItem::STATE_DONE], true)) {
            return $this->suggest($event, $fields, $item, $write);
        }
        if ($dropped && !$write->room->takes()) {
            return false;
        }
        $read = $this->tried([...$fields, 'detail' => $this->text->detail($event, $proposal->replaces, $write->zone, $write->locale)], $item, $write->zone);
        $before = ProjectItemSnapshot::of($item);
        $item->holdSourceEvent($event->asSource());
        if ($item->getSourceUid() === $event->uidHash() && ProjectItem::SOURCE_FILE === $item->getSourceKind()) {
            // One that went out under its own id and has another event behind it goes on by that one.
            $item->setSourceId($write->fileId);
        }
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
     * Keeps a change on a confirmed date until the person decides, with its
     * version: the date takes it with a yes and remembers it with a no. One
     * that waits already is not pushed away ({@see ProjectItemQuestions}).
     *
     * @param array<string, mixed> $fields
     *
     * @return array{action: string, stage: int, item: string, kind: string}|null
     */
    private function suggest(CalendarEvent $event, array $fields, ProjectItem $item, CalendarWriting $write): ?array
    {
        $this->tried($fields, $item, $write->zone);
        $item->bindSourceEvent($event->asSource());
        $question = ['fields' => $fields, 'stage' => ProjectBoardStage::TO_CONFIRM, 'messageId' => 0, 'fileId' => $write->fileId, 'event' => $event->asSource()->toArray()];
        $waiting = ProjectItemQuestions::of($item);
        foreach ($waiting as $i => $other) {
            if ($fields !== $other['fields']) {
                continue;
            }
            if (strcmp($event->seenAs(), ProjectItemQuestions::versionOf($other)) < 0) {
                // The same question with a lower version: a yes to it must not hold the higher one, which nobody has to have sent.
                ProjectItemQuestions::put($item, array_replace($waiting, [$i => $question]));
            }

            return null;
        }
        $before = ProjectItemSnapshot::of($item);
        ProjectItemQuestions::put($item, [...$waiting, $question]);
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
