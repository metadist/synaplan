<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\ProjectItem;
use App\Service\Project\Board\ProjectNotes;
use App\Service\Project\ProjectTurnContext;
use PHPUnit\Framework\TestCase;

/** The notes of a project chat are fitted to the model that answers, at the first call and at every unit. */
final class ProjectTurnContextTest extends TestCase
{
    public function testTheOptionsOfATurnCarryAsManyNotesAsTheModelHolds(): void
    {
        $context = $this->context(1000);

        $large = ProjectTurnContext::fitted([ProjectTurnContext::CONTEXT_OPTION => $context], 1_000_000);
        self::assertStringContainsString('"Note 1 ', $large['project_overview']);
        self::assertStringStartsWith('[project]', $large['project_overview']);
        self::assertStringEndsWith('[board]', $large['project_overview']);

        $small = ProjectTurnContext::fitted([ProjectTurnContext::CONTEXT_OPTION => $context], 16_000);
        self::assertStringContainsString('"Note 1000 ', $small['project_overview']);
        self::assertStringNotContainsString('"Note 1 ', $small['project_overview']);
        self::assertSame($small['project_overview'], $context->within(16_000)->overview, 'a unit reads what the first call read');

        self::assertSame($context->within(ProjectNotes::FALLBACK_WINDOW)->overview, $context->within(null)->overview, 'a model without a known size gets a careful share');
    }

    public function testAContextFittedToAModelKeepsWhetherTheProjectHasABoard(): void
    {
        $context = new ProjectTurnContext('grp', 'Garden', null, '[project]', $this->context(3)->notes, '[board]', 5, true);

        self::assertTrue($context->within(16_000)->boardOn);
        self::assertFalse($this->context(3)->within(16_000)->boardOn);
    }

    public function testATurnOutsideAProjectKeepsItsOptions(): void
    {
        self::assertSame(['a' => 1], ProjectTurnContext::fitted(['a' => 1], 128_000));
        $plain = new ProjectTurnContext('grp', 'Garden', null, '[project]');
        self::assertSame('[project]', $plain->within(8_000)->overview);
    }

    private function context(int $notes): ProjectTurnContext
    {
        $items = [];
        for ($i = $notes; $i >= 1; --$i) {
            $items[] = new ProjectItem('n-'.$i, 5, ProjectItem::KIND_NOTE, ProjectItem::STATE_OPEN, 'Note '.$i.' '.str_repeat('word ', 20), 'manual', 7);
        }

        return new ProjectTurnContext('grp', 'Garden', null, '[project]', ProjectNotes::of('Intro', $items), '[board]');
    }
}
