<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Document;

use App\Entity\File;
use App\Entity\User;
use App\Service\Chat\GuestSessionService;
use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\DocumentToolRegistry;
use App\Service\Document\Tool\DocumentToolResult;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The model names a stored file by its number. It opens only files of the
 * person whose turn it is, and the answer does not tell whether the number
 * belongs to somebody else.
 */
final class DocumentFileAccessTest extends KernelTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private EntityManagerInterface $em;
    private string $folder;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->folder = 'document-access-'.uniqid();
        mkdir($this->uploads().'/'.$this->folder, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        array_map(unlink(...), glob($this->uploads().'/'.$this->folder.'/*') ?: []);
        rmdir($this->uploads().'/'.$this->folder);
        parent::tearDown();
    }

    public function testOnlyTheOwnDocumentIsMerged(): void
    {
        $owner = $this->person();
        $own = $this->word($owner, 'Mine');
        $foreign = $this->word($this->person(), 'Theirs');

        $session = $this->sessionFor($owner);
        self::assertTrue($this->merge($session, [(int) $own->getId()])->ok);
        self::assertSame(['Mine'], $this->texts($session));

        $session = $this->sessionFor($owner);
        $refused = $this->merge($session, [(int) $own->getId(), (int) $foreign->getId()]);
        self::assertFalse($refused->ok);
        self::assertFalse($session->hasMutations());
        self::assertSame([], $this->texts($session), 'a refused merge leaves the document as it was');
    }

    public function testAFileOfSomeoneElseLooksLikeAMissingOne(): void
    {
        $owner = $this->person();
        $foreign = (int) $this->word($this->person(), 'Theirs')->getId();
        $missing = $foreign + 100000;

        $refused = $this->merge($this->sessionFor($owner), [$foreign]);
        $absent = $this->merge($this->sessionFor($owner), [$missing]);

        self::assertFalse($refused->ok);
        self::assertSame(str_replace((string) $missing, 'N', $absent->message), str_replace((string) $foreign, 'N', $refused->message));
        self::assertSame($absent->labelParams, $refused->labelParams);
    }

    public function testNobodyAndTheSharedGuestAccountOpenNoStoredFile(): void
    {
        $file = (int) $this->word($this->person(), 'Text')->getId();
        self::assertFalse($this->merge(DocumentSession::empty('docx'), [$file])->ok);

        $guests = static::getContainer()->get(GuestSessionService::class)->getProcessingUser();
        self::assertInstanceOf(User::class, $guests);
        self::assertFalse($this->merge($this->sessionFor($guests), [(int) $this->word($guests, 'Another guest')->getId()])->ok);
    }

    public function testAWordImageIsAnOwnStoredImageAndNeverAPath(): void
    {
        $owner = $this->person();
        $own = $this->image($owner);
        $foreign = $this->image($this->person());
        $refused = [
            ['reference' => 'file:'.$foreign->getId()],
            ['reference' => 'file:'.$this->word($owner, 'No image')->getId()],
            ['reference' => $this->uploads().'/'.$foreign->getFilePath()],
            ['path' => $this->uploads().'/'.$foreign->getFilePath()],
        ];
        foreach ($refused as $input) {
            $session = $this->sessionFor($owner);
            self::assertFalse($this->runTool('insert_image', $session, $input)->ok, json_encode($input, JSON_THROW_ON_ERROR));
            self::assertSame([], $session->word()?->blocks);
        }
        $session = $this->sessionFor($owner);
        $block = $this->runTool('insert_block', $session, ['type' => 'image', 'text' => '', 'path' => $this->uploads().'/'.$foreign->getFilePath()]);
        self::assertFalse($block->ok);
        self::assertStringContainsString('insert_image', $block->message);

        self::assertTrue($this->runTool('insert_image', $session, ['reference' => '{{IMAGE:file:'.$own->getId().'}}'])->ok);
        self::assertStringEndsWith($own->getFilePath(), (string) ($session->word()?->blocks[0]->payload['path'] ?? ''));
    }

    /**
     * @param list<int> $ids
     */
    private function merge(DocumentSession $session, array $ids): DocumentToolResult
    {
        return $this->runTool('merge_documents', $session, ['fileIds' => $ids]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runTool(string $tool, DocumentSession $session, array $input): DocumentToolResult
    {
        $result = static::getContainer()->get(DocumentToolRegistry::class)->get($tool)?->execute($session, $input);
        self::assertInstanceOf(DocumentToolResult::class, $result);
        $session->record($result);

        return $result;
    }

    private function sessionFor(User $person): DocumentSession
    {
        $session = DocumentSession::empty('docx');
        $session->filesOwnerId = $person->getId();

        return $session;
    }

    /**
     * @return list<string>
     */
    private function texts(DocumentSession $session): array
    {
        return array_map(static fn (WordBlock $block): string => (string) ($block->payload['text'] ?? ''), $session->word()->blocks ?? []);
    }

    private function word(User $owner, string $text): File
    {
        $path = $this->folder.'/'.uniqid().'.docx';
        $model = WordModel::empty();
        $model->blocks[] = new WordBlock('p', WordBlock::TYPE_PARAGRAPH, ['text' => $text]);
        (new DocxRenderer())->render($model, $this->uploads().'/'.$path);

        return $this->stored($owner, $path, 'docx');
    }

    private function image(User $owner): File
    {
        $path = $this->folder.'/'.uniqid().'.png';
        file_put_contents($this->uploads().'/'.$path, base64_decode(self::PNG, true));

        return $this->stored($owner, $path, 'png');
    }

    private function stored(User $owner, string $path, string $type): File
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
        $this->em->flush();

        return $file;
    }

    private function person(): User
    {
        $user = (new User())
            ->setMail('document-access-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('da-'.uniqid())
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
