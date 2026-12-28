<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A message lies in the account of its chat (`getUserId()`), and its turn
 * runs for the person who wrote it (`Message::personOf()`): their files,
 * apps, memories, models and budget. Once somebody else writes into a chat
 * these are two people, and a step that asks for the account works with the
 * rights of the owner.
 *
 * This is a source scan. The list names every file that asks a message for
 * its account, how often, and why the account is meant. A new place fails
 * until it asks for the person or gives its reason here.
 */
final class MessageAccountReadersTest extends TestCase
{
    /**
     * Why the account is meant => the files, each with its number of places.
     *
     * @var array<string, array<string, int>>
     */
    private const ACCOUNT_IS_MEANT = [
        'a route opens a message for the account of its chat only' => [
            'Controller/ChatAskUserController.php' => 1,
            'Controller/FileServeController.php' => 3,
            'Controller/LegacyApiController.php' => 4,
            'Controller/MessageController.php' => 2,
            'Controller/MessageExportController.php' => 1,
            'Controller/MessageVersionController.php' => 1,
            'Controller/PromptController.php' => 1,
            'Controller/StaticUploadController.php' => 2,
            'Service/Message/AgainHandler.php' => 1,
            'Service/Message/MessageEnqueueService.php' => 2,
        ],
        'an answer lies in the account of its question' => [
            'MessageHandler/ExtractMemoriesCommandHandler.php' => 1,
            'MessageHandler/ProcessMessageCommandHandler.php' => 2,
            'Service/Chat/Loop/ChatLoopTurn.php' => 1,
            'Service/Chat/Stream/CancelledTurns.php' => 1,
            'Service/Chat/Stream/NonStreamingTurn.php' => 1,
            'Service/Chat/Stream/StreamFailureReporter.php' => 1,
            'Service/Chat/Stream/StreamReplyPersister.php' => 3,
            'Service/Guard/InjectionTurnRecorder.php' => 1,
            'Service/Tool/ChatApprovalAnswer.php' => 2,
        ],
        'the rows and files of a chat are found by the account it lies in' => [
            'Service/Chat/Stream/StreamTurnPreparer.php' => 1,
            'Service/Digest/DigestSearchService.php' => 1,
            'Service/File/ConversationFileCatalog.php' => 1,
            'Service/File/DocumentImageReferenceResolver.php' => 4,
            'Service/Message/Processing/TurnHistoryLoader.php' => 3,
            'Service/SmartSearch/Index/Source/ChatDocumentSource.php' => 2,
        ],
        'work that goes on after the request takes up only a message of the account it started for' => [
            'Service/Chat/Loop/ChatLoopGate.php' => 1,
            'Service/Chat/Loop/ChatRunContinuation.php' => 1,
            'Service/Chat/Loop/ChatRunDelivery.php' => 1,
            'Service/Chat/Loop/ChatRunMemory.php' => 1,
            'Service/Chat/Loop/ChatRunReplyFiles.php' => 1,
            'Service/Chat/Stream/AnswerCutOff.php' => 1,
            'Service/Media/MediaDependentPlanContinuation.php' => 1,
            'Service/Media/MediaJobMessageSync.php' => 1,
        ],
        'a project lies in the account of its chats' => [
            'Service/Project/File/ProjectFileIntake.php' => 1,
            'Service/RAG/ChatKnowledgeContextLoader.php' => 2,
        ],
        'only the account itself writes there: mail, Telegram, saved tasks, voice' => [
            'Service/Email/Turn/InboundEmailIntake.php' => 1,
            'Service/SavedTask/Graph/SavedTaskGraphCapture.php' => 1,
            'Service/SavedTask/SavedTaskReplyFiles.php' => 1,
            'Service/SavedTask/SavedTaskRunner.php' => 1,
            'Service/Telegram/TelegramCallbackService.php' => 3,
            'Service/Telegram/TelegramMediaJobDelivery.php' => 3,
            'Service/Voice/VoiceLiveArtifact.php' => 2,
            'Service/Voice/VoiceLiveTypedTurn.php' => 1,
        ],
        'a command for messages from before the author was stored' => [
            'Command/BackfillMediaFilesCommand.php' => 2,
        ],
        'the message itself tells the two apart' => [
            'Entity/Message.php' => 2,
        ],
    ];

    private const CALL = '/(\$|->)(\w+)(?:\(\))?\s*\??->getUserId\(\)/';

    public function testEveryPlaceThatAsksForTheAccountSaysWhy(): void
    {
        $listed = array_merge(...array_values(self::ACCOUNT_IS_MEANT));
        ksort($listed);

        self::assertSame(
            $listed,
            $this->readers(),
            'A turn runs for Message::personOf($message). If the account of the chat is really meant, list the place with its reason.',
        );
    }

    public function testTheScanKnowsAMessageUnderAnyName(): void
    {
        $code = <<<'PHP'
            use App\Entity\Message;
            use App\Entity\File;

            function read(Message $question, ?Message $row, File $file, ProvisionMessage $message): void
            {
                $question->getUserId();
                $row?->getUserId();
                $step = $context->message;
                $step->getUserId();
                $this->turn->message->getUserId();
                $state->incoming()->getUserId();
                $found = $this->messages->find(1);
                $found->getUserId();
                $answer = (new Message())->setText('');
                $answer->getUserId();

                $file->getUserId();
                $message->getUserId();
                Message::personOf($question);
            }
            PHP;

        self::assertSame(7, self::places($code));
    }

    /**
     * @return array<string, int>
     */
    private function readers(): array
    {
        $root = \dirname(__DIR__, 2).'/src/';
        $readers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $places = self::places((string) file_get_contents($file->getPathname()));
            if ($places > 0) {
                $readers[substr($file->getPathname(), \strlen($root))] = $places;
            }
        }
        ksort($readers);

        return $readers;
    }

    /** How often the code asks a message for its account: by a name it gives to a message, or by one that says so. */
    private static function places(string $code): int
    {
        if (0 === preg_match_all(self::CALL, $code, $calls, \PREG_SET_ORDER)) {
            return 0;
        }
        $messages = self::namesOfMessages($code);
        preg_match_all('/\b(?!Message\b)[A-Z]\w*(?:\|null)?\s+\$(\w+)/', $code, $others);

        return \count(array_filter(
            $calls,
            static fn (array $call): bool => \in_array($call[2], [...$messages, 'incoming'], true)
                || (str_ends_with(strtolower($call[2]), 'message') && ('->' === $call[1] || !\in_array($call[2], $others[1], true))),
        ));
    }

    /**
     * @return list<string>
     */
    private static function namesOfMessages(string $code): array
    {
        $names = [];
        foreach ([
            '/\$(\w+)\s*=\s*[^;]*->message;/',
            '/\$(\w+)\s*=\s*\$this->(?:messages|messageRepository)\??->find\w*\(/',
            '/\$(\w+)\s*=[^;]*getRepository\(Message::class\)/',
        ] as $pattern) {
            preg_match_all($pattern, $code, $found);
            $names = [...$names, ...$found[1]];
        }
        if (1 === preg_match('/^\s*use App\\\\Entity\\\\Message;/m', $code)) {
            foreach ([
                '/(?<![\w\\\\$])Message(?:\|null)?\s+&?(?:\.\.\.)?\$(\w+)/',
                '/\$(\w+)\s*=\s*\(?new Message\(/',
                '/\$(\w+) instanceof Message\b/',
            ] as $pattern) {
                preg_match_all($pattern, $code, $found);
                $names = [...$names, ...$found[1]];
            }
        }

        return array_values(array_unique($names));
    }
}
