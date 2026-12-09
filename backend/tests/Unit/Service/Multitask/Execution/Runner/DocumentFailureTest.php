<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\AI\Exception\ProviderException;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Execution\Runner\DocumentFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;

final class DocumentFailureTest extends TestCase
{
    private const LANGUAGES = ['en', 'de', 'es', 'fr', 'tr'];

    /**
     * @return iterable<string, array{\Throwable, bool, string}>
     */
    public static function thrownErrors(): iterable
    {
        yield 'the provider stalled' => [
            new ProviderException('Google chat error: Idle timeout reached', 'google', null, 0, new TimeoutException('Idle timeout reached')),
            true,
            'did not answer in time',
        ];
        yield 'the provider was unreachable' => [
            new ProviderException('Google chat error: could not resolve host', 'google', null, 0, new TransportException('could not resolve host')),
            true,
            'is not available right now',
        ];
        yield 'the provider is overloaded' => [
            new ProviderException('Anthropic chat error: overloaded', 'anthropic', ['status_code' => 529], 529),
            true,
            'is not available right now',
        ];
        yield 'too many requests' => [
            new ProviderException('OpenAI chat error: rate limit', 'openai', ['status_code' => 429], 429),
            true,
            'is not available right now',
        ];
        yield 'the key was refused' => [
            new ProviderException('OpenAI chat error: invalid key', 'openai', ['status_code' => 401], 401),
            false,
            'is not available right now',
        ];
        yield 'an unnamed provider error' => [
            new ProviderException('Google chat error: unexpected response', 'google'),
            true,
            'did not return a usable file',
        ];
        yield 'a timeout only the message names' => [
            new \RuntimeException('Google chat error: Idle timeout reached for "https://example.test/v1/models/gemini:generateContent".'),
            false,
            'did not answer in time',
        ];
        yield 'an error of our own' => [
            new \LogicException('Call to a member function on null'),
            false,
            'something went wrong on our side',
        ];
    }

    #[DataProvider('thrownErrors')]
    public function testAThrownErrorBecomesOnePlainSentence(\Throwable $error, bool $retryable, string $says): void
    {
        $result = (new DocumentFailure())->thrown($error, 'en', null);

        self::assertFalse($result->isSuccessful());
        self::assertTrue($result->isExplainedFailure());
        self::assertStringStartsWith('I could not create the document: ', (string) $result->error);
        self::assertStringContainsString($says, (string) $result->error);
        self::assertStringNotContainsString($error->getMessage(), (string) $result->error);
        self::assertSame($retryable, $result->metadata[ModelFallbackRunner::META_FAILURE]['retryable']);
    }

    public function testEverySentenceIsWrittenInEveryLanguage(): void
    {
        $failures = new DocumentFailure();
        $stalled = new ProviderException('stalled', 'google', null, 0, new TimeoutException('Idle timeout reached'));
        $down = new ProviderException('down', 'google', ['status_code' => 503], 503);
        $sentences = [];
        foreach (self::LANGUAGES as $language) {
            foreach ([null, 40] as $forcedModelId) {
                $sentences[] = (string) $failures->thrown($stalled, $language, $forcedModelId)->error;
                $sentences[] = (string) $failures->thrown($down, $language, $forcedModelId)->error;
                $sentences[] = (string) $failures->noFile($language, $forcedModelId, 31)->error;
            }
            $sentences[] = (string) $failures->thrown(new \LogicException('boom'), $language, null)->error;
        }

        self::assertCount(35, array_unique($sentences));
        self::assertNotContains('', $sentences);
    }

    public function testAnUnknownLanguageIsAnsweredInEnglish(): void
    {
        $failures = new DocumentFailure();

        self::assertSame($failures->noFile('en', null, null)->error, $failures->noFile('pt', null, null)->error);
        self::assertSame($failures->noFile('en', null, null)->error, $failures->noFile(null, null, null)->error);
    }

    public function testAnErrorOfOurOwnHasOneSentenceWhateverWasTried(): void
    {
        $failures = new DocumentFailure();
        $error = new \LogicException('boom');

        self::assertSame($failures->thrown($error, 'de', null)->error, $failures->thrown($error, 'de', 40)->error);
    }
}
