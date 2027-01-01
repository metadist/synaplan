<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SummarizeApiSessionCommand;
use App\MessageHandler\SummarizeApiSessionCommandHandler;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use PHPUnit\Framework\TestCase;

final class SummarizeApiSessionCommandHandlerTest extends TestCase
{
    public function testARequestKeepsItsIdAndItsTimeOnTheWayToTheChat(): void
    {
        $service = $this->createMock(ApiSessionSummaryService::class);
        $service->expects($this->once())->method('record')->with(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', true, 77, 4711, 1_798_800_000.25);

        (new SummarizeApiSessionCommandHandler($service))(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', true, 77, 4711, 1_798_800_000.25));
    }

    public function testTheQueueHandsARequestOutAgainThatIsNotInTheChat(): void
    {
        $service = $this->createStub(ApiSessionSummaryService::class);
        $service->method('record')->willThrowException(new \RuntimeException('database down'));

        $this->expectExceptionMessage('database down');

        (new SummarizeApiSessionCommandHandler($service))(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.'));
    }
}
