<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;

/**
 * The tools an incognito run may use: reading the web, the session's own
 * files, and making files that stay as ephemeral as the session.
 *
 * An incognito chat reads but stores nothing (confirmed 2026-12-17): while
 * "Use saved memories and knowledge" is on, a run also searches the
 * person's knowledge and their connected mailbox ({@see READS_SAVED}).
 *
 * Left out is everything that writes for the person or reads what they
 * stored beyond that: sending mail, calendar, links, folders, Notion, platforms,
 * earlier chats, project sources, and their own HTTP and MCP tools. A run
 * that names one of them anyway gets "not available". An incognito plan off
 * the loop runs the same work under the same switch
 * ({@see \App\Service\Multitask\Execution\IncognitoPlanSteps}).
 *
 * A guest's run gets the same set without running code: every guest shares
 * one account, so whatever the account holds is not one guest's
 * ({@see ChatRunScope::isGuest()}), and a script would run in that
 * account's name ({@see ChatRunSendGate::NOT_AS_GUEST}).
 *
 * A run in a chat several people write in gets the same set, and searches
 * what belongs to the chat: its messages and the files of its project. No
 * app is connected there, and nothing of the person who asks is read.
 */
final class ChatRunIncognitoTools
{
    public const NAMES = [
        WebSearchTool::NAME,
        WebFetchTool::NAME,
        ChatRunFileTools::LIST_FILES,
        ChatRunFileTools::READ_DOCUMENT,
        ChatRunFileTools::ANALYZE_IMAGE,
        ChatRunFileTools::QUERY_TABLE,
        ChatRunDocuments::NAME,
        ChatRunDocumentEdits::NAME,
        ChatRunPdfs::EXPORT,
        ChatRunPdfs::COMBINE,
        ...ChatRunMedia::NAMES,
        ChatRunCode::NAME,
    ];

    /**
     * Reads of what the person saved, which keep nothing: an incognito run
     * uses them only while "Use saved memories and knowledge" is on, and a
     * guest's run never ({@see ChatRunScope::readsSaved()}).
     */
    public const READS_SAVED = [KnowledgeSearchTool::NAME, ChatRunMailSearch::NAME];

    /** A script runs in the account's name; the account every guest shares runs none. */
    private const NOT_FOR_GUESTS = [ChatRunCode::NAME];

    /**
     * Whether "Use saved memories and knowledge" is on for a turn: the person
     * turned off neither. Either flag alone keeps the reads off. The loop and
     * an incognito plan off it ask the same.
     *
     * @param array<string, mixed> $options the turn's options
     */
    public static function savedContextOn(array $options): bool
    {
        return empty($options['disable_knowledge']) && empty($options['disable_memories']);
    }

    public static function allows(ChatRunScope $scope, string $name): bool
    {
        if (!$scope->isAccountFree()) {
            return true;
        }
        if ($scope->shared && ChatRunConversationSearch::NAME === $name) {
            return true;
        }
        if ($scope->shared && KnowledgeSearchTool::NAME === $name) {
            return null !== $scope->project;
        }
        if (\in_array($name, self::READS_SAVED, true)) {
            return $scope->readsSaved();
        }

        return \in_array($name, self::NAMES, true) && !($scope->isGuest() && \in_array($name, self::NOT_FOR_GUESTS, true));
    }

    /**
     * @param list<array<string, mixed>> $declarations
     *
     * @return list<array<string, mixed>>
     */
    public static function filter(ChatRunScope $scope, array $declarations): array
    {
        if (!$scope->isAccountFree()) {
            return $declarations;
        }

        return array_values(array_filter(
            $declarations,
            static fn (array $d): bool => \is_array($d['function'] ?? null) && \is_string($d['function']['name'] ?? null) && self::allows($scope, $d['function']['name']),
        ));
    }
}
