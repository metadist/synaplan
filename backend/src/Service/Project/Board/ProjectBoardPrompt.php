<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\ProjectOverviewBlock;

/**
 * What the extraction is shown of one turn: the project's name and time,
 * the items it may refer to by number, the person's message and the
 * assistant's answer. Message and answer are data inside their frames;
 * neither can close its own frame.
 */
final class ProjectBoardPrompt
{
    /** How many items the extraction may refer to (`00` §0 #108). */
    public const ITEMS = 40;

    public const MESSAGE_CHARS = 6000;
    public const ANSWER_CHARS = 3000;

    private function __construct()
    {
    }

    /**
     * @param list<ProjectItem> $listed number 1 first
     */
    public static function build(string $projectName, \DateTimeImmutable $now, \DateTimeZone $zone, array $listed, string $message, string $answer): string
    {
        $local = $now->setTimezone($zone);
        $lines = [];
        foreach ($listed as $index => $item) {
            $lines[] = self::line($index + 1, $item, $zone);
        }

        return 'Project: "'.ProjectOverviewBlock::name($projectName)."\"\n"
            .'Today: '.$local->format('l, Y-m-d').', '.$local->format('H:i').' ('.$zone->getName().")\n\n"
            ."Items on the board:\n<items>\n".([] === $lines ? '(none yet)' : implode("\n", $lines))."\n</items>\n\n"
            ."What the person wrote:\n<message>\n".self::cut($message, self::MESSAGE_CHARS)."\n</message>\n\n"
            ."What the assistant answered (context only):\n<answer>\n".self::cut($answer, self::ANSWER_CHARS)."\n</answer>";
    }

    private static function line(int $number, ProjectItem $item, \DateTimeZone $zone): string
    {
        $parts = ['#'.$number, $item->getKind(), ProjectItem::STATE_PROPOSED === $item->getState() ? 'proposed, not confirmed' : $item->getState(), '"'.self::value($item->getTitle()).'"'];
        $at = $item->getStartAt() ?? $item->getEndAt();
        if (null !== $at) {
            $parts[] = $item->isAllDay() ? $at->format('Y-m-d') : $at->setTimezone($zone)->format('Y-m-d H:i');
        }
        if (null !== $item->getAmount()) {
            $parts[] = $item->getAmount().($item->isEstimated() ? ' (estimate)' : '');
        }
        if (null !== $item->getContact()) {
            $parts[] = 'with '.self::value($item->getContact());
        }

        return implode(' · ', $parts);
    }

    private static function cut(string $text, int $max): string
    {
        $text = self::clean($text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    /**
     * Text inside a frame. It keeps its words and cannot close the frame
     * or open another: the angle brackets become marks no frame is made of.
     */
    private static function clean(string $text): string
    {
        return trim(strtr($text, ['<' => '‹', '>' => '›']));
    }

    /** One value of an item's line: one line, and it cannot end its own quotation marks. */
    private static function value(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', strtr(self::clean($text), ['"' => "'"]));
    }
}
