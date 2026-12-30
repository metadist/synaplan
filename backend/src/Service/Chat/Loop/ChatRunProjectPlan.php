<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Repository\RunRepository;
use App\Service\Project\Board\ProjectBoardExchange;
use App\Service\Project\Board\ProjectPlanWriter;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectLive;

/**
 * A run writes a plan into the board of its chat's project
 * (`project_plan`): the first plan of a new project, and "make a plan
 * for …". It is the run's only board tool; everything else the board
 * learns, it reads from the conversation after the answer.
 *
 * Offered only in a chat of a project whose owner has the board. The
 * model never names the project: it is the one the chat is in, read from
 * the chat as stored. The steps are written at once and logged under the
 * run's answer, so the person sees "Added … Undo" under it
 * ({@see ProjectPlanWriter}).
 */
final readonly class ChatRunProjectPlan
{
    public const NAME = 'project_plan';

    public const NOT_AVAILABLE = 'This chat has no project board. Nothing was added.';
    public const NO_STEPS = 'Pass the steps of the plan in "steps": 1 or more items of {kind, title, day, time, detail, amount}. Nothing was added.';
    public const NOTHING_NEW = 'Nothing was added.';
    public const TELL = 'The person sees these under your answer and on the project page, and can take them back there with "Undo". '
        .'Say in two or three sentences what the plan covers and what comes first. Do not list every step again, and do not say that you cannot add things to the project.';

    public function __construct(
        private ProjectsAccess $access,
        private ProjectChatScope $projects,
        private ProjectBoardExchange $exchange,
        private ProjectZone $zone,
        private RunRepository $runs,
        private ProjectPlanWriter $writer,
        private ProjectLive $live,
    ) {
    }

    public function offered(ChatRunScope $scope): bool
    {
        return null !== $scope->project && null !== $scope->chat && !$scope->isIncognito() && $scope->project->isOwnOf((int) $scope->user->getId()) && $this->access->allowsBoardOwner((int) $scope->user->getId());
    }

    /** @return array<string, mixed> */
    public function declaration(): array
    {
        return ChatLoopTools::fn(
            self::NAME,
            'Write a plan onto the board of this chat\'s project: the tasks in the order to do them, and the dates that are already fixed. '
            .'Use it when the person asks you to plan something ("make a plan for ..."), and at the start of a project: there is no <project_board> block above yet and the person says what they want to get done or what lies ahead of them ("We are renovating the bathroom"), even when they ask for nothing. Then the plan is your answer: do not offer one in words, and put no question into your text. '
            .'Do not use it for a single task or date the person mentions: the board picks those up from the conversation by itself. '
            .'When they said enough to plan, write the plan at once and ask nothing. Otherwise ask first with ask_user, once: as few questions as the plan needs, four at most, and only what you cannot plan without and the person has not said, usually by when and with which budget. '
            .'What the person leaves to you on that card, decide yourself and add it as a decision. '
            .'Write every title in the language the person writes in, also where a place or a name in it comes from another language. A date is only what the person named as fixed, an appointment or a deadline: what you schedule yourself is a task, with the day to do it by. Give a day only where the person named one or it follows from what they said; never invent a time of day.',
            [
                'steps' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ProjectPlanWriter::KINDS, 'description' => 'task: something to do. date: an appointment or a deadline the person named, on its day, once. decision: something that is settled, such as a choice the person made on the card or an assumption the plan rests on. cost: the budget or a price the person named.'],
                            'title' => ['type' => 'string', 'description' => 'A few words that say what it is, e.g. "Get three offers for the worktop".'],
                            'day' => ['type' => 'string', 'description' => 'YYYY-MM-DD: when a task is due or a date takes place. Required for a date; leave it out for a task without a day.'],
                            'time' => ['type' => 'string', 'description' => 'HH:MM in 24 hours, only when the person named a time of day.'],
                            'detail' => ['type' => 'string', 'description' => 'One sentence more, when the title needs it.'],
                            'amount' => ['type' => 'number', 'description' => 'For a cost: the amount as a number, without a currency sign.'],
                        ],
                        'required' => ['kind', 'title'],
                    ],
                ],
            ],
            ['steps'],
        );
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, array $args): ChatToolResult
    {
        $userId = (int) $scope->user->getId();
        $project = $this->offered($scope) ? $this->projects->projectOf($scope->chat) : null;
        $exchange = $project instanceof Project ? $this->exchange->asking($scope->chatId(), $userId, $state->runId) : null;
        if (!$project instanceof Project || null === $exchange) {
            return ChatToolResult::failed(self::NOT_AVAILABLE);
        }
        $steps = $args['steps'] ?? null;
        if (!\is_array($steps) || [] === $steps) {
            return ChatToolResult::failed(self::NO_STEPS);
        }

        $question = $exchange['question'];
        // Where the run's answer will stand: the line under it and its "Undo" find the plan there.
        $answerId = (int) ($exchange['reply'] ?? $question)->getId();
        $written = $this->writer->write(
            $project,
            $userId,
            (int) $question->getId(),
            $answerId,
            $this->runs->findOneForUser($state->runId, $userId)?->getId(),
            array_values($steps),
            $this->zone->of($project, $question->getMeta(ProjectZone::TURN_META)),
        );
        $this->live->wrote($project, $userId, $answerId, $written['changes']);

        return self::result($written['changes'], $written['skipped'])->named('Plan for the project', 'skill');
    }

    /**
     * @param list<array{action: string, stage: int, item: string, kind: string}> $changes
     * @param list<string>                                                        $skipped
     */
    private static function result(array $changes, array $skipped): ChatToolResult
    {
        $left = [] === $skipped ? '' : "\nNot added:\n- ".implode("\n- ", $skipped);
        if ([] === $changes) {
            return ChatToolResult::failed(self::NOTHING_NEW.$left);
        }
        $counts = array_count_values(array_column($changes, 'kind'));
        $parts = [];
        foreach ([ProjectItem::KIND_TASK => 'task', ProjectItem::KIND_DATE => 'date', ProjectItem::KIND_DECISION => 'decision', ProjectItem::KIND_COST => 'cost'] as $kind => $word) {
            $count = $counts[$kind] ?? 0;
            if ($count > 0) {
                $parts[] = $count.' '.$word.(1 === $count ? '' : 's');
            }
        }

        return ChatToolResult::text('Added to the project: '.implode(', ', $parts).'. '.self::TELL.$left);
    }
}
