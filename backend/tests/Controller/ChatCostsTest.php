<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\SharedChatRepository;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Each person sees only the tokens and costs of the answers they asked for
 * (§0 #227, #232): in a chat several people write in, in a chat that is only
 * shown to somebody, in every download, and nobody through a public link.
 * Ana owns the chat and Ben writes in it.
 */
final class ChatCostsTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const HERS = ['tokens' => 4_711, 'cost' => '0.041000', 'extra' => '0.001100'];
    private const HIS = ['tokens' => 8_822, 'cost' => '0.082000', 'extra' => '0.002200'];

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

    public function testEachWriterSeesTheirOwnAndAReaderNone(): void
    {
        $cem = $this->newPerson('Cem Leser');
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $cem, 'read');
        $this->answered(null, self::HERS);
        $this->answered($this->ben, self::HIS);

        self::assertSame([self::HERS, null], $this->listed($this->ana), 'the owner of the chat does not see what Ben used either');
        self::assertSame([null, self::HIS], $this->listed($this->ben));
        self::assertSame([null, null], $this->listed($cem));
    }

    public function testASingleMessageKeepsTheRule(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $hers = $this->answered(null, self::HERS);
        $his = $this->answered($this->ben, self::HIS);

        self::assertSame(self::HERS, $this->single($this->ana, $hers));
        self::assertNull($this->single($this->ana, $his));
        self::assertSame(self::HIS, $this->single($this->ben, $his));
    }

    /** What a person used stays theirs to see after their right went down. */
    public function testSomebodyWhoMayNoLongerWriteStillSeesTheirOwn(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->answered($this->ben, self::HIS);
        $this->answered(null, self::HERS);
        $this->shareChat($this->chat, $this->ben, 'read');
        $this->switchSharing(writingTogether: false);

        self::assertSame([self::HIS, null], $this->listed($this->ben));
        self::assertSame([null, self::HERS], $this->listed($this->ana));
    }

    /** Their answers stay in the chat when their account goes; the amounts do not fall to the owner. */
    public function testWhatADeletedAccountUsedIsNobodysToSee(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'How wide?', $this->ben);
        $this->answered($this->ben, self::HIS);
        static::getContainer()->get(SharedChatRepository::class)->forget((int) $this->ben->getId());
        $this->em->clear();

        self::assertSame([null, null], $this->listed($this->ana));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function plainShares(): iterable
    {
        foreach (['read', 'use'] as $level) {
            yield $level.', writing together off' => [$level, false];
            yield $level.', writing together on' => [$level, true];
        }
    }

    /** A chat only its owner writes in, shown to somebody: with the switch off as well. */
    #[DataProvider('plainShares')]
    public function testWhoIsOnlyShownAChatSeesNoCosts(string $level, bool $writingTogether): void
    {
        $this->switchSharing(writingTogether: $writingTogether);
        $this->chat = $this->newChat($this->ana, null);
        $this->shareChat($this->chat, $this->ben, $level);
        $this->answered(null, self::HERS);

        self::assertSame([null], $this->listed($this->ben));
        self::assertSame([self::HERS], $this->listed($this->ana), 'her own chat is for her as before');
    }

    public function testNobodySeesCostsThroughAPublicLink(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->answered(null, self::HERS);
        $this->answered($this->ben, self::HIS);
        $this->chat->setShareToken('costs-public-link')->setIsPublic(true);
        $this->em->flush();

        // Signed in or not: the link knows no reader.
        foreach ([null, $this->ana, $this->ben] as $reader) {
            $this->client->getCookieJar()->clear();
            if (null !== $reader) {
                $this->authenticateClient($this->client, $reader);
            }
            $this->client->request('GET', '/api/v1/chats/shared/costs-public-link');
            self::assertResponseIsSuccessful();
            self::assertSame([null, null], $this->amounts($this->json()['messages']));
            self::assertNoAmount([self::HERS, self::HIS], (string) $this->client->getResponse()->getContent());
        }
    }

    public function testADownloadHoldsOnlyTheOwnCosts(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->answered(null, self::HERS);
        $this->answered($this->ben, self::HIS);
        $this->authenticateClient($this->client, $this->ana);

        foreach (['/export', '/export?format=json', '/export?format=pdf'] as $download) {
            $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().$download);
            self::assertResponseIsSuccessful();
            $file = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString(self::HERS['cost'], $file, $download);
            self::assertNoAmount([self::HIS], $file);
        }

        $this->client->request('GET', '/api/v1/chats/export-all');
        self::assertResponseIsSuccessful();
        $file = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(self::HERS['cost'], $file);
        self::assertNoAmount([self::HIS], $file);
    }

    /** "Continue as my copy" makes the messages the copier's own; what they cost stays behind. */
    public function testACopyBringsNoCostsAlong(): void
    {
        $this->shareChat($this->chat, $this->ben, 'use');
        $this->answered(null, self::HERS);
        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('POST', '/api/v1/chats/'.$this->chat->getId().'/continue');
        self::assertResponseStatusCodeSame(201);
        $copy = (int) $this->json()['chat']['id'];

        $this->client->request('GET', '/api/v1/chats/'.$copy.'/messages');
        self::assertResponseIsSuccessful();
        self::assertSame([null], $this->amounts($this->json()['messages']));
    }

    /**
     * @param array{tokens: int, cost: string, extra: string} $amounts
     */
    private function answered(?User $asked, array $amounts): Message
    {
        $answer = $this->said($this->chat, 'Two metres.', $asked, 'OUT')
            ->setMeta('ai_chat_provider', 'test')
            ->setMeta('ai_chat_model', 'test-model')
            ->setMeta('ai_chat_usage', (string) json_encode(['total_tokens' => $amounts['tokens']]))
            ->setMeta('ai_chat_cost', $amounts['cost'])
            ->setMeta('ai_usage_extra', (string) json_encode([['kind' => 'SORT', 'totalTokens' => 9, 'cost' => $amounts['extra']]]));
        $this->em->flush();

        return $answer;
    }

    /**
     * @return list<array{tokens: int, cost: string, extra: string}|null>
     */
    private function listed(User $reader): array
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/messages');
        self::assertResponseIsSuccessful();

        return $this->amounts($this->json()['messages']);
    }

    /**
     * @return array{tokens: int, cost: string, extra: string}|null
     */
    private function single(User $reader, Message $message): ?array
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', '/api/v1/messages/'.$message->getId());
        self::assertResponseIsSuccessful();

        return $this->amounts([$this->json()['message']])[0];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{tokens: int, cost: string, extra: string}|null>
     */
    private function amounts(array $rows): array
    {
        return array_map(static function (array $row): ?array {
            self::assertSame(null === $row['usage'], null === $row['usageExtra'], 'both or neither');

            return null === $row['usage'] ? null : ['tokens' => $row['usage']['totalTokens'], 'cost' => $row['usage']['cost'], 'extra' => $row['usageExtra'][0]['cost']];
        }, $rows);
    }

    /**
     * @param list<array{tokens: int, cost: string, extra: string}> $of
     */
    private static function assertNoAmount(array $of, string $text): void
    {
        foreach ($of as $amounts) {
            foreach (['"totalTokens":'.$amounts['tokens'], $amounts['cost'], $amounts['extra']] as $amount) {
                self::assertStringNotContainsString($amount, $text);
            }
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
