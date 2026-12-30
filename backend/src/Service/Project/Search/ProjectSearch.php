<?php

declare(strict_types=1);

namespace App\Service\Project\Search;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectChatSearchRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectFileSight;

/**
 * The search field of a project: what was said in its chats, its tasks,
 * dates, costs, decisions and notes, and the names of its files. Items are
 * found only where the board is on for the person, and only the ones they
 * may see.
 */
final readonly class ProjectSearch
{
    public const PAGE = 20;

    private const PASSAGE_CHARS = 180;
    private const PASSAGE_LEAD = 50;

    public function __construct(
        private ProjectChatFinder $finder,
        private ProjectChatSearchRepository $chats,
        private ProjectItemRepository $items,
        private FolderFileQuery $files,
        private ProjectsAccess $access,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * @param int $offset where the page of messages starts; everything else comes with the first page
     *
     * @return array<string, mixed>
     */
    public function search(Project $project, User $viewer, string $query, int $offset = 0): array
    {
        $projectId = (int) $project->getId();
        $viewerId = (int) $viewer->getId();
        $words = ProjectSearchWords::of($query);
        $found = $this->finder->find($projectId, $viewerId, $words, $offset, self::PAGE);
        $first = 0 === $offset && [] !== $words;

        return [
            'chats' => $first ? $this->chats($projectId, $viewerId, $words) : [],
            'messages' => array_map(static fn (array $hit): array => [
                'id' => (int) $hit['message']->getId(),
                'chatId' => (int) $hit['message']->getChatId(),
                'chatTitle' => $hit['message']->getChat()?->getTitle(),
                'from' => self::from($hit['message'], $viewerId),
                'at' => $hit['message']->getUnixTimestamp() > 0 ? date(\DateTimeInterface::ATOM, $hit['message']->getUnixTimestamp()) : null,
                'passage' => ProjectSearchText::passage(ProjectSearchText::withoutMarkdown($hit['text']), $found->words, self::PASSAGE_CHARS, self::PASSAGE_LEAD),
            ], $found->hits),
            'next' => $found->next,
            'items' => $first && $this->access->allowsBoardOwner($project->getUserId()) ? $this->items($projectId, $viewerId, $words) : [],
            'files' => $first ? $this->files($project, $viewerId, $words) : [],
        ];
    }

    /** Who wrote it, seen by the person who searches. */
    private static function from(Message $message, int $viewerId): string
    {
        if ('IN' !== $message->getDirection()) {
            return 'assistant';
        }

        return $message->authorId() === $viewerId ? 'me' : 'member';
    }

    /**
     * @param list<string> $words
     *
     * @return list<array<string, mixed>>
     */
    private function chats(int $projectId, int $viewerId, array $words): array
    {
        $chats = $this->chats->chats($projectId, $viewerId);

        return array_map(static fn (int $key): array => [
            'id' => (int) $chats[$key]->getId(),
            'title' => ProjectSearchText::whole((string) $chats[$key]->getTitle(), $words),
        ], ProjectSearchRank::best(array_map(static fn (Chat $chat): string => (string) $chat->getTitle(), $chats), $words));
    }

    /**
     * @param list<string> $words
     *
     * @return list<array<string, mixed>>
     */
    private function items(int $projectId, int $viewerId, array $words): array
    {
        $items = $this->items->listVisible($projectId, $viewerId, null, null, false);
        $texts = array_map(static fn (ProjectItem $item): string => $item->getTitle()."\n".self::more($item), $items);

        return array_map(static function (int $key) use ($items, $words): array {
            $item = $items[$key];
            $more = self::more($item);

            return [
                'id' => $item->getUuid(),
                'kind' => $item->getKind(),
                'state' => $item->getState(),
                'title' => ProjectSearchText::whole($item->getTitle(), $words),
                'detail' => [] === ProjectSearchText::found($more, $words) ? null : ProjectSearchText::passage($more, $words, self::PASSAGE_CHARS, self::PASSAGE_LEAD),
            ];
        }, ProjectSearchRank::best($texts, $words));
    }

    /** What an item says beside its title. */
    private static function more(ProjectItem $item): string
    {
        return implode("\n", array_filter([$item->getDetail(), $item->getPlace(), $item->getContact()]));
    }

    /**
     * @param list<string> $words
     *
     * @return list<array<string, mixed>>
     */
    private function files(Project $project, int $viewerId, array $words): array
    {
        $names = $this->files->names($project->getUserId(), $project->getGroupKey(), $this->sight->of($project, $viewerId));

        return array_map(static fn (int $id): array => [
            'id' => $id,
            'name' => ProjectSearchText::whole($names[$id], $words),
        ], ProjectSearchRank::best($names, $words));
    }
}
