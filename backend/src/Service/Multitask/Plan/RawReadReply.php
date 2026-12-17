<?php

declare(strict_types=1);

namespace App\Service\Multitask\Plan;

use App\Service\Multitask\Execution\NodeContext;

/**
 * Gives a connected system's raw result an answer.
 *
 * A plan whose reply is a read of a connected system (`mcp_fetch`, or the
 * mailbox search `email_search`), or a `compose_reply` (which copies text and
 * calls no model) of only what such reads returned, shows the person that
 * system's raw output: its ids, links, structured JSON or whole mails, and any
 * question the planner wrote around it. Such a plan gets a `chat` step that
 * answers the request from that data, in the request's topic, and the reply
 * is that answer. A read that was the reply gets a `compose_reply` after the
 * answer, so any files it returned stay attached. A reply that copies a step
 * which already writes for the person stays as it is.
 */
final class RawReadReply
{
    /** Steps whose text is a system's data, not an answer. */
    private const READS = ['mcp_fetch', 'email_search'];

    private const ANSWER = 'chat';
    private const REPLY = 'compose_reply';
    private const TOPIC = 'general';

    private const INSTRUCTION = "%s\n\nAnswer this request from the data below, which a connected system returned. "
        ."Write for the person: no ids, no raw JSON, and no question about what the data already answers.\n\n%s";

    /**
     * @param array<string, mixed> $payload
     * @param list<string>|null    $allowed
     * @param string               $topic   the topic the request's answers take
     *
     * @return array<string, mixed>
     */
    public function adjust(array $payload, string $request, ?array $allowed, string $topic): array
    {
        $tasks = $payload['tasks'] ?? null;
        $replyId = $payload['reply_node'] ?? null;
        if (!is_array($tasks) || !is_string($replyId) || (null !== $allowed && !in_array(self::ANSWER, $allowed, true))) {
            return $payload;
        }
        $tasks = array_values($tasks);
        $positions = [];
        foreach ($tasks as $position => $task) {
            if (is_array($task) && is_string($task['id'] ?? null)) {
                $positions[$task['id']] = $position;
            }
        }
        $replyAt = $positions[$replyId] ?? null;
        $capability = null === $replyAt ? null : ($tasks[$replyAt]['capability'] ?? null);
        $answerId = self::freeId($positions);
        if (in_array($capability, self::READS, true)) {
            $tasks[] = self::answer($answerId, [$replyId], $request, ['$'.$replyId.'.text'], $topic);
            $payload['reply_node'] = $answerId;
            if (null === $allowed || in_array(self::REPLY, $allowed, true)) {
                $positions[$answerId] = count($tasks) - 1;
                $tasks[] = self::reply(self::freeId($positions), $replyId, $answerId);
                $payload['reply_node'] = $tasks[count($tasks) - 1]['id'];
            }
            $payload['tasks'] = $tasks;

            return $payload;
        }
        if (null === $replyAt || self::REPLY !== $capability) {
            return $payload;
        }
        $copied = self::copiedTexts($tasks[$replyAt]['inputs']['text'] ?? null);
        $reads = self::readsOnly($copied, $tasks, $positions);
        if ([] === $reads) {
            return $payload;
        }

        $dependsOn = is_array($tasks[$replyAt]['depends_on'] ?? null) ? $tasks[$replyAt]['depends_on'] : [];
        $tasks[$replyAt]['inputs']['text'] = '$'.$answerId.'.text';
        $tasks[$replyAt]['depends_on'] = array_values(array_unique([...$dependsOn, $answerId]));
        array_splice($tasks, $replyAt, 0, [self::answer($answerId, $reads, $request, $copied, $topic)]);
        $payload['tasks'] = $tasks;

        return $payload;
    }

    /**
     * @param list<string> $reads
     * @param list<string> $copied
     *
     * @return array<string, mixed>
     */
    private static function answer(string $id, array $reads, string $request, array $copied, string $topic): array
    {
        return [
            'id' => $id,
            'capability' => self::ANSWER,
            'depends_on' => $reads,
            'inputs' => ['text' => sprintf(self::INSTRUCTION, trim($request), implode("\n\n", $copied))],
            'params' => ['topic_id' => '' !== trim($topic) ? trim($topic) : self::TOPIC],
        ];
    }

    /**
     * The answer as the reply, with the files the read returned.
     *
     * @return array<string, mixed>
     */
    private static function reply(string $id, string $readId, string $answerId): array
    {
        return [
            'id' => $id,
            'capability' => self::REPLY,
            'depends_on' => [$readId, $answerId],
            'inputs' => ['text' => '$'.$answerId.'.text', 'attachments' => ['$'.$readId.'.files']],
        ];
    }

    /**
     * @return list<string>
     */
    private static function copiedTexts(mixed $text): array
    {
        if (is_string($text)) {
            return [$text];
        }

        return is_array($text) ? array_values(array_filter($text, 'is_string')) : [];
    }

    /**
     * The read steps the texts copy, or none when they copy any other step.
     *
     * @param list<string>       $texts
     * @param array<mixed>       $tasks
     * @param array<string, int> $positions
     *
     * @return list<string>
     */
    private static function readsOnly(array $texts, array $tasks, array $positions): array
    {
        $aliases = NodeContext::TEXT_FIELD_ALIASES;
        usort($aliases, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '/\$\{?([A-Za-z0-9_]+)\.(?:'.implode('|', $aliases).')\b\}?/';
        $reads = [];
        foreach ($texts as $text) {
            preg_match_all($pattern, $text, $matches);
            foreach ($matches[1] as $id) {
                $capability = isset($positions[$id]) ? ($tasks[$positions[$id]]['capability'] ?? null) : null;
                if (!in_array($capability, self::READS, true)) {
                    return [];
                }
                $reads[] = $id;
            }
        }

        return array_values(array_unique($reads));
    }

    /**
     * @param array<string, int> $positions
     */
    private static function freeId(array $positions): string
    {
        $number = count($positions) + 1;
        while (isset($positions['n'.$number])) {
            ++$number;
        }

        return 'n'.$number;
    }
}
