<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatRunPdfs;
use App\Service\Chat\Loop\ChatRunReplyFiles;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\File\GeneratedDocumentStore;
use App\Service\File\Office\DocumentCombineException;
use App\Service\File\Office\DocumentCombineService;
use App\Service\File\Office\DocumentExportService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * A run makes a PDF of a file of its chat, or joins several (§0 #186):
 * only files of this chat, and the sources stay as they are.
 */
final class ChatRunPdfsTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const USER = 7;
    private const CHAT = 11;
    private const INCOMING = 90;

    private Message $incoming;

    protected function setUp(): void
    {
        $this->incoming = (new Message())->setUserId(self::USER)->setChatId(self::CHAT)->setDirection('IN');
    }

    public function testAnOfficeFileOfTheChatBecomesAPdfUnderTheAnswer(): void
    {
        $export = $this->createMock(DocumentExportService::class);
        $export->method('isEnabled')->willReturn(true);
        $export->expects(self::once())->method('exportToPdf')->willReturn('/tmp/concept.export.pdf');
        $store = $this->createMock(GeneratedDocumentStore::class);
        $store->expects(self::once())->method('storePdfFor')->willReturn($this->file(70, 'Concept.pdf', 'pdf'));

        $result = $this->tool(export: $export, store: $store)->run($this->scope(), $this->state(), ChatRunPdfs::EXPORT, ['file_id' => 55]);

        self::assertFalse($result->failed);
        self::assertStringContainsString('Concept.pdf · file_id 70', $result->text);
        self::assertCount(1, $this->incoming->getFiles());
    }

    public function testAFileOfAnotherChatIsNeverConverted(): void
    {
        $export = $this->createMock(DocumentExportService::class);
        $export->expects(self::never())->method('exportToPdf');

        $result = $this->tool(export: $export)->run($this->scope(), $this->state(), ChatRunPdfs::EXPORT, ['file_id' => 999]);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunPdfs::NOT_IN_CHAT, $result->text);
    }

    public function testWithoutTheConverterTheToolSaysSoAndMakesNothing(): void
    {
        $export = $this->createMock(DocumentExportService::class);
        $export->method('isEnabled')->willReturn(false);
        $export->expects(self::never())->method('exportToPdf');

        $result = $this->tool(export: $export)->run($this->scope(), $this->state(), ChatRunPdfs::EXPORT, ['file_id' => 55]);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunPdfs::NO_ENGINE, $result->text);
    }

    public function testAPdfIsNotExportedAgainAndAFailedConversionIsSaid(): void
    {
        $export = $this->createStub(DocumentExportService::class);
        $export->method('isEnabled')->willReturn(true);
        $export->method('exportToPdf')->willReturn(null);
        $tool = $this->tool(export: $export);

        self::assertSame(ChatRunPdfs::ALREADY_PDF, $tool->run($this->scope(), $this->state(), ChatRunPdfs::EXPORT, ['file_id' => 57])->text);
        $failed = $tool->run($this->scope(), $this->state(), ChatRunPdfs::EXPORT, ['file_id' => 55]);
        self::assertTrue($failed->failed);
        self::assertSame(ChatRunPdfs::NOT_CONVERTED, $failed->text);
        self::assertCount(0, $this->incoming->getFiles());
    }

    public function testSeveralFilesOfTheChatAreJoinedInTheOrderGiven(): void
    {
        $combine = $this->createMock(DocumentCombineService::class);
        $combine->expects(self::once())->method('combineToPdf')
            ->with(self::anything(), [56, 55, 57], 'Offer pack')
            ->willReturn($this->file(71, 'Offer pack.pdf', 'pdf'));

        $result = $this->tool(combine: $combine)->run($this->scope(), $this->state(), ChatRunPdfs::COMBINE, ['file_ids' => [56, '55', 56, 57], 'filename' => "Offer/pack\n"]);

        self::assertFalse($result->failed);
        self::assertStringContainsString('Offer pack.pdf · file_id 71', $result->text);
        self::assertCount(1, $this->incoming->getFiles());
    }

    public function testOneFileOfAnotherChatStopsTheJoin(): void
    {
        $combine = $this->createMock(DocumentCombineService::class);
        $combine->expects(self::never())->method('combineToPdf');
        $tool = $this->tool(combine: $combine);

        self::assertSame(ChatRunPdfs::NOT_IN_CHAT, $tool->run($this->scope(), $this->state(), ChatRunPdfs::COMBINE, ['file_ids' => [55, 999]])->text);
        self::assertSame(ChatRunPdfs::TOO_FEW, $tool->run($this->scope(), $this->state(), ChatRunPdfs::COMBINE, ['file_ids' => [55, 55]])->text);
        self::assertSame(ChatRunPdfs::TOO_FEW, $tool->run($this->scope(), $this->state(), ChatRunPdfs::COMBINE, ['file_ids' => 'all'])->text);
    }

    public function testTheServicesRefusalBecomesAPlainSentence(): void
    {
        foreach (['unsupported' => ChatRunPdfs::UNSUPPORTED, 'engine_required' => ChatRunPdfs::NO_ENGINE, 'failed' => ChatRunPdfs::NOT_COMBINED] as $reason => $text) {
            $combine = $this->createStub(DocumentCombineService::class);
            $combine->method('combineToPdf')->willThrowException(new DocumentCombineException($reason, 'internal detail', 400));

            $result = $this->tool(combine: $combine)->run($this->scope(), $this->state(), ChatRunPdfs::COMBINE, ['file_ids' => [55, 56]]);

            self::assertTrue($result->failed, $reason);
            self::assertSame($text, $result->text, $reason);
        }
    }

    private function tool(?DocumentExportService $export = null, ?DocumentCombineService $combine = null, ?GeneratedDocumentStore $store = null): ChatRunPdfs
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $userId, int $chatId, ?string $groupKey, int $id): ?File => self::USER === $userId && self::CHAT === $chatId && \in_array($id, [55, 56, 57], true)
            ? $this->file($id, 57 === $id ? 'Scan.pdf' : 'Concept.docx', 57 === $id ? 'pdf' : 'docx')
            : null);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(fn (int $id): ?Message => self::INCOMING === $id ? $this->incoming : null);

        return new ChatRunPdfs(
            $files,
            $export ?? $this->createStub(DocumentExportService::class),
            $combine ?? $this->createStub(DocumentCombineService::class),
            $store ?? $this->createStub(GeneratedDocumentStore::class),
            new ChatRunReplyFiles($messages, $this->createStub(EntityManagerInterface::class), $this->createStub(IncognitoSessions::class), $this->createStub(ClockInterface::class)),
        );
    }

    private function file(int $id, string $name, string $type): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getFileName')->willReturn($name);
        $file->method('getFileType')->willReturn($type);
        $file->method('getFileText')->willReturn('text');

        return $file;
    }

    private function scope(): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT);

        return new ChatRunScope($user, $chat, null);
    }

    private function state(): ChatRunState
    {
        return new ChatRunState(self::RUN_ID, self::USER, self::CHAT, self::INCOMING, null, null, 'en', '', [], 1);
    }
}
