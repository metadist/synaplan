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
 * The code is read as PHP tokens, so a bracket or a comma inside a string,
 * a comment, and a chain over several lines are what PHP takes them for.
 * Two shapes are read:
 *
 * - `setStatus()` with a spelled-out failure among its own arguments, on any
 *   receiver, however it is reached: `$reply`, `$state->incoming?->…`,
 *   `$turn->getMessage()->…`, `(new Message())->setText(…)->…`. Only a
 *   receiver whose name ends in one of {@see self::OTHER_STATUS} is left
 *   out: files and mail handlers have a status of their own in which `error`
 *   is a value, and so do runs and jobs. Setters in a chain are passed over,
 *   a getter names what it returns (`getFile()`).
 * - Any call that hands over a Message together with a spelled-out failure,
 *   because the status then reaches the Message through a method in between
 *   (`$this->store->setStatus($inbound, 'failed')`, a `finish()` that passes
 *   its `$status` on). Here the Message is an argument that is a variable or
 *   a property with exactly one of {@see self::MESSAGE_NAMES}; `$errorMessage`
 *   and `$e->getMessage()` are texts.
 *
 * A failure is spelled out where the string is the value itself or one side
 * of a choice (`?:`, `match`), grouped or not. A string handed to a call
 * inside the argument, held in an array, or written in the body of a closure
 * is not the status.
 */
final class FailedTurnStatusTest extends TestCase
{
    /** What a failed turn was written as before it had one status. */
    private const FAILURES = ['error', 'failed'];
    /** The names a Message goes by where it is handed to a method. */
    private const MESSAGE_NAMES = ['message', 'incoming', 'outgoing', 'inbound', 'outbound', 'msg'];
    /** Receivers with a status of their own, by the end of their name. */
    private const OTHER_STATUS = ['file', 'handler', 'run', 'job'];
    /** Methods that return their own object: in a chain they say nothing about what it is. */
    private const SETTERS = ['set', 'add', 'remove', 'clear', 'with'];
    /** The fewest status writes `src/` holds. A scan that reads less is not reading the code. */
    private const WRITES_AT_LEAST = 100;
    private const NAMES = [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE];
    private const ARROWS = [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR];
    /** Tokens after which a round bracket holds arguments or a declaration, not a grouped value. */
    private const BEFORE_A_LIST = [
        ...self::NAMES, \T_VARIABLE, \T_STATIC, \T_CLASS,
        \T_FN, \T_FUNCTION, \T_USE, \T_ARRAY, \T_LIST, \T_ISSET, \T_EMPTY, \T_UNSET, \T_MATCH,
    ];

    public function testNoWriterSpellsAFailedTurnItself(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        $found = [];
        $writes = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            self::assertIsString($code, 'Not readable: '.$file->getPathname());
            $read = self::read($code);
            $writes += $read['writes'];
            foreach ($read['lines'] as $line) {
                $found[] = substr($file->getPathname(), \strlen($root) + 1).':'.$line;
            }
        }
        sort($found);

