<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\VectorizationService;
use App\Service\Prompt\PromptService;
use App\Service\Widget\WidgetService;
use App\Service\Widget\WordPressApiKeyIssuer;
use App\Service\Widget\WordPressIntegrationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class WordPressIntegrationServiceTest extends TestCase
{
    public function testExistingAccountWithTheWrongPasswordIsNotDisclosedOrContacted(): void
    {
        $owner = (new User())->setMail('owner@example.com')->setPw(password_hash('correct-horse', PASSWORD_BCRYPT));
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->never())->method('request');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->once())->method('findByEmail')->with('owner@example.com')->willReturn($owner);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WordPress site verification failed');

        $this->service($http, $em, $users)->step1VerifyAndCreateUser([
            'email' => 'owner@example.com',
            'password' => 'nope',
            'verification_token' => 'token',
            'verification_url' => 'https://example.com/verify',
            'site_url' => 'https://example.com',
        ]);
    }

    public function testAMissingAccountIsNotCreated(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->never())->method('request');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $users = $this->createMock(UserRepository::class);
        $users->method('findByEmail')->willReturn(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WordPress site verification failed');

        $this->service($http, $em, $users)->step1VerifyAndCreateUser([
            'email' => 'stranger@example.com',
            'password' => 'correct-horse',
            'verification_token' => 'token',
            'verification_url' => 'https://example.com/verify',
            'site_url' => 'https://example.com',
        ]);
    }

    public function testVerificationTargetMustBeTheSamePublicHttpsHost(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->never())->method('request');
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->never())->method('findByEmail');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WordPress site verification failed');

        $this->service($http, $this->createStub(EntityManagerInterface::class), $users)->step1VerifyAndCreateUser([
            'email' => 'owner@example.com',
            'password' => 'correct-horse',
            'verification_token' => 'token',
            'verification_url' => 'https://evil.example/verify',
            'site_url' => 'https://example.com',
        ]);
    }

    public function testPrivateVerificationTargetIsRejected(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->never())->method('request');
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->never())->method('findByEmail');

        $this->expectException(\RuntimeException::class);

        $this->service($http, $this->createStub(EntityManagerInterface::class), $users)->step1VerifyAndCreateUser([
            'email' => 'owner@example.com',
            'password' => 'correct-horse',
            'verification_token' => 'token',
            'verification_url' => 'https://127.0.0.1/verify',
            'site_url' => 'https://127.0.0.1',
        ]);
    }

    public function testUploadedFileIsVectorizedUnderTheFileIdNotTheMessageId(): void
    {
        $vectors = $this->createMock(VectorizationService::class);
        $vectors->expects($this->once())
            ->method('vectorizeAndStore')
            ->with('Opening hours', 7, 501, 'WORDPRESS_WIZARD', 0)
            ->willReturn(['success' => true, 'chunks_created' => 3, 'error' => null, 'provider' => 'mariadb']);

        [$result, $file] = $this->upload($vectors);

        $this->assertSame(501, $result['data']['file_id']);
        $this->assertSame(File::VECTOR_STATE_VECTORIZED, $file->getVectorState());
        $this->assertSame(3, $file->getChunkCount());
    }

    public function testAFailedVectorizationLeavesTheFileUnvectorized(): void
    {
        $vectors = $this->createStub(VectorizationService::class);
        $vectors->method('vectorizeAndStore')
            ->willReturn(['success' => false, 'chunks_created' => 0, 'error' => 'No embedding model configured', 'provider' => 'mariadb']);

        [$result, $file] = $this->upload($vectors);

        $this->assertTrue($result['success']);
        $this->assertSame('processed', $file->getStatus());
        $this->assertNotSame(File::VECTOR_STATE_VECTORIZED, $file->getVectorState());
    }

    /**
     * Uploads "handbook.txt" for user 7. The file gets id 501 and the
     * message written next to it id 902, so the two ids cannot be confused.
     *
     * @return array{0: array<string, mixed>, 1: File}
     */
    private function upload(VectorizationService $vectors): array
    {
        $user = (new User())->setMail('owner@example.com');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnMap([[7, null, null, $user]]);

        $stored = ['file' => null];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$stored): void {
            if ($entity instanceof File) {
                (new \ReflectionProperty(File::class, 'id'))->setValue($entity, 501);
                $stored['file'] = $entity;
            } elseif ($entity instanceof Message) {
                (new \ReflectionProperty(Message::class, 'id'))->setValue($entity, 902);
            }
        });

        $storage = $this->createStub(FileStorageService::class);
        $storage->method('storeUploadedFile')->willReturn([
            'success' => true,
            'path' => '7/2026/12/handbook.txt',
            'extension' => 'txt',
            'display_name' => 'handbook.txt',
            'size' => 12,
            'mime' => 'text/plain',
        ]);
        $processor = $this->createStub(FileProcessor::class);
        $processor->method('extractText')->willReturn(['Opening hours', []]);

        $result = (new WordPressIntegrationService(
            $this->createStub(HttpClientInterface::class),
            $em,
            $users,
            $this->createStub(WordPressApiKeyIssuer::class),
            $this->createStub(PromptRepository::class),
            $this->createStub(PromptService::class),
            $storage,
            $processor,
            $vectors,
            $this->createStub(WidgetService::class),
            $this->createStub(LoggerInterface::class),
        ))->step3UploadFile(7, $this->createStub(UploadedFile::class));

        $this->assertInstanceOf(File::class, $stored['file']);

        return [$result, $stored['file']];
    }

    private function service(HttpClientInterface $http, EntityManagerInterface $em, UserRepository $users): WordPressIntegrationService
    {
        return new WordPressIntegrationService(
            $http,
            $em,
            $users,
            $this->createStub(WordPressApiKeyIssuer::class),
            $this->createStub(PromptRepository::class),
            $this->createStub(PromptService::class),
            $this->createStub(FileStorageService::class),
            $this->createStub(FileProcessor::class),
            $this->createStub(VectorizationService::class),
            $this->createStub(WidgetService::class),
            $this->createStub(LoggerInterface::class),
        );
    }
}
