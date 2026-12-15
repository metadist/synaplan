<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Entity\Message;
use App\Service\Connection\PlannerChannel;
use App\Service\File\ConnectedFolderGuardCatalog;
use App\Service\Multitask\ConnectedFolderMention;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Runtime\RuntimeProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ConnectedFolderMentionTest extends TestCase
{
    private const GENERAL = ['topic' => 'general'];

    /**
     * @return iterable<string, array{0: PlannerChannel, 1: string, 2: bool}>
     */
    public static function messages(): iterable
    {
        $nextcloud = self::folder('nextcloud', 'cloud.example.com-Ordner (kim)');
        $second = self::folder('nextcloud-2', 'Archive');
        $openCloud = self::folder('opencloud', 'Office files');
        $webDav = self::folder('folder', 'dav.example.com-Ordner (kim)');
        $linked = new PlannerChannel('owncloud', PlannerChannel::KIND_FOLDER, 'cloud.example.org', 9, ['folder_fetch']);

        yield 'the channel' => [$nextcloud, 'Welche Dateien liegen im Ordner Rechnungen meiner Nextcloud?', true];
        yield 'the channel inside a compound' => [$openCloud, 'Was liegt im OpenCloud-Ordner?', true];
        yield 'the name of the connection' => [$openCloud, 'Summarize the offer in Office files', true];
        yield 'the product of a second folder' => [$second, 'What is in my Nextcloud?', true];
        yield 'the key of a second folder' => [$second, 'What is in nextcloud-2?', true];
        yield 'ownCloud is filed under nextcloud' => [$nextcloud, 'Read the minutes from my ownCloud', true];
        yield 'a linked cloud by its product' => [$linked, 'Read the minutes from my ownCloud', true];
        yield 'a linked cloud by its address' => [$linked, 'What is on cloud.example.org?', true];
        yield 'the own WebDAV folder' => [$webDav, 'Which files are in my folder?', true];
        yield 'the own WebDAV folder in German' => [$webDav, 'Was liegt in meinem Ordner?', true];
        yield 'the connected WebDAV folder' => [$webDav, 'Fasse die Datei im verbundenen Ordner zusammen', true];
        yield 'a WebDAV folder by its channel word' => [$webDav, 'Which files are in the folder Invoices?', true];
        yield 'the channel word after the folder name' => [$webDav, 'Summarize the files in my Invoices folder', true];
        yield 'the channel word in Spanish' => [$webDav, '¿Qué archivos hay en folder?', true];
        yield 'a folder in the WebDAV folder in German' => [$webDav, 'Was liegt im Ordner Rechnungen?', true];
        yield 'a second WebDAV folder by its key' => [self::folder('folder-2', 'Archive'), 'What is in folder-2?', true];
        yield 'the everyday word folder' => [$webDav, 'How do I delete a folder in Windows?', false];
        yield 'a folder to create' => [$webDav, 'Create a folder structure for a React project', false];
        yield 'a new folder in German' => [$webDav, 'Wie lege ich einen neuen Ordner in Windows an?', false];
        yield 'the own folder next to a named product' => [$nextcloud, 'Why is my folder on the desktop empty?', false];
        yield 'a WebDAV folder by the product behind it' => [$webDav, 'Was liegt in meiner Nextcloud?', true];
        yield 'another product' => [$nextcloud, 'Was liegt in meiner OpenCloud?', false];
        yield 'part of a longer word' => [$nextcloud, 'Is nextcloudpi worth a try?', false];
        yield 'no folder' => [$nextcloud, 'Was ist der Unterschied zwischen Miete und Pacht?', false];
    }

    #[DataProvider('messages')]
    public function testOnlyAMessageThatNamesTheFolderIsPlanned(PlannerChannel $folder, string $text, bool $planned): void
    {
        self::assertSame($planned, $this->mention([$folder])->namedOrContinued(1, $this->message($text), self::GENERAL));
    }

    public function testWithoutAReadableFolderNothingIsPlanned(): void
    {
        $plans = $this->createMock(TaskPlanStore::class);
        $plans->expects(self::never())->method('previousTurnReadFolder');
        $dropbox = new PlannerChannel('dropbox', PlannerChannel::KIND_FOLDER, 'Dropbox', 4, ['save_to_folder']);

        self::assertFalse($this->mention([], $plans)->namedOrContinued(1, $this->message('What is in my Nextcloud?'), self::GENERAL));
        self::assertFalse($this->mention([$dropbox], $plans)->namedOrContinued(1, $this->message('What is in my Dropbox?'), self::GENERAL));
        self::assertFalse($this->mention([self::folder('nextcloud', 'Files')], $plans)->namedOrContinued(null, $this->message('What is in my Nextcloud?'), self::GENERAL));
    }

    public function testAFollowUpToATurnThatReadAFolderIsPlanned(): void
    {
        $plans = $this->createMock(TaskPlanStore::class);
        $plans->expects(self::exactly(2))->method('previousTurnReadFolder')->with(31, 512)->willReturnOnConsecutiveCalls(true, false);
        $mention = $this->mention([self::folder('nextcloud', 'Files on the server')], $plans);

        self::assertTrue($mention->namedOrContinued(1, $this->message('And what does the price list say?'), self::GENERAL));
        self::assertFalse($mention->namedOrContinued(1, $this->message('And what does the price list say?'), self::GENERAL));
    }

    public function testAnAssistantThatMayNotReadFoldersIsNotPlanned(): void
    {
        $profile = new RuntimeProfile(null, 'general', null, [], [], [], null, ['folder_fetch'], []);

        self::assertFalse($this->mention([self::folder('nextcloud', 'Files')])->namedOrContinued(1, $this->message('What is in my Nextcloud?'), self::GENERAL + ['runtime_profile' => $profile]));
    }

    public function testAFailedLookupLeavesTheTurnAsItWas(): void
    {
        $catalog = $this->createStub(ConnectedFolderGuardCatalog::class);
        $catalog->method('folderSourcesForUser')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $mention = new ConnectedFolderMention($catalog, $this->createStub(TaskPlanStore::class), $logger);

        self::assertFalse($mention->namedOrContinued(1, $this->message('What is in my Nextcloud?'), self::GENERAL));
    }

    private static function folder(string $key, string $label): PlannerChannel
    {
        return new PlannerChannel($key, PlannerChannel::KIND_FOLDER, $label, 7, ['save_to_folder', 'folder_fetch']);
    }

    /**
     * @param list<PlannerChannel> $folders
     */
    private function mention(array $folders, ?TaskPlanStore $plans = null): ConnectedFolderMention
    {
        $catalog = $this->createStub(ConnectedFolderGuardCatalog::class);
        $catalog->method('folderSourcesForUser')->willReturn($folders);

        return new ConnectedFolderMention($catalog, $plans ?? $this->createStub(TaskPlanStore::class), $this->createStub(LoggerInterface::class));
    }

    private function message(string $text): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn($text);
        $message->method('getChatId')->willReturn(31);
        $message->method('getId')->willReturn(512);

        return $message;
    }
}
