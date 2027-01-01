<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Gate G24: every class that touches the person's own memory, feedback
 * examples, message digests or the "other chat" tail is accounted for.
 *
 * A class is either behind the project wall (it asks
 * {@see \App\Service\Project\ProjectMemoryWall}, or the class named next to
 * it does before it is reached) or it never handles a chat turn of a web
 * chat, and says why. A new class that imports one of the stores and is on
 * neither list fails this test, so a new path cannot read or write personal
 * memory from a project chat unnoticed.
 */
final class ProjectMemoryReadersTest extends TestCase
{
    /** The stores of a person: importing one of these makes a class a reader or writer. */
    private const STORES = [
        'App\Service\Memory\UserMemoryService',
        'App\Service\Memory\MemoryExtractionService',
        'App\Service\Memory\MemoryExtractionDispatcher',
        'App\Service\Memory\PendingMemoryExtraction',
        'App\Service\Memory\ChatMemoryContextLoader',
        'App\Service\Digest\DigestSearchService',
        'App\Service\Digest\MessageDigestRunner',
        'App\Service\Digest\MessageDigestService',
        'App\Service\Digest\LongTermMemoryService',
        'App\Service\Digest\MessageDigestMaintenance',
        'App\Service\Feedback\FeedbackExampleService',
        'App\Service\Feedback\FeedbackContradictionService',
        'App\Repository\OtherChatTailRepository',
        'App\Repository\MessageDigestRepository',
        'App\Message\ExtractMemoriesCommand',
        'App\Message\DigestOtherChatsCommand',
        'App\Repository\UserMemoryRepository',
        'App\Entity\UserMemory',
    ];

    /** Reading or writing the person's memories or digests in the vector store directly. */
    private const VECTOR_STORE_CALLS = '/->(?:upsertMemory|getMemory|searchMemories|scrollMemories|upsertDigest|searchDigests|scrollDigests)\(/';

    /** What a guard file must mention to count as asking the wall. */
    private const WALL_TOKENS = ['ProjectMemoryWall', 'MessageMeta::KEY_PROJECT', 'FeedbackMessageGate'];

    /**
     * Behind the wall: file => the file that asks the wall for it.
     *
     * @var array<string, string>
     */
    private const ASKS_THE_WALL = [
        // Read path of a turn: memories, feedback, digests and the tail.
        'src/Service/Memory/ChatMemoryContextLoader.php' => 'src/Service/Memory/ChatMemoryContextLoader.php',
        'src/Service/Message/Chat/ChatTurnContextLoader.php' => 'src/Service/Memory/ChatMemoryContextLoader.php',
        'src/Service/Digest/DigestSearchService.php' => 'src/Service/Digest/DigestSearchService.php',
        'src/Repository/OtherChatTailRepository.php' => 'src/Repository/OtherChatTailRepository.php',
        // Badge reload: digests hold no project message; a message without one resolves under the tail's rules.
        'src/Service/Digest/MessageReferenceLookup.php' => 'src/Repository/OtherChatTailRepository.php',
        // Write path of a turn: every extraction is built in one place and checked again by the worker.
        'src/Service/Memory/PendingMemoryExtraction.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Service/Message/Handler/ChatHandler.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Service/Message/Chat/ChatSystemPromptAssembler.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Service/Message/Handler/Media/MediaTurnMemory.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Service/Memory/MemoryExtractionDispatcher.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Service/Chat/Stream/StreamTurnFinisher.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Service/Chat/Loop/ChatRunMemory.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/Message/ExtractMemoriesCommand.php' => 'src/Service/Memory/PendingMemoryExtraction.php',
        'src/MessageHandler/ExtractMemoriesCommandHandler.php' => 'src/MessageHandler/ExtractMemoriesCommandHandler.php',
        'src/Service/Memory/MemoryExtractionService.php' => 'src/MessageHandler/ExtractMemoriesCommandHandler.php',
        // Digests: the candidates of every run come from one query that leaves project messages out.
        'src/Service/Digest/MessageDigestRunner.php' => 'src/Repository/MessageRepository.php',
        'src/Service/Digest/MessageDigestService.php' => 'src/Repository/MessageRepository.php',
        'src/Message/DigestOtherChatsCommand.php' => 'src/Repository/MessageRepository.php',
        'src/MessageHandler/DigestOtherChatsCommandHandler.php' => 'src/Repository/MessageRepository.php',
        'src/Service/Chat/ConversationSummaryRefreshDispatcher.php' => 'src/Repository/MessageRepository.php',
        'src/Command/DigestRunCommand.php' => 'src/Repository/MessageRepository.php',
        'src/Command/DigestBackfillCommand.php' => 'src/Repository/MessageRepository.php',
        // Answers written from a deleted memory: looked up for the hits and the tail of the digest search only.
        'src/Service/Digest/GoneMemoryQuotes.php' => 'src/Service/Digest/DigestSearchService.php',
        // Citations of an answer: asks the wall before it looks whether a cited memory exists.
        'src/Service/Memory/MemoryCitationFilter.php' => 'src/Service/Memory/MemoryCitationFilter.php',
        // Feedback on a message.
        'src/Controller/FeedbackController.php' => 'src/Service/Feedback/FeedbackMessageGate.php',
    ];

