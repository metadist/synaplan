<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\AI\Service\AiFacade;
use App\Controller\MessageController;
use App\Entity\User;
use App\Repository\MessageRepository;
use App\Repository\SearchResultRepository;
use App\Repository\StagedChatFileQuery;
use App\Service\Auth\ProviderDiagnosticsAccess;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\File\ChatUploadAdmission;
use App\Service\File\DataUrlFixer;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\File\VectorizationService;
use App\Service\Message\AgainHandler;
use App\Service\Message\InputEnhancer;
use App\Service\Message\MessageApiFormatter;
use App\Service\Message\MessageEnqueueService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\TranscriptionUsageRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Microphone dictation reuses `/upload-file` only as STT transport (issue #1909).
 * The recording must not remain as a Source and must not consume FILE_ANALYSIS.
 */
final class MessageControllerDictationUploadTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private RateLimitService&MockObject $rateLimits;
    private FileStorageService&MockObject $storage;
    private FileProcessor&MockObject $processor;
    private MessageController $controller;
    private ChatUploadAdmission $admission;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->rateLimits = $this->createMock(RateLimitService::class);
        $this->storage = $this->createMock(FileStorageService::class);
        $this->processor = $this->createMock(FileProcessor::class);

        $this->controller = new MessageController(
            $this->em,
            $this->createMock(AiFacade::class),
            $this->createMock(AgainHandler::class),
            $this->createStub(InputEnhancer::class),
            $this->createMock(ModelConfigService::class),
            $this->createMock(MessageEnqueueService::class),
            $this->rateLimits,
            $this->storage,
            $this->processor,
            $this->createMock(VectorizationService::class),
            $this->createMock(MessageRepository::class),
            new MessageApiFormatter(
                $this->createMock(SearchResultRepository::class),
                new DataUrlFixer(
                    $this->em,
                    new UserUploadPathBuilder(),
                    '/tmp',
                    new NullLogger(),
                ),
                $this->createStub(ProviderDiagnosticsAccess::class),
            ),
            new PremiumFeatureGate(new BillingService('', new StripePriceMap([]))),
            new NullLogger(),
        );
        $this->controller->setContainer(new Container());
        $this->admission = new ChatUploadAdmission($this->rateLimits, new StagedChatFileQuery($this->createStub(Connection::class)));
    }

    public function testDictationOmitsFileIdAndDeletesTheBlob(): void
    {
        $user = $this->makeUser(7);
        $this->rateLimits->expects(self::once())
            ->method('checkLimit')
            ->with($user, TranscriptionUsageRecorder::ACTION)
            ->willReturn(['allowed' => true, 'used' => 0, 'limit' => 100]);

        $this->storage->method('storeUploadedFile')->willReturn([
            'success' => true,
            'path' => 'uploads/7/recording.webm',
            'size' => 21,
            'mime' => 'audio/webm',
            'extension' => 'webm',
            'display_name' => 'recording.webm',
            'error' => null,
        ]);
        $this->storage->expects(self::once())->method('deleteFile')->with('uploads/7/recording.webm');
        $this->processor->method('extractText')->willReturn(['hello from dictation', ['strategy' => 'plain']]);
        $this->em->method('contains')->willReturn(true);
        $this->em->expects(self::once())->method('remove');

        $response = $this->controller->uploadFileForChat($this->dictationRequest(), $user, $this->admission);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertTrue($body['success']);
        self::assertArrayNotHasKey('file_id', $body);
        self::assertSame('hello from dictation', $body['text']);
    }

    public function testChatAttachmentStillGatesOnFileAnalysisAndKeepsTheFile(): void
    {
        $user = $this->makeUser(7);
        $this->rateLimits->expects(self::once())
            ->method('checkLimit')
            ->with($user, 'FILE_ANALYSIS')
            ->willReturn(['allowed' => true, 'used' => 0, 'limit' => 100]);

        $this->storage->method('storeUploadedFile')->willReturn([
            'success' => true,
            'path' => 'uploads/7/notes.txt',
            'size' => 5,
            'mime' => 'text/plain',
            'extension' => 'txt',
            'display_name' => 'notes.txt',
            'error' => null,
        ]);
        $this->storage->expects(self::never())->method('deleteFile');
        $this->processor->method('extractText')->willReturn(['notes', ['strategy' => 'plain']]);
        $this->em->expects(self::never())->method('remove');

        $tmp = tempnam(sys_get_temp_dir(), 'att');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, 'notes');
        $request = new Request([], [], [], [], [
            'file' => new UploadedFile($tmp, 'notes.txt', 'text/plain', null, true),
        ]);

        $response = $this->controller->uploadFileForChat($request, $user, $this->admission);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertArrayHasKey('file_id', $body);
    }

    public function testNonAudioDictationIsRejectedWithoutTranscriptionGate(): void
    {
        $user = $this->makeUser(7);
        $this->rateLimits->expects(self::never())->method('checkLimit');
        $this->storage->expects(self::never())->method('storeUploadedFile');

        $tmp = tempnam(sys_get_temp_dir(), 'dict');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, "hello from dictation\n");
        $request = new Request(['purpose' => 'dictation'], ['purpose' => 'dictation'], [], [], [
            'file' => new UploadedFile($tmp, 'recording.txt', 'text/plain', null, true),
        ]);

        $response = $this->controller->uploadFileForChat($request, $user, $this->admission);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('Microphone dictation only accepts audio recordings. Nothing was stored.', $body['error']);
    }

    public function testAUsedUpDictationLimitIsNotCalledTheOneForReadingFiles(): void
    {
        $user = $this->makeUser(7);
        $this->rateLimits->method('checkLimit')
            ->willReturn(['allowed' => false, 'used' => 5, 'limit' => 5, 'reset_at' => 1767225600]);
        $this->storage->expects(self::never())->method('storeUploadedFile');

        $response = $this->controller->uploadFileForChat($this->dictationRequest(), $user, $this->admission);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame([
            'error' => 'Rate limit exceeded for '.TranscriptionUsageRecorder::ACTION,
            'rate_limit_exceeded' => true,
            'action' => TranscriptionUsageRecorder::ACTION,
            'used' => 5,
            'limit' => 5,
        ], json_decode((string) $response->getContent(), true));
    }

    private function dictationRequest(): Request
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dict');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, "hello from dictation\n");

        return new Request(['purpose' => 'dictation'], ['purpose' => 'dictation'], [], [], [
            'file' => new UploadedFile($tmp, 'recording.webm', 'audio/webm', null, true),
        ]);
    }

    private function makeUser(int $id): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isAdmin')->willReturn(false);

        return $user;
    }
}
