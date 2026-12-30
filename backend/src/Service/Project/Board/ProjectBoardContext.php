<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Prompt\PromptCatalog;
use App\Repository\ProjectItemRepository;
use App\Service\Context\TokenEstimator;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectCurrency;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use Psr\Clock\ClockInterface;

/**
 * What a turn of a project chat is told about the project's board. It is
 * read from the board at the start of the turn, never from a chat, so a
 * new chat knows an item another chat wrote a moment ago (§0 #115, G23).
 *
 * Only confirmed items are shown: a proposal is never handed to the model
 * as a fact (`05` §3). Notes get their own budget and are not part of it.
 * An item of a private chat is shown to its author only.
 */
final readonly class ProjectBoardContext
{
    public const TOPIC = 'tools:project_board';

    public function __construct(
        private ProjectsAccess $access,
        private ProjectsConfig $config,
        private ProjectItemRepository $items,
        private ProjectZone $zone,
        private ClockInterface $clock,
        private TokenEstimator $estimator,
        private ProjectCurrency $currency,
    ) {
    }

    /**
     * The block for a turn of `$viewerId` in `$project`; empty when the
     * board is off in the project or holds nothing confirmed.
     *
     * @param string|null $screen the zone of the screen the turn came from, so the answer names the time the board stores
     */
    public function block(Project $project, int $viewerId, ?string $screen = null): string
    {
        if (!$this->access->allowsBoardOwner($project->getUserId())) {
            return '';
        }
        $projectId = (int) $project->getId();
        $limit = $this->config->boardItemsInPrompt();
        $items = $this->items->confirmedForAnswer($projectId, $viewerId, $limit);
        if ([] === $items) {
            return '';
        }
        $total = \count($items) < $limit ? \count($items) : $this->items->countConfirmedForAnswer($projectId, $viewerId);

        return ProjectBoardBlock::render(self::intro(), $this->clock->now(), $this->zone->of($project, $screen), $items, $total, $this->config->boardPromptMaxTokens(), $this->estimator, $this->currency->of($project));
    }

    public static function intro(): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if (self::TOPIC === $entry['topic']) {
                return $entry['prompt'];
            }
        }

        throw new \LogicException('The prompt catalog has no '.self::TOPIC.' entry.');
    }
}
