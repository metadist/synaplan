<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\ConfigRepository;
use App\Service\Auth\TokenService;
use App\Service\Billing\BillingService;
use App\Service\Billing\StripePriceMap;
use App\Service\Project\Export\ProjectExportTurn;
use App\Service\Project\ProjectsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Who gets an answer at all, and what a download leaves behind that ends in another way than planned. */
final class ProjectExportAttackTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private const FILE_BYTES = 3 * 1024 * 1024;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;
    private string $token = '';
    private string $onDisk;
    private int $timeLimit;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->beginTransaction();
        $this->onDisk = static::getContainer()->getParameter('kernel.project_dir').'/var/uploads/project-export-attack-'.bin2hex(random_bytes(6));
        $this->timeLimit = (int) ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        set_time_limit($this->timeLimit);
        if (is_file($this->onDisk)) {
            unlink($this->onDisk);
        }
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @return iterable<string, array{0: string, 1: string|null, 2: bool, 3: int, 4: string|null}>
     */
    public static function switches(): iterable
    {
        $people = [
            'a free owner' => [AccountLevel::FREE, true],
            'a paying owner' => [AccountLevel::LEGACY_PRO, true],
            'an admin with the project' => [AccountLevel::ADMIN, true],
            'a paying stranger' => [AccountLevel::LEGACY_PRO, false],
            'an admin without the project' => [AccountLevel::ADMIN, false],
            'nobody signed in' => [null, false],
        ];
        $ok = [200, null];
        $off = [404, 'feature_not_configured'];
        $none = [404, 'Project not found'];
        $signIn = [401, null];
        $answers = [
            '0' => [$off, $off, $off, $off, $off, $signIn],
            'admins' => [$off, $off, $ok, $off, $none, $signIn],
            'paid' => [$off, $ok, $ok, $none, $none, $signIn],
            '1' => [$ok, $ok, $ok, $none, $none, $signIn],
        ];
        foreach ($answers as $switch => $row) {
            foreach (array_combine(array_keys($people), $row) as $who => $answer) {
                yield 'export "'.$switch.'", '.$who => [(string) $switch, ...$people[$who], ...$answer];
            }
        }
    }

    #[DataProvider('switches')]
    public function testTheSwitchAndTheOwnerDecideWhoGetsAnAnswer(string $switch, ?string $level, bool $owns, int $status, ?string $error): void
    {
        $this->switchExport($switch);
        $this->ownerWithProject();
        $this->newProjectFile($this->project, 'SECRET.txt', text: 'SECRET text');
        if (null !== $level) {
            $person = $owns ? $this->owner : $this->newUser('project-export-attack-stranger');
            $person->setUserLevel($level);
            $this->em->flush();
            $this->signIn($person);
        }

        foreach (['/plan', '', '?group='] as $path) {
            $this->client->request('GET', $this->url().$path);

            $body = $this->client->getInternalResponse()->getContent();
            self::assertSame($status, $this->client->getResponse()->getStatusCode(), $path.' '.substr($body, 0, 300));
            if (200 !== $status) {
                self::assertStringNotContainsString('SECRET', $body);
                self::assertStringNotContainsString($this->project->getName(), $body);
            }
            if (null !== $error) {
                self::assertSame($error, json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['error']);
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function listsForOneValue(): iterable
    {
        yield 'groups' => ['?group[]=Offers'];
        yield 'zones' => ['?timezone[]=UTC'];
    }

    #[DataProvider('listsForOneValue')]
    public function testAnExportThatIsOffIsNotFoundWhateverIsAskedFor(string $query): void
    {
        $this->switchExport('0');
        $this->ownerWithProject();
        $this->signIn($this->owner);

        $this->client->request('GET', $this->url().$query);

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testAGroupThePersonDoesNotSeeAnswersLikeOneThatDoesNotExist(): void
    {
        $this->ownerWithProject();
        $this->signIn($this->owner);
        $member = $this->newUser('project-export-attack-member');
        $private = $this->newProjectFile($this->project, 'private.txt');
        $elsewhere = $this->newProjectFile($this->newProject($this->owner, 'Bath'), 'elsewhere.txt');
        $connection = $this->em->getConnection();
        $connection->update('BPROJECTFILES', ['BGROUP' => 'Private', 'BVISIBILITY' => 'private', 'BADDEDBY' => $member->getId()], ['BFILEID' => $private->getId()]);
        $connection->update('BPROJECTFILES', ['BGROUP' => 'Elsewhere'], ['BFILEID' => $elsewhere->getId()]);

        $answers = [];
        foreach (['Nowhere', 'Private', 'Elsewhere'] as $group) {
            $this->client->request('GET', $this->url().'?group='.$group);
            $answers[] = [$this->client->getResponse()->getStatusCode(), $this->client->getInternalResponse()->getContent()];
        }

        self::assertSame(404, $answers[0][0]);
        self::assertSame([$answers[0]], array_unique($answers, \SORT_REGULAR));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function hostileProjectNames(): iterable
    {
        yield 'another file name behind a quote' => ['plan"; filename="evil.exe'];
        yield 'another file name in the long form' => ["plan; filename*=UTF-8''evil.exe"];
        yield 'a percent sign, which the plain name may not hold' => ['100% %0d%0aX-Evil: 1'];
        yield 'a header after two line breaks' => ["plan\r\n\r\n<script>alert(1)</script>"];
        yield 'an extension that is written backwards' => ["plan\u{202E}exe.fdp"];
        yield 'a way out of the folder for downloads' => ['..\\../..\\evil'];
        yield 'nothing that can be seen' => [" \u{200B}. .\u{FEFF}"];
        yield 'a name that is as long as it may be' => [str_repeat("\u{1F4D0}", 120)];
    }

    #[DataProvider('hostileProjectNames')]
    public function testTheNameOfAProjectStaysTheNameOfOneFile(string $name): void
    {
        $this->ownerWithProject();
        $this->signIn($this->owner);
        $this->em->getConnection()->update('BPROJECTS', ['BNAME' => $name], ['BID' => $this->project->getId()]);
        $this->em->clear();

        $this->client->request('GET', $this->url());

        $headers = $this->client->getResponse()->headers;
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertFalse($headers->has('X-Evil'));
        self::assertCount(1, $headers->all('Content-Disposition'));
        self::assertMatchesRegularExpression(
            '/^attachment; filename="?[A-Za-z0-9 _()-][A-Za-z0-9 ._()-]*\.zip"?(; filename\*=utf-8\'\'(?:[A-Za-z0-9._~-]|%(?!0|1|2F|5C|3A|22|E2%80%AE)[0-9A-F]{2})+\.zip)?$/',
            (string) $headers->get('Content-Disposition'),
        );
    }

    public function testAskingForTheHeadersAloneTakesNoTurn(): void
    {
        $this->ownerWithProject();
        $this->signIn($this->owner);

        $this->client->request('HEAD', $this->url());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('', $this->client->getInternalResponse()->getContent());
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Content-Length'));
        self::assertFalse($this->hasTurn(), 'Nothing is sent, so nothing gives the turn back: the download that follows gets 429.');
        self::assertSame($this->timeLimit, (int) ini_get('max_execution_time'));
        $this->client->request('GET', $this->url());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<string, array{0: int|null}>
     */
    public static function changes(): iterable
    {
        yield 'it grew' => [self::FILE_BYTES + 100];
        yield 'it shrank' => [self::FILE_BYTES - 100];
        yield 'it is gone' => [null];
    }

    /**
     * An office document that is saved while the download runs, or a file that is deleted.
     *
     * @param int|null $bytes what the file holds when it is sent; null when it is gone
     */
    #[DataProvider('changes')]
    public function testAFileThatChangedSinceItWasCountedMakesTheDownloadFail(?int $bytes): void
    {
        $response = $this->answerWithAnUpload();
        null === $bytes ? unlink($this->onDisk) : file_put_contents($this->onDisk, str_repeat('b', $bytes));

        $sent = $this->send($response);

        self::assertFalse($this->hasTurn());
        self::assertSame($this->timeLimit, (int) ini_get('max_execution_time'));
        self::assertLessThan((int) $response->headers->get('Content-Length'), $sent, 'The download is as long as was said, so the browser reports a cut file as saved.');
    }

    public function testAStoppedDownloadGivesTheTurnBack(): void
    {
        $response = $this->answerWithAnUpload();
        self::assertTrue($this->hasTurn());

        $sent = $this->send($response, intdiv(self::FILE_BYTES, 3));

        self::assertLessThan(self::FILE_BYTES, $sent);
        self::assertFalse($this->hasTurn());
        self::assertSame($this->timeLimit, (int) ini_get('max_execution_time'));
        $this->client->request('GET', $this->url());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    private function url(): string
    {
        return '/api/v1/projects/'.$this->project->getUuid().'/export';
    }

    /** Before the first account is saved: that already starts the services which are replaced here. */
    private function switchExport(string $for): void
    {
        static::getContainer()->set(BillingService::class, new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro'])));
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', '1', exportEnvValue: $for));
    }

    private function ownerWithProject(): void
    {
        $this->owner = $this->newUser('project-export-attack-http');
        $this->project = $this->newProject($this->owner);
    }

    private function signIn(User $person): void
    {
        $this->token = $this->authenticateClient($this->client, $person);
    }

    private function hasTurn(): bool
    {
        return static::getContainer()->get(ProjectExportTurn::class)->isTaken((int) $this->owner->getId());
    }

    /** The answer for a project with one file on the disk, before its first byte is sent. */
    private function answerWithAnUpload(): Response
    {
        $this->ownerWithProject();
        $this->signIn($this->owner);
        file_put_contents($this->onDisk, str_repeat('a', self::FILE_BYTES));
        $this->newProjectFile($this->project, 'offer.docx', type: 'docx')->setFilePath(basename($this->onDisk))->setFileSize(self::FILE_BYTES);
        $this->em->flush();
        $kernel = static::$kernel ?? throw new \LogicException('No kernel.');
        $response = $kernel->handle(Request::create($this->url(), cookies: [TokenService::ACCESS_COOKIE => $this->token]));
        self::assertSame(200, $response->getStatusCode());

        return $response;
    }

    /**
     * @param int|null $stopAfter from how many bytes on the person has closed the browser
     *
     * @return int how many bytes arrived
     */
    private function send(Response $response, ?int $stopAfter = null): int
    {
        $sent = 0;
        ob_start();
        ob_start(static function (string $data) use (&$sent, $stopAfter): string {
            $sent += \strlen($data);
            if (null !== $stopAfter && $sent > $stopAfter && '' !== $data) {
                throw new \RuntimeException('The download was stopped');
            }

            return '';
        });
        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
            ob_end_clean();
        }

        return $sent;
    }
}
