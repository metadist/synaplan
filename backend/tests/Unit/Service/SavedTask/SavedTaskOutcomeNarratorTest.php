<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Service\SavedTask\SavedTaskOutcomeNarrator;
use PHPUnit\Framework\TestCase;

final class SavedTaskOutcomeNarratorTest extends TestCase
{
    public function testDoesNotClaimNothingHappenedAfterALaterStepFails(): void
    {
        $message = (new SavedTaskOutcomeNarrator())->failureMessage(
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
        $message = (new SavedTaskOutcomeNarrator())->failureMessage(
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
        $message = (new SavedTaskOutcomeNarrator())->nothingSucceeded(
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
        $message = (new SavedTaskOutcomeNarrator())->nothingSucceeded(
            self::resultOf(['n1' => 'failed'], allFailed: true),
            [['capability' => 'email_me', 'nodeId' => 'n1', 'state' => 'running']],
        );

        self::assertSame('The email did not complete.', $message);
    }

    public function testARefusedStepExplainsARunWithoutAFailedStep(): void
    {
        $message = (new SavedTaskOutcomeNarrator())->nothingSucceeded(
            self::resultOf(['n1' => 'skipped'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'skipped', 'error' => 'This tool is turned off']],
        );

        self::assertSame('The connected action did not complete: This tool is turned off.', $message);
    }

    /** The run's error is plain text: the link our own refusals end with would show as raw Markdown. */
    public function testARefusalGoesWithoutItsLink(): void
    {
        $message = (new SavedTaskOutcomeNarrator())->nothingSucceeded(
            self::resultOf(['n1' => 'skipped'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'skipped', 'error' => 'I cannot do that. You switched this skill off. [Open Skills](/skills)']],
        );

        self::assertSame('The connected action did not complete: I cannot do that. You switched this skill off.', $message);
    }

    /** Only the link of a refusal goes: the text of another system stays as it came. */
    public function testALinkOfTheOtherSystemStays(): void
    {
        $message = (new SavedTaskOutcomeNarrator())->nothingSucceeded(
            self::resultOf(['n1' => 'failed'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'failed', 'error' => 'See [the status page](status) for details']],
        );

        self::assertSame('The connected action did not complete: See [the status page](status) for details.', $message);
    }

    public function testALongReasonIsCut(): void
    {
        $message = (new SavedTaskOutcomeNarrator())->nothingSucceeded(
            self::resultOf(['n1' => 'failed'], allFailed: true),
            [['capability' => 'tool_call', 'nodeId' => 'n1', 'state' => 'failed', 'error' => str_repeat('x', 2000)]],
        );

        self::assertNotNull($message);
        self::assertStringEndsWith('…', $message);
        self::assertLessThan(600, mb_strlen($message));
    }

    public function testNothingToSayAboutARunInWhichAStepSucceeded(): void
    {
        $narrator = new SavedTaskOutcomeNarrator();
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
            (new SavedTaskOutcomeNarrator())->nothingSucceeded(self::resultOf(['n1' => 'failed'], allFailed: true), []),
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

    public function testGenericStopWhenNothingFinished(): void
    {
        $message = (new SavedTaskOutcomeNarrator())->failureMessage([], [], null);

        self::assertSame('This run stopped before anything was sent or saved.', $message);
    }
}
