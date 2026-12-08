<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Entity\Message;
use App\Service\File\ConversationFile;
use App\Service\Message\Classification\ImageEditIntent;

/**
 * Keep creative image follow-ups on `image_generation` (PIC2PIC).
 *
 * Rule 3a sends pixel-exact stamps to `code_run`. The planner also treats
 * "text in the corner" on a generated picture as a stamp, so a request like
 * "make the sitting bird fly and write SYNAPLAN top right" runs a Python
 * overlay, finds no attached file this turn, and fails. Scene changes stay
 * image generation; only an unchanged-picture stamp stays file work.
 *
 * A follow-up that swaps an object, moves the lettering, or keeps the text
 * already on the picture is the same kind of edit. When the thread still
 * shows that picture, a chat or web-search plan is replaced by one
 * image-to-image step. "Look at the current posters" in that sentence stays
 * a hint inside the edit.
 */
final class ImageFollowUpPlan
{
    /**
     * @param array<string, mixed> $payload
     * @param array<int, mixed>    $thread
     *
     * @return array<string, mixed>
     */
    public static function adjustPlan(array $payload, string $messageText, ?Message $message = null, array $thread = []): array
    {
        $tasks = $payload['tasks'] ?? null;
        if (!is_array($tasks) || !self::isCreativeImageFollowUp($messageText)) {
            return $payload;
        }

        if (self::hasCodeRun($tasks)) {
            foreach ($tasks as $i => $task) {
                if (!is_array($task) || ($task['capability'] ?? '') !== 'code_run') {
                    continue;
                }
                $tasks[$i] = self::asImageGeneration($task, $messageText);
            }
            $payload['tasks'] = $tasks;
        }

        if (!self::editsPictureInThread($messageText, $message, $thread)) {
            return $payload;
        }

        /** @var list<mixed> $tasks */
        $tasks = $payload['tasks'];
        if (self::isTalkOnly($tasks)) {
            $payload['tasks'] = [self::freshImageTask($messageText)];
            $payload['reply_node'] = 'n1';

            return $payload;
        }

        foreach ($tasks as $i => $task) {
            if (!is_array($task) || ($task['capability'] ?? '') !== 'image_generation') {
                continue;
            }
            $params = is_array($task['params'] ?? null) ? $task['params'] : [];
            if (!is_string($params['input_mode'] ?? null) || '' === $params['input_mode']) {
                $params['input_mode'] = 'reference_images';
                $tasks[$i]['params'] = $params;
            }
        }
        $payload['tasks'] = $tasks;

        return $payload;
    }

    public static function isCreativeImageFollowUp(string $messageText): bool
    {
        $text = trim($messageText);
        if ('' === $text) {
            return false;
        }
        if (self::isExplicitScript($text) || self::isChartFromTable($text) || self::isPixelExactStamp($text)) {
            return false;
        }

        return 1 === preg_match(
            '/(?:'
            .'lass es|genau so aber|keep it|make it'
            .'|fliegend|hintergrund|verschwommen|blass'
            .'|restyle|recolor|background|blur|pose'
            .'|mach den|auch flieg|both birds'
            .'|oben rechts|top right|in die ecke|in the corner'
            .'|großbuchstaben|capital buchstaben'
            .'|\b(?:tausch\w*|austausch\w*|ersetz\w*|swap|replace)\b'
            .'|\b(?:schrift|lettering|beschriftung)\b'
            .'|text der (?:jetzt )?drauf'
            .'|\banders verteilt\b'
            .'|\boben nur\b'
            .'|\b(?:unten|oben) (?:rechts|links)\b'
            .')/iu',
            $text,
        );
    }

    /**
     * The sentence edits a picture that is already in the thread, or a picture
     * attached to this turn. A lookup on its own ("schau dir die Poster an")
     * does not.
     *
     * @param array<int, mixed> $thread
     */
    public static function editsPictureInThread(string $messageText, ?Message $message, array $thread): bool
    {
        if (!self::isCreativeImageFollowUp($messageText)) {
            return false;
        }
        if (null !== $message && (new ImageEditIntent())->carriesImage($message)) {
            return true;
        }

        return self::threadShowsPicture($thread);
    }

