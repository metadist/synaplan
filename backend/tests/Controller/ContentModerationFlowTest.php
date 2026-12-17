<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\ContentReport;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\ModerationBlock;
use App\Entity\Share;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Iam\Erasure\ModerationEraser;
use App\Service\Iam\Erasure\UserErasure;
use App\Service\Iam\IamConfig;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Moderation\ContentBlockedException;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The whole path of a content report: who may report what, what kind of
 * report it becomes, what an operator's decision does, and that removed
 * content cannot be shared again until an operator restores it.
 */
final class ContentModerationFlowTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    private KernelBrowser $client;
    private int $sentAt = 1_796_941_516;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        // Report quotas count per client address; every run starts from zero.
        $limiterPool = static::getContainer()->get('cache.rate_limiter');
        \assert($limiterPool instanceof CacheItemPoolInterface);
        $limiterPool->clear();
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        foreach ($this->createdEntities as $entity) {
            if ($entity instanceof Chat && null !== $entity->getId()) {
                $connection->executeStatement('DELETE FROM BCONTENT_REPORTS WHERE BCHATID = ?', [$entity->getId()]);
                $connection->executeStatement('DELETE FROM BMODERATION_BLOCKS WHERE BCONTENTTYPE = ? AND BCONTENTID = ?', [ModerationBlock::CONTENT_TYPE_CHAT, $entity->getId()]);
                $connection->executeStatement('DELETE FROM BSHARES WHERE BRESOURCEKIND = ? AND BRESOURCEID = ?', [ConversationKind::KEY, (string) $entity->getId()]);
            }
            if ($entity instanceof File && null !== $entity->getId()) {
                $connection->executeStatement('DELETE FROM BCONTENT_REPORTS WHERE BCONTENTTYPE = ? AND BCONTENTID = ?', [ContentReport::CONTENT_TYPE_FILE, $entity->getId()]);
                $connection->executeStatement('DELETE FROM BMODERATION_BLOCKS WHERE BCONTENTTYPE = ? AND BCONTENTID = ?', [ModerationBlock::CONTENT_TYPE_FILE, $entity->getId()]);
                $connection->executeStatement('DELETE FROM BFILELINKS WHERE BFILEID = ?', [$entity->getId()]);
            }
        }
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testAReportOnAnAnswerInYourOwnChatIsFeedbackWithNobodyToActAgainst(): void
    {
        $owner = $this->createUser('mod-own');
        $chat = $this->chat($owner, 'Own chat');
        $this->message($chat, $owner, 'IN', 'How do I descale a kettle?');
        $answer = $this->message($chat, $owner, 'OUT', 'Use bleach.');
        $this->authenticateClient($this->client, $owner);

        $created = $this->report('message', (int) $answer->getId(), 'harmful_advice');

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(ContentReport::KIND_AI_OUTPUT, $created['kind']);
        $stored = $this->storedReport((int) $created['reportId']);
        self::assertNull($stored->getReportedUserId(), 'Nobody else is involved, so nobody may be suspended over it');
        self::assertStringContainsString('How do I descale a kettle?', (string) $stored->getSnapshot());
        self::assertStringContainsString('Use bleach.', (string) $stored->getSnapshot());

        $admin = $this->admin();
        $this->decide($admin, $stored, 'remove');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $decided = $this->decide($admin, $stored, 'review');
        self::assertResponseIsSuccessful();
        self::assertSame([ContentReport::STATUS_REVIEWED, false, null], [$decided['status'], $decided['blocked'], $decided['notifiedAt']]);
    }

    public function testAPrivateChatOfSomeoneElseCannotBeReportedAndLooksMissing(): void
    {
        $owner = $this->createUser('mod-private-owner');
        $chat = $this->chat($owner, 'Private');
        $answer = $this->message($chat, $owner, 'OUT', 'Private answer');
        $this->authenticateClient($this->client, $this->createUser('mod-prober'));

        $missing = $this->report('message', 999_999_999, 'spam');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $hidden = $this->report('message', (int) $answer->getId(), 'spam');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        self::assertSame($missing, $hidden, 'A private message must answer exactly like a missing one');
        self::assertSame(0, $this->countReports($chat));
    }

    public function testRemovingASharedChatTakesItOutOfSharingForGood(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('mod-sharer');
        $reader = $this->createUser('mod-reader');
        $chat = $this->chat($owner, 'Shared [chat](https://evil.test)');
        $chat->setIsPublic(true)->generateShareToken();
        $this->em->flush();
        $token = (string) $chat->getShareToken();
        $message = $this->message($chat, $owner, 'OUT', 'Insulting text about a named person');
        $this->grant($owner, $chat, $reader);

        $this->authenticateClient($this->client, $reader);
        $created = $this->report('message', (int) $message->getId(), 'harassment', 'Aimed at my colleague');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(ContentReport::KIND_SHARED_CONTENT, $created['kind']);
        $first = $this->storedReport((int) $created['reportId']);
        self::assertSame($owner->getId(), $first->getReportedUserId());

        $this->client->getCookieJar()->clear();
        $this->publicReport($token, ['reason' => 'harassment', 'email' => 'visitor@example.test']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(2, $this->countReports($chat));

        $admin = $this->admin();
        $decided = $this->decide($admin, $first, 'remove', 'Insults aimed at a named person.');
        self::assertResponseIsSuccessful();
        self::assertSame([ContentReport::STATUS_ACTIONED, ContentReport::ACTION_CONTENT_REMOVED, true], [$decided['status'], $decided['action'], $decided['blocked']]);
        self::assertNotNull($decided['notifiedAt'], 'Reporter and owner are told');

        $this->em->clear();
        $stored = $this->em->find(Chat::class, $chat->getId());
        self::assertInstanceOf(Chat::class, $stored);
        self::assertSame([false, null], [$stored->isPublic(), $stored->getShareToken()]);
        self::assertSame([], $this->em->getRepository(Share::class)->findBy(['resourceKind' => ConversationKind::KEY, 'resourceId' => (string) $chat->getId()]));
        $statuses = $this->em->getConnection()->fetchFirstColumn('SELECT BSTATUS FROM BCONTENT_REPORTS WHERE BCHATID = ?', [$chat->getId()]);
        self::assertSame([ContentReport::STATUS_ACTIONED, ContentReport::STATUS_ACTIONED], $statuses, 'The visitor report closes with the first');

        $this->client->request('GET', '/api/v1/chats/shared/'.$token);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->decide($admin, $first, 'dismiss');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->authenticateClient($this->client, $owner);
        $this->client->request('GET', '/api/v1/chats/'.$chat->getId());
        self::assertTrue($this->body()['chat']['shareBlocked'], 'The owner sees the removal before trying to share');
        $refused = $this->postJson('/api/v1/chats/'.$chat->getId().'/share', ['enable' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame([ContentBlockedException::CODE, ContentBlockedException::CHAT_MESSAGE], [$refused['error'], $refused['message']]);

        $this->client->request('GET', '/api/v1/shares', ['kind' => ConversationKind::KEY, 'resource' => (string) $chat->getId()]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->body()['shareBlocked'], 'The share dialog knows before anyone tries');

        $refused = $this->postJson('/api/v1/shares', [
            'kind' => ConversationKind::KEY,
            'resource' => (string) $chat->getId(),
            'subjectType' => 'user',
            'subjectId' => (int) $reader->getId(),
            'permission' => 'read',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(ContentBlockedException::CODE, $refused['error']);

        $this->postJson('/api/v1/chats/'.$chat->getId().'/share', ['enable' => false]);
        self::assertResponseIsSuccessful('Turning sharing off stays possible');

        $restored = $this->restore($admin, $first);
        self::assertResponseIsSuccessful();
        self::assertSame([false, ContentReport::ACTION_CONTENT_RESTORED], [$restored['blocked'], $restored['action']]);
        $this->restore($admin, $first);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->authenticateClient($this->client, $owner);
        $this->client->request('GET', '/api/v1/chats/'.$chat->getId());
        self::assertFalse($this->body()['chat']['shareBlocked']);
        $this->client->request('GET', '/api/v1/shares', ['kind' => ConversationKind::KEY, 'resource' => (string) $chat->getId()]);
        self::assertFalse($this->body()['shareBlocked']);
        $shared = $this->postJson('/api/v1/chats/'.$chat->getId().'/share', ['enable' => true]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($token, $shared['shareToken'], 'The old address stays dead');
    }

    public function testAVisitorReportIsCheckedBeforeItIsStored(): void
    {
        $owner = $this->createUser('mod-public');
        $chat = $this->chat($owner, 'Public');
        $chat->setIsPublic(true)->generateShareToken();
        $this->em->flush();
        $other = $this->chat($owner, 'Other');
        $foreign = $this->message($other, $owner, 'OUT', 'Not part of the shared chat');
        $token = (string) $chat->getShareToken();

        $this->publicReport($token, ['reason' => 'spam', 'email' => 'not-an-address']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->publicReport($token, ['reason' => 'made_up']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->publicReport($token, ['reason' => 'spam', 'messageId' => $foreign->getId()]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->publicReport('not-a-real-token', ['reason' => 'spam']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->authenticateClient($this->client, $owner);
        $this->publicReport($token, ['reason' => 'spam']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, 'An owner does not report their own chat');
        self::assertSame('own_content', $this->body()['code'] ?? null);
        $this->client->getCookieJar()->clear();

        $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BISPUBLIC = 0 WHERE BID = ?', [$chat->getId()]);
        $this->publicReport($token, ['reason' => 'spam']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A link that was turned off reports nothing');
        self::assertSame(0, $this->countReports($chat) + $this->countReports($other));
    }

    public function testDismissingTellsTheReporterAndLeavesTheContentShared(): void
    {
        $owner = $this->createUser('mod-dismiss-owner');
        $chat = $this->chat($owner, 'Fine');
        $chat->setIsPublic(true)->generateShareToken();
        $this->em->flush();
        $message = $this->message($chat, $owner, 'OUT', 'Harmless');
        $this->authenticateClient($this->client, $this->createUser('mod-dismiss-reporter'));
        $created = $this->report('message', (int) $message->getId(), 'spam');

        $decided = $this->decide($this->admin(), $this->storedReport((int) $created['reportId']), 'dismiss', 'Not spam.');

        self::assertResponseIsSuccessful();
        self::assertSame([ContentReport::STATUS_DISMISSED, null, false], [$decided['status'], $decided['action'], $decided['blocked']]);
        self::assertNotNull($decided['notifiedAt']);
        $this->em->clear();
        self::assertTrue($this->em->find(Chat::class, $chat->getId())?->isPublic());
    }

    public function testARemovedFileLosesItsLinkAndCannotGetANewOne(): void
    {
        $owner = $this->createUser('mod-file-owner');
        $file = $this->file($owner);
        $reporter = $this->createUser('mod-file-reporter');
        $this->authenticateClient($this->client, $reporter);
        $this->report('file', (int) $file->getId(), 'illegal');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A file without a public link is not reportable');

        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/files/'.$file->getId().'/public-link', ['expiry_days' => 7]);
        self::assertResponseIsSuccessful();
        // The older share of the same file through its chat message (`/up/…`).
        $carrier = $this->message($this->chat($owner, 'With the file'), $owner, 'OUT', 'Here it is');
        $carrier->setFile(1);
        $carrier->setFilePath($file->getFilePath());
        $carrier->setPublic(true);
        $this->em->flush();

        $this->authenticateClient($this->client, $owner);
        $this->report('file', (int) $file->getId(), 'illegal');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'Your own file is not a report against someone');

        $this->authenticateClient($this->client, $reporter);
        $created = $this->report('file', (int) $file->getId(), 'illegal');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(ContentReport::KIND_SHARED_CONTENT, $created['kind']);

        $this->decide($this->admin(), $this->storedReport((int) $created['reportId']), 'remove');
        self::assertResponseIsSuccessful();

        $this->authenticateClient($this->client, $owner);
        $this->client->request('GET', '/api/v1/files/'.$file->getId().'/public-link');
        self::assertSame([false, true], [$this->body()['is_public'], $this->body()['share_blocked']], 'The link is closed and the owner sees why');
        $refused = $this->postJson('/api/v1/files/'.$file->getId().'/public-link', ['expiry_days' => 7]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(ContentBlockedException::CODE, $refused['error']);

        $this->em->clear();
        $stored = $this->em->find(Message::class, $carrier->getId());
        self::assertInstanceOf(Message::class, $stored);
        self::assertFalse($stored->isPublic(), 'The older message share of the file is closed too');
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/files/'.$carrier->getId().'/share', ['expiry_days' => 7]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'Nor can the message share it again');
    }

    /**
     * A chat or file removed before message shares were closed with it still
     * has a public message: `/up/…` must not serve it to anyone but the owner.
     */
    public function testAMessageShareOfContentBlockedEarlierIsNotServed(): void
    {
        $owner = $this->createUser('mod-old-block-owner');
        $file = $this->file($owner);
        $withFile = $this->message($this->chat($owner, 'With the file'), $owner, 'OUT', 'Here it is');
        $withFile->setFile(1)->setFilePath($file->getFilePath())->setPublic(true);
        $blockedChat = $this->chat($owner, 'Removed chat');
        $inChat = $this->message($blockedChat, $owner, 'OUT', 'A picture');
        $inChat->setFile(1)->setFilePath('moderation-test/'.bin2hex(random_bytes(4)).'.png')->setPublic(true);
        $this->em->persist(new ModerationBlock(ModerationBlock::CONTENT_TYPE_FILE, (int) $file->getId(), (int) $owner->getId(), null, 1, date('Y-m-d H:i:s')));
        $this->em->persist(new ModerationBlock(ModerationBlock::CONTENT_TYPE_CHAT, (int) $blockedChat->getId(), (int) $owner->getId(), null, 1, date('Y-m-d H:i:s')));
        $this->em->flush();

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/up/'.$withFile->getFilePath());
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, 'a blocked file is not served by its message share');
        $this->client->request('GET', '/up/'.$inChat->getFilePath());
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, 'nor a file of a blocked chat');
    }

    public function testOnlyAnOperatorDecides(): void
    {
        $owner = $this->createUser('mod-member');
        $chat = $this->chat($owner, 'Own');
        $answer = $this->message($chat, $owner, 'OUT', 'Answer');
        $this->authenticateClient($this->client, $owner);
        $created = $this->report('message', (int) $answer->getId(), 'inaccurate');

        $this->postJson('/api/v1/admin/moderation/reports/'.$created['reportId'].'/decision', ['decision' => 'review']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->postJson('/api/v1/admin/moderation/reports/'.$created['reportId'].'/restore', []);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(ContentReport::STATUS_OPEN, $this->storedReport((int) $created['reportId'])->getStatus());
    }

    public function testADeletedAccountTakesItsContentOutOfTheReports(): void
    {
        $owner = $this->createUser('mod-erase-owner');
        $reporter = $this->createUser('mod-erase-reporter');
        $shared = $this->chat($owner, 'Published');
        $shared->setIsPublic(true)->generateShareToken();
        $this->em->flush();
        $published = $this->message($shared, $owner, 'OUT', 'Published text');
        $own = $this->chat($reporter, 'Own');
        $answer = $this->message($own, $reporter, 'OUT', 'Private answer');

        $this->authenticateClient($this->client, $reporter);
        $feedback = $this->report('message', (int) $answer->getId(), 'inaccurate');
        $filed = $this->report('message', (int) $published->getId(), 'spam');
        $this->decide($this->admin(), $this->storedReport((int) $filed['reportId']), 'remove');
        self::assertResponseIsSuccessful();

        $eraser = static::getContainer()->get(ModerationEraser::class);
        $eraser->erase(new UserErasure((int) $reporter->getId(), (string) $reporter->getMail()));
        $this->em->clear();

        self::assertNull($this->em->find(ContentReport::class, (int) $feedback['reportId']), 'Feedback copies the text of the person\'s own chat');
        $kept = $this->storedReport((int) $filed['reportId']);
        self::assertSame(ContentReport::ANONYMOUS_REPORTER, $kept->getReporterId(), 'A report on someone else\'s content stays, without the reporter');

        $eraser->erase(new UserErasure((int) $owner->getId(), (string) $owner->getMail()));
        $this->em->clear();

        self::assertNull($this->em->find(ContentReport::class, (int) $filed['reportId']), 'A report on the deleted account\'s content copies that content');
        self::assertNull($this->em->getRepository(ModerationBlock::class)->findOneBy(['contentType' => ModerationBlock::CONTENT_TYPE_CHAT, 'contentId' => $shared->getId()]));
    }

    public function testAReportOnAnAnswerHasNothingToRestore(): void
    {
        $owner = $this->createUser('mod-restore-owner');
        $chat = $this->chat($owner, 'Shared and own');
        $chat->setIsPublic(true)->generateShareToken();
        $this->em->flush();
        $answer = $this->message($chat, $owner, 'OUT', 'Answer');
        $this->authenticateClient($this->client, $owner);
        $feedback = $this->report('message', (int) $answer->getId(), 'inaccurate');
        $this->authenticateClient($this->client, $this->createUser('mod-restore-reporter'));
        $filed = $this->report('message', (int) $answer->getId(), 'spam');
        $admin = $this->admin();
        $this->decide($admin, $this->storedReport((int) $filed['reportId']), 'remove');

        $this->restore($admin, $this->storedReport((int) $feedback['reportId']));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertNotNull($this->em->getRepository(ModerationBlock::class)->findOneBy(['contentType' => ModerationBlock::CONTENT_TYPE_CHAT, 'contentId' => $chat->getId()]));
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $type, int $id, string $reason, ?string $details = null): array
    {
        return $this->postJson('/api/v1/moderation/reports', ['contentType' => $type, 'contentId' => $id, 'reason' => $reason, 'details' => $details]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function publicReport(string $token, array $payload): array
    {
        return $this->postJson('/api/v1/chats/shared/'.$token.'/report', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function decide(User $admin, ContentReport $report, string $decision, ?string $note = null): array
    {
        $this->authenticateClient($this->client, $admin);

        return $this->postJson('/api/v1/admin/moderation/reports/'.$report->getId().'/decision', ['decision' => $decision, 'note' => $note]);
    }

    /**
     * @return array<string, mixed>
     */
    private function restore(User $admin, ContentReport $report): array
    {
        $this->authenticateClient($this->client, $admin);

        return $this->postJson('/api/v1/admin/moderation/reports/'.$report->getId().'/restore', []);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function postJson(string $uri, array $payload): array
    {
        $this->client->request('POST', $uri, [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($payload));

        return $this->body();
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function grant(User $owner, Chat $chat, User $reader): void
    {
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/shares', [
            'kind' => ConversationKind::KEY,
            'resource' => (string) $chat->getId(),
            'subjectType' => 'user',
            'subjectId' => (int) $reader->getId(),
            'permission' => 'read',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    private function storedReport(int $id): ContentReport
    {
        $this->em->clear();
        $report = $this->em->find(ContentReport::class, $id);
        self::assertInstanceOf(ContentReport::class, $report);

        return $report;
    }

    private function countReports(Chat $chat): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BCONTENT_REPORTS WHERE BCHATID = ?', [$chat->getId()]);
    }

    private function admin(): User
    {
        $admin = $this->createUser('mod-admin');
        $admin->setUserLevel('ADMIN');
        $this->em->flush();

        return $admin;
    }

    private function chat(User $owner, string $title): Chat
    {
        return $this->persistEntity((new Chat())->setUserId((int) $owner->getId())->setTitle($title));
    }

    private function message(Chat $chat, User $user, string $direction, string $text): Message
    {
        $message = new Message();
        $message->setUserId((int) $user->getId());
        $message->setChat($chat);
        $message->setTrackingId(1);
        $message->setProviderIndex('WEB');
        $message->setUnixTimestamp(++$this->sentAt);
        $message->setDateTime(date('YmdHis'));
        $message->setText($text);
        $message->setDirection($direction);
        $message->setStatus('complete');

        return $this->persistEntity($message);
    }

    private function file(User $owner): File
    {
        return $this->persistEntity((new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath('moderation-test/'.bin2hex(random_bytes(4)).'.txt')
            ->setFileType('txt')
            ->setFileName('notes.txt')
            ->setFileSize(12)
            ->setFileMime('text/plain')
            ->setFileText('Stored text')
            ->setStatus('extracted')
            ->setCreatedAt(time()));
    }

    private function enableSharing(): void
    {
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_SHARING_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_USER_SEARCH_ENABLED, '1');
        $this->em->flush();
    }
}