        self::assertGreaterThanOrEqual(self::WRITES_AT_LEAST, $writes, 'The scan saw too few setStatus() calls to have read src/.');
        self::assertSame([], $found, 'A failed turn is written as Message::STATUS_FAILED. These lines spell the status themselves.');
    }

    #[TestWith(['$message->setStatus(\'error\');'])]
    #[TestWith(['$incoming->setStatus(\'failed\');'])]
    #[TestWith(['$inbound->setStatus(\'failed\');'])]
    #[TestWith(['$stored->message->setStatus("failed");'])]
    #[TestWith(['$this->outgoing->setStatus(\'error\');'])]
    #[TestWith(['$message->setStatus($ok ? \'complete\' : \'failed\');'])]
    #[TestWith(['$message->setStatus(status: \'failed\');'])]
    #[TestWith(['$message->setStatus(match ($kind) { \'lost\', \'late\' => \'failed\', default => \'complete\' });'])]
    public function testAFailureSpelledOutOnAMessageIsFound(string $code): void
    {
        self::assertSame([1], self::spelledOut($code));
    }

    /**
     * A Message is not always called one. These are the shapes the chat run
     * and the stream write a status in: a reply, a nullsafe property, a
     * getter, a new Message, with setters before and after.
     */
    #[TestWith(['$reply->setStatus(\'failed\');'])]
    #[TestWith(['$question?->setStatus(\'error\');'])]
    #[TestWith(['$state->incoming?->setStatus(\'failed\');'])]
    #[TestWith(['$turn->getMessage()->setStatus(\'failed\');'])]
    #[TestWith(['$turn?->getMessage()?->setStatus(\'error\');'])]
    #[TestWith(['$reply->setStatus(\'failed\')->setMeta(ChatRunDelivery::META, $start->runId);'])]
    #[TestWith(['$reply->setText(self::text($state))->setStatus(\'failed\')->setMeta(self::META, $state->runId);'])]
    #[TestWith(['(new Message())->setText(\'Sorry\')->setStatus(\'failed\');'])]
    #[TestWith(['(new Message)->setStatus(\'failed\');'])]
    #[TestWith(['new Message()->setStatus(\'error\');'])]
    #[TestWith(['$rows[0]->setStatus(\'failed\');'])]
    #[TestWith(['$this->setStatus(\'failed\');'])]
    #[TestWith(['self::answer($turn)->setStatus(\'failed\');'])]
    #[TestWith(['$this->answers[$id]()->setStatus(\'failed\');'])]
    public function testAFailureSpelledOutOnAnyOtherReceiverIsFound(string $code): void
    {
        self::assertSame([1], self::spelledOut($code));
    }

    public function testTheLineIsTheOneOfTheStatusInAChainOverSeveralLines(): void
    {
        $code = <<<'PHP'
            $reply = (new Message())
                ->setText(self::text($state))
                ->setStatus('failed')
                ->setMeta(self::META, $state->runId);
            PHP;

        self::assertSame([3], self::spelledOut($code));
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
    #[TestWith(['$this->finish($turn, $stored?->message, \'failed\');'])]
    #[TestWith(['$this->finish(inbound: $inbound, status: \'failed\');'])]
    #[TestWith(['$this->finish($turn, $inbound, match (true) { $late => \'failed\', default => \'complete\' });'])]
    #[TestWith(['$finish($inbound, \'failed\');'])]
    public function testAFailureHandedOverWithAMessageIsFound(string $code): void
    {
        self::assertSame([1], self::spelledOut($code));
    }

    /**
     * A bracket, a comma or a quote inside a string is text, and so is a
     * comment. It ends no argument and closes no call.
     */
    #[TestWith(['$this->finish($turn, $chat, $inbound, \'Unexpected token ")"\', \'error\');'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, "Unexpected token \')\'", \'error\');'])]
    #[TestWith(['$this->finish($turn, $inbound, \'one, two (three\', \'failed\');'])]
    #[TestWith(['$this->finish($turn, $inbound, "({$turn->text}", \'failed\');'])]
    #[TestWith(['$this->finish($turn, $inbound, "$turn->text)", \'failed\');'])]
    #[TestWith(['$message->setStatus(/* ) */ \'failed\');'])]
    public function testTextThatLooksLikeCodeHidesNoFailure(string $code): void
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
    #[TestWith(['$message->setStatus(\'complete\')->setMeta(\'reason\', \'error\');'])]
    #[TestWith(['$message->setText(\'failed\')->setStatus(\'complete\');'])]
    #[TestWith(['$message->setStatus(match ($was) { \'error\', \'failed\' => Message::STATUS_FAILED, default => $was });'])]
    #[TestWith(['$messageFile->setStatus(\'error\');'])]
    #[TestWith(['$file->setStatus(\'failed\');'])]
    #[TestWith(['$file->setText($text)->setStatus(\'error\');'])]
    #[TestWith(['$message->getFile()->setStatus(\'error\');'])]
    #[TestWith(['(new File())->setStatus(\'error\');'])]
    #[TestWith(['new \\App\\Entity\\File()->setStatus(\'error\');'])]
    #[TestWith(['$handler->setStatus(\'error\');'])]
    #[TestWith(['$run->setStatus(\'failed\');'])]
    #[TestWith(['$this->job?->setStatus(\'failed\');'])]
    #[TestWith(['$this->store->setStatus($inbound, Message::STATUS_FAILED);'])]
    #[TestWith(['$this->store->setStatus($inbound, \'complete\');'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, $this->say($turn, \'failed\'), Message::STATUS_FAILED);'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, \'It failed (error), sorry\', Message::STATUS_FAILED);'])]
    #[TestWith(['$this->notify($progressCallback, \'error\', $errorMessage);'])]
    #[TestWith(['$this->notify($progressCallback, \'error\', $e->getMessage());'])]
    #[TestWith(['$this->logger->error(\'Turn failed\', [\'error\' => $e->getMessage(), \'message\' => $message]);'])]
    #[TestWith(['$sse->send($message, [\'error\' => $text]);'])]
    #[TestWith(['$this->record($state, \'failed\', $outcome);'])]
    #[TestWith(['$this->finish($turn, $chat, $inbound, ($this->say($turn, \'failed\')), Message::STATUS_FAILED);'])]
    #[TestWith(['$this->run($inbound, static function () use ($log): void { $log->note(\'failed\'); });'])]
    #[TestWith(['$this->tell($inbound, [\'failed\', \'error\']);'])]
    #[TestWith(['// $message->setStatus(\'failed\');'])]
    #[TestWith(['$hint = \'$message->setStatus("failed");\';'])]
    #[TestWith(['private function finish(Message $inbound, string $status = \'failed\'): void {}'])]
    public function testEverythingElseIsLeftAlone(string $code): void
    {
        self::assertSame([], self::spelledOut($code));
    }

    /**
     * The scan matches no pattern, so there is no pattern limit it could hit
     * and take for "nothing found". With the limits at their lowest it reads
     * the same.
     */
    public function testTheScanDoesNotDependOnPatternLimits(): void
    {
        $code = '$this->em->wrapInTransaction(function () use ($inbound): void { $this->finish($turn, [[[$a]]], $inbound, ((\'failed\'))); });';
        $before = [];
        foreach (['pcre.backtrack_limit' => '1', 'pcre.recursion_limit' => '1', 'pcre.jit' => '0'] as $name => $value) {
            $before[$name] = ini_set($name, $value);
        }

        try {
            $found = self::spelledOut($code);
        } finally {
            foreach ($before as $name => $value) {
                if (false !== $value) {
                    ini_set($name, $value);
                }
            }
        }

        self::assertSame([1], $found);
    }

    /**
     * Code the scan cannot follow stops the test. It is never read as clean.
     */
    #[TestWith(['$this->finish($turn, $inbound, \'failed\';'])]
    #[TestWith(['$this->finish($turn, $inbound], \'failed\');'])]
    #[TestWith(['$message->setStatus(\'failed\'));'])]
    public function testCodeWithBracketsThatDoNotMatchIsRefused(string $code): void
    {
        $this->expectException(\LogicException::class);

        self::spelledOut($code);
    }

    public function testEveryStatusWriteIsCounted(): void
    {
        $code = <<<'PHP'
            $message->setStatus('complete');
            $state->incoming?->setStatus(Message::STATUS_FAILED);
            $this->store->setStatus($inbound, 'complete');
            // $message->setStatus('complete');
            PHP;

        self::assertSame(3, self::read($code)['writes']);
    }

    /**
     * @return list<int> the lines on which a Message gets a failure status written as a string
     */
    private static function spelledOut(string $code): array
    {
        return self::read($code)['lines'];
    }

    /**
     * @return array{lines: list<int>, writes: int} the lines that spell a failure, and how many `setStatus()` calls were read
     */
    private static function read(string $code): array
    {
        $tokens = self::tokens($code);
        $pairs = self::pairs($tokens);
        $opening = array_flip($pairs);
        $lines = [];
        $writes = 0;
        foreach ($pairs as $open => $close) {
            $callee = $tokens[$open - 1] ?? null;
            $link = $tokens[$open - 2] ?? null;
            if (!self::is($tokens[$open], '(') || null === $callee || !self::isOneOf($callee, [...self::NAMES, \T_VARIABLE])) {
                continue;
            }
            if (null !== $link && \T_FUNCTION === $link->id) {
                // A declaration, not a call.
                continue;
            }
            $failure = false;
            $message = false;
            foreach (self::arguments($tokens, $pairs, $open + 1, $close) as [$from, $to]) {
                $failure = $failure || self::spellsAFailure($tokens, $pairs, $from, $to);
                $message = $message || self::isAMessage($tokens, $from, $to);
            }

            $writesStatus = 'setStatus' === $callee->text && null !== $link && self::isOneOf($link, self::ARROWS);
            if ($writesStatus) {
                ++$writes;
            }
            if ($failure && ($message || ($writesStatus && !self::hasItsOwnStatus(self::receiver($tokens, $opening, $open - 3))))) {
                $lines[] = $callee->line;
            }
        }
        $lines = array_values(array_unique($lines));
        sort($lines);

        return ['lines' => $lines, 'writes' => $writes];
    }

    /**
     * @return list<\PhpToken> the code without whitespace and comments
     */
    private static function tokens(string $code): array
    {
        $source = str_starts_with(ltrim($code), '<?php') ? $code : '<?php '.$code;

        return array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->isIgnorable(),
        ));
    }

    /**
     * Every bracket with the one that closes it. A bracket inside a string
     * is part of the string's token and is none.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array<int, int> the position of the closing bracket, by the position of the opening one
     */
    private static function pairs(array $tokens): array
    {
        $pairs = [];
        $open = [];
        foreach ($tokens as $at => $token) {
            if (null !== self::closerOf($token)) {
                $open[] = $at;
                continue;
            }
            if (!self::is($token, ')') && !self::is($token, ']') && !self::is($token, '}')) {
                continue;
            }
            $start = array_pop($open);
            if (null === $start || self::closerOf($tokens[$start]) !== $token->text) {
                throw new \LogicException(sprintf('Line %d closes a bracket that is not open. The scan cannot read this code.', $token->line));
            }
            $pairs[$start] = $at;
        }
        if ([] !== $open) {
            throw new \LogicException(sprintf('The bracket on line %d is never closed. The scan cannot read this code.', $tokens[$open[0]]->line));
        }
        ksort($pairs);

        return $pairs;
    }

    /**
     * The arguments of a call, split at the commas that are its own.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pairs
     *
     * @return list<array{int, int}> where each argument starts and where it ends (the position after its last token)
     */
    private static function arguments(array $tokens, array $pairs, int $from, int $to): array
    {
        $arguments = [];
        $start = $from;
        for ($at = $from; $at < $to; ++$at) {
            if (isset($pairs[$at])) {
                $at = $pairs[$at];
            } elseif (self::is($tokens[$at], ',')) {
                $arguments[] = self::withoutItsName($tokens, $start, $at);
                $start = $at + 1;
            }
        }
        $arguments[] = self::withoutItsName($tokens, $start, $to);

        return $arguments;
    }

    /**
     * A named argument (`status: 'failed'`) is its value.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array{int, int}
     */
    private static function withoutItsName(array $tokens, int $from, int $to): array
    {
        $named = $to - $from > 2 && \T_STRING === $tokens[$from]->id && self::is($tokens[$from + 1], ':');

        return [$named ? $from + 2 : $from, $to];
    }

    /**
     * Whether the tokens from $from up to $to hold a failure as their value:
     * the string itself, or one side of a choice. What a call, an array or a
     * closure inside holds is not the value.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pairs
     */
    private static function spellsAFailure(array $tokens, array $pairs, int $from, int $to): bool
    {
        for ($at = $from; $at < $to; ++$at) {
            $token = $tokens[$at];
            if (\T_MATCH === $token->id && isset($pairs[$at + 1], $pairs[$pairs[$at + 1] + 1])) {
                $body = $pairs[$at + 1] + 1;
                if (self::anArmSpellsAFailure($tokens, $pairs, $body + 1, $pairs[$body])) {
                    return true;
                }
                $at = $pairs[$body];
                continue;
            }
            if (isset($pairs[$at])) {
                // A bracket that only groups is stepped into; any other is passed over as a whole.
                $at = self::is($token, '(') && self::onlyGroups($tokens[$at - 1] ?? null) ? $at : $pairs[$at];
                continue;
            }
            if (self::isAFailure($token) && \T_DOUBLE_ARROW !== ($tokens[$at + 1] ?? null)?->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The arms of a `match`: what stands before `=>` is asked, what stands
     * after it is given. Only what is given can be the status.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pairs
     */
    private static function anArmSpellsAFailure(array $tokens, array $pairs, int $from, int $to): bool
    {
        $given = null;
        for ($at = $from; $at < $to; ++$at) {
            if (isset($pairs[$at])) {
                $at = $pairs[$at];
            } elseif (null === $given && \T_DOUBLE_ARROW === $tokens[$at]->id) {
                $given = $at + 1;
            } elseif (null !== $given && self::is($tokens[$at], ',')) {
                if (self::spellsAFailure($tokens, $pairs, $given, $at)) {
                    return true;
                }
                $given = null;
            }
        }

        return null !== $given && self::spellsAFailure($tokens, $pairs, $given, $to);
    }

    /**
     * Whether the argument is a Message by its name: a variable, or a
     * property reached from one, and nothing else.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isAMessage(array $tokens, int $from, int $to): bool
    {
        if ($to <= $from || \T_VARIABLE !== $tokens[$from]->id || 0 === ($to - $from) % 2) {
            return false;
        }
        for ($at = $from + 1; $at < $to; $at += 2) {
            if (!self::isOneOf($tokens[$at], self::ARROWS) || \T_STRING !== $tokens[$at + 1]->id) {
                return false;
            }
        }

        return \in_array(strtolower(ltrim($tokens[$to - 1]->text, '$')), self::MESSAGE_NAMES, true);
    }

    /**
     * What the receiver of a call goes by: the variable, the property, the
     * getter or the new class the chain before the arrow ends in. Setters on
     * the way are passed over, as is an index.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $opening the position of the opening bracket, by the position of the closing one
     *
     * @return string|null null where the chain starts with something that has no name to go by
     */
    private static function receiver(array $tokens, array $opening, int $at): ?string
    {
        while ($at >= 0) {
            $token = $tokens[$at];
            $before = $tokens[$at - 1] ?? null;
            if (self::is($token, ']') && isset($opening[$at])) {
                $at = $opening[$at] - 1;
                continue;
            }
            if (self::is($token, ')') && isset($opening[$at])) {
                $open = $opening[$at];
                $callee = $tokens[$open - 1] ?? null;
                $link = $tokens[$open - 2] ?? null;
                if (self::onlyGroups($callee)) {
                    // `(new Message())->…`: what the brackets hold is the receiver.
                    --$at;
                    continue;
                }
                if (null === $callee || null === $link || !self::isOneOf($callee, self::NAMES)) {
                    return null;
                }
                if (\T_NEW === $link->id) {
                    return self::baseName($callee->text);
                }
                if (!self::isOneOf($link, self::ARROWS)) {
                    return null;
                }
                if (!self::isASetter($callee->text)) {
                    return $callee->text;
                }
                $at = $open - 3;
                continue;
            }
            if (\T_VARIABLE === $token->id) {
                return ltrim($token->text, '$');
            }
            if (self::isOneOf($token, self::NAMES) && null !== $before && (\T_NEW === $before->id || self::isOneOf($before, self::ARROWS))) {
                return self::baseName($token->text);
            }

            return null;
        }

        return null;
    }

    /**
     * Whether a round bracket after this token only groups a value. After a
     * name, a variable or another closing bracket it holds the arguments of
     * a call.
     */
    private static function onlyGroups(?\PhpToken $before): bool
    {
        return null === $before
            || (!self::isOneOf($before, self::BEFORE_A_LIST) && !self::is($before, ')') && !self::is($before, ']') && !self::is($before, '}'));
    }

    private static function hasItsOwnStatus(?string $receiver): bool
    {
        if (null === $receiver) {
            return false;
        }
        foreach (self::OTHER_STATUS as $ending) {
            if (str_ends_with(strtolower($receiver), $ending)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `setText()`, `addFile()`: the word, then a capital.
     */
    private static function isASetter(string $method): bool
    {
        foreach (self::SETTERS as $start) {
            if (str_starts_with($method, $start) && ctype_upper(substr($method, \strlen($start), 1))) {
                return true;
            }
        }

        return false;
    }

    private static function isAFailure(\PhpToken $token): bool
    {
        return \T_CONSTANT_ENCAPSED_STRING === $token->id && \in_array(substr($token->text, 1, -1), self::FAILURES, true);
    }

    private static function baseName(string $class): string
    {
        return substr($class, (int) strrpos('\\'.$class, '\\'));
    }

    /**
     * The bracket that closes this one, when the token opens one. `{$` and
     * `${` open inside a string, `#[` opens an attribute.
     */
    private static function closerOf(\PhpToken $token): ?string
    {
        return match (true) {
            \T_CURLY_OPEN === $token->id, \T_DOLLAR_OPEN_CURLY_BRACES === $token->id => '}',
            \T_ATTRIBUTE === $token->id => ']',
            self::is($token, '(') => ')',
            self::is($token, '[') => ']',
            self::is($token, '{') => '}',
            default => null,
        };
    }

    /**
     * Whether the token is this one character of code. A piece of a string
     * that reads `(` has a token id of its own.
     */
    private static function is(\PhpToken $token, string $character): bool
    {
        return $token->id < 256 && $character === $token->text;
    }

    /**
     * @param list<int> $kinds
     */
    private static function isOneOf(\PhpToken $token, array $kinds): bool
    {
        return \in_array($token->id, $kinds, true);
    }
}
