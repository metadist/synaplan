<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Stt;

use App\Service\Stt\Exception\SttUploadTooLargeException;
use App\Service\Stt\SttRequestLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SttRequestLimitsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function goodLanguages(): iterable
    {
        foreach (['en', 'de', 'yue', 'pt-BR', 'zh-hans', 'auto', 'EN'] as $code) {
            yield $code => [$code];
        }
    }

    #[DataProvider('goodLanguages')]
    public function testALanguageCodePasses(string $code): void
    {
        SttRequestLimits::checkOptions(['language' => $code]);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLanguages(): iterable
    {
        foreach (['English', 'e', 'en;id', 'en us', '--model', 'de-', "en\n"] as $code) {
            yield json_encode($code, \JSON_THROW_ON_ERROR) => [$code];
        }
    }

    #[DataProvider('badLanguages')]
    public function testAnythingElseIsRefused(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SttRequestLimits::checkLanguage($code);
    }

    public function testAnEmptyOrMissingLanguageMeansDetect(): void
    {
        SttRequestLimits::checkOptions([]);
        SttRequestLimits::checkOptions(['language' => '  ', 'prompt' => null]);
        $this->addToAssertionCount(1);
    }

    public function testThePromptCapCountsCharactersNotBytes(): void
    {
        SttRequestLimits::checkPrompt(str_repeat('ü', SttRequestLimits::MAX_PROMPT_CHARS));
        $this->expectException(\InvalidArgumentException::class);
        SttRequestLimits::checkPrompt(str_repeat('a', SttRequestLimits::MAX_PROMPT_CHARS + 1));
    }

    public function testTheUploadCapIs25Megabytes(): void
    {
        SttRequestLimits::checkUploadSize(25 * 1024 * 1024);
        $this->expectException(SttUploadTooLargeException::class);
        SttRequestLimits::checkUploadSize(25 * 1024 * 1024 + 1);
    }
}
