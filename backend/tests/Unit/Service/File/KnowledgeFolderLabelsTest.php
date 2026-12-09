<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Repository\AgentRepository;
use App\Repository\PromptRepository;
use App\Repository\WidgetRepository;
use App\Service\File\KnowledgeFolderLabels;
use PHPUnit\Framework\TestCase;

/**
 * A knowledge folder shows its owner's name, never a machine key (UX polish
 * plan, D13). One case per owner kind, plus the owner that is gone.
 */
final class KnowledgeFolderLabelsTest extends TestCase
{
    public function testAFolderAPersonNamedIsItsOwnLabel(): void
    {
        $labels = $this->labels()->forOwner(7, ['Contracts', '0', 'DEFAULT']);

        self::assertSame('Contracts', $labels['Contracts']);
        self::assertSame('0', $labels['0']);
        self::assertSame('DEFAULT', $labels['DEFAULT']);
    }

    public function testAnAgentsFolderTakesTheAgentsName(): void
    {
        $agents = $this->createMock(AgentRepository::class);
        $agents->expects(self::once())->method('findNamesBySlugs')
            ->with(7, ['offer-writer'])->willReturn(['offer-writer' => 'Offer writer']);

        $labels = $this->labels(agents: $agents)->forOwner(7, ['TASKPROMPT:agent:offer-writer']);

        self::assertSame('Offer writer', $labels['TASKPROMPT:agent:offer-writer']);
    }

    public function testATopicFolderTakesTheNameOfTheWidgetThatAnswersWithIt(): void
    {
        $widgets = $this->createMock(WidgetRepository::class);
        $widgets->expects(self::once())->method('findNamesByTaskPromptTopics')
            ->with(7, ['w_3f9a1c2b7d4e5f'])->willReturn(['w_3f9a1c2b7d4e5f' => 'Support widget']);
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('findShortDescriptionsByTopics')->willReturn(['w_3f9a1c2b7d4e5f' => 'Answers on the support page']);

        $labels = $this->labels(widgets: $widgets, prompts: $prompts)->forOwner(7, ['TASKPROMPT:w_3f9a1c2b7d4e5f']);

        self::assertSame('Support widget', $labels['TASKPROMPT:w_3f9a1c2b7d4e5f']);
    }

    public function testATopicFolderNoWidgetAnswersWithTakesTheTopicsDescription(): void
    {
        $prompts = $this->createMock(PromptRepository::class);
        $prompts->expects(self::once())->method('findShortDescriptionsByTopics')
            ->with(7, ['customer-support'])->willReturn(['customer-support' => 'Customer questions']);

        $labels = $this->labels(prompts: $prompts)->forOwner(7, ['TASKPROMPT:customer-support']);

        self::assertSame('Customer questions', $labels['TASKPROMPT:customer-support']);
    }

    public function testAWidgetsCrawledPagesTakeTheWidgetsName(): void
    {
        $widgets = $this->createMock(WidgetRepository::class);
        $widgets->method('findNamesByTaskPromptTopics')->willReturn([]);
        $widgets->expects(self::once())->method('findNamesByWidgetIds')
            ->with(7, ['wdg_ab12'])->willReturn(['wdg_ab12' => 'Support widget']);

        $labels = $this->labels(widgets: $widgets)->forOwner(7, ['WIDGET:wdg_ab12']);

        self::assertSame('Support widget', $labels['WIDGET:wdg_ab12']);
    }

    public function testAMachineKeyWhoseOwnerIsGoneHasNoLabel(): void
    {
        $labels = $this->labels()->forOwner(7, ['TASKPROMPT:agent:gone', 'TASKPROMPT:deleted-topic', 'WIDGET:wdg_gone']);

        self::assertSame(
            ['TASKPROMPT:agent:gone' => null, 'TASKPROMPT:deleted-topic' => null, 'WIDGET:wdg_gone' => null],
            $labels,
        );
    }

    public function testEachKindIsLookedUpOnceForTheWholePage(): void
    {
        $agents = $this->createMock(AgentRepository::class);
        $agents->expects(self::once())->method('findNamesBySlugs')->with(7, ['a', 'b'])->willReturn([]);
        $widgets = $this->createMock(WidgetRepository::class);
        $widgets->expects(self::once())->method('findNamesByTaskPromptTopics')->with(7, ['t1', 't2'])->willReturn([]);
        $widgets->expects(self::once())->method('findNamesByWidgetIds')->with(7, ['wdg_1'])->willReturn([]);
        $prompts = $this->createMock(PromptRepository::class);
        $prompts->expects(self::once())->method('findShortDescriptionsByTopics')->with(7, ['t1', 't2'])->willReturn([]);

        $this->labels($agents, $widgets, $prompts)->forOwner(7, [
            'TASKPROMPT:agent:a', 'TASKPROMPT:t1', 'TASKPROMPT:agent:b', 'TASKPROMPT:t2', 'TASKPROMPT:t1', 'WIDGET:wdg_1', 'Notes',
        ]);
    }

    private function labels(
        ?AgentRepository $agents = null,
        ?WidgetRepository $widgets = null,
        ?PromptRepository $prompts = null,
    ): KnowledgeFolderLabels {
        return new KnowledgeFolderLabels(
            $agents ?? $this->createStub(AgentRepository::class),
            $widgets ?? $this->createStub(WidgetRepository::class),
            $prompts ?? $this->createStub(PromptRepository::class),
        );
    }
}
