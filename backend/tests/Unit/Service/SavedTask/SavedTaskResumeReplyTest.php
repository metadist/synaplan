<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\SavedTask\SavedTaskReplyFiles;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\ToolGateDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Both ways a paused run goes on, after an approval and after research, post
 * their result here.
 */
final class SavedTaskResumeReplyTest extends TestCase
{
    use ToolGateDoubles;

    private const IMAGE = ['path' => '/api/v1/files/uploads/09/cat.png', 'type' => 'image', 'local_path' => '09/cat.png'];
    private const REPORT = ['path' => '/api/v1/files/uploads/09/report.pdf', 'type' => 'pdf', 'local_path' => '09/report.pdf'];
    private const TABLE = ['path' => '/api/v1/files/44/download', 'type' => 'text/csv', 'name' => 'table.csv'];

    private const LINKED = ['path' => 'https://example.org/api/v1/files/uploads/10/cat.png', 'type' => 'image'];
    private const WORKING_COPY = ['path' => '/api/v1/files/uploads/09/invoice.pdf', 'type' => 'document', 'local_path' => '09/invoice.pdf'];

    /** @var list<Message> */
    private array $posted = [];

    /** @var list<array{string, string, string, list<string>}> what the last flush stored of them */
    private array $stored = [];

    /** @var list<array{string, ?int}> path and message of every file handed to the file manager */
    private array $registered = [];

    /**
     * The reply of the plan, then the text, main file, type and listed files
     * of the message in the chat.
     *
     * @return iterable<string, array{string, list<array<string, mixed>>, array{string, string, string, list<string>}|null}>
     */
    public static function results(): iterable
    {
        yield 'text and a picture' => ['Here it is.', [self::IMAGE], ['Here it is.', self::IMAGE['path'], 'image', []]];
        yield 'a picture only' => ['__IMAGE_GENERATED__', [self::IMAGE], ['__IMAGE_GENERATED__', self::IMAGE['path'], 'image', []]];
        yield 'a document only' => ['', [self::REPORT], ['', self::REPORT['path'], 'pdf', ['09/report.pdf']]];
        yield 'a picture and a document' => ['Both.', [self::IMAGE, self::REPORT], ['Both.', self::IMAGE['path'], 'image', ['09/report.pdf']]];
        yield 'a file of a code run' => ['3 rows', [self::TABLE], ['3 rows', '/api/v1/files/uploads/09/table.csv', 'csv', ['09/table.csv']]];
        yield 'a linked picture of another server' => ['Look.', [self::LINKED], ['Look.', self::LINKED['path'], 'image', []]];
        yield 'a media token over another kind of file' => ['__IMAGE_GENERATED__', [self::REPORT], ['', self::REPORT['path'], 'pdf', ['09/report.pdf']]];
        yield 'a text only' => ['Mail sent.', [], ['Mail sent.', '', '', []]];
        yield 'nothing' => ['', [], null];
        yield 'a media token without its file' => ['__IMAGE_GENERATED__', [], null];
    }

    /**
     * @param list<array<string, mixed>>                       $files
     * @param array{string, string, string, list<string>}|null $expected
     */
    #[DataProvider('results')]
    public function testTheReplyCarriesTheFilesOfTheResult(string $content, array $files, ?array $expected): void
    {
        $this->reply([])->post($this->task(), $this->pausedRun(), ['content' => $content, 'files' => $files]);

        self::assertSame(null === $expected ? [] : [$expected], $this->stored);
        foreach ($this->posted as $message) {
            self::assertSame([] === $files ? 0 : 1, $message->getFile());
        }
        self::assertSame(
            array_map(static fn (array $file): array => [$file['local_path'] ?? '09/table.csv', 71], array_values(array_filter($files, static fn (array $file): bool => self::LINKED !== $file))),
            $this->registered,
            'Files lists every new file of the app with a way back to the reply.',
        );
    }

