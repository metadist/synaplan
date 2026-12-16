<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\File;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\GuestSessionService;
use App\Service\File\DocumentImageReferenceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A new document places an image the model names by its number. Widget
 * visitors write under the account of the widget's owner and all guests
 * share one account, so for them only an image of their own conversation counts.
 */
final class DocumentImageOwnerTest extends KernelTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private EntityManagerInterface $em;
    private string $folder;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->folder = 'document-image-owner-'.uniqid();
        mkdir($this->uploads().'/'.$this->folder, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        array_map(unlink(...), glob($this->uploads().'/'.$this->folder.'/*') ?: []);
        rmdir($this->uploads().'/'.$this->folder);
        parent::tearDown();
    }

    public function testAGuestPlacesOnlyImagesOfTheOwnConversation(): void
    {
        $guests = static::getContainer()->get(GuestSessionService::class)->getProcessingUser();
        self::assertInstanceOf(User::class, $guests);
        $own = $this->chat($guests, 'web');
        $other = $this->chat($guests, 'web');

        self::assertSame(['own'], $this->placed($this->message($own), ['own' => $this->image($own), 'other' => $this->image($other)]));
    }

    /** A planned step writes from a copy of the message without its chat, as `DocumentGenerationRunner` makes it. */
    public function testAGuestStepOfAPlannedTurnKeepsTheImagesOfTheConversation(): void
    {
        $guests = static::getContainer()->get(GuestSessionService::class)->getProcessingUser();
        self::assertInstanceOf(User::class, $guests);
        $own = $this->chat($guests, 'web');
        $images = ['own' => $this->image($own), 'other' => $this->image($this->chat($guests, 'web'))];
        $step = (new Message())->setUserId((int) $guests->getId())->setText('Write a document with the picture');
        (new \ReflectionProperty(Message::class, 'id'))->setValue($step, $this->message($own)->getId());

        self::assertSame(['own'], $this->placed($step, $images));
        self::assertSame([], $this->placed((new Message())->setUserId((int) $guests->getId()), $images), 'a copy without an id names no conversation');
    }

    public function testAWidgetVisitorPlacesOnlyImagesOfTheOwnConversation(): void
    {
        $owner = $this->person();
        $visit = $this->chat($owner, 'widget');
        $images = ['visit' => $this->image($visit), 'owner' => $this->image($this->chat($owner, 'web'))];

        self::assertSame(['visit'], $this->placed($this->message($visit), $images));
        self::assertSame(['visit'], $this->placed($this->message($visit, 'WDGT')->setChat(null)->setChatId($visit->getId()), $images), 'a widget message counts without its chat too');
    }

    public function testAPersonPlacesTheirImagesFromEveryConversation(): void
    {
        $person = $this->person();
        $images = ['earlier' => $this->image($this->chat($person, 'web')), 'foreign' => $this->image($this->chat($this->person(), 'web'))];

        self::assertSame(['earlier'], $this->placed($this->message($this->chat($person, 'web')), $images));
    }

    /**
     * @param array<string, File> $images
     *
     * @return list<string> the names of the images the document got
     */
    private function placed(Message $message, array $images): array
    {
        $content = implode("\n", array_map(static fn (File $file): string => '{{IMAGE:file:'.$file->getId().'}}', $images));
        $resolved = static::getContainer()->get(DocumentImageReferenceResolver::class)->resolve($content, $message);

        return array_keys(array_filter($images, static fn (File $file): bool => isset($resolved['images']['file:'.$file->getId()])));
    }

    private function image(Chat $chat): File
    {
        $path = $this->folder.'/'.uniqid().'.png';
        file_put_contents($this->uploads().'/'.$path, base64_decode(self::PNG, true));
        $file = (new File())
            ->setUserId($chat->getUserId())
            ->setMessageId($this->message($chat)->getId())
            ->setFilePath($path)
            ->setFileType('png')
            ->setFileName(basename($path))
            ->setFileSize(1)
            ->setFileMime('image/png')
            ->setStatus('uploaded');
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function message(Chat $chat, string $type = 'WEB'): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setMessageType($type)
            ->setText('Write a document with the picture')
            ->setDirection('IN')
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setDateTime(date('Y-m-d H:i:s'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function chat(User $owner, string $source): Chat
    {
        $chat = (new Chat())->setUserId((int) $owner->getId())->setTitle('Images')->setSource($source);
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function person(): User
    {
        $user = (new User())
            ->setMail('document-image-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('di-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function uploads(): string
    {
        return (string) static::getContainer()->getParameter('app.upload_dir');
    }
}
