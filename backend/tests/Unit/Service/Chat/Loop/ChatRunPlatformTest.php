<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\ExternalIdentity;
use App\Repository\ApprovalRepository;
use App\Service\Chat\Loop\ChatRunPlatform;
use App\Service\Destination\FileSendService;
use App\Service\PlatformLink\PlatformLinkExchangeService;
use App\Service\PlatformLink\PlatformLinksConfig;
use App\Service\Tool\Execution\ToolInvoker;
use PHPUnit\Framework\TestCase;

/**
 * A run copies files of its chat into a cloud the person linked, only over
 * the person's own active link that takes copies, after the approval.
 */
final class ChatRunPlatformTest extends TestCase
{
    use ChatRunSendHarness;

    private const TOOL = 'skill:send_to_platform';

    public function testTheToolIsOfferedOnlyWithALinkThatTakesCopies(): void
    {
        self::assertNull($this->tool(links: [$this->link(4, 'cloud.example.com', canCopy: false)])->declaration($this->scope()));
        self::assertNull($this->tool(links: [$this->link(4, 'cloud.example.com', status: 'revoked')])->declaration($this->scope()));
        self::assertNull($this->tool(enabled: false)->declaration($this->scope()));
        self::assertStringContainsString('Linked clouds (name in "destination"): cloud.example.com (Nextcloud).', $this->tool()->declaration($this->scope())['function']['description'] ?? '');
    }

    public function testTheFirstSendWaitsForTheApproval(): void
    {
        $send = $this->createMock(FileSendService::class);
        $send->expects(self::never())->method('send');

        $result = $this->tool(send: $send, invoker: $this->waiting())->run($this->scope(), $this->state(), ['file_ids' => [55]]);

        self::assertSame(91, $result->approvalId);
    }

    public function testAnApprovedSendCopiesEachFileOverTheApprovedLink(): void
    {
        $send = $this->createMock(FileSendService::class);
        $send->expects(self::exactly(2))->method('send')
            ->willReturnCallback(static fn (int $fileId, int $actor, string $destination, array $params): array => self::USER === $actor && 'platform' === $destination && 4 === $params['identity_id'] && 400 === $params['message_id']
                ? (55 === $fileId ? ['status' => 200, 'body' => ['reference' => '/Synaplan/Concept.docx']] : ['status' => 202, 'body' => []])
                : ['status' => 403, 'body' => []]);
        $approvals = $this->approved(self::TOOL, ['files' => 'Concept.docx, Other.pdf', 'destination' => 'cloud.example.com', 'file_ids' => [55, 56]]);

        $result = $this->tool(send: $send, approvals: $approvals)->run($this->scope(), $this->state(), ['file_ids' => [99]], 91);

        self::assertFalse($result->failed);
        self::assertSame('Arrived in cloud.example.com: Concept.docx (/Synaplan/Concept.docx). On their way to cloud.example.com (the cloud takes them in a moment): Other.pdf. Say they are on their way, not that they arrived.', $result->text);
        self::assertSame("Destination: cloud.example.com\nArrived: Concept.docx (/Synaplan/Concept.docx)\nOn the way: Other.pdf", $result->shown);
    }

    public function testWhenNothingArrivesTheSendFailed(): void
    {
        $send = $this->createStub(FileSendService::class);
        $send->method('send')->willReturn(['status' => 422, 'body' => []]);

        $result = $this->tool(send: $send)->run($this->scope(), $this->state(), ['file_ids' => [55]]);

        self::assertTrue($result->failed);
        self::assertStringStartsWith('Not sent: Concept.docx.', $result->text);
        self::assertSame("Destination: cloud.example.com\nDid not work: Concept.docx", $result->shown);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'no file' => [[], ChatRunPlatform::NO_FILES];
        yield 'too many' => [['file_ids' => [1, 2, 3, 4, 5, 6]], ChatRunPlatform::TOO_MANY];
        yield 'a file of another chat' => [['file_ids' => [99]], ChatRunPlatform::NOT_IN_CHAT];
    }

