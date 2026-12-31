<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * In a chat several people write in, what a model thought before it answered
 * is for the person who asked, whichever way the answer goes out. A public
 * link never holds it, also when one person writes alone.
 */
final class SharedChatThinkingTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const HERS = 'Ana saw a doctor.';
    private const HIS = 'Ben is short of money.';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Chat $chat;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->beginTransaction();
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->chat = $this->newChat($this->ana, $this->newProject($this->ana));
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

    public function testEachWriterReadsTheirOwnAndAReaderNone(): void
    {
        $cem = $this->newPerson('Cem Leser');
        $this->shareChat($this->chat, $cem, 'read');
        $this->answered(null, self::HERS);
        $this->shareChat($this->chat, $this->ben);
        $this->answered($this->ben, self::HIS);

        // Written before Ben came in: he gets the answer, not what the AI thought of her.
        self::assertSame([true, false], $this->thoughts($this->ana));
        self::assertSame([false, true], $this->thoughts($this->ben));
        self::assertSame([false, false], $this->thoughts($cem));

        $this->shareChat($this->chat, $this->ben, null);
        self::assertSame([true, false], $this->thoughts($this->ana), 'also after Ben is gone');
    }

    public function testAMessageKeepsWhatItsPersonWrote(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'What does <think>x</think> mean?', $this->ben);

        self::assertSame('What does <think>x</think> mean?', $this->rows($this->ana)[0]['text']);
    }

    public function testNobodyReadsItThroughAPublicLink(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->answered(null, self::HERS);
        $this->answered($this->ben, self::HIS);
        $this->chat->setShareToken('thinking-public-link')->setIsPublic(true);
        $this->em->flush();

        $this->client->request('GET', '/api/v1/chats/shared/thinking-public-link');
        self::assertResponseIsSuccessful();
        $this->assertOnlyTheAnswer([self::HERS, self::HIS]);
    }

    public function testAPublicLinkOfAChatOfOnePersonHoldsOnlyTheAnswer(): void
    {
        $table = "| Name | Age |\n|---|---|\n| Ana | 41 |";
        // As it is stored: the answer follows the thinking on the same line,
        // where a table is only a table once the thinking is gone.
        $this->answered(null, self::HERS, $table);
        $this->chat->setTitle('New Chat')->setShareToken('thinking-of-one-person')->setIsPublic(true);
        $this->em->flush();

        $this->client->request('GET', '/api/v1/chats/shared/thinking-of-one-person');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::HERS, (string) $this->client->getResponse()->getContent());
        $row = $this->json()['messages'][0];
        self::assertSame($table, $row['text']);
        self::assertSame($table, $row['taskPlan']['cards'][0]['text']);
        self::assertSame($table, $row['taskPlan']['cards'][0]['step_output']);
        self::assertNull($row['thinking_seconds']);

        self::assertSame([true], array_map(static fn (array $own): bool => str_contains($own['text'], self::HERS), $this->rows($this->ana)), 'she still reads her own');
    }

    public function testAPublicLinkHoldsNothingOfAnAnswerThatWasOnlyThoughtAbout(): void
    {
        $this->said($this->chat, '<think>'.self::HERS, null, 'OUT');
        $this->chat->setTitle('New Chat')->setShareToken('thinking-only')->setIsPublic(true);
        $this->em->flush();

        $this->client->request('GET', '/api/v1/chats/shared/thinking-only');
        self::assertResponseIsSuccessful();
        self::assertSame('', $this->json()['messages'][0]['text']);

        $this->client->request('GET', '/shared/de/thinking-only', server: ['HTTP_USER_AGENT' => 'WhatsApp/2']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<title>Shared Chat | ', (string) $this->client->getResponse()->getContent());
    }

    public function testTheLinkPreviewIsNamedAfterTheAnswer(): void
    {
        $this->answered(null, self::HERS);
        $this->chat->setTitle('New Chat')->setShareToken('thinking-link-preview')->setIsPublic(true);
        $this->em->flush();

        $this->client->request('GET', '/shared/de/thinking-link-preview', server: ['HTTP_USER_AGENT' => 'WhatsApp/2']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(rtrim(self::HERS, '.'), $html);
        self::assertStringContainsString('<title>Two metres | ', $html);
    }

    public function testTheLinkPreviewIsNotNamedAfterATable(): void
    {
        $this->answered(null, self::HERS, "| Name | Age |\n|---|---|\n| Ana | 41 |\n\n```sh\nls\n```\n\n## **Two** people\nMore");
        $this->chat->setTitle('New Chat')->setShareToken('thinking-table-preview')->setIsPublic(true);
        $this->em->flush();

        $this->client->request('GET', '/shared/de/thinking-table-preview', server: ['HTTP_USER_AGENT' => 'WhatsApp/2']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<title>Two people | ', (string) $this->client->getResponse()->getContent());
    }

    public function testADownloadHoldsOnlyTheOwn(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->answered(null, self::HERS);
        $this->answered($this->ben, self::HIS);
        $this->authenticateClient($this->client, $this->ana);

        foreach (['/'.$this->chat->getId().'/export', '/'.$this->chat->getId().'/export?format=json', '/export-all'] as $download) {
            $this->client->request('GET', '/api/v1/chats'.$download);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString(self::HERS, (string) $this->client->getResponse()->getContent());
            $this->assertOnlyTheAnswer([self::HIS]);
        }
    }

    public function testACopyBringsOnlyTheOwnAlong(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->answered(null, self::HERS);
        $this->answered($this->ben, self::HIS);
        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('POST', '/api/v1/chats/'.$this->chat->getId().'/continue');
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', '/api/v1/chats/'.$this->json()['chat']['id'].'/messages');
        self::assertStringContainsString(self::HIS, (string) $this->client->getResponse()->getContent());
        $this->assertOnlyTheAnswer([self::HERS]);
    }

    public function testAChatOfOnePersonKeepsIt(): void
    {
        $this->shareChat($this->chat, $this->ben, 'read');
        $this->answered(null, self::HERS);

        self::assertSame([true], $this->thoughts($this->ana));
        self::assertSame([true], $this->thoughts($this->ben));
    }

    private function answered(?User $asked, string $thought, string $said = 'Two metres.'): void
    {
        $answer = $this->said($this->chat, '<think>'.$thought.'</think>'.$said, $asked, 'OUT')
            ->setMeta('thinking_seconds', '4')
            ->setMeta('task_plan', (string) json_encode(['reply_node' => 'n1', 'cards' => [['nodeId' => 'n1', 'capability' => 'chat', 'kind' => 'text', 'state' => 'done', 'text' => '<think>'.$thought.'</think>'.$said, 'step_output' => '<think>'.$thought.'</think>'.$said]]]));
        \assert(null !== $answer->getId());
        $this->em->flush();
    }

    /**
     * @return list<bool> whether the reader gets the thinking of each answer
     */
    private function thoughts(User $reader): array
    {
        return array_map(static function (array $row): bool {
            $has = str_contains($row['text'], '<think>');
            self::assertStringEndsWith('Two metres.', $row['text']);
            self::assertSame($has ? 4 : null, $row['thinking_seconds']);
            self::assertSame($has, str_contains($row['taskPlan']['cards'][0]['text'], '<think>'));

            return $has;
        }, $this->rows($reader));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(User $reader): array
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/messages');
        self::assertResponseIsSuccessful();
        $rows = $this->json()['messages'];
        foreach ($rows as $row) {
            $this->client->request('GET', '/api/v1/messages/'.$row['id']);
            if ($this->client->getResponse()->isSuccessful()) {
                self::assertSame($row['text'], $this->json()['message']['text'], 'one message is what the list says');
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $thoughts
     */
    private function assertOnlyTheAnswer(array $thoughts): void
    {
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Two metres.', $content);
        foreach ($thoughts as $thought) {
            self::assertStringNotContainsString($thought, $content);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
