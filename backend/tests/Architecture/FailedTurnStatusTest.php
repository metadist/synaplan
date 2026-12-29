<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Entity\Message;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A failed chat turn has one status: {@see Message::STATUS_FAILED}.
 *
 * The counts of a chat (the widget's visitor quota, the export) skip that
 * value and no other. A writer that spells a failure its own way is counted
 * as an ordinary message, which is how `error` and `failed` came to mean the
 * same thing on one column.
 *
 * The scan reads the receiver of a `setStatus()` call by its name: a
 * variable or property that ends in `message`, `incoming`, `outgoing` or
 * `msg` holds a Message. Files, jobs, runs and mail handlers have their own
 * statuses and are not read.
 */
final class FailedTurnStatusTest extends TestCase
{
    private const CALL = '/\$(?<receiver>\w+(?:->\w+)*)->setStatus\((?<argument>[^;]*)\);/';
    private const MESSAGE_RECEIVER = '/(?:message|incoming|outgoing|msg)$/i';
    private const SPELLED_OUT = '/[\'"](?:error|failed)[\'"]/';

    public function testNoWriterSpellsAFailedTurnItself(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            foreach (self::spelledOut((string) file_get_contents($file->getPathname())) as $line) {
                $found[] = substr($file->getPathname(), \strlen($root) + 1).':'.$line;
            }
        }
        sort($found);

        self::assertSame([], $found, 'A failed turn is written as Message::STATUS_FAILED. These lines spell the status themselves.');
    }

    #[TestWith(['$message->setStatus(\'error\');'])]
    #[TestWith(['$incoming->setStatus(\'failed\');'])]
    #[TestWith(['$stored->message->setStatus("failed");'])]
    #[TestWith(['$this->outgoing->setStatus(\'error\');'])]
    #[TestWith(['$message->setStatus($ok ? \'complete\' : \'failed\');'])]
    public function testAFailureSpelledOutOnAMessageIsFound(string $code): void
    {
        self::assertSame([1], self::spelledOut($code));
    }

    #[TestWith(['$message->setStatus(Message::STATUS_FAILED);'])]
    #[TestWith(['$message->setStatus($ok ? \'complete\' : Message::STATUS_FAILED);'])]
    #[TestWith(['$message->setStatus(\'complete\');'])]
    #[TestWith(['$messageFile->setStatus(\'error\');'])]
    #[TestWith(['$file->setStatus(\'failed\');'])]
    #[TestWith(['$handler->setStatus(\'error\');'])]
    #[TestWith(['$run->setStatus(\'failed\');'])]
    public function testEverythingElseIsLeftAlone(string $code): void
    {
        self::assertSame([], self::spelledOut($code));
    }

    /**
     * @return list<int> the lines on which a Message gets a failure status written as a string
     */
    private static function spelledOut(string $code): array
    {
        $lines = [];
        if (false === preg_match_all(self::CALL, $code, $calls, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            return $lines;
        }
        foreach ($calls as $call) {
            $receiver = $call['receiver'][0];
            $property = substr($receiver, (int) strrpos('>'.$receiver, '>'));
            if (1 !== preg_match(self::MESSAGE_RECEIVER, $property) || 1 !== preg_match(self::SPELLED_OUT, $call['argument'][0])) {
                continue;
            }
            $lines[] = substr_count($code, "\n", 0, $call[0][1]) + 1;
        }

        return $lines;
    }
}
