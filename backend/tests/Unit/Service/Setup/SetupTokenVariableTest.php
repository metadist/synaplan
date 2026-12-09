<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Setup;

use App\Service\Setup\SetupTokenVariable;
use App\Service\Update\UpdatePlatformGuide;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SetupTokenVariableTest extends TestCase
{
    /**
     * Coolify fills SETUP_TOKEN with a reference and shows the generated value
     * under its own name; every other deployment shows it under SETUP_TOKEN.
     */
    #[DataProvider('platforms')]
    public function testNamesTheVariableThatShowsTheValue(string $platform, string $expected): void
    {
        $variable = new SetupTokenVariable(new UpdatePlatformGuide($platform));

        self::assertSame($expected, $variable->name());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function platforms(): iterable
    {
        yield 'coolify' => ['coolify', 'SERVICE_PASSWORD_SETUPTOKEN'];
        yield 'coolify, other casing' => [' Coolify ', 'SERVICE_PASSWORD_SETUPTOKEN'];
        yield 'self-hosted' => ['selfhost', 'SETUP_TOKEN'];
        yield 'elestio' => ['elestio', 'SETUP_TOKEN'];
        yield 'unset' => ['', 'SETUP_TOKEN'];
        yield 'unknown' => ['something-else', 'SETUP_TOKEN'];
    }
}
