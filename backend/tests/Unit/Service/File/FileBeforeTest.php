<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileBefore;
use App\Service\File\FileHelper;
use PHPUnit\Framework\TestCase;

final class FileBeforeTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/before-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->path = $this->dir.'/offer.docx';
        file_put_contents($this->path, 'version 1');
    }

    protected function tearDown(): void
    {
        foreach ($this->names() as $name) {
            is_dir($this->dir.'/'.$name) ? rmdir($this->dir.'/'.$name) : unlink($this->dir.'/'.$name);
        }
        rmdir($this->dir);
    }

    public function testTheVersionBeforeComesBackOrGoes(): void
    {
        $before = FileBefore::keep($this->path);
        self::assertTrue(FileHelper::replaceFile($this->path, 'version 2'));
        self::assertTrue($before?->restore());
        self::assertSame(['version 1', ['offer.docx']], [file_get_contents($this->path), $this->names()]);

        $before = FileBefore::keep($this->path);
        self::assertTrue(FileHelper::replaceFile($this->path, 'version 2'));
        $before?->drop();
        self::assertSame(['version 2', ['offer.docx']], [file_get_contents($this->path), $this->names()]);
    }

    public function testAFileThatNothingHasReplacedKeepsNoSecondName(): void
    {
        self::assertTrue(FileBefore::keep($this->path)?->restore());
        self::assertSame(['version 1', ['offer.docx']], [file_get_contents($this->path), $this->names()]);
    }

    public function testAFileThatIsNotThereHasNoneBefore(): void
    {
        self::assertNull(FileBefore::keep($this->dir.'/other.docx'));
    }

    /** Else the only copy is replaced, and nothing can come back. */
    public function testAStorageThatDoesNotKeepItIsAnError(): void
    {
        // Something that is in the way and cannot be taken away.
        mkdir(FileHelper::besidePath($this->path, 'old'));

        $this->expectException(\RuntimeException::class);
        FileBefore::keep($this->path);
    }

    /** A process can be killed at any point. */
    public function testWhatAKilledProcessLeftIsReplacedByTheNextOneOrGoesWithTheFile(): void
    {
        $this->leftovers();
        $before = FileBefore::keep($this->path);
        self::assertTrue(FileHelper::replaceFile($this->path, 'version 2'));
        self::assertTrue($before?->restore());
        self::assertSame(['version 1', ['offer.docx']], [file_get_contents($this->path), $this->names()]);

        $this->leftovers();
        file_put_contents(FileHelper::besidePath($this->dir.'/other.docx', 'old'), 'of another file');
        FileHelper::dropBeside($this->path);
        self::assertCount(2, $this->names(), 'The one of another file stays.');
    }

    private function leftovers(): void
    {
        file_put_contents(FileHelper::besidePath($this->path, 'old'), 'left behind');
        file_put_contents(FileHelper::besidePath($this->path, 'new'), 'left behind');
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_values(array_diff((array) scandir($this->dir), ['.', '..']));
    }
}
