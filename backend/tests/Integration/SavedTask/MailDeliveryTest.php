<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Service\SavedTask\SavedTaskService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Email" as the place a task's result goes: the result arrives as one mail,
 * also when the task already had a step of its own that mails it, when that
 * step came from the steps editor, and after the schedule changed.
 */
final class MailDeliveryTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testChoosingEmailForATaskThatMailsItselfSendsTheResultOnce(): void
    {
        $owner = $this->taskOwner('mail-once');
        $task = $this->taskWithSteps($owner, 'Write the weekly note', [
            ['id' => 'n1', 'capability' => 'chat', 'depends_on' => [], 'inputs' => [], 'params' => []],
            ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text'], 'params' => []],
        ], 'n1');
        static::getContainer()->get(SavedTaskService::class)->update($task, ['delivery' => 'email']);

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertEmailCount(1, null, 'The result must arrive as exactly one mail.');
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', $owner->getMail());
        self::assertEmailTextBodyContains($mail, trim($this->replyOf($task)), 'The mail does not carry the reply.');
    }

    public function testAMailStepAddedInTheStepsEditorMailsTheReplyOfTheStepBefore(): void
    {
        $owner = $this->taskOwner('mail-step');
        // The steps editor saves a mail step without an input of its own and names no reply step.
        $task = $this->taskWithSteps($owner, 'Write the daily note', [
            ['id' => 'step_1', 'capability' => 'chat', 'depends_on' => [], 'params' => []],
            ['id' => 'step_2', 'capability' => 'email_me', 'depends_on' => ['step_1'], 'params' => []],
        ], null);

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertEmailCount(1, null, 'The mail step sent nothing.');
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        $written = $this->outputOf($run, 'step_1');
        self::assertNotSame('', $written);
        self::assertEmailTextBodyContains($mail, $written, 'The mail step did not send what the step before it wrote.');
    }

    public function testANewScheduleKeepsEmailAsTheResultTarget(): void
    {
        $owner = $this->taskOwner('mail-schedule');
        $task = $this->taskWithSteps($owner, 'Write the weekly note', [
            ['id' => 'n1', 'capability' => 'chat', 'depends_on' => [], 'inputs' => [], 'params' => []],
        ], 'n1');
        $tasks = static::getContainer()->get(SavedTaskService::class);
        $tasks->update($task, ['delivery' => 'email']);

        // The task card sends a new schedule without the result target.
        $tasks->update($task, [
            'triggerType' => SavedTask::TRIGGER_SCHEDULE,
            'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'],
            'allowUnattended' => true,
        ]);
        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertEmailCount(1, null, 'Setting a schedule switched the result from email back to the chat.');
    }

    /** What a step wrote, as the run view shows it. */
    private function outputOf(SavedTaskRun $run, string $step): string
    {
        foreach ($run->getPlanSnapshot()['cards'] ?? [] as $card) {
            if (is_array($card) && $step === ($card['nodeId'] ?? null)) {
                return trim((string) ($card['step_output'] ?? ''));
            }
        }

        return '';
    }
}
