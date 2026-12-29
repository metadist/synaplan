<?php

namespace App\Tests\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\MessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tests for MessageRepository.
 *
 * Focus on findChatHistory() with intelligent limit logic
 */
class MessageRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MessageRepository $repository;
    private ?User $testUser = null;
    private ?Chat $testChat = null;

    protected function setUp(): void
    {
        parent::setUp();

        $kernel = self::bootKernel();
        $this->em = $kernel->getContainer()
            ->get('doctrine')
            ->getManager();

        $this->repository = $this->em->getRepository(Message::class);

        // Create test user
        $this->testUser = new User();
        $this->testUser->setMail('test_'.time().'@test.com');
        $this->testUser->setPw('test123');
        $this->testUser->setProviderId('WEB');
        $this->testUser->setUserLevel('NEW');
        $this->em->persist($this->testUser);
        $this->em->flush(); // Flush user first to get ID

        // Create test chat (now user has ID)
        $this->testChat = new Chat();
        $this->testChat->setUserId($this->testUser->getId());
        $this->testChat->setTitle('Test Chat');
        $this->em->persist($this->testChat);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        // Clean up test data
        if ($this->testChat) {
            $messages = $this->repository->findBy(['chatId' => $this->testChat->getId()]);
            foreach ($messages as $message) {
                $this->em->remove($message);
            }
            $this->em->remove($this->testChat);
        }

        if ($this->testUser) {
            $this->em->remove($this->testUser);
        }

        $this->em->flush();

        parent::tearDown();
    }

    public function testFindChatHistoryReturnsMessagesFromSpecificChat(): void
    {
        // Create messages in our test chat
        $this->createTestMessage('Message 1', 100);
        $this->createTestMessage('Message 2', 200);
        $this->createTestMessage('Message 3', 300);

        // Create messages in a different chat (should not be returned)
        $otherChat = new Chat();
        $otherChat->setUserId($this->testUser->getId());
        $otherChat->setTitle('Other Chat');
        $this->em->persist($otherChat);
        $this->em->flush();

        $otherMessage = new Message();
        $otherMessage->setUserId($this->testUser->getId());
        $otherMessage->setChat($otherChat); // Use setChat() instead of setChatId()
        $otherMessage->setTrackingId(999);
        $otherMessage->setUnixTimestamp(400);
        $otherMessage->setDateTime(date('YmdHis'));
        $otherMessage->setText('Other chat message');
        $otherMessage->setDirection('IN');
        $otherMessage->setProviderIndex('WEB');
        $otherMessage->setMessageType('TEST');
        $otherMessage->setTopic('CHAT');
        $otherMessage->setLanguage('en');
        $otherMessage->setStatus('complete');
        $this->em->persist($otherMessage);
        $this->em->flush();

        // Get chat history
        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId()
        );

        $this->assertCount(3, $history, 'Should return exactly 3 messages from test chat');
        $this->assertEquals('Message 1', $history[0]->getText());
        $this->assertEquals('Message 2', $history[1]->getText());
        $this->assertEquals('Message 3', $history[2]->getText());

        // Clean up
        $this->em->remove($otherChat);
        $this->em->remove($otherMessage);
        $this->em->flush();
    }

    public function testFindChatHistoryRespectsMaxMessages(): void
    {
        // Create 40 short messages
        for ($i = 1; $i <= 40; ++$i) {
            $this->createTestMessage("Message {$i}", $i * 10);
        }

        // Request max 30 messages
        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            30  // maxMessages
        );

        $this->assertCount(30, $history, 'Should return max 30 messages');
        // Should return newest 30 messages (11-40) in chronological order
        $this->assertEquals('Message 11', $history[0]->getText());
        $this->assertEquals('Message 40', $history[29]->getText());
    }

    public function testFindChatHistoryRespectsMaxTotalChars(): void
    {
        // Create messages with known lengths
        // Each message is exactly 100 chars long (including "Message X: " prefix)
        for ($i = 1; $i <= 20; ++$i) {
            $baseText = "Message {$i}: ";
            $padding = str_repeat('x', 85 - strlen($baseText));
            $this->createTestMessage($baseText.$padding, $i * 10);
        }

        // Request with 500 char limit (should fit ~5 messages)
        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            30,      // maxMessages
            500      // maxTotalChars
        );

        $this->assertLessThanOrEqual(6, count($history), 'Should return ~5 messages within 500 chars');

        // Verify total chars is under limit
        $totalChars = 0;
        foreach ($history as $msg) {
            $totalChars += strlen($msg->getText());
        }
        $this->assertLessThanOrEqual(500, $totalChars, 'Total chars should not exceed limit');
    }

    public function testFindChatHistoryDoesNotCountFileTextTowardCharBudget(): void
    {
        $older = new Message();
        $older->setUserId($this->testUser->getId());
        $older->setChat($this->testChat);
        $older->setTrackingId(time());
        $older->setUnixTimestamp(time());
        $older->setDateTime(date('YmdHis'));
        $older->setText('Short text');
        $older->setFileText(str_repeat('x', 1000));
        $older->setDirection('IN');
        $older->setProviderIndex('WEB');
        $older->setMessageType('TEST');
        $older->setTopic('CHAT');
        $older->setLanguage('en');
        $older->setStatus('complete');
        $this->em->persist($older);

        $newer = new Message();
        $newer->setUserId($this->testUser->getId());
        $newer->setChat($this->testChat);
        $newer->setTrackingId(time());
        $newer->setUnixTimestamp(time() + 1);
        $newer->setDateTime(date('YmdHis'));
        $newer->setText('Another message');
        $newer->setDirection('IN');
        $newer->setProviderIndex('WEB');
        $newer->setMessageType('TEST');
        $newer->setTopic('CHAT');
        $newer->setLanguage('en');
        $newer->setStatus('complete');
        $this->em->persist($newer);

        $this->em->flush();

        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            30,
            500
        );

        $this->assertCount(2, $history, 'fileText must not evict older text-only turns');
        $this->assertEquals('Short text', $history[0]->getText());
        $this->assertEquals('Another message', $history[1]->getText());
    }

    public function testFindChatHistoryExcludeMessageIdKeepsPriorTurnsWhenCurrentIsHuge(): void
    {
        $prior = $this->createTestMessage('My name is Thomas', 100);
        $current = $this->createTestMessage(str_repeat('x', 20000), 200);

        $withoutExclude = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            15,
            15000
        );
        $this->assertCount(1, $withoutExclude);
        $this->assertSame($current->getId(), $withoutExclude[0]->getId());

        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            15,
            15000,
            $current->getId(),
        );

        $this->assertCount(1, $history);
        $this->assertSame($prior->getId(), $history[0]->getId());
        $this->assertSame('My name is Thomas', $history[0]->getText());
    }

    public function testFindChatHistoryBeforeAMessageCutsBeforeTheCaps(): void
    {
        $prior = $this->createTestMessage('My name is Thomas', 100);
        $current = $this->createTestMessage('I live in Bonn', 200);
        $this->createTestMessage(str_repeat('x', 20000), 300);
        $this->createTestMessage('Written later', 400);

        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            30,
            15000,
            before: $current,
        );

        $this->assertSame([$prior->getId()], array_map(static fn (Message $m): ?int => $m->getId(), $history), 'a long answer after the message must not evict the turns before it');
    }

    public function testFindChatHistoryKeepsALongAnswerThatIsContinuedAgain(): void
    {
        $this->createTestMessage('Write a long essay', 100);
        $answer = $this->createCustomTestMessage(str_repeat('A', 9000), 200, 'OUT', 'complete');
        foreach ([300, 400] as $at) {
            $this->createCustomTestMessage('Continue your previous response.', $at, 'IN', 'hidden')->setTopic(Message::CONTINUE_TOPIC);
        }
        $this->em->flush();

        $history = $this->repository->findChatHistory($this->testUser->getId(), $this->testChat->getId(), 30, 5000);

        $this->assertSame([$answer->getId()], array_map(static fn (Message $m): ?int => $m->getId(), $history));
    }

    /** Read along, one that waits would be answered before its turn, and one that gets no answer would get one. */
    public function testTheModelReadsNoMessageThatWaitsOrGetsNoAnswer(): void
    {
        $question = $this->createTestMessage('How wide is the niche?', 100);
        $this->createCustomTestMessage('And how high?', 200, 'IN', 'waiting');
        $this->createCustomTestMessage('And how deep?', 300, 'IN', 'unanswered');
        $answer = $this->createCustomTestMessage('Two metres.', 400, 'OUT', 'complete');
        [$user, $chat] = [(int) $this->testUser->getId(), (int) $this->testChat->getId()];

        foreach ([
            $this->repository->findChatHistory($user, $chat),
            $this->repository->findMessagesBetween($user, $chat, 0, (int) $answer->getId()),
        ] as $read) {
            $this->assertSame([$question->getId(), $answer->getId()], array_map(static fn (Message $m): ?int => $m->getId(), $read));
        }
    }

    public function testFindChatHistoryAlwaysReturnsAtLeastOneMessage(): void
    {
        // Create one huge message (exceeds char limit)
        $this->createTestMessage(str_repeat('x', 20000), time());

        // Request with small char limit
        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId(),
            30,
            100  // Very small limit
        );

        $this->assertCount(1, $history, 'Should always return at least 1 message');
    }

    public function testFindChatHistoryReturnsOldestFirst(): void
    {
        $this->createTestMessage('First', 100);
        $this->createTestMessage('Second', 200);
        $this->createTestMessage('Third', 300);

        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId()
        );

        $this->assertEquals('First', $history[0]->getText());
        $this->assertEquals('Second', $history[1]->getText());
        $this->assertEquals('Third', $history[2]->getText());
    }

    public function testFindChatHistoryWithEmptyChat(): void
    {
        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId()
        );

        $this->assertIsArray($history);
        $this->assertEmpty($history);
    }

    public function testFindChatHistoryReturnsMixedUserIdMessages(): void
    {
        // Simulate WhatsApp scenario: incoming messages have a different userId
        // than outgoing messages, but all belong to the same chat.
        $whatsappSystemUserId = 99999;

        $incomingMsg = new Message();
        $incomingMsg->setUserId($whatsappSystemUserId);
        $incomingMsg->setChat($this->testChat);
        $incomingMsg->setTrackingId(1000001);
        $incomingMsg->setUnixTimestamp(100);
        $incomingMsg->setDateTime('20260101120000');
        $incomingMsg->setText('User question via WhatsApp');
        $incomingMsg->setDirection('IN');
        $incomingMsg->setProviderIndex('WHATSAPP');
        $incomingMsg->setMessageType('WTSP');
        $incomingMsg->setTopic('CHAT');
        $incomingMsg->setLanguage('en');
        $incomingMsg->setStatus('complete');
        $this->em->persist($incomingMsg);

        $outgoingMsg = new Message();
        $outgoingMsg->setUserId($this->testUser->getId());
        $outgoingMsg->setChat($this->testChat);
        $outgoingMsg->setTrackingId(1000002);
        $outgoingMsg->setUnixTimestamp(200);
        $outgoingMsg->setDateTime('20260101120100');
        $outgoingMsg->setText('AI response');
        $outgoingMsg->setDirection('OUT');
        $outgoingMsg->setProviderIndex('WHATSAPP');
        $outgoingMsg->setMessageType('WTSP');
        $outgoingMsg->setTopic('CHAT');
        $outgoingMsg->setLanguage('en');
        $outgoingMsg->setStatus('complete');
        $this->em->persist($outgoingMsg);
        $this->em->flush();

        $history = $this->repository->findChatHistory(
            $this->testUser->getId(),
            $this->testChat->getId()
        );

        $this->assertCount(2, $history, 'Should return both messages regardless of userId');
        $this->assertEquals('User question via WhatsApp', $history[0]->getText());
        $this->assertEquals('AI response', $history[1]->getText());
    }

    public function testFindLatestIncomingEmailByExternalIdFindsMatchingMessage(): void
    {
        $matchingMessage = new Message();
        $matchingMessage->setUserId($this->testUser->getId());
        $matchingMessage->setChat($this->testChat);
        $matchingMessage->setTrackingId(time());
        $matchingMessage->setUnixTimestamp(time());
        $matchingMessage->setDateTime(date('YmdHis'));
        $matchingMessage->setText('Incoming email');
        $matchingMessage->setDirection('IN');
        $matchingMessage->setProviderIndex('EMAIL');
        $matchingMessage->setMessageType('MAIL');
        $matchingMessage->setTopic('CHAT');
        $matchingMessage->setLanguage('en');
        $matchingMessage->setStatus('complete');
        $this->em->persist($matchingMessage);
        $this->em->flush();
        $matchingMessage->setMeta('channel', 'email');
        $matchingMessage->setMeta('external_id', '<abc123@example.com>');
        $matchingMessage->setMeta('from_email', 'sender@example.com');
        $this->em->flush();

        $otherMessage = new Message();
        $otherMessage->setUserId($this->testUser->getId());
        $otherMessage->setChat($this->testChat);
        $otherMessage->setTrackingId(time() + 1);
        $otherMessage->setUnixTimestamp(time() + 1);
        $otherMessage->setDateTime(date('YmdHis', time() + 1));
        $otherMessage->setText('Different sender');
        $otherMessage->setDirection('IN');
        $otherMessage->setProviderIndex('EMAIL');
        $otherMessage->setMessageType('MAIL');
        $otherMessage->setTopic('CHAT');
        $otherMessage->setLanguage('en');
        $otherMessage->setStatus('complete');
        $this->em->persist($otherMessage);
        $this->em->flush();
        $otherMessage->setMeta('channel', 'email');
        $otherMessage->setMeta('external_id', '<abc123@example.com>');
        $otherMessage->setMeta('from_email', 'other@example.com');
        $this->em->flush();

        $found = $this->repository->findLatestIncomingEmailByExternalId('<abc123@example.com>', 'sender@example.com');

        $this->assertNotNull($found);
        $this->assertSame($matchingMessage->getId(), $found->getId());
    }

    public function testFindRecentIncomingEmailByFingerprintReturnsMostRecentMatch(): void
    {
        $now = time();

        $olderMessage = new Message();
        $olderMessage->setUserId($this->testUser->getId());
        $olderMessage->setChat($this->testChat);
        $olderMessage->setTrackingId($now - 120);
        $olderMessage->setUnixTimestamp($now - 120);
        $olderMessage->setDateTime(date('YmdHis', $now - 120));
        $olderMessage->setText('Old incoming email');
        $olderMessage->setDirection('IN');
        $olderMessage->setProviderIndex('EMAIL');
        $olderMessage->setMessageType('MAIL');
        $olderMessage->setTopic('CHAT');
        $olderMessage->setLanguage('en');
        $olderMessage->setStatus('complete');
        $this->em->persist($olderMessage);
        $this->em->flush();
        $olderMessage->setMeta('channel', 'email');
        $olderMessage->setMeta('email_fingerprint', 'fp-123');
        $this->em->flush();

        $newerMessage = new Message();
        $newerMessage->setUserId($this->testUser->getId());
        $newerMessage->setChat($this->testChat);
        $newerMessage->setTrackingId($now - 60);
        $newerMessage->setUnixTimestamp($now - 60);
        $newerMessage->setDateTime(date('YmdHis', $now - 60));
        $newerMessage->setText('New incoming email');
        $newerMessage->setDirection('IN');
        $newerMessage->setProviderIndex('EMAIL');
        $newerMessage->setMessageType('MAIL');
        $newerMessage->setTopic('CHAT');
        $newerMessage->setLanguage('en');
        $newerMessage->setStatus('complete');
        $this->em->persist($newerMessage);
        $this->em->flush();
        $newerMessage->setMeta('channel', 'email');
        $newerMessage->setMeta('email_fingerprint', 'fp-123');
        $this->em->flush();

        $found = $this->repository->findRecentIncomingEmailByFingerprint('fp-123', 600);

        $this->assertNotNull($found);
        $this->assertSame($newerMessage->getId(), $found->getId());
    }

    public function testFindRecentIncomingEmailByFingerprintReturnsNullWhenNoMatch(): void
    {
        $now = time();
        $message = new Message();
        $message->setUserId($this->testUser->getId());
        $message->setChat($this->testChat);
        $message->setTrackingId($now);
        $message->setUnixTimestamp($now);
        $message->setDateTime(date('YmdHis', $now));
        $message->setText('Incoming email without matching fingerprint');
        $message->setDirection('IN');
        $message->setProviderIndex('EMAIL');
        $message->setMessageType('MAIL');
        $message->setTopic('CHAT');
        $message->setLanguage('en');
        $message->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();
        $message->setMeta('channel', 'email');
        $message->setMeta('email_fingerprint', 'different-fp');
        $this->em->flush();

        $found = $this->repository->findRecentIncomingEmailByFingerprint('fp-123', 600);

        $this->assertNull($found);
    }

    public function testCountByChatIdReturnsZeroForNullChat(): void
    {
        $this->assertSame(0, $this->repository->countByChatId(null));
    }

    public function testCountByChatIdReturnsTotalForChat(): void
    {
        $this->createTestMessage('A', 100);
        $this->createTestMessage('B', 200);
        $this->createTestMessage('C', 300);

        $this->assertSame(3, $this->repository->countByChatId($this->testChat->getId()));
    }

    public function testCountByChatIdExcludesFailedMessagesByDefault(): void
    {
        $this->createTestMessage('Complete 1', 100);
        $this->createCustomTestMessage('Failed', 150, 'IN', 'failed');
        $this->createTestMessage('Complete 2', 200);

        $this->assertSame(2, $this->repository->countByChatId($this->testChat->getId()));
    }

    public function testCountByChatIdCanIncludeFailedMessages(): void
    {
        $this->createTestMessage('Complete', 100);
        $this->createCustomTestMessage('Failed', 150, 'IN', 'failed');

        $this->assertSame(
            2,
            $this->repository->countByChatId($this->testChat->getId(), null, null, false)
        );
    }

    public function testCountByChatIdFiltersByDirection(): void
    {
        $this->createCustomTestMessage('Visitor 1', 100, 'IN', 'complete');
        $this->createCustomTestMessage('AI reply', 110, 'OUT', 'complete');
        $this->createCustomTestMessage('Visitor 2', 200, 'IN', 'complete');
        $this->createCustomTestMessage('Operator', 210, 'OUT', 'complete');

        $this->assertSame(
            2,
            $this->repository->countByChatId($this->testChat->getId(), 'IN'),
            'should count only IN-direction messages'
        );
        $this->assertSame(
            2,
            $this->repository->countByChatId($this->testChat->getId(), 'OUT'),
            'should count only OUT-direction messages'
        );
    }

    public function testCountByChatIdFiltersByTimestampLowerBound(): void
    {
        $this->createTestMessage('Old', 100);
        $this->createTestMessage('Recent1', 200);
        $this->createTestMessage('Recent2', 300);

        // Inclusive lower bound: 200 should still match.
        $this->assertSame(
            2,
            $this->repository->countByChatId($this->testChat->getId(), null, 200)
        );
    }

    public function testCountByChatIdsBulkReturnsMapKeyedByChatId(): void
    {
        $this->createTestMessage('A1', 100);
        $this->createTestMessage('A2', 200);

        $secondChat = new Chat();
        $secondChat->setUserId($this->testUser->getId());
        $secondChat->setTitle('Second Chat');
        $this->em->persist($secondChat);
        $this->em->flush();

        $secondMessage = new Message();
        $secondMessage->setUserId($this->testUser->getId());
        $secondMessage->setChat($secondChat);
        $secondMessage->setTrackingId(time());
        $secondMessage->setUnixTimestamp(500);
        $secondMessage->setDateTime(date('YmdHis', 500));
        $secondMessage->setText('B1');
        $secondMessage->setDirection('IN');
        $secondMessage->setProviderIndex('WEB');
        $secondMessage->setMessageType('TEST');
        $secondMessage->setTopic('CHAT');
        $secondMessage->setLanguage('en');
        $secondMessage->setStatus('complete');
        $this->em->persist($secondMessage);
        $this->em->flush();

        $counts = $this->repository->countByChatIds([
            $this->testChat->getId(),
            $secondChat->getId(),
            999999, // does not exist; must be absent from the map (NOT keyed with 0)
        ]);

        $this->assertSame(2, $counts[$this->testChat->getId()] ?? null);
        $this->assertSame(1, $counts[$secondChat->getId()] ?? null);
        $this->assertArrayNotHasKey(999999, $counts);

        // Cleanup
        $this->em->remove($secondMessage);
        $this->em->remove($secondChat);
        $this->em->flush();
    }

    public function testCountByChatIdsReturnsEmptyMapForEmptyInput(): void
    {
        $this->assertSame([], $this->repository->countByChatIds([]));
    }

    /**
     * The live-chat quiet exception is an OR. Doctrine andWhere() does not
     * wrap the expression, so without extra parens `unixTimestamp < :beforeUnix`
     * would bypass user / cursor / source filters and leak other users' rows.
     */
    public function testFindDigestCandidatesLiveChatOrDoesNotBypassUserFilter(): void
    {
        $otherUser = new User();
        $otherUser->setMail('digest_leak_'.time().'@test.com');
        $otherUser->setPw('test123');
        $otherUser->setProviderId('WEB');
        $otherUser->setUserLevel('NEW');
        $this->em->persist($otherUser);
        $this->em->flush();

        $otherChat = new Chat();
        $otherChat->setUserId($otherUser->getId());
        $otherChat->setTitle('Other user chat');
        $this->em->persist($otherChat);
        $this->em->flush();

        $foreign = new Message();
        $foreign->setUserId($otherUser->getId());
        $foreign->setChat($otherChat);
        $foreign->setTrackingId(time());
        $foreign->setUnixTimestamp(100);
        $foreign->setDateTime(date('YmdHis', 100));
        $foreign->setText('foreign old message');
        $foreign->setDirection('IN');
        $foreign->setProviderIndex('WEB');
        $foreign->setMessageType('TEST');
        $foreign->setTopic('CHAT');
        $foreign->setLanguage('en');
        $foreign->setStatus('complete');
        $this->em->persist($foreign);
        $this->em->flush();

        $ownOtherChat = new Chat();
        $ownOtherChat->setUserId($this->testUser->getId());
        $ownOtherChat->setTitle('Own other chat');
        $this->em->persist($ownOtherChat);
        $this->em->flush();

        $own = new Message();
        $own->setUserId($this->testUser->getId());
        $own->setChat($ownOtherChat);
        $own->setTrackingId(time());
        $own->setUnixTimestamp(9_999_999);
        $own->setDateTime(date('YmdHis', 9_999_999));
        $own->setText('own recent other-chat should match via chatId');
        $own->setDirection('IN');
        $own->setProviderIndex('WEB');
        $own->setMessageType('TEST');
        $own->setTopic('CHAT');
        $own->setLanguage('en');
        $own->setStatus('complete');
        $this->em->persist($own);
        $this->em->flush();

        $hits = $this->repository->findDigestCandidates(
            $this->testUser->getId(),
            0,
            1_000,
            50,
            null,
            $this->testChat->getId(),
        );

        $ids = array_map(static fn (Message $m): int => (int) $m->getId(), $hits);
        $this->assertContains($own->getId(), $ids);
        $this->assertNotContains($foreign->getId(), $ids);

        $this->em->remove($own);
        $this->em->remove($ownOtherChat);
        $this->em->remove($foreign);
        $this->em->remove($otherChat);
        $this->em->remove($otherUser);
        $this->em->flush();
    }

    /**
     * A failed turn is never digested: its question and the error reply would
     * come back as a memory of something the model never answered.
     */
    public function testFindDigestCandidatesLeavesFailedTurnsOut(): void
    {
        $answered = $this->createTestMessage('weisst Du, wer ich bin?', 100);
        $failedQuestion = $this->createTestMessage('du kennst meinen namen', 101);
        $failedReply = $this->createCustomTestMessage('Bei der Beantwortung dieser Anfrage ist etwas schiefgelaufen.', 102, 'OUT', 'complete');
        $failedQuestion->setTopic(Message::FAILED_TOPIC);
        $failedReply->setTopic(Message::FAILED_TOPIC);
        $this->em->flush();

        $hits = $this->repository->findDigestCandidates($this->testUser->getId(), 0, 1_000, 50);

        $ids = array_map(static fn (Message $m): int => (int) $m->getId(), $hits);
        $this->assertContains($answered->getId(), $ids);
        $this->assertNotContains($failedQuestion->getId(), $ids);
        $this->assertNotContains($failedReply->getId(), $ids);
    }

    /**
     * A young failed turn will never become a candidate, so it must not hold
     * the digest cursor back the way a young answered turn does.
     */
    public function testAYoungFailedTurnDoesNotHoldTheDigestCursor(): void
    {
        $failed = $this->createTestMessage('du kennst meinen namen', 5_000);
        $failed->setTopic(Message::FAILED_TOPIC);
        $this->em->flush();

        $this->assertNull($this->repository->lowestSkippedDigestCandidateId($this->testUser->getId(), 0, 1_000));

        $answered = $this->createTestMessage('weisst Du, wer ich bin?', 5_001);
        $this->assertSame($answered->getId(), $this->repository->lowestSkippedDigestCandidateId($this->testUser->getId(), 0, 1_000));
    }

    /**
     * Helper to create test message.
     */
    private function createTestMessage(string $text, int $timestamp): Message
    {
        return $this->createCustomTestMessage($text, $timestamp, 'IN', 'complete');
    }

    /**
     * Helper to create a test message with explicit direction/status — used by the
     * countByChatId() tests which need to exercise direction filtering and the
     * "exclude failed" code path.
     */
    private function createCustomTestMessage(
        string $text,
        int $timestamp,
        string $direction,
        string $status,
    ): Message {
        $message = new Message();
        $message->setUserId($this->testUser->getId());
        $message->setChat($this->testChat);
        $message->setTrackingId(time());
        $message->setUnixTimestamp($timestamp);
        $message->setDateTime(date('YmdHis', $timestamp));
        $message->setText($text);
        $message->setDirection($direction);
        $message->setProviderIndex('WEB');
        $message->setMessageType('TEST');
        $message->setTopic('CHAT');
        $message->setLanguage('en');
        $message->setStatus($status);

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
