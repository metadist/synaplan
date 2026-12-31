<?php

namespace App\Tests\Controller;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Media\MediaAccessTokenService;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

class FileControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private $client;
    private $em;
    private ?User $testUser = null;
    private string $authToken;

    /**
     * Files we created on disk during the test, removed in tearDown.
     *
     * @var list<string>
     */
    private array $diskPaths = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get('doctrine')->getManager();

        $userRepository = $this->client->getContainer()->get(UserRepository::class);
        $this->testUser = $userRepository->findOneBy(['mail' => 'admin@synaplan.com']);

        if (!$this->testUser) {
            $this->markTestSkipped('Test user not found. Run fixtures first.');
        }

        $this->authToken = $this->authenticateClient($this->client, $this->testUser);
    }

    protected function tearDown(): void
    {
        if (isset($this->testUser)) {
            if (!$this->em || !$this->em->isOpen()) {
                self::bootKernel();
                $this->em = self::getContainer()->get('doctrine')->getManager();
            }

            $files = $this->em->getRepository(File::class)
                ->findBy(['userId' => $this->testUser->getId()]);
            foreach ($files as $file) {
                $this->em->remove($file);
            }
            $this->em->flush();
        }

        if ([] !== $this->diskPaths) {
            foreach ($this->diskPaths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $this->diskPaths = [];
        }

        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testUploadSingleTextFile(): void
    {
        $testFile = $this->createTestFile('test.txt', 'This is a test file with some content for extraction.');

        $uploadedFile = new UploadedFile(
            $testFile,
            'test.txt',
            'text/plain',
            null,
            true
        );

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'TEST_GROUP',
            'process_level' => 'vectorize',
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(1, $data['files']);
        $this->assertArrayHasKey('id', $data['files'][0]);
        $this->assertArrayHasKey('extracted_text_length', $data['files'][0]);
        $this->assertGreaterThan(0, $data['files'][0]['extracted_text_length']);
        $this->assertArrayHasKey('vectorized', $data['files'][0]);
    }

    public function testUploadMultipleFiles(): void
    {
        $file1 = $this->createTestFile('doc1.txt', 'First document content');
        $file2 = $this->createTestFile('doc2.txt', 'Second document content');

        $uploadedFile1 = new UploadedFile($file1, 'doc1.txt', 'text/plain', null, true);
        $uploadedFile2 = new UploadedFile($file2, 'doc2.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'MULTI_TEST',
            'process_level' => 'extract',
        ], [
            'files' => [$uploadedFile1, $uploadedFile2],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertCount(2, $data['files']);
    }

    public function testUploadWithExtractOnlyProcessLevel(): void
    {
        $testFile = $this->createTestFile('extract_only.txt', 'Test content');
        $uploadedFile = new UploadedFile($testFile, 'extract_only.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'EXTRACT_ONLY',
            'process_level' => 'extract',
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('extracted_text_length', $data['files'][0]);
        $this->assertArrayNotHasKey('vectorized', $data['files'][0], 'Extract-only should not attempt vectorization');
    }

    public function testUploadWithInvalidProcessLevel(): void
    {
        $testFile = $this->createTestFile('test.txt', 'content');
        $uploadedFile = new UploadedFile($testFile, 'test.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'TEST',
            'process_level' => 'invalid_level',
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('extracted_text_length', $data['files'][0]);
        $this->assertEquals('vectorize', $data['process_level'], 'Invalid process level should default to vectorize');
    }

    public function testUploadWithoutAuthentication(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $testFile = $this->createTestFile('test.txt', 'content');
        $uploadedFile = new UploadedFile($testFile, 'test.txt', 'text/plain', null, true);

        $client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'TEST',
        ], [
            'files' => [$uploadedFile],
        ]);

        $response = $client->getResponse();
        $this->assertEquals(401, $response->getStatusCode());
    }

    public function testUploadWithoutFiles(): void
    {
        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'TEST',
            'process_level' => 'extract',
        ], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(400, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertStringContainsString('No files uploaded', $data['error']);
    }

    public function testListFiles(): void
    {
        $testFile = $this->createTestFile('list_test.txt', 'Content for listing test');
        $uploadedFile = new UploadedFile($testFile, 'list_test.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'LIST_TEST',
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $this->client->request('GET', '/api/v1/files', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('files', $data);
        $this->assertArrayHasKey('pagination', $data);
        $this->assertIsArray($data['files']);
        $this->assertGreaterThan(0, count($data['files']));
    }

    public function testListFilesWithGroupFilter(): void
    {
        $testFile = $this->createTestFile('filtered.txt', 'Filtered content');
        $uploadedFile = new UploadedFile($testFile, 'filtered.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'FILTER_TEST_UNIQUE',
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $this->client->request('GET', '/api/v1/files?group_key=FILTER_TEST_UNIQUE', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $data = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('files', $data);
        $this->assertIsArray($data['files']);
    }

    public function testDeleteFile(): void
    {
        $testFile = $this->createTestFile('delete_test.txt', 'To be deleted');
        $uploadedFile = new UploadedFile($testFile, 'delete_test.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => 'DELETE_TEST',
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $uploadResponse = json_decode($this->client->getResponse()->getContent(), true);
        $fileId = $uploadResponse['files'][0]['id'];

        $this->client->request('DELETE', '/api/v1/files/'.$fileId, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
    }

    public function testDeleteNonExistentFile(): void
    {
        $this->client->request('DELETE', '/api/v1/files/999999', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertEquals(404, $response->getStatusCode());
    }

    public function testAProjectsSourceIsNotReachableThroughTheLibraryRoutes(): void
    {
        $projectFolder = Project::GROUP_KEY_PREFIX.'6f1c0b6e-0000-4000-8000-'.bin2hex(random_bytes(6));
        $source = new File();
        $source->setUserId((int) $this->testUser->getId());
        $source->setFileName('project-source.txt');
        $source->setFilePath('/uploads/project-source-'.bin2hex(random_bytes(4)).'.txt');
        $source->setFileType('txt');
        $source->setFileSize(12);
        $source->setFileMime('text/plain');
        $source->setStatus('uploaded');
        $source->setSource('project_file');
        $source->setGroupKey($projectFolder);
        $this->em->persist($source);
        $this->em->flush();
        $sourceId = $source->getId();
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken, 'CONTENT_TYPE' => 'application/json'];

        $this->client->request('DELETE', '/api/v1/files/'.$sourceId, [], [], $auth);
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('PUT', '/api/v1/files/'.$sourceId.'/group-key', [], [], $auth, json_encode(['groupKey' => 'Elsewhere']));
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('DELETE', '/api/v1/files/'.$sourceId.'/group-key', [], [], $auth);
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('DELETE', '/api/v1/files/groups?group_key='.rawurlencode($projectFolder), [], [], $auth);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        $kept = $this->em->getRepository(File::class)->find($sourceId);
        $this->assertInstanceOf(File::class, $kept);
        $this->assertSame($projectFolder, $kept->getGroupKey());
    }

    public function testAProjectsFolderIsNotATargetForLibraryFiles(): void
    {
        $projectFolder = Project::GROUP_KEY_PREFIX.'6f1c0b6e-0000-4000-8000-'.bin2hex(random_bytes(6));
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken];

        $blocked = new UploadedFile($this->createTestFile('into_project.txt', 'Not a source'), 'into_project.txt', 'text/plain', null, true);
        $this->client->request('POST', '/api/v1/files/upload', ['group_key' => $projectFolder], ['files' => [$blocked]], $auth);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $own = new UploadedFile($this->createTestFile('own_folder.txt', 'A library file'), 'own_folder.txt', 'text/plain', null, true);
        $this->client->request('POST', '/api/v1/files/upload', ['group_key' => 'project:customer-docs'], ['files' => [$own]], $auth);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $fileId = json_decode($this->client->getResponse()->getContent(), true)['files'][0]['id'];

        $this->client->request('PUT', '/api/v1/files/'.$fileId.'/group-key', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['groupKey' => $projectFolder]));
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/api/v1/files/'.$fileId.'/accept', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['group_key' => $projectFolder]));
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        $this->assertSame('project:customer-docs', $this->em->getRepository(File::class)->find($fileId)->getGroupKey());
    }

    public function testDeleteGroupRejectsAMissingName(): void
    {
        $this->client->request('DELETE', '/api/v1/files/groups', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testDeleteGroupRemovesTheFolder(): void
    {
        $groupKey = 'FOLDER_DELETE_ROUTE_'.bin2hex(random_bytes(4));
        $testFile = $this->createTestFile('folder-delete.txt', 'inside the folder');
        $uploadedFile = new UploadedFile($testFile, 'folder-delete.txt', 'text/plain', null, true);

        $this->client->request('POST', '/api/v1/files/upload', [
            'group_key' => $groupKey,
        ], [
            'files' => [$uploadedFile],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $upload = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertArrayHasKey('id', $upload['files'][0]);

        $this->client->request('DELETE', '/api/v1/files/groups?group_key='.rawurlencode($groupKey), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertSame(1, $data['deleted_files']);

        $this->client->request('GET', '/api/v1/files?group_key='.rawurlencode($groupKey), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);
        $listing = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame(0, $listing['pagination']['total']);

        $this->client->request('GET', '/api/v1/files/groups', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);
        $groups = json_decode($this->client->getResponse()->getContent(), true);
        $names = array_column($groups['groups'] ?? [], 'name');
        $this->assertNotContains($groupKey, $names);
    }

    public function testCheckUploadAllowsValidFile(): void
    {
        $this->client->request(
            'POST',
            '/api/v1/files/check-upload',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode(['filename' => 'doc.pdf', 'size' => 1024])
        );

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['allowed']);
        $this->assertArrayHasKey('max_file_size', $data);
        $this->assertArrayHasKey('allowed_extensions', $data);
        $this->assertArrayHasKey('remaining', $data);
    }

    public function testCheckUploadRejectsDisallowedExtension(): void
    {
        $this->client->request(
            'POST',
            '/api/v1/files/check-upload',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode(['filename' => 'evil.exe', 'size' => 1024])
        );

        $response = $this->client->getResponse();
        $this->assertEquals(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['allowed']);
        $this->assertSame('extension_not_allowed', $data['reason']);
    }

    public function testCheckUploadRequiresFilename(): void
    {
        $this->client->request(
            'POST',
            '/api/v1/files/check-upload',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode(['size' => 1024])
        );

        $response = $this->client->getResponse();
        $this->assertEquals(400, $response->getStatusCode());
    }

    public function testCheckUploadRequiresAuthentication(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();

        $client->request(
            'POST',
            '/api/v1/files/check-upload',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['filename' => 'doc.pdf', 'size' => 1024])
        );

        $response = $client->getResponse();
        $this->assertEquals(401, $response->getStatusCode());
    }

    /**
     * Issue #1190: a chat-generated file whose on-disk binary is missing but
     * whose BFILETEXT survives must be downloadable — the controller
     * regenerates the binary from the stored text instead of returning 404.
     */
    public function testDownloadRegeneratesMissingGeneratedBinaryFromText(): void
    {
        $file = new File();
        $file->setUserId($this->testUser->getId());
        $file->setFilePath('missing/'.uniqid('regen_', true).'.docx');
        $file->setFileType('docx');
        $file->setFileName('Trainingsplan.docx');
        $file->setFileSize(0);
        $file->setFileMime('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $file->setFileText("# Trainingsplan\n\nMontag: **Bankdrücken** 3 x 10 Wdh.");
        $file->setStatus('generated');
        $file->setSource('generated');
        $file->setCreatedAt(time());

        $this->em->persist($file);
        $this->em->flush();
        $fileId = $file->getId();

        $this->client->request('GET', '/api/v1/files/'.$fileId.'/download', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        // A 200 binary response for a file whose on-disk path does not exist can
        // ONLY come from the BFILETEXT regeneration fallback — a 404 JSON error
        // would be returned otherwise.
        $this->assertEquals(200, $response->getStatusCode(), 'Missing-binary generated file must be regenerated, not 404');
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
        $this->assertStringContainsString(
            'Trainingsplan.docx',
            (string) $response->headers->get('Content-Disposition'),
            'Regenerated download must keep the original filename'
        );
    }

    public function testIssuesAMediaTokenToTheAuthenticatedCaller(): void
    {
        $this->client->request('GET', '/api/v1/files/media-token', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->authToken,
        ]);

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('token', $data);
        $this->assertIsString($data['token']);
        $this->assertNotSame('', $data['token']);
        $this->assertSame(MediaAccessTokenService::TTL, $data['expiresIn']);
    }

    public function testMediaTokenRequiresAuthentication(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/files/media-token');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A media element cannot send an Authorization header. The download route
     * is therefore public at the firewall and the controller accepts the
     * read-only media token in the query string.
     */
    public function testDownloadAcceptsAMediaTokenWithoutASession(): void
    {
        $this->assertInstanceOf(User::class, $this->testUser);
        $file = $this->persistDownloadableFile();
        $token = $this->client->getContainer()->get(MediaAccessTokenService::class)
            ->generate($this->testUser);

        $this->client->getCookieJar()->clear();
        $this->client->request(
            'GET',
            '/api/v1/files/'.$file->getId().'/download?'.MediaAccessTokenService::QUERY_PARAM.'='.urlencode($token),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testDownloadRejectsAnInvalidMediaToken(): void
    {
        $file = $this->persistDownloadableFile();

        $this->client->getCookieJar()->clear();
        $this->client->request(
            'GET',
            '/api/v1/files/'.$file->getId().'/download?'.MediaAccessTokenService::QUERY_PARAM.'=not-a-token',
        );

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    public function testDownloadStillRequiresACredential(): void
    {
        $file = $this->persistDownloadableFile();

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/files/'.$file->getId().'/download');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The native app loads previews from another origin, where an <img> sends
     * no session cookie. The media token is then its only credential.
     */
    public function testThumbAcceptsAMediaTokenWithoutASession(): void
    {
        $this->assertInstanceOf(User::class, $this->testUser);
        $file = $this->persistFileWithThumb();
        $token = $this->client->getContainer()->get(MediaAccessTokenService::class)
            ->generate($this->testUser);

        $this->client->getCookieJar()->clear();
        $this->client->request(
            'GET',
            '/api/v1/files/'.$file->getId().'/thumb?'.MediaAccessTokenService::QUERY_PARAM.'='.urlencode($token),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testThumbStillRequiresAValidCredential(): void
    {
        $file = $this->persistFileWithThumb();

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/files/'.$file->getId().'/thumb');
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'GET',
            '/api/v1/files/'.$file->getId().'/thumb?'.MediaAccessTokenService::QUERY_PARAM.'=not-a-token',
        );
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    private function persistFileWithThumb(): File
    {
        $file = $this->persistDownloadableFile();
        // The stored picture doubles as its own preview: only the access rule matters here.
        $file->setThumbPath($file->getFilePath());
        $this->em->flush();

        return $file;
    }

    private function persistDownloadableFile(): File
    {
        $this->assertInstanceOf(User::class, $this->testUser);
        $userId = $this->testUser->getId();
        $this->assertNotNull($userId);

        $uploadDir = $this->client->getContainer()->getParameter('app.upload_dir');
        if (!is_string($uploadDir)) {
            $this->fail('app.upload_dir must be a string.');
        }

        $pathBuilder = $this->client->getContainer()->get(UserUploadPathBuilder::class);
        $relativePath = $pathBuilder->buildUserBaseRelativePath($userId)
            .'/'.date('Y').'/'.date('m').'/media_'.bin2hex(random_bytes(4)).'.png';
        $absolute = $uploadDir.'/'.$relativePath;
        if (!is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0o775, true);
        }
        file_put_contents($absolute, 'png-bytes');
        $this->diskPaths[] = $absolute;

        $file = new File();
        $file->setUserId($userId);
        $file->setFilePath($relativePath);
        $file->setFileType('image');
        $file->setFileName(basename($relativePath));
        $file->setFileSize((int) filesize($absolute));
        $file->setFileMime('image/png');
        $file->setStatus('uploaded');
        $file->setCreatedAt(time());
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function createTestFile(string $filename, string $content): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'synaplan_test_');
        file_put_contents($tempFile, $content);

        return $tempFile;
    }
}
