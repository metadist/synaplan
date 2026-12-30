<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Repository\ConfigRepository;
use App\Service\File\CloudFilesConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CloudFilesConfigTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, bool}> */
    public static function switches(): iterable
    {
        yield 'nothing set' => ['', null, true];
        yield 'an empty row' => ['', '', true];
        yield 'turned on by an administrator' => ['', '1', true];
        yield 'turned off by an administrator' => ['', '0', false];
        yield 'the variable turns it off' => ['0', '1', false];
        yield 'the variable turns it on' => ['1', '0', true];
        yield 'a value that says neither' => ['', 'maybe', false];
    }

    #[DataProvider('switches')]
    public function testOnUnlessItIsTurnedOff(string $env, ?string $stored, bool $expected): void
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturn($stored);

        self::assertSame($expected, (new CloudFilesConfig($repository, $env))->isEnabled());
    }

    public function testBundledGlyphsStayWhenTheOverrideIsEmpty(): void
    {
        $config = new CloudFilesConfig($this->createStub(ConfigRepository::class), '', '  ', '');

        self::assertSame(['bird' => null, 'bird_eyes' => null], $config->glyphs());
    }

    public function testAWhiteLabelInstallCanReplaceBothGlyphs(): void
    {
        $config = new CloudFilesConfig(
            $this->createStub(ConfigRepository::class),
            '',
            ' https://cdn.example/bird.svg ',
            'https://cdn.example/eyes.svg',
        );

        self::assertSame([
            'bird' => 'https://cdn.example/bird.svg',
            'bird_eyes' => 'https://cdn.example/eyes.svg',
        ], $config->glyphs());
    }
}
