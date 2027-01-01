<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SummarizeApiSessionCommand;
use App\MessageHandler\SummarizeApiSessionCommandHandler;
use App\Service\MessagesGateway\ApiSessionChatNotHereYetException;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class SummarizeApiSessionCommandHandlerTest extends TestCase
{
    public function testARequestKeepsItsIdOnTheWayToTheChat(): void
    {
        $service = $this->createMock(ApiSessionSummaryService::class);
        $service->expects($this->once())->method('record')->with(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', true, 77, 4711);

        (new SummarizeApiSessionCommandHandler($service, new NullLogger()))(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', true, 77, 4711));
    }

    public function testTheQueueHandsARequestOutAgainWhileItsChatIsNotHere(): void
    {
        $service = $this->createStub(ApiSessionSummaryService::class);
        $service->method('record')->willThrowException(new ApiSessionChatNotHereYetException());

        $this->expectException(ApiSessionChatNotHereYetException::class);

        (new SummarizeApiSessionCommandHandler($service, new NullLogger()))(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.'));
    }

    public function testAnyOtherFailureIsLoggedAndOver(): void
    {
        $service = $this->createStub(ApiSessionSummaryService::class);
        $service->method('record')->willThrowException(new \RuntimeException('database down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new SummarizeApiSessionCommandHandler($service, $logger))(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.'));
    }
}
