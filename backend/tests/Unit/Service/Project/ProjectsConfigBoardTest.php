<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Repository\ConfigRepository;
use App\Service\Project\ProjectsAudience;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;

final class ProjectsConfigBoardTest extends TestCase
{
    public function testTheBoardShipsOff(): void
    {
        self::assertFalse($this->config(['ENABLED' => '1'])->isBoardEnabled());
    }

    public function testTheBoardNeedsProjects(): void
    {
        self::assertFalse($this->config(['ENABLED' => '0', 'BOARD_ENABLED' => '1'])->isBoardEnabled());
        self::assertFalse($this->config([], '0', '1')->isBoardEnabled());
    }

    public function testTheStoredSwitchOrTheEnvironmentTurnsItOn(): void
    {
        self::assertTrue($this->config(['ENABLED' => '1', 'BOARD_ENABLED' => '1'])->isBoardEnabled());
        self::assertTrue($this->config(['ENABLED' => '1'], '', 'true')->isBoardEnabled());
        self::assertFalse($this->config(['ENABLED' => '1', 'BOARD_ENABLED' => '1'], '', 'off')->isBoardEnabled());
    }

    public function testTheBoardCanBeOnForAdminsOnly(): void
    {
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'admins'])->boardAudience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => '1'], '', 'admins')->boardAudience(), 'the variable wins over the stored row');
        self::assertSame(ProjectsAudience::Everyone, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'admins'], '', '1')->boardAudience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'admins'], '', '0')->boardAudience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'admins'], '', 'staff')->boardAudience(), 'an unreadable variable pins nothing');
        self::assertTrue($this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'admins'])->isBoardEnabled());
    }

    public function testTheBoardNeverReachesFurtherThanProjects(): void
    {
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'admins', 'BOARD_ENABLED' => '1'])->boardAudience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'admins', 'BOARD_ENABLED' => 'admins'])->boardAudience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => '0', 'BOARD_ENABLED' => 'admins'])->boardAudience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => 'admins'])->boardAudience());
    }

    public function testTheBoardCanBeOnForPaidPlans(): void
    {
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'paid'])->boardAudience());
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'admins'], '', 'paid')->boardAudience(), 'the variable wins over the stored row');
        self::assertTrue($this->config(['ENABLED' => '1', 'BOARD_ENABLED' => 'paid'])->isBoardEnabled());
    }

    public function testTheBoardIsForPaidPlansAtMostWhileProjectsAre(): void
    {
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => 'paid', 'BOARD_ENABLED' => '1'])->boardAudience());
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => 'paid', 'BOARD_ENABLED' => 'paid'])->boardAudience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'paid', 'BOARD_ENABLED' => 'admins'])->boardAudience());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'admins', 'BOARD_ENABLED' => 'paid'])->boardAudience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => 'paid'])->boardAudience());
        self::assertSame(ProjectsAudience::Off, $this->config(['ENABLED' => '0', 'BOARD_ENABLED' => 'paid'])->boardAudience());
    }

    public function testAProjectHoldsAnyNumberOfItemsAndFilesUnlessTheOperatorSetsALimit(): void
    {
        self::assertNull($this->config([])->maxItems());
        self::assertNull($this->config(['MAX_ITEMS' => '-3'])->maxItems());
        self::assertSame(5, $this->config(['MAX_ITEMS' => '5'])->maxItems());
        self::assertSame(25000, $this->config(['MAX_ITEMS' => '25000'])->maxItems());

        self::assertNull($this->config([])->maxSources());
        self::assertNull($this->config(['MAX_SOURCES' => '0'])->maxSources());
        self::assertSame(200, $this->config(['MAX_SOURCES' => '200'])->maxSources());
        self::assertSame(25000, $this->config(['MAX_SOURCES' => '25000'])->maxSources());
    }

    public function testWhatAnAnswerIsToldOfTheBoardHasTwoLimits(): void
    {
        self::assertSame(40, $this->config([])->boardItemsInPrompt());
        self::assertSame(2000, $this->config([])->boardPromptMaxTokens());
        self::assertSame(12, $this->config(['BOARD_ITEMS_IN_PROMPT' => '12'])->boardItemsInPrompt());
        self::assertSame(800, $this->config(['BOARD_PROMPT_MAX_TOKENS' => '800'])->boardPromptMaxTokens());
        self::assertSame(40, $this->config(['BOARD_ITEMS_IN_PROMPT' => '0'])->boardItemsInPrompt());
        self::assertSame(2000, $this->config(['BOARD_PROMPT_MAX_TOKENS' => 'many'])->boardPromptMaxTokens());
    }

    public function testTheNotesOfAnAnswerHaveNoLimitUnlessTheOperatorSetsOne(): void
    {
        self::assertNull($this->config([])->notesPromptMaxTokens());
        self::assertNull($this->config(['NOTES_PROMPT_MAX_TOKENS' => '0'])->notesPromptMaxTokens());
        self::assertSame(800, $this->config(['NOTES_PROMPT_MAX_TOKENS' => '800'])->notesPromptMaxTokens());
    }

    /**
     * @param array<string, string> $stored
     */
    private function config(array $stored, string $env = '', string $boardEnv = ''): ProjectsConfig
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => $stored[$setting] ?? null);

        return new ProjectsConfig($repository, $env, $boardEnv);
    }
}
