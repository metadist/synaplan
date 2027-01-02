<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Wopi;

use App\Entity\File;
use App\Service\File\FileHelper;
use App\Tests\Support\StoredDocumentReadings;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use PHPUnit\Framework\TestCase;

final class StoredDocumentReadingTest extends TestCase
{
    use StoredDocumentReadings;

    private string $dir;
    private File $file;

    /** @var list<string> what was read, in this order */
    private array $read = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/reading-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir.'/notes.docx', 'version 1');
        $this->file = (new File())->setUserId(4)->setFilePath('notes.docx')->setFileText('');
        (new \ReflectionProperty(File::class, 'id'))->setValue($this->file, 9);
    }

    public function testAFileNobodyTouchesIsReadOnce(): void
    {
        self::assertTrue($this->reads(static fn () => null));
        self::assertSame([['version 1'], 'version 1'], [$this->read, $this->file->getFileText()]);
    }

    public function testAFileSavedWhileItIsReadIsReadAgain(): void
    {
        self::assertTrue($this->reads(fn (int $reads) => 1 === $reads && $this->save('version 2')));
        self::assertSame([['version 1', 'version 2'], 'version 2'], [$this->read, $this->file->getFileText()]);
    }

    /** It was saved, closed, and read by {@see \App\Service\Office\Wopi\EditedFileReader} before this one came to an end. */
    public function testTheTextOfANewerVersionStays(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(fn () => $this->file->setFileText('version 2, read by another'));

        self::assertFalse($this->reads(fn () => $this->save('version 2'), $em));
        self::assertSame([['version 1'], 'version 2, read by another'], [$this->read, $this->file->getFileText()]);
    }

    /** It is stored in a place of its own, and the one before goes only after the row says so. */
    public function testAFileThatACloudReplacesWhileItIsReadIsReadAgainFromItsNewPlace(): void
    {
        file_put_contents($this->dir.'/notes-2.docx', 'version 2');
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(fn () => $this->file->setFilePath('notes-2.docx'));

        self::assertTrue($this->reads(static fn () => null, $em));
        self::assertSame([['version 1', 'version 2'], 'version 2'], [$this->read, $this->file->getFileText()]);
    }

    public function testAFileDeletedWhileItIsReadKeepsNothing(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willThrowException(new EntityNotFoundException());

        self::assertFalse($this->reads(static fn () => null, $em));
        self::assertSame('', $this->file->getFileText());
    }

    public function testAFileSavedAllTheTimeKeepsNoTextThatIsNotItsOwn(): void
    {
        self::assertFalse($this->reads(fn (int $reads) => $this->save('version '.($reads + 1))));
        self::assertSame([['version 1', 'version 2', 'version 3'], ''], [$this->read, $this->file->getFileText()]);
    }

    private function save(string $bytes): bool
    {
        return FileHelper::replaceFile($this->dir.'/notes.docx', $bytes);
    }

    /** @param callable(int): mixed $meanwhile what happens after the file was opened */
    private function reads(callable $meanwhile, ?EntityManagerInterface $em = null): bool
    {
        return $this->storedDocumentReading($this->dir, $em)->run($this->file, function () use ($meanwhile): string {
            $this->read[] = $text = (string) file_get_contents($this->dir.'/'.$this->file->getFilePath());
            $meanwhile(\count($this->read));

            return $text;
        }, function (string $text): void {
            $this->file->setFileText($text);
        });
    }
}
