<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Service\Project\File\ProjectGroupName;
use App\Service\Project\ProjectException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectGroupNameTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function names(): iterable
    {
        yield 'plain' => ['Offers', 'Offers'];
        yield 'spaces collapse' => ["  Kitchen \t plans  ", 'Kitchen plans'];
        yield 'umlauts stay' => ['Küche & Bad', 'Küche & Bad'];
        yield 'zero-width and bidi marks go' => ["Off\u{200B}ers\u{202E}", 'Offers'];
        yield 'a control character goes' => ["Off\x07ers", 'Offers'];
        yield 'two lines are refused' => ["Offers\nPhotos", null];
        yield 'a carriage return is refused' => ["Offers\rPhotos", null];
        yield 'empty' => ['   ', null];
        yield '64 characters' => [str_repeat('a', 64), str_repeat('a', 64)];
        yield '65 characters' => [str_repeat('a', 65), null];
        yield '64 multibyte characters' => [str_repeat('ü', 64), str_repeat('ü', 64)];
    }

    #[DataProvider('names')]
    public function testCleansAName(string $raw, ?string $expected): void
    {
        self::assertSame($expected, ProjectGroupName::clean($raw));
    }

    public function testANameThatIsNotTextIsRefusedWith422(): void
    {
        $this->expectExceptionCode(ProjectException::INVALID);

        ProjectGroupName::require(['Offers'], 'group');
    }
}
