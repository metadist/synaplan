<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunStepText;
use PHPUnit\Framework\TestCase;

final class ChatRunStepTextTest extends TestCase
{
    public function testEveryTextExistsInEveryLanguageAndNamesTheSame(): void
    {
        foreach (ChatRunStepText::cases() as $text) {
            $named = str_contains($text->in('en', 'plan.pdf'), 'plan.pdf');
            $all = [];
            foreach (['en', 'de', 'es', 'fr', 'tr'] as $locale) {
                $all[] = $text->in($locale, 'plan.pdf');
                self::assertSame($named, str_contains($text->in($locale, 'plan.pdf'), 'plan.pdf'), $text->value.' in '.$locale);
            }
            self::assertCount(5, array_unique($all), $text->value.' is not translated everywhere');
            self::assertStringNotContainsString('%', implode('', $all));
        }
    }

    public function testARegionReadsItsLanguageAndAnUnknownLanguageEnglish(): void
    {
        self::assertSame('Erledigt.', ChatRunStepText::Done->in('de-AT'));
        self::assertSame('Done.', ChatRunStepText::Done->in('nl'));
    }

    public function testNamesAreSaidOnlyWhenThereAreSome(): void
    {
        self::assertSame('Unterwegs: a.pdf, b.pdf', ChatRunStepText::OnTheWay->naming('de', ['a.pdf', 'b.pdf']));
        self::assertSame('', ChatRunStepText::OnTheWay->naming('de', []));
    }
}