    /**
     * What the chat shows, the reply of the plan, and what is posted.
     *
     * @return iterable<string, array{Message, string, list<array<string, mixed>>, array{string, string, string, list<string>}|null}>
     */
    public static function repeatedResults(): iterable
    {
        $picture = static fn (string $text): Message => self::shown($text)->setFile(1)->setFilePath(self::IMAGE['path'])->setFileType('image');

        yield 'the same text and picture' => [$picture('Done.'), 'Done.', [self::IMAGE], null];
        yield 'the same text with a new document' => [self::shown('Done.'), 'Done.', [self::REPORT], ['', self::REPORT['path'], 'pdf', ['09/report.pdf']]];
        yield 'a new text with the same picture' => [$picture('Waiting for your approval.'), 'Mail sent.', [self::IMAGE], ['Mail sent.', '', '', []]];
        yield 'the same picture and nothing else' => [$picture('Waiting for your approval.'), '__IMAGE_GENERATED__', [self::IMAGE], null];
        yield 'a second picture after the first' => [$picture('__IMAGE_GENERATED__'), '__IMAGE_GENERATED__', [self::IMAGE, ['path' => '/api/v1/files/uploads/09/dog.png', 'type' => 'image', 'local_path' => '09/dog.png']], ['__IMAGE_GENERATED__', '/api/v1/files/uploads/09/dog.png', 'image', []]];
        yield 'a file of a code run the chat links' => [self::shown('3 rows')->setFile(1)->setFilePath(self::TABLE['path'])->setFileType('csv'), '3 rows', [self::TABLE], null];
        yield 'a document the chat lists' => [self::shown('Done.')->addFile(self::row('09/report.pdf')), 'Mail sent.', [self::REPORT], ['Mail sent.', '', '', []]];
    }

    /**
     * @param list<array<string, mixed>>                       $files
     * @param array{string, string, string, list<string>}|null $expected
     */
    #[DataProvider('repeatedResults')]
    public function testOnlyWhatTheChatDoesNotShowYetIsPosted(Message $shown, string $content, array $files, ?array $expected): void
    {
        $this->reply([$shown])->post($this->task(), $this->pausedRun(), ['content' => $content, 'files' => $files]);

        self::assertSame(null === $expected ? [] : [$expected], $this->stored);
    }

    public function testAReportTheChatShowsOnItsOwnLeavesOnlyTheNewFile(): void
    {
        $this->reply([])->post($this->task(), $this->pausedRun(), ['content' => 'Ferries run hourly.', 'files' => [self::REPORT]], ['Ferries run hourly.']);

        self::assertSame([['', self::REPORT['path'], 'pdf', ['09/report.pdf']]], $this->stored);
    }

    /**
     * How the plan stands, and whether a copy a step fetched to read it is part of the reply.
     *
     * @return iterable<string, array{array<string, string>, bool, bool}>
     */
    public static function plansWithAWorkingCopy(): iterable
    {
        yield 'the reply step attached it' => [['n2' => 'done', 'n3' => 'done'], false, true];
        yield 'the reply step failed' => [['n2' => 'done', 'n3' => 'failed'], true, false];
        yield 'the run waits again' => [['n2' => 'done', 'n3' => 'waiting_approval'], false, false];
    }

    /**
     * @param array<string, string> $statuses
     */
    #[DataProvider('plansWithAWorkingCopy')]
    public function testACopyAStepOnlyReadIsNoResult(array $statuses, bool $partialFailure, bool $listed): void
    {
        $this->reply([])->post($this->task(), $this->pausedRun(), [
            'content' => 'Two invoices are open.',
            'files' => [self::REPORT, self::WORKING_COPY],
            'node_statuses' => $statuses,
            'metadata' => ['multitask' => ['partial_failure' => $partialFailure]],
        ]);

        self::assertSame($listed ? ['09/report.pdf', '09/invoice.pdf'] : ['09/report.pdf'], $this->stored[0][3]);
    }