    /** @param array<string, mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testABadCallAsksNobodyAndSendsNothing(array $args, string $expected): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool(invoker: $invoker)->run($this->scope(), $this->state(), $args);

        self::assertTrue($result->failed);
        self::assertSame($expected, $result->text);
    }

    public function testWithTwoCloudsOneIsNeverGuessed(): void
    {
        $tool = $this->tool(links: [$this->link(4, 'cloud.example.com'), $this->link(5, 'other.example.org')]);

        $result = $tool->run($this->scope(), $this->state(), ['file_ids' => [55]]);

        self::assertSame('Name the cloud in "destination". Linked: cloud.example.com (Nextcloud), other.example.org (Nextcloud). Nothing was sent.', $result->text);
    }

    public function testTheKindOfCloudNamesItWhenOnlyOneIsOfThatKind(): void
    {
        $send = $this->createMock(FileSendService::class);
        $send->expects(self::once())->method('send')
            ->willReturnCallback(static fn (int $fileId, int $actor, string $destination, array $params): array => 5 === $params['identity_id'] ? ['status' => 200, 'body' => []] : ['status' => 403, 'body' => []]);
        $links = [$this->link(4, 'cloud.example.com', client: 'owncloud'), $this->link(5, 'other.example.org')];

        $result = $this->tool(links: $links, send: $send, invoker: $this->allowing())->run($this->scope(), $this->state(), ['file_ids' => [55], 'destination' => 'Nextcloud']);

        self::assertFalse($result->failed);
        self::assertStringStartsWith('Arrived in other.example.org', $result->text);
    }

    public function testACloudLinkedAgainIsOneCloudAndTheNewLinkSends(): void
    {
        $send = $this->createMock(FileSendService::class);
        $send->expects(self::once())->method('send')
            ->willReturnCallback(static fn (int $fileId, int $actor, string $destination, array $params): array => 7 === $params['identity_id'] ? ['status' => 200, 'body' => []] : ['status' => 403, 'body' => []]);
        $links = [$this->link(7, 'cloud.example.com', lastSeen: 200), $this->link(4, 'cloud.example.com', lastSeen: 100)];
        $tool = $this->tool(links: $links, send: $send, invoker: $this->allowing());

        self::assertStringContainsString('Linked clouds (name in "destination"): cloud.example.com (Nextcloud). ', $tool->declaration($this->scope())['function']['description'] ?? '');
        self::assertFalse($tool->run($this->scope(), $this->state(), ['file_ids' => [55]])->failed);
    }

    /** @param list<array<string, mixed>>|null $links */
    private function tool(?array $links = null, bool $enabled = true, ?FileSendService $send = null, ?ToolInvoker $invoker = null, ?ApprovalRepository $approvals = null): ChatRunPlatform
    {
        $config = $this->createStub(PlatformLinksConfig::class);
        $config->method('isEnabled')->willReturn($enabled);
        $exchange = $this->createStub(PlatformLinkExchangeService::class);
        $exchange->method('listForUser')->willReturn($links ?? [$this->link(4, 'cloud.example.com')]);

        return new ChatRunPlatform($config, $exchange, $send ?? $this->createStub(FileSendService::class), $this->chatFiles(), $this->gate(self::TOOL, $invoker, $approvals));
    }

    /** @return array<string, mixed> */
    private function link(int $id, string $host, bool $canCopy = true, string $status = ExternalIdentity::STATUS_ACTIVE, string $client = 'nextcloud', int $lastSeen = 0): array
    {
        return ['id' => $id, 'client' => $client, 'host' => $host, 'external_id' => 'x', 'key_id' => null, 'key_label' => '', 'created' => 0, 'last_seen' => $lastSeen, 'mode' => null, 'status' => $status, 'can_copy' => $canCopy, 'can_read' => false, 'read_scope' => ['mode' => 'none', 'folders' => []]];
    }
}
