<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SummarizeApiSessionCommand;
use PHPUnit\Framework\TestCase;

final class SummarizeApiSessionCommandTest extends TestCase
{
    /** Commands wait in the queue while a new version is installed. */
    public function testACommandOfTheVersionBeforeComesBackWithoutTheNewFields(): void
    {
        $before = serialize(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', false, 77, 4711, 1_798_800_000.25));
        foreach (['summaryModelId' => 77, 'id' => 4711, 'at' => 1_798_800_000.25] as $field => $value) {
            $before = str_replace(serialize("\0".SummarizeApiSessionCommand::class."\0".$field).serialize($value), '', $before);
        }

        $command = unserialize(str_replace('":10:{', '":7:{', $before));

        self::assertInstanceOf(SummarizeApiSessionCommand::class, $command);
        self::assertSame('Fix it', $command->getRequestExcerpt());
        self::assertSame([null, null, null], [$command->getSummaryModelId(), $command->getId(), $command->getAt()]);
    }

    public function testTheQueueKeepsTheIdAndTheTimeOfARequest(): void
    {
        $again = unserialize(serialize(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', false, 77, 4711, 1_798_800_000.25)));

        self::assertInstanceOf(SummarizeApiSessionCommand::class, $again);
        self::assertSame([77, 4711, 1_798_800_000.25], [$again->getSummaryModelId(), $again->getId(), $again->getAt()]);
    }
}
