<?php

declare(strict_types=1);

namespace App\Tests\Unit\Monolog;

use App\Monolog\CalendarFeedAddressMask;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/** The secret of a calendar subscription address reaches no log line, whatever wrote it. */
final class CalendarFeedAddressMaskTest extends TestCase
{
    private const TOKEN = 'aB3-dE6_gH9jK2mN5pQ8sT1vW4yZ7aB0cD3eF6gH9jK';

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('lines')]
    public function testTheSecretIsNotWritten(string $message, array $context): void
    {
        $record = (new CalendarFeedAddressMask())(new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, $message, $context));

        $line = new LineFormatter();
        $line->includeStacktraces();
        foreach ([new JsonFormatter(), $line] as $formatter) {
            self::assertStringNotContainsString(self::TOKEN, $formatter->format($record));
        }
        self::assertStringContainsString('***', (new JsonFormatter())->format($record));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function lines(): iterable
    {
        $url = 'https://web.example.com/api/v1/projects/feed/'.self::TOKEN.'.ics';
        yield 'the route the framework matched' => ['Matched route "{route}".', [
            'route' => 'api_projects_feed_read',
            'route_parameters' => ['_route' => 'api_projects_feed_read', 'token' => self::TOKEN],
            'request_uri' => $url,
            'method' => 'GET',
        ]];
        $refused = new MethodNotAllowedHttpException(['GET'], 'No route found for "PROPFIND '.$url.'"');
        yield 'a method the route does not take' => ['Uncaught PHP Exception: "'.$refused->getMessage().'"', ['exception' => $refused]];
        yield 'the cause of another error' => ['Failed', ['exception' => new \LogicException('Failed', previous: $refused)]];
        yield 'an encoded address in a deeper value' => ['Read', ['request' => ['url' => rawurlencode($url)]]];
        yield 'an address inside JSON' => [json_encode(['url' => $url], \JSON_THROW_ON_ERROR), []];
        yield 'a path written another way' => ['GET /api/v1/projects/%66eed/'.self::TOKEN.'.ics', ['uri' => '/api/v1/%70rojects/feed/'.self::TOKEN.'%2Eics']];
        yield 'a path behind the token' => ['GET /api/v1/projects/feed/'.self::TOKEN.'/x', []];
    }

    public function testOtherLinesAndErrorsStayAsTheyAre(): void
    {
        $error = new \RuntimeException('The feedback could not be saved');
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Feed /api/v1/feedback/7 failed', ['exception' => $error, 'id' => 7]);

        $written = (new CalendarFeedAddressMask())($record);

        self::assertSame($record->message, $written->message);
        self::assertSame(['exception' => $error, 'id' => 7], $written->context);
    }
}
