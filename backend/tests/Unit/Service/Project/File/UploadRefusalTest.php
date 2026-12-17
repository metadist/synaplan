<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Service\Project\File\UploadRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UploadRefusalTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function errors(): iterable
    {
        yield 'type' => ['File type not allowed. Allowed: pdf, docx', UploadRefusal::TYPE];
        yield 'size' => ['File too large. Maximum size is 128 MB', UploadRefusal::TOO_LARGE];
        yield 'empty' => ['File appears to be empty. If using Dropbox …', UploadRefusal::EMPTY];
        yield 'rate' => ['Rate limit exceeded for FILE_ANALYSIS. Used: 5/5', UploadRefusal::RATE];
        yield 'storage' => ['Storage limit exceeded. You have 1 MB remaining, but the file is 4 MB. Upgrade your plan for more storage.', UploadRefusal::STORAGE_FULL];
        yield 'anything else' => ['Upload failed: disk full', UploadRefusal::FAILED];
        yield 'nothing' => ['', UploadRefusal::FAILED];
    }

    #[DataProvider('errors')]
    public function testTheCodeFollowsHowTheSentenceBegins(string $error, string $code): void
    {
        self::assertSame($code, UploadRefusal::codeOf($error));
    }
}