    public function testTheMailGetsThePagesItsTextCites(): void
    {
        $found = ['query' => 'ferries', 'results' => [['url' => 'https://ferries.example/']]];
        $task = $this->task();
        $user = new User();
        $delivered = [];
        $mail = $this->createStub(SavedTaskResultMail::class);
        $mail->method('deliver')->willReturnCallback(function (SavedTask $task, User $user, string $content, ?array $searchResults = null) use (&$delivered): ?string {
            $delivered[] = [$content, $searchResults];

            return null;
        });

        $this->reply([], $mail)->mail($task, $user, ['content' => 'Hourly [1].', 'metadata' => ['search_results' => $found]], 'A report [1].');
        $this->reply([], $mail)->mail($task, $user, ['content' => 'Hourly [1].']);
        $this->reply([], $mail)->mail($task, $user, ['metadata' => ['search_results' => $found]], 'A report [1].');

        self::assertSame([['Hourly [1].', $found], ['Hourly [1].', null], ['A report [1].', null]], $delivered);
    }

    /**
     * @return array{string, string, string, list<string>}
     */
    private static function seen(Message $message): array
    {
        return [
            $message->getText(),
            $message->getFilePath(),
            $message->getFileType(),
            array_values($message->getFiles()->map(static fn (File $file): string => $file->getFilePath())->toArray()),
        ];
    }

    private static function shown(string $text): Message
    {
        $message = (new Message())->setTrackingId(5)->setDirection('OUT')->setText($text);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 70);

        return $message;
    }

    private static function row(string $path, int $id = 43): File
    {
        $file = new File();
        $file->setFilePath($path);
        $file->setFileType(pathinfo($path, PATHINFO_EXTENSION));
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);

        return $file;
    }

    private function task(): SavedTask
    {
        return (new SavedTask(9, 12, 'Weekly report'))->setChatId(31);
    }

    private function pausedRun(): SavedTaskRun
    {
        $run = new SavedTaskRun(5, 'manual');
        $run->markWaitingApproval('n2', 69, []);

        return $run;
    }

    /**
     * @param list<Message> $shown the replies the run has posted so far
     */
    private function reply(array $shown, ?SavedTaskResultMail $mail = null): SavedTaskResumeReply
    {
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturn((new Chat())->setUserId(9));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $message): void {
            \assert($message instanceof Message);
            $this->posted[] = $message;
        });
        $em->method('flush')->willReturnCallback(function (): void {
            foreach ($this->posted as $message) {
                (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 71);
            }
            $this->stored = array_map(self::seen(...), $this->posted);
        });
        $question = (new Message())->setTrackingId(5)->setDirection('IN')->setText('Weekly report, please');
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturn($question);
        $messages->method('findByTrackingId')->willReturn([$question, ...$shown]);
        $registrar = $this->createStub(GeneratedFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(function (int $userId, string $path, string $type, ?int $messageId): File {
            $this->registered[] = [$path, $messageId];

            return self::row($path);
        });
        $files = $this->createStub(FileRepository::class);
        $files->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?File => match ($criteria) {
            ['id' => 44, 'userId' => 9] => self::row('09/table.csv', 44),
            ['userId' => 9, 'filePath' => ['09/invoice.pdf', '09/invoice.pdf'], 'ephemeral' => true] => self::row('09/invoice.pdf'),
            default => null,
        });
        $files->method('findAllFilesByMessageIds')->willReturnCallback(static fn (int $userId, array $ids): array => [] === $ids ? [] : array_merge(...array_map(static fn (Message $message): array => $message->getFiles()->toArray(), $shown)));

        return new SavedTaskResumeReply($chats, $em, new NullLogger(), $mail ?? $this->createStub(SavedTaskResultMail::class), $this->openToolGate(), $messages, new SavedTaskReplyFiles($registrar, $files), ApprovalsTranslator::taskWording());
    }
}
