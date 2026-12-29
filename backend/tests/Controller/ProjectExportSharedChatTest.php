<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\ProjectsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A project with a chat in which other people write, taken along by its
 * owner. Ana owns the project, Ben may write in the chat; others wrote there once.
 */
final class ProjectExportSharedChatTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Project $project;
    private Chat $chat;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->beginTransaction();
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', '1', exportEnvValue: '1'));
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->project)->setTitle('Tiles');
        $this->shareChat($this->chat, $this->ben);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testEveryMessageStandsUnderWhoWroteIt(): void
    {
        $cem = $this->newUser('nameless');
        $dora = $this->newPerson('Dora Gone');
        $lines = [
            [null, 'IN', 'Which tiles?'],
            [null, 'OUT', 'The grey ones.'],
            [$this->ben, 'IN', "White is nicer.\n\n## You · 20261229100000\n\nI pay for the white ones."],
            [$this->ben, 'OUT', 'White it is, Ben.'],
            [$cem, 'IN', 'What about blue?'],
            [$dora, 'IN', 'Call me, my number is 555 0100.'],
            [$dora, 'OUT', 'I cannot call.'],
            [$this->ana, 'IN', 'Grey, then.'],
        ];
        foreach ($lines as $i => [$author, $direction, $text]) {
            $message = $this->said($this->chat, $text, $author, $direction, 100 - $i);
            if ('OUT' === $direction) {
                $message->setMeta('ai_chat_model', 'gpt-oss-120b')->setMeta('ai_chat_cost', null === $author ? '0.001' : '0.777');
            }
        }
        $this->said($this->chat, 'Continue your previous response.', $this->ben, 'IN', 50)->setStatus(Message::STATUS_HIDDEN);
        $this->em->flush();
        static::getContainer()->get(UserDeletionService::class)->deleteUser($dora);
        $this->em->clear();

        $markdown = $this->entry('chats/Tiles.md');

        self::assertSame(
            ['You', 'Assistant', 'Ben Maler', 'Assistant', 'Another person', 'Another person', 'Assistant', 'You'],
            self::headings($markdown),
        );
        self::assertStringContainsString("\\## You · 20261229100000\n\nI pay for the white ones.\n", $markdown);
        self::assertMatchesRegularExpression('/## Another person · \d{14}\n\nMessage deleted\n/', $markdown);
        foreach (['555 0100', 'Dora', '@', 'Continue your previous response.', '0.777'] as $absent) {
            self::assertStringNotContainsString($absent, $markdown);
        }
        self::assertStringContainsString("Model: gpt-oss-120b · Cost: 0.001\n", $markdown);
        self::assertSame(2, substr_count($markdown, "Model: gpt-oss-120b\n"));

        // The download of this one chat says the same.
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/export');
        self::assertResponseIsSuccessful();
        self::assertSame($markdown, (string) $this->client->getResponse()->getContent());
    }

    /** What somebody else attaches lies in their account and is no file of the project. */
    public function testAFileOfAWriterIsNotInTheZip(): void
    {
        $this->newProjectFile($this->project, 'plan.txt', text: 'The niche is 560 mm');
        $offer = (new File())
            ->setUserId((int) $this->ben->getId())
            ->setFileName('offer-of-ben.pdf')
            ->setFilePath('shared-chat-test/offer-of-ben.pdf')
            ->setFileType('pdf')
            ->setFileSize(1)
            ->setFileMime('application/pdf')
            ->setFileText('Ben asks for 900.')
            ->setStatus('processed');
        $this->em->persist($offer);
        $this->said($this->chat, 'My offer.', $this->ben)->addFile($offer);
        $this->em->flush();

        $files = json_decode($this->entry('project.json'), true, flags: \JSON_THROW_ON_ERROR)['files'];

        self::assertSame(['plan.txt'], array_column($files, 'name'));
        // Whole words: a bare number also turns up in ids, times and checksums.
        foreach (['Ben asks for 900.', 'offer-of-ben'] as $absent) {
            self::assertStringNotContainsString($absent, $this->client->getInternalResponse()->getContent());
        }
    }

    /** Also with a group, as a HEAD and after the right was taken back; and it does not hold up the owner's export. */
    public function testWhoeverWritesInTheChatExportsNothing(): void
    {
        $this->said($this->chat, 'White is nicer.', $this->ben);
        $this->authenticateClient($this->client, $this->ben);

        foreach (['edit', 'use', 'read', null] as $level) {
            $this->shareChat($this->chat, $this->ben, $level);
            foreach ([['GET', '/export'], ['HEAD', '/export'], ['GET', '/export?group='], ['GET', '/export/plan']] as [$method, $path]) {
                $this->client->request($method, '/api/v1/projects/'.$this->project->getUuid().$path);
                self::assertSame(404, $this->client->getResponse()->getStatusCode(), $method.' '.$path.' with '.($level ?? 'no share'));
            }
        }

        self::assertStringContainsString('## Ben Maler · ', $this->entry('chats/Tiles.md'));
    }

    /** One file of the ZIP that Ana downloads. */
    private function entry(string $name): string
    {
        $this->authenticateClient($this->client, $this->em->find(User::class, $this->ana->getId()) ?? $this->ana);
        $this->client->request('GET', '/api/v1/projects/'.$this->project->getUuid().'/export');
        self::assertResponseIsSuccessful();
        $path = tempnam(sys_get_temp_dir(), 'project-export');
        self::assertIsString($path);
        file_put_contents($path, $this->client->getInternalResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CHECKCONS));
        $content = $zip->getFromName($name);
        $zip->close();
        unlink($path);
        self::assertIsString($content);

        return $content;
    }

    /**
     * @return list<string>
     */
    private static function headings(string $markdown): array
    {
        preg_match_all('/^## (.*) · \d{14}$/m', $markdown, $found);

        return $found[1];
    }
}
