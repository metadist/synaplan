<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Service\Email\InternalEmailService;
use App\Service\SavedTask\SavedTaskDelivery;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Why a result was not mailed is written into the run, so it is in the
 * language of the task's owner (#4136).
 */
final class SavedTaskResultMailTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool, bool, string}>
     */
    public static function reasons(): iterable
    {
        yield 'no address, English' => ['en', '', true, false, 'This task should mail its result, but this account has no email address.'];
        yield 'no address, German' => ['de', '', true, false, 'Diese Aufgabe soll ihr Ergebnis per E-Mail senden, aber dieses Konto hat keine E-Mail-Adresse.'];
        yield 'not verified, English' => ['en', 'ada@example.org', false, false, 'This task should mail its result, but the account email address is not verified yet.'];
        yield 'not verified, German' => ['de', 'ada@example.org', false, false, 'Diese Aufgabe soll ihr Ergebnis per E-Mail senden, aber die E-Mail-Adresse des Kontos ist noch nicht bestätigt.'];
        yield 'the mail fails, English' => ['en', 'ada@example.org', true, true, 'The result could not be emailed. It is saved in the task chat.'];
        yield 'the mail fails, German' => ['de', 'ada@example.org', true, true, 'Das Ergebnis konnte nicht per E-Mail gesendet werden. Es ist im Chat der Aufgabe gespeichert.'];
    }

    #[DataProvider('reasons')]
    public function testTheReasonIsInTheOwnersLanguage(string $locale, string $address, bool $verified, bool $mailFails, string $expected): void
    {
        $mail = $this->createStub(InternalEmailService::class);
        $mail->method('withAutomaticAgentNotice')->willReturnArgument(0);
        if ($mailFails) {
            $mail->method('sendTaskResultEmail')->willThrowException(new \RuntimeException('Mail server down'));
        }
        $owner = $this->createStub(User::class);
        $owner->method('getLocale')->willReturn($locale);
        $owner->method('getMail')->willReturn($address);
        $owner->method('isEmailVerified')->willReturn($verified);
        $task = new SavedTask(9, 12, 'Weekly report');
        $task->setTrigger(SavedTask::TRIGGER_MANUAL, ['delivery' => SavedTaskDelivery::EMAIL]);

        $reason = (new SavedTaskResultMail($mail, new NullLogger(), ApprovalsTranslator::taskWording()))->deliver($task, $owner, 'The report.');

        self::assertSame($expected, $reason);
    }

    public function testAResultThatWentOutLeavesNoReason(): void
    {
        $mail = $this->createMock(InternalEmailService::class);
        $mail->method('withAutomaticAgentNotice')->willReturnArgument(0);
        $mail->expects(self::once())->method('sendTaskResultEmail')->with('ada@example.org', 'Weekly report', 'The report.');
        $owner = $this->createStub(User::class);
        $owner->method('getLocale')->willReturn('de');
        $owner->method('getMail')->willReturn('ada@example.org');
        $owner->method('isEmailVerified')->willReturn(true);
        $task = new SavedTask(9, 12, 'Weekly report');
        $task->setTrigger(SavedTask::TRIGGER_MANUAL, ['delivery' => SavedTaskDelivery::EMAIL]);

        self::assertNull((new SavedTaskResultMail($mail, new NullLogger(), ApprovalsTranslator::taskWording()))->deliver($task, $owner, 'The report.'));
    }

    public function testTheMailOfAnAgentIsNamedAfterItAndLinksItsSources(): void
    {
        $agent = $this->createStub(Agent::class);
        $agent->method('getName')->willReturn('Open-source news');
        $agents = $this->createMock(AgentRepository::class);
        $agents->expects(self::once())->method('findByIdAndOwner')->with(258, 9)->willReturn($agent);
        $mail = $this->createMock(InternalEmailService::class);
        $mail->method('withAutomaticAgentNotice')->willReturnArgument(0);
        $mail->expects(self::once())->method('sendTaskResultEmail')->with(
            'ada@example.org',
            'Open-source news',
            'OpenSSH 10.7 is out ([lwn.net](https://lwn.net/)).',
        );
        $owner = $this->createStub(User::class);
        $owner->method('getMail')->willReturn('ada@example.org');
        $owner->method('isEmailVerified')->willReturn(true);
        $task = new SavedTask(9, 12, 'Collect the most important open-source news of the last 24 hours. Five items, on');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['delivery' => SavedTaskDelivery::EMAIL, 'agentId' => 258]);

        self::assertNull((new SavedTaskResultMail($mail, new NullLogger(), ApprovalsTranslator::taskWording(), $agents))->deliver(
            $task,
            $owner,
            'OpenSSH 10.7 is out [1].',
            ['results' => [['title' => 'LWN', 'url' => 'https://lwn.net/']]],
        ));
    }
}
