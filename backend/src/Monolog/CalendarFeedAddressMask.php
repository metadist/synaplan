<?php

declare(strict_types=1);

namespace App\Monolog;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Keeps the secret of a calendar subscription address out of every log. The
 * framework writes the path of each request it matches, and of each one it
 * refuses, and here the path is the key.
 */
final readonly class CalendarFeedAddressMask implements ProcessorInterface
{
    private const MASK = '***';
    private const ADDRESS = '#(projects(?:/|\\\\/|%2F)feed(?:/|\\\\/|%2F))[^\s"\'<>?\\\\]+#i';
    /** The file name alone, whatever way the path before it is written. */
    private const FILE = '#(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?=(?:\.|%2E)ics)#i';
    private const ROUTE = 'api_projects_feed_read';
    /** Deep enough for what the framework logs; no log nests further by design. */
    private const DEPTH = 5;

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $record->context;
        if (self::ROUTE === ($context['route'] ?? null) && \is_array($context['route_parameters'] ?? null)) {
            $context['route_parameters']['token'] = self::MASK;
        }

        return $record->with(
            message: self::text($record->message),
            context: self::values($context, self::DEPTH),
            extra: self::values($record->extra, self::DEPTH),
        );
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private static function values(array $values, int $depth): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            \is_string($value) => self::text($value),
            \is_array($value) && $depth > 0 => self::values($value, $depth - 1),
            $value instanceof \Throwable => self::error($value),
            default => $value,
        }, $values);
    }

    /** An error cannot be changed: one that names an address is logged as another that does not. */
    private static function error(\Throwable $error): \Throwable
    {
        $named = false;
        $messages = [];
        for ($cause = $error; null !== $cause; $cause = $cause->getPrevious()) {
            $masked = self::text($cause->getMessage());
            $named = $named || $masked !== $cause->getMessage();
            $messages[] = $cause::class.': '.$masked;
        }
        if (!$named) {
            return $error;
        }
        $message = implode(', caused by ', $messages);

        return $error instanceof HttpExceptionInterface
            ? new HttpException($error->getStatusCode(), $message)
            : new \RuntimeException($message);
    }

    private static function text(string $text): string
    {
        // Every line of every log comes through here.
        if (false === stripos($text, 'feed') && false === stripos($text, 'ics')) {
            return $text;
        }

        return preg_replace([self::ADDRESS, self::FILE], ['$1'.self::MASK, self::MASK], $text) ?? self::MASK;
    }
}
