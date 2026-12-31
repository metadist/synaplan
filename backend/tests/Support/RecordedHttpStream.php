<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Stands in for PHP's own `http://` and `https://` streams, which
 * `file_get_contents()` and libraries open without the HTTP client. Every
 * address is written down and answered with the same bytes.
 */
final class RecordedHttpStream
{
    /** @var list<string> */
    public static array $requested = [];

    /** @var resource|null */
    public $context;

    private static string $answer = '';

    private int $position = 0;

    public static function start(string $answer): void
    {
        self::$requested = [];
        self::$answer = $answer;
        foreach (['http', 'https'] as $scheme) {
            stream_wrapper_unregister($scheme);
            stream_wrapper_register($scheme, self::class, \STREAM_IS_URL);
        }
    }

    public static function stop(): void
    {
        stream_wrapper_restore('http');
        stream_wrapper_restore('https');
    }

    public function stream_open(string $path): bool
    {
        self::$requested[] = $path;

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr(self::$answer, $this->position, $count);
        $this->position += \strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= \strlen(self::$answer);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => \strlen(self::$answer)];
    }
}
