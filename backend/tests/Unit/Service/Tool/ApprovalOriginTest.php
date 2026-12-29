<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Run;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\Tool\ApprovalOrigin;
use App\Service\Tool\ApprovalReference;
use PHPUnit\Framework\TestCase;

/**
 * An approval a chat run asked for shows in that run's chat: without the
 * chat, the run waits and the person has no card to answer.
 */
final class ApprovalOriginTest extends TestCase
{
    private const RUN = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    public function testAChatRunsApprovalBelongsToTheRunsChat(): void
    {
        $reference = $this->origin($this->aRun(Run::KIND_CHAT, 29))->of('chat_run:'.self::RUN);

        self::assertSame(ApprovalReference::KIND_CHAT, $reference->kind);
        self::assertSame(29, $reference->chatId);
        self::assertSame(self::RUN, $reference->toArray()['chatRunId'], 'the page finds the waiting answer by its run');
    }

    /**
     * @return iterable<string, array{?string, ?int}>
     */
    public static function runsWithoutAChat(): iterable
    {
        yield 'no such run' => [null, null];
        yield 'a research run' => [Run::KIND_RESEARCH, 29];
        yield 'a chat run without a chat' => [Run::KIND_CHAT, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('runsWithoutAChat')]
    public function testAnyOtherRunNamesNoChat(?string $kind, ?int $chatId): void
    {
        $reference = $this->origin(null === $kind ? null : $this->aRun($kind, $chatId))->of('chat_run:'.self::RUN);

        self::assertSame('unknown', $reference->kind);
        self::assertNull($reference->chatId);
        self::assertNull($reference->chatRunId);
    }

    public function testOtherOriginsAreReadAsBefore(): void
    {
        $origin = $this->origin(null);

        self::assertSame(ApprovalReference::KIND_HUB, $origin->of('hub:1')->kind);
        self::assertSame(12, $origin->of('chat:12')->messageId);
        self::assertSame('n1', $origin->of('task_run:4:n1')->nodeId);
    }

    private function origin(?Run $run): ApprovalOrigin
    {
        $runs = $this->createStub(RunRepository::class);
        $runs->method('findOneByUuid')->willReturnCallback(static fn (string $uuid): ?Run => self::RUN === $uuid ? $run : null);

        return new ApprovalOrigin($this->createStub(MessageRepository::class), $this->createStub(SavedTaskRunRepository::class), $runs);
    }

    private function aRun(string $kind, ?int $chatId): Run
    {
        $run = $this->createStub(Run::class);
        $run->method('getKind')->willReturn($kind);
        $run->method('getChatId')->willReturn($chatId);
        $run->method('getUuid')->willReturn(self::RUN);

        return $run;
    }
}
