<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\Message;
use App\Entity\Share;
use App\Entity\User;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ShareService;
use App\Service\Media\MediaAccessTokenService;
use App\Service\Media\StoredMediaName;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * What a chat shows travels with the chat. An account the chat is shared
 * with plays its generated video and opens its attachments; the share ending
 * closes them again, and nobody else ever reads them.
 */
final class SharedChatMediaAccessTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const VIDEO_BYTES = 'generated-video-bytes';
    private const ATTACHMENT_BYTES = 'uploaded-voice-bytes';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var list<string> */
    private array $diskPaths = [];

    /** @var list<string> */
    private array $diskDirs = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        foreach ($this->diskPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach (array_reverse($this->diskDirs) as $dir) {
            @rmdir($dir);
        }

        parent::tearDown();
    }

    public function testAGroupMemberPlaysTheGeneratedVideoOfASharedChatWhileTheShareLasts(): void
    {
        $owner = $this->user('media-owner');
        $member = $this->user('media-member');
        $stranger = $this->user('media-stranger');
        $chat = $this->chat($owner);
        $video = $this->generatedVideo($owner, $chat)->getFilePath();
        $group = $this->groupOf($owner, $member);
        $shares = static::getContainer()->get(ShareService::class);

        self::assertSame(200, $this->read($owner, $video));
        self::assertSame(403, $this->read($member, $video));
        self::assertSame(403, $this->readWithMediaToken($member, $video));

        $shares->grant($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_GROUP, (int) $group->getId(), 'use');

        self::assertSame(200, $this->read($member, $video));
        self::assertSame(self::VIDEO_BYTES, $this->servedBytes());
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(200, $this->readWithMediaToken($member, $video));
        self::assertSame(403, $this->read($stranger, $video));
        self::assertSame(403, $this->readWithMediaToken($stranger, $video));
        self::assertSame(401, $this->readAnonymously($video));

        $shares->revoke($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_GROUP, (int) $group->getId());

        self::assertSame(403, $this->read($member, $video));
        self::assertSame(403, $this->readWithMediaToken($member, $video));
    }

    public function testAGroupMemberOpensAnAttachmentOfASharedChatWhileTheShareLasts(): void
    {
        $owner = $this->user('media-owner');
        $member = $this->user('media-member');
        $stranger = $this->user('media-stranger');
        $chat = $this->chat($owner);
        $path = $this->upload($owner, 'voice_'.bin2hex(random_bytes(4)).'.ogg', self::ATTACHMENT_BYTES);
        $this->message($owner, $chat)->addFile($this->file($owner, $path, 'audio', 'audio/ogg'));
        $this->em->flush();
        $group = $this->groupOf($owner, $member);
        $shares = static::getContainer()->get(ShareService::class);

        self::assertSame(403, $this->read($member, $path));

        $shares->grant($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_GROUP, (int) $group->getId(), 'read');

        self::assertSame(200, $this->read($member, $path));
        self::assertSame(self::ATTACHMENT_BYTES, $this->servedBytes());
        self::assertSame(403, $this->read($stranger, $path));

        $shares->revoke($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_GROUP, (int) $group->getId());

        self::assertSame(403, $this->read($member, $path));
    }

    /**
     * A video is the media of the answer that made it, and a file a later
     * message can carry. Shared is the chat that carries it, not the chat it
     * was made in.
     */
    public function testAVideoMadeInAPrivateChatOpensThroughASharedChatThatCarriesIt(): void
    {
        $owner = $this->user('media-owner');
        $member = $this->user('media-member');
        $private = $this->chat($owner);
        $shared = $this->chat($owner);
        $file = $this->generatedVideo($owner, $private);
        $video = $file->getFilePath();
        $this->message($owner, $shared)->addFile($file);
        $this->em->flush();
        $group = $this->groupOf($owner, $member);
        $shares = static::getContainer()->get(ShareService::class);

        self::assertSame(403, $this->read($member, $video));

        $shares->grant($owner, ConversationKind::KEY, (string) $shared->getId(), Share::SUBJECT_GROUP, (int) $group->getId(), 'use');

        self::assertSame(200, $this->read($member, $video));
        self::assertSame(self::VIDEO_BYTES, $this->servedBytes());

        $shares->revoke($owner, ConversationKind::KEY, (string) $shared->getId(), Share::SUBJECT_GROUP, (int) $group->getId());

        self::assertSame(403, $this->read($member, $video));
    }

    public function testAShareOfOneChatDoesNotOpenTheMediaOfAnother(): void
    {
        $owner = $this->user('media-owner');
        $member = $this->user('media-member');
        $shared = $this->chat($owner);
        $private = $this->chat($owner);
        $open = $this->generatedVideo($owner, $shared)->getFilePath();
        $closed = $this->generatedVideo($owner, $private)->getFilePath();
        $group = $this->groupOf($owner, $member);
        static::getContainer()->get(ShareService::class)
            ->grant($owner, ConversationKind::KEY, (string) $shared->getId(), Share::SUBJECT_GROUP, (int) $group->getId(), 'use');

        self::assertSame(200, $this->read($member, $open));
        self::assertSame(200, $this->read($owner, $closed));
        self::assertSame(403, $this->read($member, $closed));
    }

    private function read(User $as, string $relativePath): int
    {
        $this->client->getCookieJar()->clear();
        $this->authenticateClient($this->client, $as);
        $this->client->request('GET', '/api/v1/files/uploads/'.$relativePath);
        self::assertSame('serve_static_upload', $this->client->getRequest()->attributes->get('_route'));

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * The native shell has no cookie: a media element there carries the
     * account's read-only media token in the URL.
     */
    private function readWithMediaToken(User $as, string $relativePath): int
    {
        $this->client->getCookieJar()->clear();
        $token = static::getContainer()->get(MediaAccessTokenService::class)->generate($as);
        $this->client->request('GET', '/api/v1/files/uploads/'.$relativePath.'?'.MediaAccessTokenService::QUERY_PARAM.'='.urlencode($token));

        return $this->client->getResponse()->getStatusCode();
    }

    private function readAnonymously(string $relativePath): int
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/files/uploads/'.$relativePath);

        return $this->client->getResponse()->getStatusCode();
    }

    private function servedBytes(): string
    {
        $file = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $file);

        return (string) file_get_contents($file->getFile()->getPathname());
    }

    private function user(string $prefix): User
    {
        $user = new User();
        $user->setMail($prefix.'-'.bin2hex(random_bytes(4)).'@test.com');
        $user->setPw(password_hash('password', PASSWORD_BCRYPT));
        $user->setUserLevel('NEW');
        $user->setProviderId('local');
        $user->setCreated(date('YmdHis'));
        $user->setType('WEB');
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function groupOf(User ...$members): Group
    {
        $group = new Group();
        $group->setName('Media viewers');
        $group->setSlug('media-viewers-'.bin2hex(random_bytes(4)));
        $this->em->persist($group);
        $this->em->flush();
        foreach ($members as $member) {
            $this->em->persist(new GroupMember((int) $group->getId(), (int) $member->getId()));
        }
        $this->em->flush();

        return $group;
    }

    private function chat(User $owner): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $owner->getId());
        $chat->setTitle('A chat with media');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    /**
     * A generated video the way the media job leaves it: the answer names the
     * path inside the upload directory, and a stored file is attached to it.
     */
    private function generatedVideo(User $owner, Chat $chat): File
    {
        $path = $this->upload($owner, StoredMediaName::build((int) $owner->getId(), 'google', 'mp4'), self::VIDEO_BYTES);
        $answer = $this->message($owner, $chat);
        $file = $this->file($owner, $path, 'video', 'video/mp4');
        $file->setMessageId($answer->getId());
        $answer->addFile($file);
        $answer->setFile(1);
        $answer->setFilePath($path);
        $answer->setFileType('video');
        $this->em->flush();

        return $file;
    }

    private function message(User $owner, Chat $chat): Message
    {
        $message = new Message();
        $message->setUserId((int) $owner->getId());
        $message->setChat($chat);
        $message->setTrackingId(1);
        $message->setProviderIndex('google');
        $message->setUnixTimestamp(time());
        $message->setDateTime(date('YmdHis'));
        $message->setText('Here is what you asked for.');
        $message->setDirection('OUT');
        $message->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function file(User $owner, string $relativePath, string $type, string $mime): File
    {
        $file = new File();
        $file->setUserId((int) $owner->getId());
        $file->setFilePath($relativePath);
        $file->setFileType($type);
        $file->setFileName(basename($relativePath));
        $file->setFileSize((int) filesize(static::getContainer()->getParameter('app.upload_dir').'/'.$relativePath));
        $file->setFileMime($mime);
        $file->setStatus('uploaded');
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    /**
     * Writes the bytes where the owner's uploads live and returns the path
     * relative to the upload directory.
     */
    private function upload(User $owner, string $filename, string $contents): string
    {
        $uploadDir = static::getContainer()->getParameter('app.upload_dir');
        self::assertIsString($uploadDir);
        $userBase = static::getContainer()->get(UserUploadPathBuilder::class)->buildUserBaseRelativePath((int) $owner->getId());
        $relativePath = $userBase.'/'.date('Y').'/'.date('m').'/'.$filename;

        $absolute = $uploadDir.'/'.$relativePath;
        $missing = [];
        for ($dir = dirname($absolute); !is_dir($dir); $dir = dirname($dir)) {
            $missing[] = $dir;
        }
        foreach (array_reverse($missing) as $dir) {
            mkdir($dir, 0o775);
            $this->diskDirs[] = $dir;
        }
        file_put_contents($absolute, $contents);
        $this->diskPaths[] = $absolute;

        return $relativePath;
    }
}