    /**
     * Never part of a web chat turn: file => why.
     *
     * @var array<string, string>
     */
    private const NEVER_SEES_A_PROJECT_CHAT = [
        'src/AI/Messages/MessagesContextInjector.php' => 'API gateway (/v1/messages): the caller sends the conversation, there is no chat row',
        'src/Service/Office/Assistant/EditorKnowledge.php' => 'API gateway (/v1/chat/completions) for the sidebar of the office editor: the person asks beside their own file, there is no chat row, and each change of the document needs their approval',
        'src/Mcp/McpServerFactory.php' => 'Synaplan MCP server: an outside client acts on the account, there is no chat',
        'src/Service/Tool/Execution/MemoryAddExecutor.php' => 'memory_add is offered on the MCP server only; a chat run offers builtin, custom and MCP-client tools',
        'src/Controller/UserMemoryController.php' => 'the person manages their own memories on the memory page',
        'src/Controller/MessageDigestController.php' => 'the person lists and deletes their own digests; project messages are never digested',
        'src/Service/Digest/LongTermMemoryService.php' => 'lists, exports and deletes stored digests; project messages are never digested',
        'src/Service/Digest/MessageDigestMaintenance.php' => 'deactivates and reindexes stored digests; writes no new content',
        'src/Service/Digest/MessageReferenceResolver.php' => 'turns [Message:ID] tags into digest titles; a project turn is given no digest to cite',
        'src/Controller/WidgetController.php' => 'widget chats cannot join a project (web chats only)',
        'src/Service/Telegram/TelegramCallbackService.php' => 'Telegram chats cannot join a project (web chats only)',
        'src/Service/Telegram/TelegramConversation.php' => 'Telegram chats cannot join a project (web chats only)',
        'src/Service/Message/ExternalReplyReferences.php' => 'replies on outside channels (mail, messengers), which cannot join a project',
        'src/Service/Feedback/FeedbackExampleService.php' => 'stores what FeedbackController hands it after FeedbackMessageGate; the Telegram caller is not a web chat',
        'src/Service/Feedback/FeedbackConstants.php' => 'constants only',
        'src/Service/Feedback/FeedbackContradictionService.php' => 'compares a new feedback text with the person\'s stored ones on the feedback page',
        'src/Service/SmartSearch/Provider/MemoryProvider.php' => 'the search page of the person, outside any chat',
        'src/Service/SmartSearch/Provider/DigestProvider.php' => 'the search page of the person, outside any chat; project messages are never digested',
        'src/Service/SmartSearch/QueryVectors.php' => 'embeds a search-page query, reads no stored memory',
        'src/Service/SmartSearch/QueryVectorsFactory.php' => 'embeds a search-page query, reads no stored memory',
        'src/Service/Iam/Erasure/MemoryEraser.php' => 'deletes the memories of an account that is erased',
        'src/Service/Iam/ConversationFeedbackCleanup.php' => 'withdraws feedback when access to a conversation ends',
        'src/Service/Project/Sharing/ProjectChatHandOver.php' => 'takes a chat out of the digests of the person who left it behind; reads none',
        'src/Service/Chat/Erasure/ChatDigestEraser.php' => 'deactivates the digests of a deleted chat',
        'src/Service/Chat/Erasure/ChatLeftovers.php' => 'deletes the digests earlier releases left of deleted chats; reads none',
        'src/Service/Chat/Erasure/ChatFeedbackEraser.php' => 'deletes the feedback others gave in a deleted chat',
        'src/Service/Config/FeatureStatusReporter.php' => 'reports whether the memory service is up',
        'src/Service/Config/Readiness/ServiceReadinessProbes.php' => 'reports whether the memory service is up',
        'src/Service/ModelConfigService.php' => 'resolves the embedding model, reads no stored memory',
        'src/Command/DigestEvalCommand.php' => 'operator tool that scores the digest search',
        'src/Command/DigestReindexCommand.php' => 'operator tool that re-embeds stored digests',
        'src/Entity/MessageDigest.php' => 'the entity names its repository',
        'src/Repository/MessageDigestRepository.php' => 'the digest table itself; rows are written by the digest run only',
        'src/Service/Memory/UserMemoryService.php' => 'the store itself; every caller is on one of the two lists',
        'src/Service/Memory/MemoryInputParser.php' => 'parses the memory page input',
        'src/Service/Memory/MemorySourceRetirement.php' => 'runs when a stored memory is changed or deleted; reads no chat and writes no memory',
        'src/Service/Memory/MemoryServiceStatus.php' => 'reports whether the memory service is up',
        'src/Command/BackfillUserMemoriesCommand.php' => 'operator tool that copies stored memories between the vector store and the table; reads no chat',
        'src/Service/Embedding/EmbeddingReindexService.php' => 're-embeds memories that are already stored; reads no chat',
        'src/Entity/UserMemory.php' => 'the entity names its repository',
        'src/Repository/UserMemoryRepository.php' => 'the memory table itself; rows come from UserMemoryService and the backfill only',
    ];

