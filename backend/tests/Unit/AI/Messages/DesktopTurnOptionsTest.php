<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\DesktopTurnOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class DesktopTurnOptionsTest extends TestCase
{
    public function testMissingHeadersAreEmpty(): void
    {
        $opts = DesktopTurnOptions::fromRequest(Request::create('/v1/messages', 'POST'));
        $this->assertTrue($opts->isEmpty());
        $this->assertNull($opts->agentId);
        $this->assertNull($opts->ragGroupKey);
    }

    public function testReadsValidHeadersAndIgnoresJunk(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set('x-synaplan-agent-id', '12');
        $request->headers->set('x-synaplan-rag-group-key', 'DESKTOP:personal');
        $request->headers->set('x-synaplan-unknown', 'nope');

        $opts = DesktopTurnOptions::fromRequest($request);
        $this->assertSame(12, $opts->agentId);
        $this->assertSame('DESKTOP:personal', $opts->ragGroupKey);
        $this->assertFalse($opts->isEmpty());
    }

    public function testMemoriesStayUnlessTheClientDeclinesThem(): void
    {
        $this->assertFalse(DesktopTurnOptions::fromRequest(Request::create('/v1/messages', 'POST'))->memoriesOff);
        $this->assertFalse(DesktopTurnOptions::none()->memoriesOff);
    }

    #[DataProvider('memoriesHeaderValues')]
    public function testOnlyOffDeclinesMemories(string $value, bool $expected): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set(DesktopTurnOptions::HEADER_MEMORIES, $value);

        $this->assertSame($expected, DesktopTurnOptions::fromRequest($request)->memoriesOff);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function memoriesHeaderValues(): iterable
    {
        yield 'off' => ['off', true];
        yield 'any case' => ['OFF', true];
        yield 'with spaces' => ['  Off ', true];
        yield 'on asks for nothing' => ['on', false];
        yield 'empty' => ['', false];
        yield 'a word that contains it' => ['offline', false];
        yield 'zero' => ['0', false];
    }

    public function testDecliningMemoriesPinsNothing(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set('x-synaplan-memories', 'off');

        $opts = DesktopTurnOptions::fromRequest($request);

        $this->assertTrue($opts->memoriesOff);
        $this->assertTrue($opts->isEmpty(), 'asking for less must not count as a desktop pin');
    }

    public function testAClientThatSaysNothingGetsNoActivityEvents(): void
    {
        $this->assertFalse(DesktopTurnOptions::fromRequest(Request::create('/v1/messages', 'POST'))->activity);
        $this->assertFalse(DesktopTurnOptions::none()->activity);
    }

    #[DataProvider('activityHeaderValues')]
    public function testOnlyOnAsksForActivityEvents(string $value, bool $expected): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set(DesktopTurnOptions::HEADER_ACTIVITY, $value);

        $this->assertSame($expected, DesktopTurnOptions::fromRequest($request)->activity);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function activityHeaderValues(): iterable
    {
        yield 'on' => ['on', true];
        yield 'any case' => ['ON', true];
        yield 'with spaces' => ['  On ', true];
        yield 'off' => ['off', false];
        yield 'empty' => ['', false];
        yield 'another word for yes' => ['true', false];
        yield 'one' => ['1', false];
        yield 'a word that contains it' => ['only', false];
    }

    public function testAskingForActivityEventsPinsNothing(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set('x-synaplan-activity', 'on');

        $opts = DesktopTurnOptions::fromRequest($request);

        $this->assertTrue($opts->activity);
        $this->assertTrue($opts->isEmpty(), 'what the stream says must not count as a desktop pin');
        $this->assertFalse($opts->memoriesOff);
    }

    public function testInvalidAgentIdIsIgnored(): void
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set('x-synaplan-agent-id', 'abc');
        $request->headers->set('x-synaplan-rag-group-key', '  ');

        $opts = DesktopTurnOptions::fromRequest($request);
        $this->assertTrue($opts->isEmpty());
    }
}
