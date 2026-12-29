<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\RunStep;
use App\Repository\RunStepRepository;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEvents;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The tool calls a replayed answer names come from the steps of the run
 * that wrote it, and from no other run.
 */
final class RunStepToolCallsTest extends KernelTestCase
{
    private const USER_ID = 987_654_501;
    private const RUN = '01KCTOOLCALLS0000000000001';
    private const OTHER_RUN = '01KCTOOLCALLS0000000000002';

    private EntityManagerInterface $em;
    private RunStepRepository $steps;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->steps = static::getContainer()->get(RunStepRepository::class);
    }

    public function testTheToolCallsOfAReplyComeInOrderWithoutTheirResultText(): void
    {
        $chat = (new Chat())->setUserId(self::USER_ID)->setTitle('Tool calls')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();
        $reply = $this->message($chat, 'OUT', self::RUN);
        $other = $this->message($chat, 'OUT', self::OTHER_RUN);
        $plain = $this->message($chat, 'OUT', null);

        $this->step(self::RUN, 2, ChatRunEvents::TOOL_RESULT, ['tool' => 'web_fetch', 'failed' => true, 'args' => '{"url": "https://example.org"}', 'result' => 'page text']);
        $this->step(self::RUN, 1, ChatRunEvents::TOOL_RESULT, ['tool' => 'web_search', 'failed' => false, 'args' => "{\n    \"query\": \"Zweiter \\\"Weltkrieg\\\"\"\n}", 'result' => 'hits']);
        $this->step(self::RUN, 3, ChatRunEvents::TOOL_CALL, ['tool' => 'web_search']);
        $this->step(self::RUN, 4, ChatRunEvents::TOOL_RESULT, ['tool' => 'send_mail', 'failed' => false, 'declined' => true, 'args' => '{}']);
        $this->step(self::RUN, 5, ChatRunEvents::TOOL_RESULT, ['tool' => 'create_event', 'failed' => true, 'declined' => false, 'unknown' => true, 'args' => '{}']);
        $this->step(self::OTHER_RUN, 1, ChatRunEvents::TOOL_RESULT, ['tool' => 'search_files', 'failed' => false, 'args' => '{}']);
        $this->em->flush();

        $calls = $this->steps->toolCallsOfReplies([(int) $reply->getId(), (int) $plain->getId()], ChatRunDelivery::META, ChatRunEvents::TOOL_RESULT);

        self::assertSame([
            ['message' => $reply->getId(), 'tool' => 'web_search', 'failed' => false, 'declined' => false, 'unknown' => false, 'args' => "{\n    \"query\": \"Zweiter \\\"Weltkrieg\\\"\"\n}"],
            ['message' => $reply->getId(), 'tool' => 'web_fetch', 'failed' => true, 'declined' => false, 'unknown' => false, 'args' => '{"url": "https://example.org"}'],
            ['message' => $reply->getId(), 'tool' => 'send_mail', 'failed' => false, 'declined' => true, 'unknown' => false, 'args' => '{}'],
            ['message' => $reply->getId(), 'tool' => 'create_event', 'failed' => true, 'declined' => false, 'unknown' => true, 'args' => '{}'],
        ], $calls, 'a step kept before there was such a state counts as neither declined nor unknown');
        self::assertSame([], $this->steps->toolCallsOfReplies([], ChatRunDelivery::META, ChatRunEvents::TOOL_RESULT));
        self::assertCount(1, $this->steps->toolCallsOfReplies([(int) $other->getId()], ChatRunDelivery::META, ChatRunEvents::TOOL_RESULT));
    }

    private function message(Chat $chat, string $direction, ?string $runId): Message
    {
        $message = (new Message())
            ->setUserId(self::USER_ID)
            ->setChat($chat)
            ->setChatId($chat->getId())
            ->setText('answer')
            ->setDirection($direction)
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setDateTime(date('Y-m-d H:i:s'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);
        $this->em->flush();
        // The loop stamps its run on a reply that already has its row.
        if (null !== $runId) {
            $message->setMeta(ChatRunDelivery::META, $runId);
            $this->em->flush();
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function step(string $runId, int $seq, string $event, array $data): void
    {
        $this->em->persist(new RunStep($runId, $seq, $event, $data, 0));
    }
}