    public function testGateG24EveryReaderOfThePersonsStoresIsAccountedFor(): void
    {
        $unlisted = [];
        foreach ($this->touchingFiles() as $file) {
            if (!isset(self::ASKS_THE_WALL[$file]) && !isset(self::NEVER_SEES_A_PROJECT_CHAT[$file])) {
                $unlisted[] = $file;
            }
        }

        self::assertSame([], $unlisted, 'These classes touch personal memory, feedback, digests or the other-chat tail. Put each behind ProjectMemoryWall and list it under ASKS_THE_WALL, or list it under NEVER_SEES_A_PROJECT_CHAT with the reason.');
    }

    public function testGateG24EveryNamedGuardAsksTheWall(): void
    {
        foreach (array_unique(array_values(self::ASKS_THE_WALL)) as $guard) {
            $source = (string) file_get_contents($this->root().'/'.$guard);
            $asks = false;
            foreach (self::WALL_TOKENS as $token) {
                $asks = $asks || str_contains($source, $token);
            }
            self::assertTrue($asks, $guard.' is named as a guard but no longer asks the project wall.');
        }
    }

    public function testGateG24TheListsNameOnlyFilesThatStillTouchTheStores(): void
    {
        $touching = $this->touchingFiles();
        $stale = array_values(array_diff(
            [...array_keys(self::ASKS_THE_WALL), ...array_keys(self::NEVER_SEES_A_PROJECT_CHAT)],
            $touching,
        ));

        self::assertSame([], $stale, 'These files no longer touch the stores (or are gone); take them off the list.');
        self::assertSame([], array_values(array_intersect(array_keys(self::ASKS_THE_WALL), array_keys(self::NEVER_SEES_A_PROJECT_CHAT))), 'A file is on one list only.');
    }

    /**
     * @return list<string> files under src/ that import a store, are in a store's own namespace next to it, or are a store
     */
    private function touchingFiles(): array
    {
        $root = $this->root();
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo || 'php' !== $entry->getExtension()) {
                continue;
            }
            $relative = substr($entry->getPathname(), \strlen($root) + 1);
            if ($this->touches((string) file_get_contents($entry->getPathname()))) {
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }

    private function touches(string $source): bool
    {
        if (1 !== preg_match('/^namespace\s+([^;]+);/m', $source, $ns) || 1 !== preg_match('/^[ \t]*(?:final\s+|readonly\s+|abstract\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $source, $class)) {
            return false;
        }
        $self = $ns[1].'\\'.$class[1];
        if (1 === preg_match(self::VECTOR_STORE_CALLS, $source)) {
            return true;
        }
        foreach (self::STORES as $store) {
            if ($store === $self) {
                return true;
            }
            $short = substr($store, (int) strrpos($store, '\\') + 1);
            // A plain, an aliased or a grouped import.
            $namespace = substr($store, 0, (int) strrpos($store, '\\'));
            $imported = 1 === preg_match('/^use\s+'.preg_quote($store, '/').'(\s+as\s+\w+)?;/m', $source)
                || 1 === preg_match('/^use\s+'.preg_quote($namespace, '/').'\\\\\{[^}]*\b'.preg_quote($short, '/').'\b/m', $source);
            $sibling = substr($store, 0, (int) strrpos($store, '\\')) === $ns[1]
                && 1 === preg_match('/\b'.preg_quote($short, '/').'\b/', $source);
            if ($imported || $sibling) {
                return true;
            }
        }

        return false;
    }

    private function root(): string
    {
        return \dirname(__DIR__, 2);
    }
}
