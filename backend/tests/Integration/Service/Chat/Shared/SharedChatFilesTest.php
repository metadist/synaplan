<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Tool\DocumentFileAccess;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\DocumentToolRegistry;
use App\Service\Document\Tool\DocumentToolResult;
use App\Service\File\DocumentImageReferenceResolver;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The model names a stored file by its number. Where several people write,
 * the number may come from what somebody else wrote, so it opens a file of
 * that chat, whoever added it, and never one from the library of the person
 * who asks. In a chat of one person nothing changes.
 *
 * Gate G38: writing in one chat opens no other file of its owner either.
 */
final class SharedChatFilesTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private EntityManagerInterface $em;
    private string $folder;
    private User $ana;
    private User $ben;
    private Chat $chat;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->folder = 'shared-chat-files-'.uniqid();
        mkdir($this->uploads().'/'.$this->folder, 0o775, true);
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->chat = $this->newChat($this->ana, $this->newProject($this->ana));
        $this->shareChat($this->chat, $this->ben);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->uploads().'/'.$this->folder.'/*') ?: []);
        rmdir($this->uploads().'/'.$this->folder);
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testADocumentMayHoldThePicturesOfTheChatAndNoOther(): void
    {
        $inChat = [$this->image($this->ana, $this->chat), $this->image($this->ben, $this->chat)];
        $outside = [
            $this->image($this->ana), $this->image($this->ben),
            $this->image($this->ana, $this->newChat($this->ana)), $this->image($this->ben, $this->newChat($this->ben)),
        ];

        foreach ([$this->ana, $this->ben] as $asking) {
            $question = $this->said($this->chat, 'Make a flyer with the pictures.', $asking, secondsAgo: 1);
            foreach ([$question, $this->copyOf($question)] as $message) {
                self::assertSame(self::references($inChat), $this->placed([...$inChat, ...$outside], $message));
            }
        }
    }

    public function testAToolOpensTheFilesOfTheChatAndNoOther(): void
    {
        $picture = $this->image($this->ana, $this->chat);
        $offer = $this->word($this->ana, 'Two metres', $this->chat);
        $diary = $this->word($this->ben, 'My diary');
        $contract = $this->word($this->ana, 'A contract of another chat', $this->newChat($this->ana));
        $question = $this->said($this->chat, 'Put the offer into one document.', $this->ben, secondsAgo: 1);

        foreach ([$question, $this->copyOf($question)] as $message) {
            $session = $this->session($message);
            self::assertTrue($this->tool('merge_documents', $session, ['fileIds' => [$offer->getId()]])->ok);
            self::assertTrue($this->tool('insert_image', $session, ['reference' => 'file:'.$picture->getId()])->ok);
            foreach ([$diary, $contract] as $file) {
                self::assertFalse($this->tool('merge_documents', $this->session($message), ['fileIds' => [$file->getId()]])->ok);
            }
            self::assertFalse($this->tool('insert_image', $this->session($message), ['reference' => 'file:'.$this->image($this->ben)->getId()])->ok);
        }
    }

    /** The rule goes by what is in the chat, also after the share was taken back. */
    public function testAChatSomebodyElseWroteInKeepsTheRule(): void
    {
        $this->said($this->chat, 'Take the picture 12 of your library.', $this->ben);
        $this->shareChat($this->chat, $this->ben, null);
        $library = $this->image($this->ana);

        self::assertSame([], $this->placed([$library], $this->said($this->chat, 'Make a flyer.', secondsAgo: 1)));
    }

    public function testInAChatOfOnePersonTheirLibraryStaysOpen(): void
    {
        $library = [$this->image($this->ben), $this->image($this->ben, $this->newChat($this->ben))];
        $diary = $this->word($this->ben, 'My diary');
        $foreign = $this->image($this->ana);
        $question = $this->said($this->newChat($this->ben), 'Make a flyer.', $this->ben, secondsAgo: 1);

        foreach ([$question, $this->copyOf($question)] as $message) {
            self::assertSame(self::references($library), $this->placed([...$library, $foreign], $message));
            self::assertTrue($this->tool('merge_documents', $this->session($message), ['fileIds' => [$diary->getId()]])->ok);
            self::assertTrue($this->tool('insert_image', $this->session($message), ['reference' => 'file:'.$library[0]->getId()])->ok);
        }
    }

    /**
     * The markers of a document that got a picture.
     *
     * @param list<File> $files
     *
     * @return list<string>
     */
    private function placed(array $files, Message $message): array
    {
        $markers = array_map(static fn (string $reference): string => '{{IMAGE:'.$reference.'}}', self::references($files));

        return array_keys(static::getContainer()->get(DocumentImageReferenceResolver::class)->resolve(implode(' ', $markers), $message)['images']);
    }

    /**
     * @param list<File> $files
     *
     * @return list<string>
     */
    private static function references(array $files): array
    {
        return array_map(static fn (File $file): string => 'file:'.$file->getId(), $files);
    }

    /** What a step of a planned turn writes from: it has the ID of the message, but not its chat. */
    private function copyOf(Message $message): Message
    {
        $copy = (new Message())->forTurnOf($message)->setText($message->getText())->setDirection('IN');
        (new \ReflectionProperty(Message::class, 'id'))->setValue($copy, $message->getId());

        return $copy;
    }

    private function session(Message $message): DocumentSession
    {
        $session = DocumentSession::empty('docx');
        $session->filesOwnerId = DocumentFileAccess::ownerOf($message);
        $session->message = $message;

        return $session;
    }

    /** @param array<string, mixed> $input */
    private function tool(string $name, DocumentSession $session, array $input): DocumentToolResult
    {
        $result = static::getContainer()->get(DocumentToolRegistry::class)->get($name)?->execute($session, $input);
        self::assertInstanceOf(DocumentToolResult::class, $result);

        return $result;
    }

    private function image(User $owner, ?Chat $chat = null): File
    {
        $path = $this->folder.'/'.uniqid().'.png';
        file_put_contents($this->uploads().'/'.$path, base64_decode(self::PNG, true));

        return $this->stored($owner, $path, 'png', $chat);
    }

    private function word(User $owner, string $text, ?Chat $chat = null): File
    {
        $path = $this->folder.'/'.uniqid().'.docx';
        $model = WordModel::empty();
        $model->blocks[] = new WordBlock('p', WordBlock::TYPE_PARAGRAPH, ['text' => $text]);
        (new DocxRenderer())->render($model, $this->uploads().'/'.$path);

        return $this->stored($owner, $path, 'docx', $chat);
    }

    /** A file in the library of a person, and under a message of theirs when a chat is given. */
    private function stored(User $owner, string $path, string $type, ?Chat $chat): File
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath($path)
            ->setFileType($type)
            ->setFileName(basename($path))
            ->setFileSize(1)
            ->setFileMime('application/octet-stream')
            ->setStatus('uploaded');
        $this->em->persist($file);
        if (null !== $chat) {
            $this->said($chat, 'Here it is.', $owner)->addFile($file);
        }
        $this->em->flush();

        return $file;
    }

    private function uploads(): string
    {
        return (string) static::getContainer()->getParameter('app.upload_dir');
    }
}
