<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Service\SavedTask\SavedTaskDisabledException;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A run that is not started tells its owner why in the account language; the
 * log keeps the English line (#4136).
 */
final class SavedTaskWordingTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'Saved Tasks are off' => [SavedTaskDisabledException::FEATURE_OFF, 'Saved Tasks are turned off', 'Gespeicherte Aufgaben sind ausgeschaltet'];
        yield 'the task is off' => [SavedTaskDisabledException::TASK_OFF, 'This task is turned off.', 'Diese Aufgabe ist ausgeschaltet.'];
        yield 'the agent is paused' => [SavedTaskDisabledException::AGENT_PAUSED, 'This agent is paused.', 'Dieser Agent ist pausiert.'];
        yield 'the agent is archived' => [SavedTaskDisabledException::AGENT_ARCHIVED, 'This agent is archived.', 'Dieser Agent ist archiviert.'];
        yield 'the account is gone' => [SavedTaskDisabledException::NO_ACCOUNT, 'This account cannot run Saved Tasks', 'Dieses Konto kann keine gespeicherten Aufgaben ausführen'];
    }

    #[DataProvider('refusals')]
    public function testARefusalIsInTheOwnersLanguageAndEnglishInTheLog(string $reason, string $english, string $german): void
    {
        $wording = ApprovalsTranslator::taskWording();
        $refusal = new SavedTaskDisabledException($reason);

        self::assertSame($english, $refusal->getMessage());
        self::assertSame($english, $wording->refusal($refusal, 'en'));
        self::assertSame($german, $wording->refusal($refusal, 'de'));
        self::assertSame($english, $wording->refusal($refusal, null), 'Nobody to ask for a language: English.');
    }

    public function testWithoutAReasonSavedTasksAreOff(): void
    {
        self::assertSame(SavedTaskDisabledException::FEATURE_OFF, (new SavedTaskDisabledException())->reason);
    }

    public function testARefusalWithoutASentenceOfItsOwnIsShownAsItCame(): void
    {
        $refusal = new SavedTaskDisabledException('The mailbox of this task is gone.');

        self::assertSame('The mailbox of this task is gone.', ApprovalsTranslator::taskWording()->refusal($refusal, 'de'));
    }

    public function testALanguageWithoutACatalogReadsEnglish(): void
    {
        self::assertSame(
            'This run stopped before anything was sent or saved.',
            ApprovalsTranslator::taskWording()->say('stopped_before', 'it'),
        );
    }

    public function testPlaceholdersAreFilledIn(): void
    {
        self::assertSame(
            'Tâche enregistrée en pause : Weekly digest',
            ApprovalsTranslator::taskWording()->say('paused_mail.subject', 'fr', ['name' => 'Weekly digest']),
        );
    }
}
