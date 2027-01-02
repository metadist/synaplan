<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileHelper;
use App\Service\File\SettledRead;
use PHPUnit\Framework\TestCase;

final class SettledReadTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/settled-'.bin2hex(random_bytes(6)).'.docx';
        file_put_contents($this->path, 'before');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testAFileNobodyTouchesIsReadOnce(): void
    {
        $this->assertSame(['before'], $this->read(static fn () => null));
    }

    /** Same length, same second: only another file is in its place. */
    public function testAFileSavedWhileItIsReadIsReadAgain(): void
    {
        $this->assertSame(['before', 'behind'], $this->read(fn (int $reads) => 1 === $reads && FileHelper::replaceFile($this->path, 'behind')));
    }

    public function testAFileSavedAllTheTimeStillGivesAnAnswer(): void
    {
        $this->assertSame(['before', 'text 1', 'text 2'], $this->read(fn (int $reads) => FileHelper::replaceFile($this->path, 'text '.$reads)));
    }

    public function testAFileDeletedMeanwhileIsNotReadAgain(): void
    {
        $this->assertSame(['before'], $this->read(fn () => unlink($this->path)));
    }

    /**
     * @param callable(int): mixed $meanwhile what happens after the file was opened
     *
     * @return list<string> what each reading found; the last one is the answer
     */
    private function read(callable $meanwhile): array
    {
        $found = [];
        $answer = SettledRead::of($this->path, function () use (&$found, $meanwhile): string {
            $found[] = $text = (string) file_get_contents($this->path);
            $meanwhile(\count($found));

            return $text;
        });
        $this->assertSame($answer, $found[array_key_last($found)]);

        return $found;
    }
}
