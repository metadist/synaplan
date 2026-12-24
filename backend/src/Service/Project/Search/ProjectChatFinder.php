<?php

declare(strict_types=1);

namespace App\Service\Project\Search;

use App\Entity\Message;
use App\Repository\ProjectChatSearchRepository;
use App\Service\Message\AiResponseSanitizer;

/**
 * Finds messages in the chats of a project, for the search field of the page
 * and for the lookup an answer makes. Which chats a person may search is the
 * repository's rule.
 */
final readonly class ProjectChatFinder
{
    public function __construct(private ProjectChatSearchRepository $messages)
    {
    }

    /**
     * @param list<string> $words
     * @param list<int>    $except
     */
    public function find(int $projectId, int $viewerId, array $words, int $offset, int $limit, array $except = [], bool $sharedOnly = false): ProjectChatHits
    {
        if ([] === $words) {
            return new ProjectChatHits([], [], null);
        }
        $counted = $this->messages->wordCounts($projectId, $viewerId, $words, $except, $sharedOnly);
        $weights = ProjectSearchRank::weights($words, $counted['found'], $counted['messages']);
        if ([] === $weights) {
            return new ProjectChatHits([], [], null);
        }
        $occurring = array_map(strval(...), array_keys($weights));

        $hits = [];
        $next = $offset;
        while (\count($hits) < $limit) {
            $wanted = $limit - \count($hits);
            $page = $this->messages->best($projectId, $viewerId, $weights, $next, $wanted + 1, $except, $sharedOnly);
            foreach (\array_slice($page, 0, $wanted) as $message) {
                $text = self::visible($message);
                // The word stands only in what the answer thought, which nobody was told.
                if ($text === $message->getText() || [] !== ProjectSearchText::found($text, $occurring)) {
                    $hits[] = ['message' => $message, 'text' => $text];
                }
            }
            if (\count($page) <= $wanted) {
                return new ProjectChatHits($hits, $occurring, null);
            }
            $next += $wanted;
        }

        return new ProjectChatHits($hits, $occurring, $next);
    }

    /** An answer as it was shown, without the reasoning stored with it. */
    public static function visible(Message $message): string
    {
        return AiResponseSanitizer::transcriptText($message->getText(), $message->getDirection(), $message->getProviderIndex());
    }
}
