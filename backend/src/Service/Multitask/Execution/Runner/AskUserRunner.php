<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;

/**
 * Pauses a run until the person picks an option or types an answer.
 * A resume passes `answer` in the node params and the node's text is that answer.
 *
 * The question and its options belong in `params`. A planner also writes
 * them into `inputs`, and names the question `prompt`; those are read when
 * `params` has none, so a question it did write is still asked.
 *
 * An incognito chat stores no message the run could wait on, so there the
 * question goes into the reply, and the person answers with their next
 * message. The planner leaves the step out of an incognito plan; this
 * covers the authored steps of a Saved Task.
 */
final class AskUserRunner implements TaskRunner
{
    private const MAX_OPTIONS = 5;
    private const LIFETIME_SECONDS = 86400;
    private const QUESTION_KEYS = ['question', 'prompt'];

    private const ANSWER_NEXT = [
        'de' => 'Antworte in deiner nächsten Nachricht: Ein Inkognito-Chat speichert nichts, worauf die Frage warten könnte.',
        'es' => 'Responde en tu próximo mensaje: un chat de incógnito no guarda nada en lo que la pregunta pueda esperar.',
        'fr' => 'Répondez dans votre prochain message : un chat incognito n’enregistre rien sur quoi la question pourrait attendre.',
        'tr' => 'Bir sonraki mesajında yanıtla: Gizli sohbet, sorunun bekleyebileceği hiçbir şeyi kaydetmez.',
        'en' => 'Answer in your next message: an incognito chat stores nothing the question could wait on.',
    ];

    public function supportedCapabilities(): array
    {
        return [Capability::AskUser];
    }

    public function describe(): array
    {
        return [
            new SkillDescriptor(
                Capability::AskUser,
                'Ask the person a question with up to five options (one may be recommended) and optional free text, then continue the same run with their answer. params: question, options (list), recommended, allow_text.',
            ),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $answer = $node->params['answer'] ?? null;
        if (is_string($answer) && '' !== trim($answer)) {
            return NodeResult::ok(trim($answer), [], ['ask_user_answered' => true]);
        }

        $inputs = $context->resolveInputs($node);
        $question = self::question($node->params) ?? self::question($inputs) ?? '';
        if ('' === $question) {
            return NodeResult::failed('The question was empty, so nothing was asked.');
        }

        $options = [];
        $rawOptions = $node->params['options'] ?? $inputs['options'] ?? [];
        if (is_array($rawOptions)) {
            foreach ($rawOptions as $option) {
                if (!is_string($option)) {
                    continue;
                }
                $option = trim($option);
                if ('' === $option || in_array($option, $options, true)) {
                    continue;
                }
                $options[] = $option;
                if (count($options) >= self::MAX_OPTIONS) {
                    break;
                }
            }
        }
        $recommended = $node->params['recommended'] ?? $inputs['recommended'] ?? '';
        $recommended = is_string($recommended) ? trim($recommended) : '';
        if ('' !== $recommended && !in_array($recommended, $options, true)) {
            $recommended = '';
        }

        if (!empty($context->options['incognito'])) {
            return NodeResult::explainedFailure(self::inTheReply($question, $options, $context->classification['language'] ?? null));
        }

        return NodeResult::waitingApproval(0, [], [
            'ask_user' => [
                'question' => $question,
                'options' => $options,
                'recommended' => $recommended,
                'allowText' => false !== ($node->params['allow_text'] ?? $inputs['allow_text'] ?? true),
                'expiresAt' => time() + self::LIFETIME_SECONDS,
            ],
        ]);
    }

    /**
     * The question, its options and how to answer, as a sentence of the reply.
     *
     * @param list<string> $options
     */
    private static function inTheReply(string $question, array $options, mixed $language): string
    {
        $lines = [$question];
        foreach ($options as $option) {
            $lines[] = '- '.$option;
        }
        $next = self::ANSWER_NEXT[is_string($language) ? $language : 'en'] ?? self::ANSWER_NEXT['en'];

        return implode("\n", $lines)."\n\n".$next;
    }

    /**
     * The first non-empty question among the names a planner gives it.
     *
     * @param array<mixed> $fields
     */
    private static function question(array $fields): ?string
    {
        foreach (self::QUESTION_KEYS as $key) {
            $value = $fields[$key] ?? null;
            if (is_string($value) && '' !== trim($value)) {
                return trim($value);
            }
        }

        return null;
    }
}
