<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\Subscription;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Research\UrlContentService;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a person hears whose limit for reading files or whose budget is used
 * up, for every way to give a project something to read. The limits are the
 * real ones: the rows of the plan and the usage of the account.
 */
final class ProjectFileLimitTest extends WebTestCase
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
        $pages = $this->createMock(UrlContentService::class);
        $pages->expects(self::never())->method('fetchForReading');
        static::getContainer()->set(UrlContentService::class, $pages);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheNoteAfterTheLastFreeOneSaysTheLimitIsForGood(): void
    {
        $this->setting('RATELIMITS_NEW', 'FILE_ANALYSIS_TOTAL', '1');
        $project = $this->projectOf('NEW');

        $this->send('POST', $project, '/sources', ['type' => 'text', 'title' => 'First', 'text' => 'The niche is 560 x 590 mm']);
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), $this->body());

        $this->send('POST', $project, '/sources', ['type' => 'text', 'title' => 'Second', 'text' => 'The door opens to the left']);
        $this->assertRefused('rate_limited');
        self::assertSame(1, $this->em->getRepository(File::class)->count(['groupKey' => $project->getGroupKey()]), 'nothing was added');
    }

    /**
     * @param callable(self, Project): void $ask
     */
    #[DataProvider('waysToRead')]
    public function testALimitForGoodSaysSo(callable $ask): void
    {
        $this->setting('RATELIMITS_NEW', 'FILE_ANALYSIS_TOTAL', '1');
        $project = $this->projectOf('NEW');
        $this->used($project, time() - 60);

        $ask($this, $project);

        $this->assertRefused('rate_limited');
    }

    /**
     * @param callable(self, Project): void $ask
     */
    #[DataProvider('waysToRead')]
    public function testAMonthlyLimitSaysWhenItIsFreeAgain(callable $ask): void
    {
        $this->setting('RATELIMITS_PRO', 'FILE_ANALYSIS_MONTHLY', '1');
        $project = $this->projectOf('PRO');
        $first = time() - 5 * 86_400;
        $second = time() - 3 * 86_400;
        $this->used($project, $second);
        $this->used($project, $first);

        $ask($this, $project);

        // Two files in a month of one: the second has to age out as well.
        $this->assertRefused('rate_limited', $second + self::MONTH);
    }

    /**
     * @return iterable<string, array{0: callable(self, Project): void}>
     */
    public static function waysToRead(): iterable
    {
        yield 'a note' => [static function (self $test, Project $project): void {
            $test->send('POST', $project, '/sources', ['type' => 'text', 'title' => 'Note', 'text' => 'The niche is 560 x 590 mm']);
        }];
        yield 'a link' => [static function (self $test, Project $project): void {
            $test->send('POST', $project, '/sources', ['type' => 'link', 'url' => 'https://example.com/a']);
        }];
        yield 'an upload' => [static function (self $test, Project $project): void {
            $test->upload($project);
        }];
        yield 'every unread file' => [static function (self $test, Project $project): void {
            $test->unread($project);
            $test->send('POST', $project, '/sources/read');
        }];
        yield 'one unread file' => [static function (self $test, Project $project): void {
            $test->send('POST', $project, '/sources/'.$test->unread($project)->getId().'/refresh');
        }];
        yield 'a picture from a chat' => [static function (self $test, Project $project): void {
            $test->send('POST', $project, '/sources/'.$test->unread($project, ProjectFile::ORIGIN_CHAT)->getId().'/refresh');
        }];
        yield 'a link again' => [static function (self $test, Project $project): void {
            $link = $test->newProjectFile($project, 'Page', 'project_link', 'https://example.com/a');
            $test->send('POST', $project, '/sources/'.$link->getId().'/refresh');
        }];
    }

    public function testAUsedUpBudgetSaysThatItIsTheBudget(): void
    {
        $this->budgetOf('PRO', '10.00');
        $project = $this->projectOf('PRO');
        $this->used($project, time(), '5000.000000');
        $upload = $this->unread($project);
        $picture = $this->unread($project, ProjectFile::ORIGIN_CHAT);
        $document = $this->unread($project, ProjectFile::ORIGIN_CHAT, 'pdf');

        $this->send('POST', $project, '/sources/read');
        $this->assertRefused('budget_used_up');
        foreach ([$upload, $picture, $document] as $file) {
            $this->send('POST', $project, '/sources/'.$file->getId().'/refresh');
            $this->assertRefused('budget_used_up');
        }
    }

    /** The background reader takes both without asking the limit, so the page must not refuse them. */
    public function testAFileFromAChatThatCostsNoSlotIsStillTaken(): void
    {
        $this->setting('RATELIMITS_NEW', 'FILE_ANALYSIS_TOTAL', '1');
        $project = $this->projectOf('NEW');
        $this->used($project, time() - 60);

        foreach (['with its text' => 'Some text', 'a document' => ''] as $what => $text) {
            $file = $this->unread($project, ProjectFile::ORIGIN_CHAT, 'pdf', $text);
            $this->send('POST', $project, '/sources/'.$file->getId().'/refresh');
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $what.': '.$this->body());
        }
    }

    private function assertRefused(string $code, ?int $resetAt = null): void
    {
        $body = json_decode($this->body(), true, flags: \JSON_THROW_ON_ERROR);
        $refusal = $body['errors'][0] ?? $body;
        self::assertSame(
            isset($body['errors']) ? Response::HTTP_CREATED : Response::HTTP_TOO_MANY_REQUESTS,
            $this->client->getResponse()->getStatusCode(),
            $this->body(),
        );
        self::assertNotSame('', $refusal['error']);
        unset($refusal['error'], $refusal['filename']);
        self::assertSame(['code' => $code] + (null === $resetAt ? [] : ['resetAt' => $resetAt]), $refusal);
    }

    private function projectOf(string $level): Project
    {
        $user = $this->newUser('project-limit');
        $user->setUserLevel($level);
        $this->em->flush();
        $this->authenticateClient($this->client, $user);

        return $this->newProject($user);
    }

    /** A file nobody has read yet, as an upload of a picture or a chat leaves it. */
    private function unread(Project $project, string $origin = ProjectFile::ORIGIN_UPLOAD, string $type = 'png', string $text = ''): File
    {
        $file = $this->newProjectFile($project, 'plan.'.$type, type: $type, text: $text, withRow: false);
        $file->setStatus('uploaded')->setVectorState(File::VECTOR_STATE_PENDING);
        $this->em->persist(new ProjectFile((int) $file->getId(), (int) $project->getId(), $origin, $project->getUserId()));
        $this->em->flush();

        return $file;
    }

    private function upload(Project $project): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'project-limit');
        file_put_contents($path, 'The niche is 560 x 590 mm');
        $this->client->request(
            'POST',
            '/api/v1/projects/'.$project->getUuid().'/sources',
            files: ['files' => [new UploadedFile($path, 'plan.txt', 'text/plain', null, true)]],
        );
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function used(Project $project, int $at, string $cost = '0.000000'): void
    {
        $this->em->getConnection()->executeStatement(
            "INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (?, ?, 'FILE_ANALYSIS', 'test', 'test', 0, 0, 0, 0, 0, 0, ?, 0, 'success', '', '{}')",
            [$project->getUserId(), $at, $cost],
        );
    }

    private function budgetOf(string $level, string $amount): void
    {
        $plan = static::getContainer()->get(SubscriptionRepository::class)->findOneBy(['level' => $level]);
        self::assertInstanceOf(Subscription::class, $plan);
        $plan->setCostBudgetMonthly($amount);
        $this->em->flush();
    }

    private function setting(string $group, string $setting, string $value): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, $group, $setting, $value);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, Project $project, string $rest, ?array $body = null): void
    {
        $this->client->request(
            $method,
            '/api/v1/projects/'.$project->getUuid().$rest,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    private function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
