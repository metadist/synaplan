<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Prompt\PromptCatalog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\Sharing\ProjectLive;
use App\Service\Project\Sharing\ProjectPrivacy;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads one part of a file for the board: one call of the person's model,
 * against what the board holds at that moment, so a later part does not
 * repeat what an earlier one proposed. An answer that was cut off is not
 * used: the part is read again in halves.
 */
final readonly class ProjectBoardFilePart
{
    public const TOPIC = 'tools:project_extract_file';

    /** A part this short is not split again. */
    private const SPLIT_CHARS = 2000;

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectZone $zone,
        private ProjectBoardCall $call,
        private ProjectBoardFileSections $sections,
        private ProjectBoardFileWriter $writer,
        private ProjectLive $live,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ProjectPrivacy $privacy,
    ) {
    }

    /**
     * @return bool false when the model gave no answer
     */
    public function read(Project $project, User $user, File $file, string $text, int $part, int $parts): bool
    {
        $projectId = (int) $project->getId();
        $userId = (int) $user->getId();
        $readerId = $this->privacy->ofFile($project, (int) $file->getId(), $userId)->readerId;
        $listed = $this->items->latestVisible($projectId, $readerId, [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED, ProjectItem::STATE_DONE], ProjectBoardPrompt::ITEMS);
        $turnedDown = $this->items->latestVisible($projectId, $readerId, [ProjectItem::STATE_DROPPED], ProjectBoardPrompt::TURNED_DOWN);
        $zone = $this->zone->of($project);

        $prompt = ProjectBoardFilePrompt::build($project->getName(), $this->clock->now(), $zone, $listed, $turnedDown, $file->getFileName(), $text, $part, $parts);
        $reply = $this->call->ask($user, self::instruction(), $prompt, [] !== $turnedDown);
        if (null === $reply) {
            return false;
        }
        if (!ProjectBoardReply::isWhole($reply)) {
            return $this->readInHalves($project, $user, $file, $text, $part, $parts);
        }

        $changes = $this->writer->propose($project, $userId, (int) $file->getId(), ProjectBoardReply::parse($reply), \count($turnedDown), $zone);
        $this->live->wrote($project, $userId, null, $changes);

        return true;
    }

    /**
     * Whether the board can take another item.
     *
     * @phpstan-impure
     */
    public function hasRoom(Project $project): bool
    {
        return $this->writer->hasRoom((int) $project->getId());
    }

    private function readInHalves(Project $project, User $user, File $file, string $text, int $part, int $parts): bool
    {
        $halves = mb_strlen($text) > self::SPLIT_CHARS ? $this->sections->halves($text) : [];
        if (\count($halves) < 2) {
            $this->logger->warning('ProjectBoardFilePart: a part of a file gave no usable answer and was left out', ['file' => $file->getId(), 'part' => $part]);

            return true;
        }
        foreach ($halves as $half) {
            if (!$this->read($project, $user, $file, $half, $part, max(2, $parts))) {
                return false;
            }
        }

        return true;
    }

    public static function instruction(): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if (self::TOPIC === $entry['topic']) {
                return $entry['prompt'];
            }
        }

        throw new \LogicException('The prompt catalog has no '.self::TOPIC.' entry.');
    }
}
