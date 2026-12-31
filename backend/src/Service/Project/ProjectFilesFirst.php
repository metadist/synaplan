<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Service\Message\SlashCommandParser;
use App\Service\Message\WebSearchTopicPolicy;

/**
 * A chat in a project answers from the project's files before the web.
 *
 * The files hold names, sums and plans that are nobody else's business. A
 * search phrase or a page address that a model writes from them would carry
 * them to a search engine or a foreign server. So in a project chat the web is
 * reached only when the person asked for it for this message: the chat toggle,
 * `/search`, or the request in words.
 *
 * A planned turn applies it in its runners, a chat run at each web call
 * ({@see \App\Service\Chat\Loop\ChatRunFilesFirst}).
 */
final class ProjectFilesFirst
{
    /** Decision-log and result reason. */
    public const REASON = 'project_files_first';

    /** Result metadata key of a step that was held back. */
    public const META_HELD_BACK = 'held_back';

    /** What the planner is told, because its rules name the search by word. */
    public const PLANNER_NOTE = "## This chat belongs to a project\nThe person did not ask for the web in this message. Do not plan `web_search`, whatever a rule above says, and plan `url_fetch` only for an address written in the message. Plan the answer from the project's files. When the answer needs facts from outside, say in the reply that web search can be turned on for a message.";

    /** What a held-back search step hands to the steps after it. */
    public const NO_SEARCH = 'No web search was run. This chat belongs to a project and answers from the project\'s files. Answer from the files and say that web search can be turned on for a message when outside facts are needed.';

    /** What a held-back page read hands to the steps after it. */
    public const NO_PAGE = 'No web page was opened. This chat belongs to a project and only opens a page whose address the person wrote in the message. Answer from the project\'s files.';

    /**
     * True when this turn is a project chat and the person did not ask for the web.
     *
     * @param array<string, mixed> $options        the turn's options
     * @param array<string, mixed> $classification the sorter's result
     * @param string|null          $messageText    the person's message, when the caller reads requests in words
     */
    public static function holds(array $options, array $classification = [], ?string $messageText = null): bool
    {
        return self::inProject($options) && !self::asked($options, $classification, $messageText);
    }

    /**
     * True when the person asked for the web for this message: the chat
     * toggle (`web_search`), `/search` (`force_web_search`, or still in the
     * text), or the request in words. Every path asks here, in a project
     * chat and outside one.
     *
     * @param array<string, mixed> $options        the turn's options
     * @param array<string, mixed> $classification the sorter's result
     * @param string|null          $messageText    the person's message, when the caller reads requests in words
     */
    public static function asked(array $options, array $classification = [], ?string $messageText = null): bool
    {
        return self::requested($options, $classification)
            || self::commands($messageText)
            || WebSearchTopicPolicy::isExplicitSearchRequest($messageText);
    }

    /**
     * The person's own address for each address a plan or a model asks for:
     * what is opened is written as the person wrote it, so nothing of
     * another spelling of it reaches the server. An address the person did
     * not write is left out, so there are never more than were asked for.
     *
     * Slashes at the end do not make another page. Everything else must be
     * the same: a parameter, a fragment or another case is another address.
     *
     * @param list<string> $asked   the addresses a plan or a model asks for
     * @param list<string> $written the addresses read out of the person's message
     *
     * @return list<string>
     */
    public static function named(array $asked, array $written): array
    {
        $named = [];
        foreach ($asked as $url) {
            $page = \in_array($url, $written, true)
                ? $url
                : array_find($written, static fn (string $own): bool => rtrim($own, '/') === rtrim($url, '/'));
            if (null !== $page) {
                $named[] = $page;
            }
        }

        return array_values(array_unique($named));
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function inProject(array $options): bool
    {
        return true === ($options[ProjectTurnContext::TURN_OPTION] ?? false);
    }

    /** `/search` still stands in the text of a turn that skips the classifier: the same question again with a chosen model. */
    private static function commands(?string $messageText): bool
    {
        $command = (new SlashCommandParser())->parse((string) $messageText);

        return 'search' === $command?->name && !$command->isBare();
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    private static function requested(array $options, array $classification): bool
    {
        return !empty($options['web_search'])
            || !empty($options['force_web_search'])
            || !empty($classification['force_web_search']);
    }
}
