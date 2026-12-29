<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Service\SavedTask\SavedTaskOutcomeNarrator;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SavedTaskOutcomeNarratorTest extends TestCase
{
    public function testDoesNotClaimNothingHappenedAfterALaterStepFails(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->failureMessage(
            [
                'response' => [
                    'metadata' => [
                        'multitask' => [
                            'node_statuses' => [
                                'n1' => 'done',
                                'n2' => 'failed',
                            ],
                        ],
                    ],
                ],
            ],
            [
                ['capability' => 'email_me', 'nodeId' => 'n1', 'state' => 'done'],
                ['capability' => 'outbound_webhook', 'nodeId' => 'n2', 'state' => 'failed'],
            ],
            'The AI step could not complete. Nothing was sent or saved.',
        );

        self::assertSame('The email finished. Sending to the other system did not complete.', $message);
        self::assertStringNotContainsString('Nothing was sent or saved', $message);
    }

    public function testTwoStepsOfOneKindWithOneFailureCountAsNotComplete(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->failureMessage(
            [],
            [
                ['capability' => 'save_to_folder', 'nodeId' => 'n1', 'state' => 'done'],
                ['capability' => 'email_me', 'nodeId' => 'n2', 'state' => 'done'],
                ['capability' => 'email_me', 'nodeId' => 'n3', 'state' => 'failed'],
            ],
        );

        self::assertSame('Saving the file finished. The email did not complete.', $message);
    }

    public function testARunInWhichNoStepSucceededNamesTheFailedStepAndItsReason(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(
            self::resultOf(['n1' => 'failed', 'n2' => 'skipped'], allFailed: true),
            [
                ['capability' => 'summarize', 'nodeId' => 'n2', 'state' => 'skipped', 'error' => 'Skipped: step n1 did not finish.'],
                ['capability' => 'outbound_webhook', 'nodeId' => 'n1', 'state' => 'failed', 'error' => ' HTTP 404 from https://hooks.example.org/in/secret-token '],
            ],
        );

        self::assertSame('Sending to the other system did not complete: HTTP 404 from hooks.example.org.', $message);
    }

    public function testAFailedStepWithoutAReasonIsStillNamed(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(
            self::resultOf(['n1' => 'failed'], allFailed: true),
            [['capability' => 'email_me', 'nodeId' => 'n1', 'state' => 'running']],
        );

        self::assertSame('The email did not complete.', $message);
    }

    public function testARefusedStepExplainsARunWithoutAFailedStep(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(
            self::resultOf(['n1' => 'skipped'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'skipped', 'error' => 'This tool is turned off']],
        );

        self::assertSame('The connected action did not complete: This tool is turned off.', $message);
    }

    /** The run's error is plain text: the link our own refusals end with would show as raw Markdown. */
    public function testARefusalGoesWithoutItsLink(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(
            self::resultOf(['n1' => 'skipped'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'skipped', 'error' => 'I cannot do that. You switched this skill off. [Open Skills](/skills)']],
        );

        self::assertSame('The connected action did not complete: I cannot do that. You switched this skill off.', $message);
    }

    /** Only the link of a refusal goes: the text of another system stays as it came. */
    public function testALinkOfTheOtherSystemStays(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(
            self::resultOf(['n1' => 'failed'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'failed', 'error' => 'See [the status page](status) for details']],
        );

        self::assertSame('The connected action did not complete: See [the status page](status) for details.', $message);
    }

    public function testALongReasonIsCut(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(
            self::resultOf(['n1' => 'failed'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'failed', 'error' => str_repeat('x', 2000)]],
        );

        self::assertNotNull($message);
        self::assertStringEndsWith('…', $message);
        self::assertLessThan(600, mb_strlen($message));
    }

    public function testNothingToSayAboutARunInWhichAStepSucceeded(): void
    {
        $narrator = new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording());
        $cards = [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'failed', 'error' => 'HTTP 404']];

        self::assertNull($narrator->nothingSucceeded(self::resultOf(['n1' => 'failed', 'n2' => 'done'], allFailed: false), $cards));
        // A turn the plan never ran (single answer) carries no flag.
        self::assertNull($narrator->nothingSucceeded(['response' => ['metadata' => ['multitask' => true]]], $cards));
        self::assertNull($narrator->nothingSucceeded([], $cards));
    }

    public function testARunWithoutCardsFallsBackToTheGenericSentence(): void
    {
        self::assertSame(
            'This run stopped before anything was sent or saved.',
            (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->nothingSucceeded(self::resultOf(['n1' => 'failed'], allFailed: true), []),
        );
    }

    /**
     * @param array<string, string> $statuses
     *
     * @return array<string, mixed>
     */
    private static function resultOf(array $statuses, bool $allFailed): array
    {
        return ['response' => ['metadata' => ['multitask' => [
            'node_statuses' => $statuses,
            'partial_failure' => true,
            'no_step_succeeded' => $allFailed,
        ]]]];
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function languages(): iterable
    {
        yield 'English' => ['en', [
            'nothing' => 'This run stopped before anything was sent or saved.',
            'step' => 'The email did not complete.',
            'reason' => 'The mailbox search did not complete: The mailbox is full.',
            'both' => 'Saving the file and The calendar entry finished. The email did not complete.',
            'unconfirmed' => 'Saving to Notion finished, but the run could not be confirmed as complete.',
            'not started' => 'The AI instruction for this task is empty.',
        ]];
        yield 'German' => ['de', [
            'nothing' => 'Dieser Lauf wurde beendet, bevor etwas gesendet oder gespeichert wurde.',
            'step' => 'Nicht abgeschlossen: E-Mail.',
            'reason' => 'Nicht abgeschlossen: Postfachsuche. Grund: The mailbox is full.',
            'both' => 'Erledigt: Speichern der Datei und Kalendereintrag. Nicht abgeschlossen: E-Mail.',
            'unconfirmed' => 'Erledigt: Speichern in Notion. Der Lauf konnte aber nicht als abgeschlossen bestätigt werden.',
            'not started' => 'Die KI-Anweisung dieser Aufgabe ist leer.',
        ]];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('languages')]
    public function testEverySentenceIsInTheOwnersLanguage(string $locale, array $expected): void
    {
        $narrator = new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording());
        $noStep = self::resultOf(['n1' => 'failed'], allFailed: true);

        self::assertSame($expected, [
            'nothing' => $narrator->failureMessage([], [], null, $locale),
            'step' => $narrator->nothingSucceeded($noStep, [['capability' => 'email_me', 'nodeId' => 'n1', 'state' => 'failed']], $locale),
            // The reason is the other system's own sentence and stays as it came.
            'reason' => $narrator->nothingSucceeded($noStep, [['capability' => 'email_search', 'nodeId' => 'n1', 'state' => 'failed', 'error' => 'The mailbox is full']], $locale),
            'both' => $narrator->failureMessage([], [
                ['capability' => 'save_to_folder', 'nodeId' => 'n1', 'state' => 'done'],
                ['capability' => 'calendar_event', 'nodeId' => 'n2', 'state' => 'done'],
                ['capability' => 'email_me', 'nodeId' => 'n3', 'state' => 'failed'],
            ], null, $locale),
            'unconfirmed' => $narrator->failureMessage([], [['capability' => 'save_to_notion', 'nodeId' => 'n1', 'state' => 'done']], null, $locale),
            'not started' => $narrator->notStarted('instruction_empty', $locale),
        ]);
    }

    public function testEveryKindOfStepHasANameInGerman(): void
    {
        $narrator = new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording());
        $names = [];
        foreach (['email_me', 'save_to_folder', 'save_to_notion', 'outbound_webhook', 'tool_call', 'mcp_action', 'email_search', 'chat', 'summarize', 'calendar_event', 'folder_fetch', 'something_new'] as $capability) {
            $names[$capability] = $narrator->nothingSucceeded(
                self::resultOf(['n1' => 'failed'], allFailed: true),
                [['capability' => $capability, 'nodeId' => 'n1', 'state' => 'failed']],
                'de',
            );
        }

        self::assertSame([
            'email_me' => 'Nicht abgeschlossen: E-Mail.',
            'save_to_folder' => 'Nicht abgeschlossen: Speichern der Datei.',
            'save_to_notion' => 'Nicht abgeschlossen: Speichern in Notion.',
            'outbound_webhook' => 'Nicht abgeschlossen: Senden an das andere System.',
            'tool_call' => 'Nicht abgeschlossen: verbundene Aktion.',
            'mcp_action' => 'Nicht abgeschlossen: verbundene Aktion.',
            'email_search' => 'Nicht abgeschlossen: Postfachsuche.',
            'chat' => 'Nicht abgeschlossen: geschriebene Antwort.',
            'summarize' => 'Nicht abgeschlossen: geschriebene Antwort.',
            'calendar_event' => 'Nicht abgeschlossen: Kalendereintrag.',
            'folder_fetch' => 'Nicht abgeschlossen: Lesen des Ordners.',
            'something_new' => 'Nicht abgeschlossen: ein Schritt.',
        ], $names);
    }

    public function testASentenceOfTheProcessorStaysAsItCame(): void
    {
        $narrator = new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording());

        self::assertSame('The provider is not reachable.', $narrator->failureMessage([], [], 'The provider is not reachable.', 'de'));
    }

    public function testGenericStopWhenNothingFinished(): void
    {
        $message = (new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()))->failureMessage([], [], null);

        self::assertSame('This run stopped before anything was sent or saved.', $message);
    }
}
