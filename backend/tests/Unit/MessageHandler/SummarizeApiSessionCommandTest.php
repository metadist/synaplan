<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SummarizeApiSessionCommand;
use PHPUnit\Framework\TestCase;

final class SummarizeApiSessionCommandTest extends TestCase
{
    /** Commands wait in the queue while a new version is installed. */
    public function testACommandOfTheVersionBeforeNamesNoModelAndNoId(): void
    {
        $new = new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', false, 77, 'request-1');
        $before = serialize($new);
        foreach (['id' => $new->getId(), 'summaryModelId' => 77] as $field => $value) {
            $before = str_replace(serialize("\0".SummarizeApiSessionCommand::class."\0".$field).serialize($value), '', $before);
        }

        $command = unserialize(str_replace('":9:{', '":7:{', $before));

        self::assertInstanceOf(SummarizeApiSessionCommand::class, $command);
        self::assertSame('Fix it', $command->getRequestExcerpt());
        self::assertNull($command->getSummaryModelId());
        self::assertNull($command->getId());
    }

    public function testTheQueueKeepsTheIdOfACommand(): void
    {
        $again = unserialize(serialize(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', false, 77, 'request-1')));

        self::assertInstanceOf(SummarizeApiSessionCommand::class, $again);
        self::assertSame(['request-1', 77], [$again->getId(), $again->getSummaryModelId()]);
    }
}
