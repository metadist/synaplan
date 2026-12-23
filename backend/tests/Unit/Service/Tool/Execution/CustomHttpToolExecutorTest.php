<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Execution;

use App\Entity\CustomTool;
use App\Repository\CustomToolRepository;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\Custom\InvalidToolTemplateException;
use App\Service\Tool\Execution\CustomHttpToolExecutor;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\ToolSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TimeoutException;

final class CustomHttpToolExecutorTest extends TestCase
{
    use ToolExecutionExamples;

    public function testTheOpenAiChannelNeverReachesThisExecutor(): void
    {
        $executor = new CustomHttpToolExecutor(new NullLogger());

        self::assertFalse($executor->supports($this->descriptor(ToolSource::Builtin, 'web_search')));
        self::assertTrue($executor->supports($this->descriptor(ToolSource::Custom, 'create_ticket')));
    }

    public function testGatewaySaysTheToolIsUnavailableWhenTheRowIsMissing(): void
    {
        $executor = new CustomHttpToolExecutor(
            new NullLogger(),
            $this->createStub(CustomToolRepository::class),
            $this->createStub(HttpToolExecutor::class),
        );
        $result = $executor->execute(
            $this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]),
            $this->invocation(ToolChannel::MESSAGES, 'create_ticket'),
        );

        self::assertSame('This custom tool is not available.', $result->text);
    }

    public function testResumeNamesTheMissingCustomTool(): void
    {
        $executor = new CustomHttpToolExecutor(new NullLogger(), $this->createStub(CustomToolRepository::class), $this->createStub(HttpToolExecutor::class));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]),
            $this->invocation(ToolChannel::RESUME, 'create_ticket'),
        );

        self::assertSame('Custom tool create_ticket is no longer available', $result->text);
        self::assertTrue($result->details['missing']);
    }

    public function testASavedTaskKeepsTheRegistrySentence(): void
    {
        $executor = new CustomHttpToolExecutor(new NullLogger(), $this->createStub(CustomToolRepository::class), $this->createStub(HttpToolExecutor::class));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]),
            $this->invocation(ToolChannel::SAVED_TASK, 'create_ticket'),
        );

        self::assertSame('Tool "create_ticket" is not registered', $result->text);
    }

    public function testSuccessCarriesTheCustomReference(): void
    {
        $row = $this->createStub(CustomTool::class);
        $row->method('getId')->willReturn(9);
        $row->method('isEnabled')->willReturn(true);
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('find')->willReturn($row);
        $http = $this->createMock(HttpToolExecutor::class);
        $http->expects(self::once())->method('execute')->willReturn([
            'status' => 201,
            'summary' => 'Ticket SYN-1 created',
            'fields' => ['id' => 'SYN-1'],
            'truncated' => false,
            'body' => '',
        ]);
        $executor = new CustomHttpToolExecutor(new NullLogger(), $tools, $http);
        $result = $executor->execute(
            $this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]),
            $this->invocation(ToolChannel::SAVED_TASK, 'create_ticket'),
        );

        self::assertFalse($result->isError);
        self::assertSame('Ticket SYN-1 created', $result->text);
        self::assertSame('custom:9:201', $result->details['ref']);
    }

    #[DataProvider('errorAnswers')]
    public function testAnErrorStatusIsAFailureAndNeverCarriesTheMappedSummary(string $channel, int $status): void
    {
        $row = $this->createStub(CustomTool::class);
        $row->method('getId')->willReturn(9);
        $row->method('isEnabled')->willReturn(true);
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('find')->willReturn($row);
        $http = $this->createStub(HttpToolExecutor::class);
        $http->method('execute')->willReturn([
            'status' => $status,
            'summary' => 'Ticket created',
            'fields' => ['error' => 'unknown project'],
            'truncated' => false,
            'body' => '',
        ]);
        $result = (new CustomHttpToolExecutor(new NullLogger(), $tools, $http))->execute(
            $this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]),
            $this->invocation($channel, 'create_ticket'),
        );

        self::assertTrue($result->isError);
        self::assertSame('The other system did not accept the request', $result->text);
        self::assertSame([CustomHttpToolExecutor::DETAIL_NOT_ACCEPTED => true, 'fields' => ['error' => 'unknown project'], 'status' => $status], $result->details);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function errorAnswers(): iterable
    {
        foreach ([ToolChannel::SAVED_TASK, ToolChannel::RESUME, ToolChannel::CHAT, ToolChannel::HUB] as $channel) {
            foreach ([400, 404, 500] as $status) {
                yield $channel.' '.$status => [$channel, $status];
            }
        }
    }

    /**
     * A person gets one plain sentence. A model or a client also gets the
     * answer the summary quotes, so the next call can be corrected.
     */
    #[DataProvider('quotedAnswers')]
    public function testOnlyAModelOrAClientReadsTheQuotedAnswer(string $channel, string $template, string $summary, string $expected): void
    {
        $row = $this->createStub(CustomTool::class);
        $row->method('getSpec')->willReturn(['response' => ['summary' => $template]]);
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('find')->willReturn($row);
        $http = $this->createStub(HttpToolExecutor::class);
        $http->method('execute')->willReturn(['status' => 422, 'summary' => $summary, 'fields' => [], 'truncated' => false, 'body' => '']);

        $result = (new CustomHttpToolExecutor(new NullLogger(), $tools, $http))->execute(
            $this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]),
            $this->invocation($channel, 'create_ticket'),
        );

        self::assertTrue($result->isError);
        self::assertSame($expected, $result->text);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function quotedAnswers(): iterable
    {
        $plain = 'The other system did not accept the request';
        $quoted = $plain.'. Its answer: due_date is required';
        $template = '{{response.message}}';

        yield 'chat' => [ToolChannel::CHAT, $template, 'due_date is required', $quoted];
        yield 'hub' => [ToolChannel::HUB, $template, 'due_date is required', $quoted];
        yield 'saved task' => [ToolChannel::SAVED_TASK, $template, 'due_date is required', $plain];
        yield 'after an approval' => [ToolChannel::RESUME, $template, 'due_date is required', $plain];
        yield 'fixed success text' => [ToolChannel::CHAT, 'Ticket created', 'Ticket created', $plain];
        yield 'empty answer' => [ToolChannel::CHAT, $template, '', $plain];
    }

    public function testAServiceThatDidNotAnswerInTimeIsMarkedAsATimeout(): void
    {
        $row = $this->createStub(CustomTool::class);
        $row->method('getId')->willReturn(9);
        $row->method('isEnabled')->willReturn(true);
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('find')->willReturn($row);
        $http = $this->createStub(HttpToolExecutor::class);
        $http->method('execute')->willReturnOnConsecutiveCalls(
            self::throwException(new InvalidToolTemplateException('The service did not answer: Idle timeout reached', 0, new TimeoutException('Idle timeout reached'))),
            self::throwException(new InvalidToolTemplateException('This URL is not allowed')),
        );
        $executor = new CustomHttpToolExecutor(new NullLogger(), $tools, $http);

        $slow = $executor->execute($this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]), $this->invocation(ToolChannel::HUB, 'create_ticket'));
        $refused = $executor->execute($this->descriptor(ToolSource::Custom, 'create_ticket', ['toolId' => 9]), $this->invocation(ToolChannel::HUB, 'create_ticket'));

        self::assertSame([true, ['timedOut' => true]], [$slow->isError, $slow->details]);
        self::assertSame([true, []], [$refused->isError, $refused->details]);
    }
}
