<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\File;
use App\Entity\User;
use App\Message\ReadEditedFileMessage;
use App\MessageHandler\ReadEditedFileMessageHandler;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\File\FileUploadService;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Office\Wopi\WopiLockStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ReadEditedFileMessageHandlerTest extends TestCase
{
    /** @return iterable<string, array{bool, string, string, string}> */
    public static function files(): iterable
    {
        yield 'was searchable: text and index' => [true, '', '', 'index'];
        yield 'was searchable, and a chat read the text meanwhile' => [true, 'What it says now', '', 'index'];
        yield 'an attachment: text only' => [false, '', '', 'text'];
        yield 'opened again meanwhile' => [true, '', 'held', 'nothing'];
        yield 'read already' => [false, 'What it says now', '', 'nothing'];
    }

    #[DataProvider('files')]
    public function testItReadsWhatTheFileHadBefore(bool $isStale, string $text, string $lock, string $expected): void
    {
        $file = (new File())->setUserId(4)->setFileName('notes.docx')->setStatus('uploaded')->setFileText($text)->setStale($isStale)->setGroupKey('offers');
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        $user = $this->createStub(User::class);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $locks = new WopiLockStore(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $locks->lock(9, $lock);
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects('index' === $expected ? $this->once() : $this->never())->method('reVectorize')->with($file, $user, 'offers')->willReturn(['success' => true]);
        $texts = $this->createMock(InputFileText::class);
        $texts->expects('text' === $expected ? $this->once() : $this->never())->method('ensure')->with($file)->willReturn('What it says');

        (new ReadEditedFileMessageHandler($files, $users, $locks, $uploads, $texts))(new ReadEditedFileMessage(9));
    }
}
