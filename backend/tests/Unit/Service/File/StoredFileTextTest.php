<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Entity\User;
use App\Service\File\FileHelper;
use App\Service\File\FileProcessor;
use App\Service\File\StoredFileText;
use App\Tests\Support\StoredDocumentReadings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class StoredFileTextTest extends TestCase
{
    use StoredDocumentReadings;

    private string $dir;
    private File $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/stored-text-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir.'/notes.docx', 'version 1');
        $this->file = (new File())->setUserId(4)->setFilePath('notes.docx')->setFileText('')->setStatus('uploaded');
        (new \ReflectionProperty(File::class, 'id'))->setValue($this->file, 9);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testWhatWasReadIsInTheRow(): void
    {
        self::assertSame(['version 1', ['strategy' => 'test']], $this->read(static fn () => null));
        self::assertSame(['version 1', 'extracted'], [$this->file->getFileText(), $this->file->getStatus()]);
    }

    /** The caller says why there is no text. Until then the file is not done. */
    public function testAnEmptyFileIsNotCalledRead(): void
    {
        file_put_contents($this->dir.'/notes.docx', ' ');

        self::assertSame(' ', $this->read(static fn () => null)[0] ?? null);
        self::assertSame('extracting', $this->file->getStatus());
    }

    /** Somebody saved and closed the file in the office editor meanwhile, and its new text is there already. */
    public function testTheTextOfANewerVersionIsNotReplacedByTheOneBefore(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(fn () => $this->file->setFileText('version 2')->setStatus('vectorized'));

        self::assertNull($this->read(fn () => FileHelper::replaceFile($this->dir.'/notes.docx', 'version 2'), $em));
        self::assertSame(['version 2', 'vectorized'], [$this->file->getFileText(), $this->file->getStatus()]);
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private function read(\Closure $meanwhile, ?EntityManagerInterface $em = null): ?array
    {
        $processor = $this->createStub(FileProcessor::class);
        $processor->method('extractText')->willReturnCallback(function () use ($meanwhile): array {
            self::assertSame('extracting', $this->file->getStatus());
            $text = (string) file_get_contents($this->dir.'/notes.docx');
            $meanwhile();

            return [$text, ['strategy' => 'test']];
        });
        $em ??= $this->createStub(EntityManagerInterface::class);

        return (new StoredFileText($processor, $this->storedDocumentReading($this->dir, $em), $em))->store($this->file, new User(), 'docx', 'vectorize');
    }
}
