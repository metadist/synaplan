<?php

declare(strict_types=1);

namespace App\Tests\Trait;

use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * Does something in the moment right before a statement is sent: somebody
 * else writes from a second connection, or the statement fails.
 */
trait InterceptsSqlTrait
{
    /**
     * The first such statement fails with "refused"; the same one works when it is sent again.
     *
     * @param (\Closure(array<int, mixed>): bool)|null $which gets the statement's parameters
     */
    private function refuseSqlOnce(string $pattern, ?\Closure $which = null): void
    {
        $refused = false;
        $this->beforeSql($pattern, static function (array $parameters) use ($which, &$refused): bool {
            if ($refused || (null !== $which && !$which($parameters))) {
                return $refused;
            }
            $refused = true;
            throw new \RuntimeException('refused');
        });
    }

    /**
     * @param string                            $pattern regular expression for the statement
     * @param \Closure(array<int, mixed>): bool $before  gets the statement's parameters; asked at every such statement until it returns true
     */
    private function beforeSql(string $pattern, \Closure $before): void
    {
        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class($pattern, $before) extends AbstractHandler {
            private bool $done = false;
            private bool $asking = false;

            public function __construct(
                private readonly string $pattern,
                private readonly \Closure $before,
            ) {
                parent::__construct(Level::Debug);
            }

            public function handle(LogRecord $record): bool
            {
                $sql = $record->context['sql'] ?? null;
                if (!$this->done && !$this->asking && \is_string($sql) && 1 === preg_match($this->pattern, $sql)) {
                    $parameters = $record->context['params'] ?? [];
                    // What $before does itself is no reason to ask it again.
                    $this->asking = true;
                    try {
                        $this->done = ($this->before)(\is_array($parameters) ? $parameters : []);
                    } finally {
                        $this->asking = false;
                    }
                }

                return false;
            }
        });
    }
}
