<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\SavedTaskRun;
use App\Service\SavedTask\SavedTaskService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Email" as the place a task's result goes: the result arrives as one mail,
 * also when the task already had a step of its own that mails it.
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
}
