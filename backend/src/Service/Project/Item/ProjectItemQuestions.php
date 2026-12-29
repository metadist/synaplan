<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;

/**
 * The changes calendar files ask for on one date (`03` §21). The one with
 * the latest version is the question the person sees. The others wait
 * behind it, so no file can push another one's question away: after a no
 * the next one is asked, and a yes answers those with an earlier version
 * too.
 *
 * @phpstan-import-type Question from ProjectItem
 */
final class ProjectItemQuestions
{
    private function __construct()
    {
    }

    /**
     * The version of the event that asks; empty for a question from before it was kept.
     *
     * @param Question $question
     */
    public static function versionOf(array $question): string
    {
        return $question['event']['version'] ?? '';
    }

    /**
     * @return list<Question> those of calendar files, the one that is shown first
     */
    public static function of(ProjectItem $item): array
    {
        $shown = $item->getProposedChange();
        if (null === $shown || 0 !== $shown['messageId']) {
            return [];
        }
        $behind = $shown['behind'] ?? [];
        unset($shown['behind']);

        return [$shown, ...$behind];
    }

    /** @param list<Question> $questions */
    public static function put(ProjectItem $item, array $questions): void
    {
        usort($questions, static fn (array $a, array $b): int => strcmp(self::versionOf($b), self::versionOf($a)));
        $shown = array_shift($questions);
        $item->setProposedChange(null === $shown || [] === $questions ? $shown : [...$shown, 'behind' => $questions]);
    }

    /** After a no: the next question, or none. */
    public static function next(ProjectItem $item): void
    {
        self::put($item, \array_slice(self::of($item), 1));
    }
}
