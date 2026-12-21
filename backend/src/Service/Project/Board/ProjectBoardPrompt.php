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

    private const DAYS_AHEAD = 14;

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
            .'Today: '.$local->format('l, Y-m-d').', '.$local->format('H:i').' ('.$zone->getName().")\n"
            .'The days after today: '.self::days($local)."\n\n"
            ."Items on the board:\n<items>\n".([] === $lines ? '(none yet)' : implode("\n", $lines))."\n</items>\n\n"
            ."What the person wrote:\n<message>\n".self::cut($message, self::MESSAGE_CHARS)."\n</message>\n\n"
            ."What the assistant answered (context only):\n<answer>\n".self::cut($answer, self::ANSWER_CHARS)."\n</answer>";
    }

    /**
     * The next two weeks with their weekdays. A model that works a weekday
     * out by itself lands on the wrong day now and then; one that reads it
     * off does not.
     */
    private static function days(\DateTimeImmutable $local): string
    {
        $days = [];
        for ($ahead = 1; $ahead <= self::DAYS_AHEAD; ++$ahead) {
            $days[] = $local->modify('+'.$ahead.' days')->format('l Y-m-d');
        }

        return implode(', ', $days);
    }

    private static function line(int $number, ProjectItem $item, \DateTimeZone $zone): string
    {
        return '#'.$number.' · '.ProjectBoardItemLine::of($item, $zone);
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
}
