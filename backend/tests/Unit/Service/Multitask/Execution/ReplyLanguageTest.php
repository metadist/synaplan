<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\ReplyLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplyLanguageTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string, string}>
     */
    public static function runs(): iterable
    {
        $task = ['saved_task' => true];

        yield 'a task run follows the account, not the unset language of its message' => [$task + ['account_language' => 'de'], [], 'NN', 'de'];
        yield 'a task run follows the account, not the language its instruction was sorted as' => [$task + ['account_language' => 'de'], ['language' => 'en'], 'en', 'de'];
        yield 'a region code is the language' => [$task + ['account_language' => 'tr_TR'], ['language' => 'en'], 'en', 'tr'];
        yield 'a task run of an account without a language keeps the sorted language' => [$task, ['language' => 'es'], 'NN', 'es'];
        yield 'a language the app does not speak is not an account language' => [$task + ['account_language' => 'xx'], ['language' => 'es'], 'NN', 'es'];
        yield 'a chat turn keeps the language of the message' => [[], ['language' => 'fr'], 'fr', 'fr'];
        yield 'a chat turn ignores an account language option' => [['account_language' => 'de'], ['language' => 'fr'], 'fr', 'fr'];
        yield 'without a classification the message decides' => [[], [], 'de', 'de'];
        yield 'without any language it is English' => [[], [], '', 'en'];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    #[DataProvider('runs')]
    public function testTheLanguageOfTheSentencesARunWrites(array $options, array $classification, string $messageLanguage, string $expected): void
    {
        $message = $this->createStub(Message::class);
        $message->method('getLanguage')->willReturn($messageLanguage);

        self::assertSame($expected, ReplyLanguage::of(new NodeContext($message, [], 1, $classification, $options)));
    }

    public function testOnlyAStoredAccountLanguageBecomesAnOption(): void
    {
        self::assertSame(['account_language' => 'de'], ReplyLanguage::optionFor('de'));
        self::assertSame(['account_language' => 'fr'], ReplyLanguage::optionFor('fr-CA'));
        self::assertSame([], ReplyLanguage::optionFor(null));
        self::assertSame([], ReplyLanguage::optionFor('xx'));
    }
}
