<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Message\TypedAddresses;

/**
 * `ask_user`: the run asks the person up to four questions, each with up to
 * five options and a free-text field, and waits until they answer. The loop
 * answers the tool itself; nothing here reaches a model or a provider.
 */
final class ChatRunQuestions
{
    /** The first line of what the model reads once the person answered. */
    private const RESULT_HEAD = 'The person answered:';

    /** Stands for an answer the person left to the run. */
    private const LEFT = 'left to you. Decide what fits best and say what you chose.';

    /** Stands between a question and its reply in a line of the result. */
    private const REPLY_MARK = '): ';

    public const NAME = 'ask_user';

    public const MAX_QUESTIONS = 4;
    public const MAX_OPTIONS = 5;
    public const MAX_QUESTION_CHARS = 300;
    public const MAX_OPTION_CHARS = 120;
    public const MAX_ANSWER_CHARS = 1000;

    /** How the step list marks questions the person answered with a chat message instead of the card. */
    public const BY_MESSAGE = 'message';

    /** The turn option that carries the questions a chat message answers. */
    public const TURN_OPTION = 'answered_questions';

    public const INVALID = 'ask_user needs questions: 1 to 4 items of {id, text, options (0 to 5 short strings), recommended (index of the option you would pick), multiple (true when several options may be ticked), allow_text}. A question without options must allow text.';
    public const ASKED = 'You already asked the person in this step. Wait for the answers.';

