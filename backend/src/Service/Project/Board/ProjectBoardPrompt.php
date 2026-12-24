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

    /** How many entries the person turned down the extraction is shown, the latest first. */
    public const TURNED_DOWN = 40;

    public const MESSAGE_CHARS = 6000;
    public const ANSWER_CHARS = 3000;

    private const DAYS_AHEAD = 14;

    /**
     * Stands under the list of what was turned down, and only there. An
     * exchange without that list is asked exactly as before, so what was
     * measured on the corpus holds for it.
     */
    private const AGAIN = 'For this exchange each item of your answer has one more field, "again". It is null, '
        .'or, when an item you add means the same thing as an entry of this list, in whatever words or language it is said, '
        .'the number of that entry, without the "T". Such an item is still an "add" with all its fields. '
        .'Do not leave it out yourself: the program decides whether it comes back. Something only related is not the same thing.';

    private const WROTE = 'What the person wrote:';

    /**
     * Stands over the message when the assistant asked the person back.
     * Without it a model now and then files the reply under the assistant's
     * answer, and the program then only proposes what the person said.
     */
    private const WROTE_AND_REPLIED = 'What the person wrote. Under their message stands what they replied when the assistant asked them back: '
        .'each reply is the person\'s own word, "from": "message", like the message itself. '
        .'As the quote take the words of their message that name the thing, copied as they stand:';

    private function __construct()
    {
    }

    /**
     * @param list<ProjectItem> $listed     number 1 first
     * @param list<ProjectItem> $turnedDown what the person did not want on the board, number T1 first
     * @param bool              $replied    the message holds what the person replied when the assistant asked them back
     */
    public static function build(string $projectName, \DateTimeImmutable $now, \DateTimeZone $zone, array $listed, string $message, string $answer, array $turnedDown = [], bool $replied = false): string
    {
        return 'Project: "'.ProjectOverviewBlock::name($projectName)."\"\n"
            .self::today($now, $zone)."\n\n"
            .self::board($listed, $turnedDown, $zone)
            .($replied ? self::WROTE_AND_REPLIED : self::WROTE)."\n<message>\n".self::cut($message, self::MESSAGE_CHARS)."\n</message>\n\n"
            ."What the assistant answered (context only):\n<answer>\n".self::cut($answer, self::ANSWER_CHARS)."\n</answer>";
    }

    /**
     * What the board holds and what the person turned down, each by number.
     *
     * @param list<ProjectItem> $listed     number 1 first
     * @param list<ProjectItem> $turnedDown number T1 first
     */
    public static function board(array $listed, array $turnedDown, \DateTimeZone $zone): string
    {
        $lines = [];
        foreach ($listed as $index => $item) {
            $lines[] = self::line($index + 1, $item, $zone);
        }
        $no = [];
        foreach ($turnedDown as $index => $item) {
            $no[] = 'T'.($index + 1).' · '.ProjectBoardItemLine::of($item, $zone, 'turned down');
        }

        return "Items on the board:\n<items>\n".([] === $lines ? '(none yet)' : implode("\n", $lines))."\n</items>\n\n"
            .([] === $no ? '' : "Turned down by the person (what they did not want on the board):\n<turned_down>\n".implode("\n", $no)."\n</turned_down>\n".self::AGAIN."\n\n");
    }

    /** What day it is in the project's own time, and the days after it. */
    public static function today(\DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $local = $now->setTimezone($zone);

        return 'Today: '.$local->format('l, Y-m-d').', '.$local->format('H:i').' ('.$zone->getName().")\n"
            .'The days after today: '.self::days($local);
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

    /** Text for inside a frame, at most this long; it cannot close the frame. */
    public static function cut(string $text, int $max): string
    {
        $text = self::clean($text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    /**
     * Text inside a frame. It keeps its words and cannot close the frame
     * or open another: the angle brackets become marks no frame is made of.
     */
    public static function clean(string $text): string
    {
        return trim(strtr($text, ['<' => '‹', '>' => '›']));
    }
}
