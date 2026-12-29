<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Realtime\Publisher\RealtimePublisherInterface;
use App\Repository\ApprovalRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalRealtimeNotifier;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ApprovalRowFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An approved call runs with what was asked for, and nobody sees more of it than the masked copy. */
final class ApprovalArgsTest extends TestCase
{
    private const OWNER = 7;
    private const OPAQUE = 'a1B2a1B2a1B2a1B2a1B2a1B2a1B2a1B2a1B2a1B2';
    private const ASKED = [
        'subject' => self::OPAQUE,
        'api_token' => 'not-a-real-token',
        'nested' => ['password' => 'not-a-real-password', 'ratio' => 1.0, 'none' => null],
        'resolvedRequest' => 'an argument of that name',
        'recipients' => ['ada@example.org'],
    ];

    public function testWhatRunsIsWhatWasAskedFor(): void
    {
        self::assertSame(self::ASKED, ApprovalArgsFactory::create()->open($this->requested('chat_run:1')));
    }

    public function testNeitherTheRowNorTheCardNorTheEventHoldsAMaskedValue(): void
    {
        $published = [];
        $approval = $this->requested('chat_run:1', $published);
        $service = $this->service($published);

        foreach ([$approval->getArgs(), $service->toArray($approval, new User()), $published] as $seen) {
            $text = (string) json_encode($seen);
            self::assertStringNotContainsString(self::OPAQUE, $text);
            self::assertStringNotContainsString('not-a-real', $text);
        }
        self::assertStringNotContainsString(Approval::ARGS_SEALED, (string) json_encode($service->toArray($approval, new User())));
        self::assertStringContainsString('api_token: '.ApprovalArgsRedactor::MASK, (string) $approval->getPreview());
    }

    public function testAHubCallLeavesNothingToRunFrom(): void
    {
        self::assertNull($this->requested('hub:'.str_repeat('a', 64))->getSealedArgs());
    }

    #[DataProvider('ends')]
    public function testACallThatWillNotRunAnyMoreKeepsOnlyTheMaskedCopy(\Closure $end): void
    {
        $approval = $this->requested('chat_run:1');
        $end($approval);

        self::assertNull($approval->getSealedArgs());
        self::assertSame(ApprovalArgsRedactor::MASK, $approval->getArgs()['subject'] ?? null);
    }

    /** @return iterable<string, array{\Closure(Approval): void}> */
    public static function ends(): iterable
    {
        yield 'rejected' => [static fn (Approval $approval) => $approval->markRejected(self::OWNER)];
        yield 'expired' => [static fn (Approval $approval) => $approval->markExpired()];
        yield 'executed' => [static fn (Approval $approval) => $approval->markExecuted('chat_run')];
        yield 'failed' => [static fn (Approval $approval) => $approval->markFailed('chat_run_failed')];
    }

    public function testArgumentsOfAnotherOwnerOrAnotherKeyDoNotOpen(): void
    {
        $approval = $this->requested('chat_run:1');
        $copied = new Approval(8, 'chat_run:1', 'custom:acme', 'write', time() + 3600);
        $copied->setArgs($approval->getArgs());

        self::assertNull(ApprovalArgsFactory::create()->open($copied));
        self::assertNull(ApprovalArgsFactory::create('another-app-secret')->open($approval));
    }

    /**
     * Rows an earlier release wrote hold the masked copy only.
     *
     * @param array<string, mixed>|null $stored
     * @param array<string, mixed>|null $runs
     */
    #[DataProvider('earlierRows')]
    public function testARowOfAnEarlierReleaseRunsOnlyWhenNothingInItIsMasked(?array $stored, ?array $runs): void
    {
        $approval = new Approval(self::OWNER, 'chat_run:1', 'custom:acme', 'write', time() + 3600);
        $approval->setArgs($stored);

        self::assertSame($runs, ApprovalArgsFactory::create()->open($approval));
    }

    /** @return iterable<string, array{array<string, mixed>|null, array<string, mixed>|null}> */
    public static function earlierRows(): iterable
    {
        $request = ['resolvedRequest' => ['method' => 'POST', 'url' => 'https://example.test', 'headers' => ['X-Key' => ApprovalArgsRedactor::MASK], 'body' => null]];

        yield 'nothing masked' => [['subject' => 'Offer', ...$request], ['subject' => 'Offer']];
        yield 'a masked value' => [['subject' => ApprovalArgsRedactor::MASK], null];
        yield 'a masked value further in' => [['page' => ['ids' => ['1', ApprovalArgsRedactor::MASK]]], null];
        yield 'a text that quotes the mask' => [['body' => 'It said '.ApprovalArgsRedactor::MASK.' there.'], ['body' => 'It said '.ApprovalArgsRedactor::MASK.' there.']];
        yield 'no arguments' => [null, []];
    }

    /**
     * @param list<array<string, mixed>> $published
     *
     * @param-out list<array<string, mixed>> $published
     */
    private function requested(string $requestedBy, array &$published = []): Approval
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, self::OWNER);

        return $this->service($published)->request(
            new ToolDescriptor('custom:acme', 'Acme', '', [], SideEffect::Write, ToolSource::Custom, self::OWNER),
            self::ASKED,
            $requestedBy,
            $owner,
            ['method' => 'POST', 'url' => 'https://example.test/orders', 'headers' => [], 'body' => null],
        );
    }

    /**
     * @param list<array<string, mixed>> $published
     *
     * @param-out list<array<string, mixed>> $published
     */
    private function service(array &$published = []): ApprovalService
    {
        $publisher = $this->createStub(RealtimePublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(static function (mixed $channel, string $event, array $data) use (&$published): void {
            $published[] = $data;
        });

        return new ApprovalService(
            $this->createStub(ApprovalRepository::class),
            new ApprovalArgsRedactor(),
            ApprovalArgsFactory::create(),
            $this->createStub(ToolsConfig::class),
            new ApprovalRealtimeNotifier($publisher),
            $this->createStub(AuditLogWriter::class),
            ApprovalRowFactory::create(),
        );
    }
}