    /**
     * "Swap the car for this ranger": the new file is material for the picture
     * already in the chat, so that picture stays a reference beside the upload.
     */
    public static function composesNewFileIntoPicture(string $messageText): bool
    {
        return 1 === preg_match(
            '/(?:\b(?:tausch\w*|austausch\w*|ersetz\w*|swap|replace)\b|\bmit (?:diesem|dieser|dieses|diesen)\b|\bwith this\b)/iu',
            $messageText,
        );
    }

    /**
     * @param list<mixed> $tasks
     */
    private static function hasCodeRun(array $tasks): bool
    {
        foreach ($tasks as $task) {
            if (is_array($task) && ($task['capability'] ?? '') === 'code_run') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $task
     *
     * @return array<string, mixed>
     */
    private static function asImageGeneration(array $task, string $messageText): array
    {
        $inputs = is_array($task['inputs'] ?? null) ? $task['inputs'] : [];
        unset($inputs['script'], $inputs['attachments']);
        if (!is_string($inputs['prompt'] ?? null) || '' === trim($inputs['prompt'])) {
            $inputs['prompt'] = $messageText;
        }

        $params = is_array($task['params'] ?? null) ? $task['params'] : [];
        unset($params['script'], $params['image'], $params['inputFileNames'], $params['inputFileIds']);
        $params['input_mode'] = 'reference_images';

        $task['capability'] = 'image_generation';
        $task['inputs'] = $inputs;
        $task['params'] = $params;

        return $task;
    }

    private static function isExplicitScript(string $text): bool
    {
        return 1 === preg_match(
            '/\b(python|node\.?js|javascript|script|programm|code)\b/i',
            $text,
        ) && 1 === preg_match(
            '/\b(run|execute|apply|führe|ausführen|ausfuehren)\b/iu',
            $text,
        );
    }

    private static function isChartFromTable(string $text): bool
    {
        return 1 === preg_match(
            '/\b(balken|torten|säulen|linien)?diagramm\b|\b(bar|pie|line)\s+chart\b|\bmach\s+daraus\b/iu',
            $text,
        );
    }

    private static function isPixelExactStamp(string $text): bool
    {
        if (1 !== preg_match(
            '/\b(stempel\w*|wasserzeichen|watermark|stamp|crop|resize|rotate|zuschneiden|skalier\w*)\b/iu',
            $text,
        )) {
            return false;
        }

        return 1 === preg_match(
            '/keins neu malen|don\'t (?:re)?draw|do not (?:re)?draw|pixel-exact|vorhandene[sn]? bild/iu',
            $text,
        ) || 1 !== preg_match(
            '/(?:fliegend|hintergrund|verschwommen|restyle|recolor|background|blur|lass es|genau so aber)/iu',
            $text,
        );
    }

    /**
     * @param list<mixed> $tasks
     */
    private static function isTalkOnly(array $tasks): bool
    {
        if ([] === $tasks) {
            return false;
        }
        foreach ($tasks as $task) {
            if (!is_array($task)) {
                return false;
            }
            $capability = $task['capability'] ?? '';
            if (!in_array($capability, ['chat', 'web_search', 'compose_reply'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function freshImageTask(string $messageText): array
    {
        return [
            'id' => 'n1',
            'capability' => 'image_generation',
            'inputs' => ['prompt' => $messageText],
            'params' => ['input_mode' => 'reference_images'],
        ];
    }

    /**
     * The latest file the assistant produced is a picture. A later text reply
     * (a failed chat answer) does not hide it. A later document or video does.
     *
     * @param array<int, mixed> $thread
     */
    private static function threadShowsPicture(array $thread): bool
    {
        for ($i = count($thread) - 1; $i >= 0; --$i) {
            $entry = $thread[$i];
            if (!$entry instanceof Message || 'OUT' !== $entry->getDirection()) {
                continue;
            }
            $path = $entry->getFilePath();
            if ('' === $path && !str_starts_with($entry->getText(), '__FILE_GENERATED__:')) {
                continue;
            }
            if ('' !== $path && ConversationFile::CATEGORY_IMAGE === ConversationFile::categoryForPath($path)) {
                return true;
            }

            return false;
        }

        return false;
    }
}
