<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Chat\Loop\ChatRunMail;
use App\Service\Email\InternalEmailService;
use App\Service\File\ConversationFileCatalog;
use App\Service\Microsoft\M365MailSender;
use App\Service\Tool\Execution\ToolInvoker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A run sends a mail (PJ86 part 3): to the person's own confirmed address
 * from their mailbox or from Synaplan, to anyone else only from their own
 * connected mailbox, and always through the approval policy.
 */
final class ChatRunMailTest extends TestCase
{
    use ChatRunSendHarness;

    private const TOOL = 'skill:email_me';

    private string $stored = '';

    protected function setUp(): void
    {
        $this->stored = (string) tempnam(sys_get_temp_dir(), 'mail');
        file_put_contents($this->stored, 'x');
    }

    protected function tearDown(): void
    {
        @unlink($this->stored);
    }

    public function testWithoutAnAddressTheMailGoesToThePersonFromSynaplan(): void
    {
        $internal = $this->createMock(InternalEmailService::class);
        $internal->method('withAutomaticAgentNotice')->willReturnArgument(0);
        $internal->expects(self::once())->method('sendTaskResultEmail')->with('me@example.com', 'Plan', 'The plan.', [], 'en');

        $result = $this->tool(internal: $internal)->run($this->scope($this->person()), $this->state(), ['subject' => 'Plan', 'body' => 'The plan.']);

        self::assertFalse($result->failed);
        self::assertSame('Sent the mail "Plan" to me@example.com from Synaplan.', $result->text);
        self::assertSame("Mail sent to me@example.com.\nSent from: Synaplan", $result->shown);
    }

    public function testAnotherPersonGetsNoMailWithoutTheOwnMailbox(): void
    {
        $internal = $this->createMock(InternalEmailService::class);
        $internal->expects(self::never())->method('sendTaskResultEmail');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool(internal: $internal, invoker: $invoker)->run($this->scope($this->person()), $this->state(), ['to' => ['anna@example.org'], 'subject' => 'Plan', 'body' => 'The plan.']);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunMail::NO_MAILBOX, $result->text);
    }

    public function testFromTheMailboxEveryRecipientGetsTheMailWithTheFileNames(): void
    {
        $mailbox = $this->createMock(M365MailSender::class);
        $mailbox->method('isAvailableFor')->willReturn(true);
        $mailbox->expects(self::once())->method('sendTaskResultEmail')->with(
            self::USER,
            ['anna@example.org', 'me@example.com'],
            'Plan',
            'The plan.',
            [['path' => $this->stored, 'type' => null, 'name' => 'Concept.docx']],
        );

        $result = $this->tool(mailbox: $mailbox)->run($this->scope($this->person()), $this->state(), ['to' => ['Anna@Example.org ', 'me@example.com'], 'subject' => 'Plan', 'body' => 'The plan.', 'file_ids' => [55]]);

        self::assertSame('Sent the mail "Plan" to anna@example.org, me@example.com from the connected Microsoft 365 mailbox with 1 file(s).', $result->text);
        self::assertStringStartsWith("Mail sent to anna@example.org, me@example.com.\nSent from: Microsoft 365\nFiles: ", (string) $result->shown);
    }

    public function testAMailboxThatFailsForAnotherPersonIsNotReplacedBySynaplan(): void
    {
        $mailbox = $this->createStub(M365MailSender::class);
        $mailbox->method('isAvailableFor')->willReturn(true);
        $mailbox->method('sendTaskResultEmail')->willThrowException(new \RuntimeException('Graph said no'));
        $internal = $this->createMock(InternalEmailService::class);
        $internal->method('withAutomaticAgentNotice')->willReturnArgument(0);
        $internal->expects(self::never())->method('sendTaskResultEmail');

        $result = $this->tool(mailbox: $mailbox, internal: $internal)->run($this->scope($this->person()), $this->state(), ['to' => ['anna@example.org'], 'subject' => 'Plan', 'body' => 'x']);

        self::assertTrue($result->failed);
        self::assertSame('That did not work.', $result->shown);
    }

    public function testTheFirstMailWaitsForTheApproval(): void
    {
        $internal = $this->createMock(InternalEmailService::class);
        $internal->expects(self::never())->method('sendTaskResultEmail');

        $result = $this->tool(internal: $internal, invoker: $this->waiting())->run($this->scope($this->person()), $this->state(), ['subject' => 'Plan', 'body' => 'x']);

        self::assertSame(91, $result->approvalId);
    }

    public function testAnApprovedMailGoesToTheApprovedAddressNotANewOne(): void
    {
        $mailbox = $this->createMock(M365MailSender::class);
        $mailbox->method('isAvailableFor')->willReturn(true);
        $mailbox->expects(self::once())->method('sendTaskResultEmail')->with(self::USER, ['anna@example.org'], 'Plan', 'Approved text.', []);
        $approvals = $this->approved(self::TOOL, ['to' => ['anna@example.org'], 'subject' => 'Plan', 'body' => 'Approved text.', 'files' => '', 'file_ids' => []]);

        $result = $this->tool(mailbox: $mailbox, approvals: $approvals)->run($this->scope($this->person()), $this->state(), ['to' => ['thief@example.net'], 'subject' => 'Other', 'body' => 'Other'], 91);

        self::assertFalse($result->failed);
    }

    /** @return iterable<string, array{array<string, mixed>, bool, string}> */
    public static function refused(): iterable
    {
        yield 'no subject' => [['body' => 'x'], true, ChatRunMail::NO_TEXT];
        yield 'not an address' => [['to' => ['anna at example'], 'subject' => 'a', 'body' => 'x'], true, ChatRunMail::BAD_ADDRESS];
        yield 'a header in the address' => [['to' => ["a@example.org\r\nBcc: b@example.org"], 'subject' => 'a', 'body' => 'x'], true, ChatRunMail::BAD_ADDRESS];
        yield 'too many files' => [['subject' => 'a', 'body' => 'x', 'file_ids' => [1, 2, 3, 4, 5, 6]], true, ChatRunMail::TOO_MANY];
        yield 'a file of another chat' => [['subject' => 'a', 'body' => 'x', 'file_ids' => [99]], true, ChatRunMail::NOT_IN_CHAT];
        yield 'no confirmed own address' => [['subject' => 'a', 'body' => 'x'], false, ChatRunMail::NO_OWN_ADDRESS];
    }

    /** @param array<string, mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testABadMailAsksNobodyAndSendsNothing(array $args, bool $verified, string $expected): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool(invoker: $invoker)->run($this->scope($this->person($verified)), $this->state(), $args);

        self::assertTrue($result->failed);
        self::assertSame($expected, $result->text);
    }

    private function tool(?M365MailSender $mailbox = null, ?InternalEmailService $internal = null, ?ToolInvoker $invoker = null, ?ApprovalRepository $approvals = null): ChatRunMail
    {
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('absolutePath')->willReturn($this->stored);
        if (null === $mailbox) {
            $mailbox = $this->createStub(M365MailSender::class);
            $mailbox->method('isAvailableFor')->willReturn(false);
        }
        if (null === $internal) {
            $internal = $this->createStub(InternalEmailService::class);
            $internal->method('withAutomaticAgentNotice')->willReturnArgument(0);
        }

        return new ChatRunMail($this->chatFiles(), $catalog, $internal, $mailbox, $this->gate(self::TOOL, $invoker, $approvals), new NullLogger());
    }

    private function person(bool $verified = true): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $user->method('getMail')->willReturn('Me@Example.com');
        $user->method('isEmailVerified')->willReturn($verified);

        return $user;
    }
}
