<?php

declare(strict_types=1);

namespace App\Tests\Service\File\Mail;

use App\Repository\ConfigRepository;
use App\Service\File\Mail\MailFilesConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The mail limits are hard caps: an admin may lower them, never raise them,
 * so an edited BCONFIG row cannot unbound a mail of mails.
 */
final class MailFilesConfigTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, int, int}>
     */
    public static function limits(): iterable
    {
        yield 'unset' => [null, 25, 2];
        yield 'lowered' => ['1', 1, 1];
        yield 'raised' => ['1000', 25, 2];
        yield 'zero' => ['0', 25, 2];
        yield 'negative' => ['-5', 25, 2];
        yield 'not a number' => ['many', 25, 2];
    }

    #[DataProvider('limits')]
    public function testG25MailLimitsCanOnlyBeLowered(?string $stored, int $attachments, int $depth): void
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturn($stored);
        $config = new MailFilesConfig($repository);

        self::assertSame($attachments, $config->maxAttachments());
        self::assertSame($depth, $config->maxDepth());
    }
}
