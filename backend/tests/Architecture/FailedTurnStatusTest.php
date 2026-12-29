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
 * Two shapes are read:
 *
 * - `setStatus()` on a Message. The receiver is read by its name: a variable
 *   or property that ends in `message`, `incoming`, `outgoing`, `inbound`,
 *   `outbound` or `msg` holds a Message. Files, jobs, runs and mail handlers
 *   have their own statuses and are not read.
 * - Any call that hands over a Message together with a spelled-out failure,
 *   because the status then reaches the Message through a method in between
 *   (`$this->store->setStatus($inbound, 'failed')`, a `finish()` that passes
 *   its `$status` on). Here the Message is an argument with exactly one of
 *   those names; `$errorMessage` and the like are texts.
 */
final class FailedTurnStatusTest extends TestCase
{
    private const SET_STATUS = '/\$(?<receiver>\w+(?:->\w+)*)->setStatus\((?<argument>[^;]*)\);/';
    private const MESSAGE_RECEIVER = '/(?:message|incoming|outgoing|inbound|outbound|msg)$/i';
    private const ANY_CALL = '/\b\w+(?<arguments>\((?:[^()]++|(?&arguments))*\))/';
    private const MESSAGE_ARGUMENT = '/^\$(?:\w+->)*(?:message|incoming|outgoing|inbound|outbound|msg)$/i';
    private const SPELLED_OUT = '/[\'"](?:error|failed)[\'"](?!\s*=>)/';
    /** What an argument holds that is not its own value: a call it makes, an array, the body of a closure. Brackets that only group stay. */
    private const NOT_THE_VALUE = [
        '/\w+\s*(?<list>\((?:[^()]++|(?&list))*\))/',
        '/(?<list>\[(?:[^\[\]]++|(?&list))*\])/',
        '/(?<list>\{(?:[^{}]++|(?&list))*\})/',
    ];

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
    #[TestWith(['$inbound->setStatus(\'failed\');'])]
    #[TestWith(['$stored->message->setStatus("failed");'])]
    #[TestWith(['$this->outgoing->setStatus(\'error\');'])]
    #[TestWith(['$message->setStatus($ok ? \'complete\' : \'failed\');'])]
    public function testAFailureSpelledOutOnAMessageIsFound(string $code): void
    {
        self::assertSame([1], self::spelledOut($code));
    }

    /**
     * The status reaches the Message through a method in between. These are
     * the shapes the Telegram and WhatsApp turns had.
     */
    #[TestWith(['$this->store->setStatus($inbound, \'failed\');'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, $sentence, \'failed\', $previous, $replyTo);'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, $this->say($turn, \'transcript_empty\'), \'error\');'])]
    #[TestWith(['$this->recorder->record($turn->user, \'WHATSAPP\', $stored->chat, $stored->message, $reply, $sent ? \'sent\' : \'failed\', $meta);'])]
    #[TestWith(["\$this->finish(\n    \$turn,\n    \$inbound,\n    'failed',\n);"])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, $sentence, ($ok ? \'complete\' : \'failed\'));'])]
    #[TestWith(['$this->finish($turn, $inbound, ((\'failed\')));'])]
    #[TestWith(['$this->finish($turn, $inbound, $this->ok($turn) ? \'complete\' : \'error\');'])]
    public function testAFailureHandedOverWithAMessageIsFound(string $code): void
    {
        self::assertSame([1], self::spelledOut($code));
    }

    public function testACallInsideAnotherCallIsRead(): void
    {
        $code = <<<'PHP'
            $this->em->wrapInTransaction(function () use ($inbound): void {
                $this->touch($inbound);
                $this->store->setStatus($inbound, 'failed');
            });
            PHP;

        self::assertSame([3], self::spelledOut($code));
    }

