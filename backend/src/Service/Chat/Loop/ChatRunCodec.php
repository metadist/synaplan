<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Prompt\ChatPromptBlocks;
use App\Service\Run\RunIds;
use App\Service\Run\RunState;
use App\Service\Run\RunStateCodec;

/**
 * Reads and writes the stored form of a chat run. A form that is not a chat
 * run is refused; a broken chat run counts as no run.
 */
final readonly class ChatRunCodec implements RunStateCodec
{
    private const KIND = 'chat';
    /** Files of one run the state keeps track of; a run that makes more forgets the later ones. */
    private const MAX_FILES = 200;
    private const NAME_CHARS = 255;
    private const VERSION = 1;
    /**
     * The reads that worked. An earlier release kept failed and declined ones
     * as well, under "reads": a run it stored brings none along, so such a call
     * runs again instead of coming back as one that worked.
     */
    private const READS = 'workedReads';

    public static function encode(ChatRunState $state, int $expectedSeq, int $checkpointSeq, int $now, ?int $expiresAt): string
    {
        return json_encode([
            'kind' => self::KIND,
            'v' => self::VERSION,
            'runId' => $state->runId,
            'userId' => $state->userId,
            'chatId' => $state->chatId,
            'incomingMessageId' => $state->incomingMessageId,
            'replyMessageId' => $state->replyMessageId,
            'provider' => $state->provider,
            'model' => $state->model,
            'locale' => $state->locale,
            'basePrompt' => $state->basePrompt,
            'messages' => $state->messages,
            'pending' => $state->pending,
            'began' => $state->began,
            'lastApproval' => $state->lastApproval,
            'plan' => $state->plan,
            self::READS => (object) $state->reads,
            'opened' => $state->opened,
            'analyzed' => $state->analyzed,
            'made' => $state->made,
            'shown' => $state->shown,
            'startedAt' => $state->startedAt,
            'media' => $state->media,
            'changed' => (object) $state->changed,
            'rebuilt' => $state->rebuilt,
            'built_anew' => (object) $state->builtAnew,
            'head' => $state->head,
            'window' => $state->window,
            'maxOutput' => $state->maxOutput,
            'thinking' => $state->thinking,
            'notes' => $state->notes?->encode(),
            'compactions' => $state->compactions,
            'status' => $state->status->value,
            'end' => $state->end?->value,
            'waitReason' => $state->waitReason,
            'answer' => $state->answer,
            'said' => $state->said,
            'note' => $state->note,
            'mode' => $state->mode,
            'steps' => $state->steps,
            'costMicro' => $state->costMicro,
            'tokens' => $state->tokens,
            'streamedMicro' => $state->streamedMicro,
            'streamedTokens' => $state->streamedTokens,
            'nudges' => $state->nudges,
            'modelFailures' => $state->modelFailures,
            'retried' => $state->retried,
            'remembers' => $state->remembers,
            'incognito' => $state->incognito,
            'savedContext' => $state->savedContext,
            'typed' => $state->typed,
            'shared' => $state->shared,
            'filesFirst' => $state->filesFirst,
            'dearestMicro' => $state->dearestMicro,
            'lastCallMicro' => $state->lastCallMicro,
            'lastCallChars' => $state->lastCallChars,
            'lastPromptTokens' => $state->lastPromptTokens,
            'budgetNudged' => $state->budgetNudged,
            'rates' => $state->rates?->encode(),
            'wrapUp' => $state->wrapUp?->value,
            'stall' => ChatRunStallDetector::encode($state->stall),
            'expected' => $expectedSeq,
            'checkpoint' => $checkpointSeq,
            'updated' => $now,
            'expiresAt' => $expiresAt,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function decode(string $stored): ?RunState
    {
        try {
            // The default depth, as on the way in: tool arguments nest as deep as the model writes them.
            $data = json_decode($stored, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($data)) {
            return null;
        }
        if (self::KIND !== ($data['kind'] ?? null)) {
            throw new \UnexpectedValueException('This stored run is not a chat run.');
        }

        return self::state($data);
    }

    /**
     * @param array<mixed> $data
     */
    private static function state(array $data): ?ChatRunState
    {
        $runId = $data['runId'] ?? null;
        $status = ChatRunStatus::tryFrom((string) ($data['status'] ?? ''));
        if (!\is_string($runId) || 1 !== preg_match(RunIds::PATTERN, $runId) || null === $status
            || !self::positiveInt($data['userId'] ?? null) || !self::chat($data)
            || !\is_array($data['messages'] ?? null) || !array_is_list($data['messages'])
            || !\is_string($data['basePrompt'] ?? null) || !\is_string($data['locale'] ?? null)) {
            return null;
        }
        $incoming = $data['incomingMessageId'] ?? null;
        $state = new ChatRunState(
            $runId,
            (int) $data['userId'],
            (int) $data['chatId'],
            self::positiveInt($incoming) ? (int) $incoming : null,
            self::optionalString($data['provider'] ?? null),
            self::optionalString($data['model'] ?? null),
            $data['locale'],
            $data['basePrompt'],
            $data['messages'],
            (int) ($data['updated'] ?? 0),
        );
        $state->status = $status;
        $reply = $data['replyMessageId'] ?? null;
        $state->replyMessageId = self::positiveInt($reply) ? (int) $reply : null;
        $state->end = ChatRunEnd::tryFrom((string) ($data['end'] ?? ''));
        $state->waitReason = self::optionalString($data['waitReason'] ?? null);
        $state->answer = self::optionalString($data['answer'] ?? null);
        $state->said = \is_string($data['said'] ?? null) ? ChatRunSpeaker::cap($data['said']) : '';
        $state->note = \is_string($data['note'] ?? null) ? ChatRunSpeaker::cap($data['note']) : null;
        // A run stored before the last call lost its JSON form asks again in the form it has now.
        $mode = 'finish_json' === ($data['mode'] ?? null) ? ChatRunState::MODE_FINISH : ($data['mode'] ?? ChatRunState::MODE_FREE);
        $state->mode = \in_array($mode, ChatRunState::MODES, true) ? $mode : ChatRunState::MODE_FREE;
        $state->steps = max(0, (int) ($data['steps'] ?? 0));
        $state->costMicro = max(0, (int) ($data['costMicro'] ?? 0));
        $state->tokens = max(0, (int) ($data['tokens'] ?? 0));
        $state->streamedMicro = max(0, (int) ($data['streamedMicro'] ?? 0));
        $state->streamedTokens = max(0, (int) ($data['streamedTokens'] ?? 0));
        $state->nudges = max(0, (int) ($data['nudges'] ?? 0));
        $state->modelFailures = max(0, (int) ($data['modelFailures'] ?? 0));
        $state->retried = true === ($data['retried'] ?? false);
        $state->remembers = true === ($data['remembers'] ?? false);
        $state->incognito = IncognitoSecret::isHash($data['incognito'] ?? null) ? $data['incognito'] : null;
        // A run stored before the switch was carried reads nothing saved, as it did.
        $state->savedContext = null !== $state->incognito && true === ($data['savedContext'] ?? false);
        $state->typed = array_values(array_filter(\is_array($data['typed'] ?? null) ? $data['typed'] : [], is_string(...)));
        $state->shared = true === ($data['shared'] ?? false);
        // An earlier release stores a run without this, also one that this release started. The prompt of a project chat
        // says that it is one. A run without that counts as a plain chat's, although its chat may have been in a project
        // for a while: an old node leaves no trace of it, and holding back every such run would take the web from each
        // plain chat that is answered while an update is rolled out.
        $state->filesFirst = true === ($data['filesFirst'] ?? str_contains($data['basePrompt'], ChatPromptBlocks::IN_PROJECT));
        $state->dearestMicro = max(0, (int) ($data['dearestMicro'] ?? 0));
        $state->lastCallMicro = max(0, (int) ($data['lastCallMicro'] ?? 0));
        $state->lastCallChars = max(0, (int) ($data['lastCallChars'] ?? 0));
        $state->lastPromptTokens = max(0, (int) ($data['lastPromptTokens'] ?? 0));
        $state->budgetNudged = true === ($data['budgetNudged'] ?? false);
        $state->rates = ChatRunRates::decode($data['rates'] ?? null);
        $state->wrapUp = ChatRunWrapUp::reason($data['wrapUp'] ?? null);
        $state->stall = ChatRunStallDetector::decode($data['stall'] ?? null);
        $state->pending = self::pending($data['pending'] ?? []);
        $state->began = self::optionalString($data['began'] ?? null);
        // A run stored before this was kept may have asked already: no approval of it counts as new.
        $state->lastApproval = max(0, (int) ($data['lastApproval'] ?? \PHP_INT_MAX));
        $state->plan = self::plan($data['plan'] ?? []);
        $state->reads = self::reads($data[self::READS] ?? []);
        $state->opened = self::opened($data['opened'] ?? []);
        $state->analyzed = self::analyzed($data['analyzed'] ?? []);
        $state->made = self::fileIds($data['made'] ?? []);
        $state->startedAt = \is_int($data['startedAt'] ?? null) && $data['startedAt'] > 0 ? $data['startedAt'] : 0;
        $state->shown = null === $state->incognito ? [] : self::fileIds($data['shown'] ?? []);
        $state->media = ChatRunMediaBook::decode($data['media'] ?? []);
        $state->changed = self::changed($data['changed'] ?? []);
        $state->rebuilt = self::names($data['rebuilt'] ?? []);
        $state->builtAnew = self::builtAnew($data['built_anew'] ?? []);
        $head = $data['head'] ?? 0;
        $state->head = \is_int($head) ? min(max(0, $head), \count($state->messages)) : 0;
        $state->window = self::positiveInt($data['window'] ?? null) ? (int) $data['window'] : null;
        $state->maxOutput = self::positiveInt($data['maxOutput'] ?? null) ? (int) $data['maxOutput'] : null;
        $state->thinking = ChatRunThinkingLevel::of($data['thinking'] ?? null);
        $state->notes = null === ($data['notes'] ?? null) ? null : ChatRunNotes::read($data['notes']);
        $state->compactions = max(0, (int) ($data['compactions'] ?? 0));
        $expiresAt = $data['expiresAt'] ?? null;
        $state->restore(
            max(1, (int) ($data['expected'] ?? 1)),
            max(0, (int) ($data['checkpoint'] ?? 0)),
            (int) ($data['updated'] ?? 0),
            \is_int($expiresAt) ? $expiresAt : null,
        );

        return $state;
    }

    /**
     * @return list<array{id: string, name: string, args: array<string, mixed>, approval?: int, decision?: string, note?: string}>
     */
    private static function pending(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $call) {
            if (!\is_array($call) || !\is_string($call['id'] ?? null) || !\is_string($call['name'] ?? null) || !\is_array($call['args'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed> $args */
            $args = $call['args'];
            $row = ['id' => $call['id'], 'name' => $call['name'], 'args' => $args];
            if (self::positiveInt($call['approval'] ?? null)) {
                $row['approval'] = (int) $call['approval'];
            }
            if (\in_array($call['decision'] ?? null, [ChatRunState::DECISION_APPROVED, ChatRunState::DECISION_REJECTED], true)) {
                $row['decision'] = $call['decision'];
            }
            if (\is_string($call['note'] ?? null) && '' !== ($note = ChatRunRejectNote::clean($call['note']))) {
                $row['note'] = $note;
            }
            if (ChatRunQuestions::NAME === $call['name'] && null !== ($questions = ChatRunQuestions::parse(['questions' => self::asked($call['questions'] ?? null)]))) {
                $row['questions'] = $questions;
                $answers = ChatRunQuestions::accept($questions, $call['answers'] ?? null);
                if (null !== $answers && \is_array($call['answers'] ?? null) && [] !== $call['answers']) {
                    $row['answers'] = $answers;
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Stored questions in the shape the model sends them, so one parser reads both.
     *
     * @return list<array<string, mixed>>
     */
    private static function asked(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $question) {
            if (\is_array($question)) {
                $out[] = [...$question, 'allow_text' => $question['allowText'] ?? true];
            }
        }

        return $out;
    }

    /**
     * @return list<array{text: string, state: string}>
     */
    private static function plan(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $item) {
            if (\is_array($item) && \is_string($item['text'] ?? null) && \in_array($item['state'] ?? null, ChatRunState::PLAN_STATES, true)) {
                $out[] = ['text' => $item['text'], 'state' => (string) $item['state']];
            }
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    private static function reads(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $hash => $index) {
            if (\is_string($hash) && \is_int($index) && $index >= 0) {
                $out[$hash] = $index;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function opened(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $name) {
            if (\is_string($name) && 1 === preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $name) && !\in_array($name, $out, true)) {
                $out[] = $name;
            }
        }

        return \array_slice($out, 0, ConnectedToolCatalog::MAX_OPEN);
    }

    /**
     * @return list<int>
     */
    private static function analyzed(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $id) {
            if (\is_int($id) && $id > 0 && !\in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return \array_slice($out, 0, ChatRunFileTools::MAX_PICTURES);
    }

    /**
     * @return list<int>
     */
    private static function fileIds(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $id) {
            if (\is_int($id) && $id > 0 && !\in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return \array_slice($out, 0, self::MAX_FILES);
    }

    /**
     * @return array<int, array{to: int, step: int}>
     */
    private static function changed(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $from => $copy) {
            $to = \is_array($copy) ? ($copy['to'] ?? null) : null;
            $step = \is_array($copy) ? ($copy['step'] ?? null) : null;
            if (is_numeric($from) && (int) $from > 0 && \is_int($to) && $to > 0 && \is_int($step) && \count($out) < self::MAX_FILES) {
                $out[(int) $from] = ['to' => $to, 'step' => $step];
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private static function builtAnew(mixed $raw): array
    {
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $copy => $name) {
            foreach ((int) $copy > 0 && \count($out) < self::MAX_FILES ? self::names([$name]) : [] as $plain) {
                $out[(int) $copy] = $plain;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function names(mixed $raw): array
    {
        $names = array_filter(\is_array($raw) ? $raw : [], static fn (mixed $name): bool => \is_string($name) && '' !== $name);

        return array_map(static fn (string $name): string => mb_substr($name, 0, self::NAME_CHARS), \array_slice(array_values($names), 0, self::MAX_FILES));
    }

    /**
     * A run belongs to one chat, or, as an incognito run, to no chat and to
     * the incognito session that started it: never to both.
     *
     * @param array<mixed> $data
     */
    private static function chat(array $data): bool
    {
        $incognito = IncognitoSecret::isHash($data['incognito'] ?? null);

        return $incognito ? 0 === ($data['chatId'] ?? null) : self::positiveInt($data['chatId'] ?? null);
    }

    private static function positiveInt(mixed $value): bool
    {
        return \is_int($value) && $value > 0;
    }

    private static function optionalString(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