    /** @return array<string, mixed> */
    public static function declaration(): array
    {
        return ChatLoopTools::fn(
            self::NAME,
            'The only way to ask the person a question back: they get a card to tick, which is easier than answering questions written into your text. Use it when you cannot do the work well without their choice: a budget, a size, which of several things they mean. Ask early, before the long work, and everything in one call. Do not ask what the chat, its files or its project already say, and do not ask for permission to go on. The work waits until they answer; a question they leave to you is yours to decide.',
            [
                'questions' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_QUESTIONS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'A short name for the question, e.g. budget.'],
                            'text' => ['type' => 'string', 'description' => 'The question, one sentence, in the language of the person.'],
                            'options' => ['type' => 'array', 'maxItems' => self::MAX_OPTIONS, 'items' => ['type' => 'string'], 'description' => 'Short answers to pick from. Leave empty for a question only free text answers.'],
                            'recommended' => ['type' => 'integer', 'description' => 'Index of the option you would pick, starting at 0, and only with a reason from the chat or from what you found. Leave it out where only the person can know the answer: their budget, a size, a place, a date, their taste.'],
                            'multiple' => ['type' => 'boolean', 'description' => 'True when the person may tick several options: which of these matter to you, which to include, what to rank first. False, the default, when exactly one option fits: a budget range, one size, yes or no.'],
                            'allow_text' => ['type' => 'boolean', 'description' => 'Whether the person may type an answer of their own. Default true.'],
                        ],
                        'required' => ['id', 'text'],
                    ],
                ],
            ],
            ['questions'],
        );
    }

    /**
     * The questions of a call as the card shows them, or null when the call is not usable.
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}>|null
     */
    public static function parse(array $args): ?array
    {
        $raw = $args['questions'] ?? null;
        if (!\is_array($raw) || [] === $raw || \count($raw) > self::MAX_QUESTIONS) {
            return null;
        }
        $out = [];
        foreach (array_values($raw) as $i => $question) {
            if (!\is_array($question) || !\is_string($question['text'] ?? null) || '' === trim($question['text'])) {
                return null;
            }
            $options = [];
            foreach (\is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
                if (\is_string($option) && '' !== trim($option)) {
                    $options[] = mb_substr(trim($option), 0, self::MAX_OPTION_CHARS);
                }
            }
            if (\count($options) > self::MAX_OPTIONS) {
                return null;
            }
            $id = \is_string($question['id'] ?? null) ? preg_replace('/[^a-z0-9_-]+/', '', strtolower($question['id'])) : '';
            $id = '' === $id || null === $id ? 'q'.($i + 1) : mb_substr($id, 0, 40);
            if (isset($out[$id])) {
                $id .= '-'.($i + 1);
            }
            $recommended = $question['recommended'] ?? null;
            // Several answers need at least two options to tick.
            $multiple = true === ($question['multiple'] ?? false) && \count($options) > 1;
            $out[$id] = [
                'id' => $id,
                'text' => mb_substr(trim($question['text']), 0, self::MAX_QUESTION_CHARS),
                'options' => $options,
                'recommended' => !$multiple && \is_int($recommended) && isset($options[$recommended]) ? $recommended : null,
                // A question nobody can pick an answer for must take typed text.
                'allowText' => [] === $options || false !== ($question['allow_text'] ?? true),
                'multiple' => $multiple,
            ];
        }

        return array_values($out);
    }

    /**
     * The person's answers, one per question and in the questions' order, or
     * null when they do not fit the questions. A question without an entry
     * counts as left to the run.
     *
     * @param list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}> $questions
     *
     * @return list<array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}>|null
     */
    public static function accept(array $questions, mixed $raw): ?array
    {
        if (!\is_array($raw)) {
            return null;
        }
        $given = [];
        foreach ($raw as $answer) {
            if (!\is_array($answer) || !\is_string($answer['id'] ?? null) || isset($given[$answer['id']])) {
                return null;
            }
            $given[$answer['id']] = $answer;
        }
        $out = [];
        foreach ($questions as $question) {
            $answer = $given[$question['id']] ?? ['skipped' => true];
            unset($given[$question['id']]);
            $text = \is_string($answer['text'] ?? null) ? trim($answer['text']) : '';
            $option = $answer['option'] ?? null;
            if (true === ($answer['skipped'] ?? false)) {
                $out[] = ['id' => $question['id'], 'option' => null, 'text' => null, 'skipped' => true];
            } elseif ($question['multiple'] ?? false) {
                $several = self::several($question, $answer['options'] ?? null, $text);
                if (null === $several) {
                    return null;
                }
                $out[] = $several;
            } elseif ('' !== $text && $question['allowText']) {
                // What the person typed wins over the option that was still ticked.
                $out[] = ['id' => $question['id'], 'option' => null, 'text' => mb_substr($text, 0, self::MAX_ANSWER_CHARS), 'skipped' => false];
            } elseif (\is_int($option) && isset($question['options'][$option])) {
                $out[] = ['id' => $question['id'], 'option' => $option, 'text' => null, 'skipped' => false];
            } else {
                return null;
            }
        }

        return [] === $given ? $out : null;
    }

    /**
     * The answer to a question that takes several: every ticked option once,
     * in the question's order, and what the person typed besides where the
     * question takes text. Null when nothing is ticked or typed, or an index
     * names no option.
     *
     * @param array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool} $question
     *
     * @return array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}|null
     */
    private static function several(array $question, mixed $picked, string $text): ?array
    {
        $ticked = [];
        foreach (\is_array($picked) ? $picked : [] as $index) {
            if (!\is_int($index) || !isset($question['options'][$index])) {
                return null;
            }
            $ticked[$index] = $index;
        }
        ksort($ticked);
        $typed = '' !== $text && $question['allowText'] ? mb_substr($text, 0, self::MAX_ANSWER_CHARS) : null;
        if ([] === $ticked && null === $typed) {
            return null;
        }

        return ['id' => $question['id'], 'option' => null, 'text' => $typed, 'skipped' => false, 'options' => array_values($ticked)];
    }

    /**
     * What one answer says, as the step list and the model read it; null when it was left to the run.
     *
     * @param array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool} $question
     * @param array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}|null                     $answer
     */
    private static function said(array $question, ?array $answer): ?string
    {
        if (null === $answer || $answer['skipped']) {
            return null;
        }
        $parts = [];
        foreach ($answer['options'] ?? [] as $index) {
            if (isset($question['options'][$index])) {
                $parts[] = $question['options'][$index];
            }
        }
        if (null !== $answer['text']) {
            $parts[] = $answer['text'];
        } elseif (null !== $answer['option'] && isset($question['options'][$answer['option']])) {
            $parts[] = $question['options'][$answer['option']];
        }

        return [] === $parts ? null : implode('; ', $parts);
    }

    /**
     * Each question with what the person answered; null where they left it to the run.
     *
     * @param list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}> $questions
     * @param list<array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}>                          $answers
     *
     * @return list<array{id: string, question: string, answer: ?string}>
     */
    public static function pairs(array $questions, array $answers): array
    {
        $out = [];
        foreach ($questions as $i => $question) {
            $answer = $answers[$i] ?? null;
            $out[] = [
                'id' => $question['id'],
                'question' => $question['text'],
                'answer' => self::said($question, $answer),
            ];
        }

        return $out;
    }

    /**
     * What the person typed on a card with a web address in it. An option they
     * picked is the assistant's text.
     *
     * @param list<array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}> $answers
     *
     * @return list<string>
     */
    public static function typedAddresses(array $answers): array
    {
        return array_values(array_filter(array_map(static fn (array $answer): string => (string) $answer['text'], $answers), TypedAddresses::in(...)));
    }

    /**
     * What the model reads as the result of its call.
     *
     * @param list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}> $questions
     * @param list<array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}>                          $answers
     */
    public static function result(array $questions, array $answers): string
    {
        $lines = [self::RESULT_HEAD];
        foreach (self::pairs($questions, $answers) as $pair) {
            $lines[] = '- '.$pair['id'].' ('.$pair['question'].self::REPLY_MARK.($pair['answer'] ?? self::LEFT);
        }

        return implode("\n", $lines);
    }

    /**
     * What the person answered on the cards of a run, as the lines the model
     * read, without the questions they left to the run. Empty when the run
     * asked nothing or every question was left to it.
     *
     * @param list<array<string, mixed>> $messages the run's transcript
     */
    public static function answeredIn(array $messages): string
    {
        $lines = [];
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;
            if ('tool' !== ($message['role'] ?? null) || self::NAME !== ($message['name'] ?? null) || !\is_string($content) || !str_starts_with($content, self::RESULT_HEAD)) {
                continue;
            }
            foreach (\array_slice(explode("\n", $content), 1) as $line) {
                if ('' !== trim($line) && !str_ends_with($line, self::LEFT)) {
                    $lines[] = $line;
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Each reply with the id of its question in front, the way a reader of
     * the lines may name it: "notary_time: 10:00".
     *
     * @return list<string>
     */
    public static function namedRepliesIn(string $answered): array
    {
        $named = [];
        foreach (explode("\n", $answered) as $line) {
            $at = strrpos($line, self::REPLY_MARK);
            $reply = false === $at ? '' : trim(substr($line, $at + \strlen(self::REPLY_MARK)));
            if ('' !== $reply && 1 === preg_match('/^- (\S+) \(/', $line, $match)) {
                $named[] = $match[1].': '.$reply;
            }
        }

        return $named;
    }

    /**
     * The replies alone, without the questions: the words that are the
     * person's own in the lines of {@see answeredIn()}. A question is the
     * assistant's text, so a reader that checks what the person said must
     * not count it.
     *
     * @return list<string>
     */
    public static function repliesIn(string $answered): array
    {
        $replies = [];
        foreach (explode("\n", $answered) as $line) {
            $at = strrpos($line, self::REPLY_MARK);
            if (false !== $at && '' !== trim(substr($line, $at + \strlen(self::REPLY_MARK)))) {
                $replies[] = trim(substr($line, $at + \strlen(self::REPLY_MARK)));
            }
        }

        return $replies;
    }
}
