<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SummarizeApiSessionCommand;
use PHPUnit\Framework\TestCase;

final class SummarizeApiSessionCommandTest extends TestCase
{
    /** Commands wait in the queue while a new version is installed. */
    public function testACommandOfTheVersionBeforeNamesNoModel(): void
    {
        $now = serialize(new SummarizeApiSessionCommand(7, 'session', 'kilo-code', 'z-ai/glm-5.3', 'Fix it', 'Done.', false, 77));
        $name = "\0".SummarizeApiSessionCommand::class."\0summaryModelId";
        $before = str_replace([sprintf('s:%d:"%s";i:77;', \strlen($name), $name), '":8:{'], ['', '":7:{'], $now);

        $command = unserialize($before);

        self::assertInstanceOf(SummarizeApiSessionCommand::class, $command);
        self::assertSame('Fix it', $command->getRequestExcerpt());
        self::assertNull($command->getSummaryModelId());
        self::assertSame(77, unserialize($now)->getSummaryModelId());
    }
}
