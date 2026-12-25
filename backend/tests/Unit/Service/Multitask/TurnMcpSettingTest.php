<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Service\Multitask\TurnMcpSetting;
use App\Service\Runtime\RuntimeProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One answer to "may this turn use MCP, and which servers" (#4135): the
 * agent's tool settings for a turn that carries its profile, the switches of
 * the prompt for every other turn.
 */
final class TurnMcpSettingTest extends TestCase
{
    public function testAnAgentWithMcpServersAllowsThemWhateverThePromptSays(): void
    {
        $setting = TurnMcpSetting::of([], self::profile(['tool_mcp' => true, 'mcp_servers' => [5, 7]]));

        self::assertTrue($setting->allowed);
        self::assertSame([5, 7], $setting->servers);
        self::assertTrue($setting->allowsServer(5));
        self::assertFalse($setting->allowsServer(6), 'A server the agent does not name was allowed.');
    }

    public function testTheAgentsListBeatsTheListOfThePrompt(): void
    {
        $setting = TurnMcpSetting::of(['tool_mcp' => true, 'mcp_servers' => '6'], self::profile(['tool_mcp' => true, 'mcp_servers' => [5]]));

        self::assertSame([5], $setting->servers);
    }

    public function testAProfileThatTurnsMcpOffBeatsAPromptThatHasItOn(): void
    {
        $setting = TurnMcpSetting::of(['tool_mcp' => true], self::profile(['tool_mcp' => false]));

        self::assertFalse($setting->allowed);
        self::assertFalse($setting->allowsServer(5));
    }

    public function testAProfileWithoutTheFlagLeavesThePromptToDecide(): void
    {
        $profile = self::profile(['tool_files' => true, 'tool_internet' => true]);

        self::assertFalse(TurnMcpSetting::readsProfile($profile));
        self::assertTrue(TurnMcpSetting::of(['tool_mcp' => true], $profile)->allowed);
        self::assertFalse(TurnMcpSetting::of([], $profile)->allowed);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, list<int>|null}>
     */
    public static function promptSwitches(): iterable
    {
        yield 'no switch' => [[], false, null];
        yield 'on, as the prompt service hands it over' => [['tool_mcp' => true], true, null];
        yield 'on, as a stored row' => [['tool_mcp' => '1'], true, null];
        yield 'off' => [['tool_mcp' => false], false, null];
        yield 'off, as a stored row' => [['tool_mcp' => '0'], false, null];
        yield 'a value that is no flag' => [['tool_mcp' => ['yes']], false, null];
        yield 'two servers' => [['tool_mcp' => true, 'mcp_servers' => '55, 56'], true, [55, 56]];
        yield 'a blank list allows every server' => [['tool_mcp' => true, 'mcp_servers' => '  '], true, null];
        yield 'a list without an id restricts nothing, as before' => [['tool_mcp' => true, 'mcp_servers' => 'abc'], true, null];
        yield 'servers without the switch' => [['mcp_servers' => '55'], false, null];
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<int>|null       $servers
     */
    #[DataProvider('promptSwitches')]
    public function testATurnWithoutAProfileReadsThePrompt(array $metadata, bool $allowed, ?array $servers): void
    {
        $setting = TurnMcpSetting::of($metadata, null);

        self::assertSame($allowed, $setting->allowed);
        self::assertSame($servers, $setting->servers);
    }

    public function testAnEmptyListOfAnAgentAllowsNoServer(): void
    {
        $setting = TurnMcpSetting::of([], self::profile(['tool_mcp' => true, 'mcp_servers' => []]));

        self::assertTrue($setting->allowed);
        self::assertFalse($setting->allowsServer(5));
    }

    /** The planner reads the profile of the turn's options before the one of its classification. */
    public function testTheProfileOfTheOptionsComesBeforeTheOneOfTheClassification(): void
    {
        $never = static fn (): array => self::fail('The prompt must not be loaded when a profile decides.');
        $ofTheOptions = self::profile(['tool_mcp' => true, 'mcp_servers' => [5]]);

        $optionsOnly = TurnMcpSetting::forTurn(['topic' => 'general'], $never, $ofTheOptions);
        $both = TurnMcpSetting::forTurn(['topic' => 'general', 'runtime_profile' => self::profile(['tool_mcp' => true, 'mcp_servers' => [9]])], $never, $ofTheOptions);

        self::assertTrue($optionsOnly->allowsServer(5));
        self::assertFalse($optionsOnly->allowsServer(9));
        self::assertTrue($both->allowsServer(5));
        self::assertFalse($both->allowsServer(9));
    }

    public function testThePromptIsNotLoadedWhenTheProfileDecides(): void
    {
        $loaded = false;
        $setting = TurnMcpSetting::forTurn(
            ['topic' => 'general', 'runtime_profile' => self::profile(['tool_mcp' => true, 'mcp_servers' => [5]])],
            static function () use (&$loaded): array {
                $loaded = true;

                return [];
            },
        );

        self::assertTrue($setting->allowsServer(5));
        self::assertFalse($loaded);
    }

    public function testATurnWithoutAProfileLoadsThePromptOfItsTopic(): void
    {
        $setting = TurnMcpSetting::forTurn(['topic' => 'general'], static fn (string $topic): array => 'general' === $topic ? ['tool_mcp' => true] : []);

        self::assertTrue($setting->allowsServer(5));
        self::assertFalse(TurnMcpSetting::forTurn(['topic' => ''], static fn (): array => ['tool_mcp' => true])->allowed, 'A turn without a topic has no prompt to allow it.');
        self::assertFalse(TurnMcpSetting::forTurn([], static fn (): array => ['tool_mcp' => true])->allowed);
    }

    /** @param array<string, mixed> $toolFlags */
    private static function profile(array $toolFlags): RuntimeProfile
    {
        return new RuntimeProfile(null, 'general', null, [], [], $toolFlags, null, null, []);
    }
}
