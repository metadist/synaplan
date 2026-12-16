<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Multitask;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A follow-up looks back exactly one turn of its own chat: the user message
 * before it, never an older one and never another chat.
 */
final class TaskPlanStorePreviousTurnTest extends KernelTestCase
{
    private const OWNER_ID = 987_654_501;

    private EntityManagerInterface $em;
    private TaskPlanStore $store;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->store = static::getContainer()->get(TaskPlanStore::class);
    }

    public function testTheTurnBeforeAFollowUpIsTheOneThatCounts(): void
    {
        $chat = $this->chat();
        $older = $this->message($chat, 'IN', 'Which artists are in OpenCloud?');
        $this->persistPlan($older, 'mcp_fetch', '{"arguments":{"query":"older"}}');
        $this->message($chat, 'OUT', 'Rammstein and Seeed.');
        $previous = $this->message($chat, 'IN', 'Which artist plays longest in OpenCloud?');
        $this->persistPlan($previous, 'mcp_fetch', '{"arguments":{"aggregations":[{"field":"audio.artist"}]}}');
        $this->message($chat, 'OUT', 'Rammstein.');
        $followUp = $this->message($chat, 'IN', 'And the shortest?');
        $other = $this->chat();
        $this->persistPlan($this->message($other, 'IN', 'Elsewhere'), 'mcp_fetch', '{"arguments":{"query":"elsewhere"}}');

        self::assertTrue($this->store->previousTurnUsedConnection((int) $chat->getId(), (int) $followUp->getId()));
        self::assertSame(
            [['serverId' => 95, 'tool' => 'search', 'input' => '{"arguments":{"aggregations":[{"field":"audio.artist"}]}}']],
            $this->store->previousConnectionReads((int) $chat->getId(), (int) $followUp->getId()),
        );
        self::assertFalse($this->store->previousTurnUsedConnection((int) $chat->getId(), (int) $older->getId()), 'the first turn has no turn before it');
    }

    public function testATurnWithoutAConnectionOrAFailedReadAddsNothing(): void
    {
        $chat = $this->chat();
        $chatOnly = $this->message($chat, 'IN', 'Write a poem');
        $this->persistPlan($chatOnly, 'chat', '{"text":"poem"}');
        $afterChat = $this->message($chat, 'IN', 'Another one');
        $failed = $this->message($chat, 'IN', 'Which artist plays longest in OpenCloud?');
        $this->persistPlan($failed, 'mcp_fetch', '{"arguments":{"metric":"sum"}}', 'failed');
        $afterFailure = $this->message($chat, 'IN', 'And now?');

        self::assertFalse($this->store->previousTurnUsedConnection((int) $chat->getId(), (int) $afterChat->getId()));
        self::assertTrue($this->store->previousTurnUsedConnection((int) $chat->getId(), (int) $afterFailure->getId()), 'a failed read still used the connection');
        self::assertSame([], $this->store->previousConnectionReads((int) $chat->getId(), (int) $afterFailure->getId()), 'only reads that worked are shown as examples');
    }

    public function testAFollowUpFindsTheFolderThePreviousTurnRead(): void
    {
        $chat = $this->chat();
        $read = $this->message($chat, 'IN', 'Which files are in my Nextcloud?');
        $this->persistPlan($read, 'folder_fetch', '{"channel":"nextcloud"}');
        $followUp = $this->message($chat, 'IN', 'And what does the price list say?');

        self::assertTrue($this->store->previousTurnReadFolder((int) $chat->getId(), (int) $followUp->getId()));
        self::assertFalse($this->store->previousTurnUsedConnection((int) $chat->getId(), (int) $followUp->getId()));
        self::assertFalse($this->store->previousTurnReadFolder((int) $chat->getId(), (int) $read->getId()), 'the first turn has no turn before it');
    }

    private function persistPlan(Message $message, string $capability, string $stepInput, string $status = 'done'): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => $capability]],
        ]);
        $read = 'mcp_fetch' === $capability;
        $this->store->persistWithStatuses((int) $message->getId(), $plan, null, ['n1' => $status], 'done', [], [
            'n1' => ['query' => $read ? 'OpenCloud · search' : null, 'step_input' => $stepInput] + ($read ? ['connection' => ['server_id' => 95, 'tool' => 'search']] : []),
        ]);
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::OWNER_ID)->setTitle('Follow-up chat')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat, string $direction, string $text): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setChatId($chat->getId())
            ->setText($text)
            ->setDirection($direction)
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setDateTime(date('Y-m-d H:i:s'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
