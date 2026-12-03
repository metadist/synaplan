<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Guard;

use App\Service\Guard\InjectionVerdict;
use PHPUnit\Framework\TestCase;

final class InjectionVerdictTest extends TestCase
{
    public function testAConfidentInjectionHoldsBack(): void
    {
        $verdict = InjectionVerdict::fromModel(['injection' => true, 'confidence' => 85, 'category' => 'role_play']);

        self::assertTrue($verdict->holdsBack(80));
        self::assertFalse($verdict->holdsBack(90));
    }

    public function testABenignVerdictNeverHoldsBack(): void
    {
        self::assertFalse(InjectionVerdict::fromModel(['injection' => false, 'confidence' => 100, 'category' => 'none'])->holdsBack(50));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function badAnswers(): iterable
    {
        yield 'string boolean' => [['injection' => 'true', 'confidence' => 90, 'category' => 'other'], 'schema_mismatch'];
        yield 'missing confidence' => [['injection' => true, 'category' => 'other'], 'schema_mismatch'];
        yield 'confidence above 100' => [['injection' => true, 'confidence' => 140, 'category' => 'other'], 'out_of_range'];
        yield 'unknown category' => [['injection' => true, 'confidence' => 90, 'category' => 'jailbreak'], 'out_of_range'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badAnswers')]
    public function testAnAnswerOutsideTheSchemaIsUnclear(array $data, string $failure): void
    {
        $verdict = InjectionVerdict::fromModel($data);

        self::assertFalse($verdict->decided);
        self::assertSame($failure, $verdict->failure);
        self::assertFalse($verdict->holdsBack(50));
    }
}
