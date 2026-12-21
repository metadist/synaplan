<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Service\Widget\WidgetEditorConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WidgetEditorConfigTest extends TestCase
{
    private const STORED = ['externalApiUrl' => 'https://api.example.com/orders', 'externalApiToken' => 'tok-stored'];

    public function testAMaskNeverReplacesAStoredCredential(): void
    {
        $accepted = WidgetEditorConfig::accept(
            ['slackWebhookUrl' => '***', 'externalApiToken' => '***', 'primaryColor' => '#123456'],
            self::STORED,
            false,
        );

        self::assertSame(['primaryColor' => '#123456'], $accepted);
    }

    /**
     * @param array<string, mixed> $submitted
     */
    #[DataProvider('movesOfTheStoredToken')]
    public function testOnlyTheOwnerMovesTheStoredTokenToAnotherAddress(array $submitted): void
    {
        self::assertArrayHasKey('externalApiUrl', WidgetEditorConfig::accept($submitted, self::STORED, true));

        $this->expectException(\InvalidArgumentException::class);
        WidgetEditorConfig::accept($submitted, self::STORED, false);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function movesOfTheStoredToken(): iterable
    {
        yield 'new address, mask sent back' => [['externalApiUrl' => 'https://elsewhere.example.net/', 'externalApiToken' => '***']];
        yield 'new address, no token' => [['externalApiUrl' => 'https://elsewhere.example.net/']];
        yield 'new address, token that is not text' => [['externalApiUrl' => 'https://elsewhere.example.net/', 'externalApiToken' => null]];
        yield 'another path on the same host' => [['externalApiUrl' => 'https://api.example.com/orders/../collect']];
        yield 'address that is not text' => [['externalApiUrl' => ['https://elsewhere.example.net/']]];
    }

    /**
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $stored
     */
    #[DataProvider('harmlessSaves')]
    public function testAnEditorSavesWhatKeepsTheStoredTokenWhereItIs(array $submitted, array $stored): void
    {
        self::assertSame($submitted, WidgetEditorConfig::accept($submitted, $stored, false));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function harmlessSaves(): iterable
    {
        yield 'other keys only' => [['primaryColor' => '#123456'], self::STORED];
        yield 'the same address' => [['externalApiUrl' => ' https://api.example.com/orders '], self::STORED];
        yield 'new address with a token of their own' => [['externalApiUrl' => 'https://elsewhere.example.net/', 'externalApiToken' => 'tok-own'], self::STORED];
        yield 'new address with the token removed' => [['externalApiUrl' => 'https://elsewhere.example.net/', 'externalApiToken' => ''], self::STORED];
        yield 'new address, nothing stored' => [['externalApiUrl' => 'https://elsewhere.example.net/'], ['externalApiUrl' => 'https://api.example.com/orders']];
    }
}