    #[TestWith(['$message->setStatus(Message::STATUS_FAILED);'])]
    #[TestWith(['$message->setStatus($ok ? \'complete\' : Message::STATUS_FAILED);'])]
    #[TestWith(['$message->setStatus(\'complete\');'])]
    #[TestWith(['$messageFile->setStatus(\'error\');'])]
    #[TestWith(['$file->setStatus(\'failed\');'])]
    #[TestWith(['$handler->setStatus(\'error\');'])]
    #[TestWith(['$run->setStatus(\'failed\');'])]
    #[TestWith(['$this->store->setStatus($inbound, Message::STATUS_FAILED);'])]
    #[TestWith(['$this->store->setStatus($inbound, \'complete\');'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, $this->say($turn, \'failed\'), Message::STATUS_FAILED);'])]
    #[TestWith(['$this->notify($progressCallback, \'error\', $errorMessage);'])]
    #[TestWith(['$this->logger->error(\'Turn failed\', [\'error\' => $e->getMessage(), \'message\' => $message]);'])]
    #[TestWith(['$sse->send($message, [\'error\' => $text]);'])]
    #[TestWith(['$this->record($state, \'failed\', $outcome);'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, ($this->say($turn, \'failed\')), Message::STATUS_FAILED);'])]
    #[TestWith(['$this->run($inbound, static function () use ($log): void { $log->note(\'failed\'); });'])]
    #[TestWith(['$this->tell($inbound, [\'failed\', \'error\']);'])]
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
        if (false !== preg_match_all(self::SET_STATUS, $code, $calls, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            foreach ($calls as $call) {
                $receiver = $call['receiver'][0];
                $property = substr($receiver, (int) strrpos('>'.$receiver, '>'));
                if (1 === preg_match(self::MESSAGE_RECEIVER, $property) && 1 === preg_match(self::SPELLED_OUT, $call['argument'][0])) {
                    $lines[] = self::lineOf($code, $call[0][1]);
                }
            }
        }
        foreach (self::handOvers($code, 0) as $offset) {
            $lines[] = self::lineOf($code, $offset);
        }
        $lines = array_values(array_unique($lines));
        sort($lines);

        return $lines;
    }

    /**
     * Every call in $code that hands over a failure, calls inside the
     * arguments of another call (a closure, a nested call) included.
     *
     * @return list<int> the offsets of those calls in the whole file
     */
    private static function handOvers(string $code, int $base): array
    {
        $offsets = [];
        if (false === preg_match_all(self::ANY_CALL, $code, $calls, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            return $offsets;
        }
        foreach ($calls as $call) {
            $inside = substr($call['arguments'][0], 1, -1);
            if (self::handsOverAFailure(self::arguments($inside))) {
                $offsets[] = $base + $call[0][1];
            }
            array_push($offsets, ...self::handOvers($inside, $base + $call['arguments'][1] + 1));
        }

        return $offsets;
    }

    /**
     * @param list<string> $arguments
     */
    private static function handsOverAFailure(array $arguments): bool
    {
        $message = false;
        $failure = false;
        foreach ($arguments as $argument) {
            $message = $message || 1 === preg_match(self::MESSAGE_ARGUMENT, $argument);
            // A status is a plain value or a choice between two, grouped or not. A string
            // handed to a call inside the argument, or held in an array, is not one.
            $value = preg_replace(self::NOT_THE_VALUE, '', $argument) ?? $argument;
            $failure = $failure || 1 === preg_match(self::SPELLED_OUT, $value);
        }

        return $message && $failure;
    }

    /**
     * The arguments of a call, split at the commas that are not inside
     * brackets.
     *
     * @return list<string>
     */
    private static function arguments(string $list): array
    {
        $arguments = [];
        $depth = 0;
        $current = '';
        foreach (str_split($list) as $character) {
            if ('(' === $character || '[' === $character || '{' === $character) {
                ++$depth;
            } elseif (')' === $character || ']' === $character || '}' === $character) {
                --$depth;
            } elseif (',' === $character && 0 === $depth) {
                $arguments[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $arguments[] = trim($current);

        return $arguments;
    }

    private static function lineOf(string $code, int $offset): int
    {
        return substr_count($code, "\n", 0, $offset) + 1;
    }
}
