<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\File;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Billing\PlanLimitEnforcement;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the Files page and the chat are told when the account's limit for
 * reading files is used up or its storage is full: a code the app says in the
 * person's language, and when the limit frees again if it ever does.
 */
final class FileReadingLimitTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private const MONTH = 2_592_000;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->setting(PlanLimitEnforcement::CONFIG_GROUP, PlanLimitEnforcement::KEY_WITHOUT_BILLING, 'true');
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @param callable(self, User): array<string, mixed> $ask
     */
    #[DataProvider('waysToRead')]
    public function testALimitForGoodSaysSo(callable $ask, int $status): void
    {
        $this->setting('RATELIMITS_NEW', 'FILE_ANALYSIS_TOTAL', '1');
        $user = $this->userOf('NEW');
        $this->used($user, time() - 60);

        $refusal = $ask($this, $user);

        self::assertSame($status, $this->client->getResponse()->getStatusCode(), $this->body());
        self::assertSame('rate_limited', $refusal['code'] ?? null, $this->body());
        self::assertArrayNotHasKey('resetAt', $refusal);
    }

    /**
     * @param callable(self, User): array<string, mixed> $ask
     */
    #[DataProvider('waysToRead')]
    public function testAMonthlyLimitSaysWhenItIsFreeAgain(callable $ask, int $status): void
    {
        $this->setting('RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '1');
        $user = $this->userOf('PRO');
        $read = time() - 3 * 86_400;
        $this->used($user, $read);

        $refusal = $ask($this, $user);

        self::assertSame($status, $this->client->getResponse()->getStatusCode(), $this->body());
        self::assertSame('rate_limited', $refusal['code'] ?? null, $this->body());
        self::assertSame($read + self::MONTH, $refusal['resetAt'] ?? null);
    }

    /**
     * @return iterable<string, array{0: callable(self, User): array<string, mixed>, 1: int}>
     */
    public static function waysToRead(): iterable
    {
        yield 'the question before an upload' => [static fn (self $test): array => $test->check('plan.txt', 26), Response::HTTP_OK];
        yield 'an upload to the files' => [static fn (self $test): array => $test->upload('/api/v1/files/upload', 'files')['errors'][0], Response::HTTP_PARTIAL_CONTENT];
        yield 'a file for a message' => [static fn (self $test): array => $test->upload('/api/v1/messages/upload-file', 'file'), Response::HTTP_TOO_MANY_REQUESTS];
        yield 'reading a stored file' => [static fn (self $test, User $user): array => $test->ask($test->unread($user), 'process'), Response::HTTP_OK];
        yield 'describing a file' => [static fn (self $test, User $user): array => $test->ask($test->unread($user), 'describe'), Response::HTTP_TOO_MANY_REQUESTS];
        yield 'a created file for the knowledge' => [static fn (self $test, User $user): array => $test->ask($test->unread($user), 'index-prompt'), Response::HTTP_TOO_MANY_REQUESTS];
    }

    public function testAnUploadNamesEveryReasonAsACode(): void
    {
        $this->setting('RATELIMITS_PRO', 'STORAGE_GB', '0');
        $this->userOf('PRO');

        $check = $this->check('plan.txt', 26);
        self::assertSame('storage_exceeded', $check['reason']);
        self::assertSame('storage_full', $check['code']);

        $errors = $this->upload('/api/v1/files/upload', 'files')['errors'];
        self::assertSame('plan.txt', $errors[0]['filename']);
        self::assertSame('storage_full', $errors[0]['code']);
        self::assertArrayNotHasKey('resetAt', $errors[0]);
    }

    /** The app falls back to its own words, but an older client still reads these. */
    public function testTheAnswerKeepsWhatItSaidBefore(): void
    {
        $this->setting('RATELIMITS_NEW', 'FILE_ANALYSIS_TOTAL', '1');
        $user = $this->userOf('NEW');
        $this->used($user, time() - 60);

        $check = $this->check('plan.txt', 26);
        self::assertSame(['rate_limit_exceeded', 1, 1], [$check['reason'], $check['used'], $check['limit']]);
        self::assertStringStartsWith('Rate limit exceeded', $check['message']);

        $chat = $this->upload('/api/v1/messages/upload-file', 'file');
        self::assertSame(
            ['Rate limit exceeded for FILE_ANALYSIS', true, 'FILE_ANALYSIS', 1, 1],
            [$chat['error'], $chat['rate_limit_exceeded'], $chat['action'], $chat['used'], $chat['limit']],
        );

        $describe = $this->ask($this->unread($user), 'describe');
        self::assertSame('rate_limited', $describe['errorType']);
    }

    private function userOf(string $level): User
    {
        $user = $this->newUser('file-limit');
        $user->setUserLevel($level);
        $this->em->flush();
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    private function unread(User $user): File
    {
        $file = (new File())
            ->setUserId((int) $user->getId())
            ->setFilePath('')
            ->setFileType('png')
            ->setFileName('plan.png')
            ->setFileSize(26)
            ->setFileMime('image/png')
            ->setFileText('')
            ->setSource('web_upload')
            ->setStatus('uploaded')
            ->setVectorState(File::VECTOR_STATE_PENDING);
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    private function check(string $name, int $size): array
    {
        $this->client->request(
            'POST',
            '/api/v1/files/check-upload',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['filename' => $name, 'size' => $size], \JSON_THROW_ON_ERROR),
        );

        return $this->answer();
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(string $path, string $field): array
    {
        $stored = (string) tempnam(sys_get_temp_dir(), 'file-limit');
        file_put_contents($stored, 'The niche is 560 x 590 mm');
        $file = new UploadedFile($stored, 'plan.txt', 'text/plain', null, true);
        $this->client->request('POST', $path, files: [$field => 'files' === $field ? [$file] : $file]);
        if (is_file($stored)) {
            unlink($stored);
        }

        return $this->answer();
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(File $file, string $what): array
    {
        $this->client->request('POST', '/api/v1/files/'.$file->getId().'/'.$what, server: ['CONTENT_TYPE' => 'application/json']);

        return $this->answer();
    }

    private function used(User $user, int $at): void
    {
        $this->em->getConnection()->executeStatement(
            "INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (?, ?, 'FILE_ANALYSIS', 'test', 'test', 0, 0, 0, 0, 0, 0, '0.000000', 0, 'success', '', '{}')",
            [$user->getId(), $at],
        );
    }

    private function setting(string $group, string $setting, string $value): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, $group, $setting, $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        return json_decode($this->body(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
