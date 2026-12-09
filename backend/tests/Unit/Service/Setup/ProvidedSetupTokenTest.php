<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Setup;

use App\Service\Setup\ProvidedSetupToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProvidedSetupTokenTest extends TestCase
{
    public function testAnEmptyValueIsNotSet(): void
    {
        $token = new ProvidedSetupToken('');

        self::assertFalse($token->isSet());
        self::assertFalse($token->isUsable());
        self::assertFalse($token->matches(''));
    }

    /**
     * Only letters and digits count toward the minimum, so padding a short
     * value with separators does not make it usable.
     */
    #[DataProvider('tooShort')]
    public function testAShortValueIsSetButNeverMatches(string $value): void
    {
        $token = new ProvidedSetupToken($value);

        self::assertTrue($token->isSet());
        self::assertFalse($token->isUsable());
        self::assertFalse($token->matches($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tooShort(): iterable
    {
        yield 'a word' => ['changeme'];
        yield 'one character short' => [str_repeat('a', ProvidedSetupToken::MIN_LENGTH - 1)];
        yield 'padded with separators' => ['abc-----------------------------def'];
    }

    public function testAValueOfTheMinimumLengthMatchesHoweverItIsTyped(): void
    {
        $value = str_repeat('aB3', 7);
        self::assertGreaterThanOrEqual(ProvidedSetupToken::MIN_LENGTH, strlen($value));
        $token = new ProvidedSetupToken($value);

        self::assertTrue($token->isUsable());
        self::assertTrue($token->matches($value));
        self::assertTrue($token->matches('  '.strtoupper($value)."\n"));
        self::assertTrue($token->matches(implode('-', str_split($value, 4))));
        self::assertFalse($token->matches($value.'x'));
        self::assertFalse($token->matches(''));
    }
}
