<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\AI\Stream\ThinkingFilter;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Run;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\SharedChatRepository;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Run\ChatRun;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Stream\ContinuationSeam;
use App\Service\Run\RunStoreUnavailable;

/**
 * The answer one person is getting in a chat, for the others who read along.
 *
 * Of everything a turn reports while it works, only the words of the answer
 * leave here: the same words the others find in the finished message. The
 * thinking of the model, steps, tools, files, sources, models, amounts, errors
 * and questions to the person are not passed on, and an event nobody thought
 * of is not either. What a turn began
 * alone and will be dropped is not shown ({@see ChatWriters::mayGoOn()}).
 *
 * @phpstan-type Following array{turn: string, questionId: int|null, messageId: int|null, replyTo: int, mine: bool, paused: bool, from: int, seq: int, text: string}
 */
final readonly class AnswerInTheMaking
{
    public function __construct(
        private ChatRunService $turns,
        private RunRepository $runs,
        private ChatRunStore $checkpoints,
        private ChatRunEvents $events,
        private MessageRepository $messages,
        private SharedChatRepository $rows,
        private ChatWriters $writers,
    ) {
    }

    /**
     * The person who asked follows their own answer in their own stream: they
     * learn that it is being written, so a page that lost the stream finds it
     * again, and not a word of it here.
     *
     * @return Following|null
     */
    public function forReader(Chat $chat, int $readerId, ?string $turn, int $after): ?array
    {
        $run = $this->turns->writingIn((int) $chat->getId());

        return null !== $run
            ? $this->ofTurn($chat, $run, $readerId, $turn, $after)
            : $this->ofRun($chat, $readerId, $turn, $after);
    }

    /**
     * @return Following|null
     */
    private function ofTurn(Chat $chat, ChatRun $run, int $readerId, ?string $turn, int $after): ?array
    {
        $question = $this->turns->questionOf($run);
        if (null === $question || !$this->writers->mayGoOnWith($question)) {
            return null;
        }
        $reply = $this->turns->replyOf($run);
        if (null !== $reply && 'processing' !== $reply->getStatus()) {
            // Its words are in the chat already; only its voice is still being made.
            return null;
        }
        $continued = null === $run->getContinuesMessageId() ? null : $this->messages->find($run->getContinuesMessageId());
        if ($continued instanceof Message && $continued->getChatId() !== $chat->getId()) {
            return null;
        }

        $mine = Message::personOf($question) === $readerId;
        $from = $turn === $run->getRunId() ? $after : 0;
        $seq = $from;
        $text = '';
        foreach ($mine ? [] : $this->turns->readEvents($run->getRunId(), $from) as $event) {
            $seq = $event['seq'];
            $told = json_decode($event['payload'], true);
            if (!\is_array($told) || 'data' !== ($told['status'] ?? null)) {
                continue;
            }
            $words = $told['said'] ?? $told['chunk'] ?? null;
            $text .= \is_string($words) ? $words : '';
        }
        if (!$mine && 0 === $from && $continued instanceof Message) {
            // Until the rest begins, the answer stands as it was cut off.
            $seq = '' === $text ? 0 : $seq;
            $text = ThinkingFilter::strip('' === $text ? $continued->getText() : (new ContinuationSeam($continued->getText()))->kept).$text;
        }

        return [
            'turn' => $run->getRunId(),
            'questionId' => $continued instanceof Message || $reply instanceof Message ? null : $question->getId(),
            'messageId' => $continued?->getId() ?? $reply?->getId(),
            'replyTo' => Message::personOf($question),
            'mine' => $mine,
            'paused' => false,
            'from' => $from,
            'seq' => $seq,
            'text' => $text,
        ];
    }

    /**
     * A run that goes on after its stream has ended.
     *
     * @return Following|null
     */
    private function ofRun(Chat $chat, int $readerId, ?string $turn, int $after): ?array
    {
        $chatId = (int) $chat->getId();
        $paused = null;
        foreach ($this->runs->openChatRunsIn($chatId, [$chat->getUserId(), ...$this->rows->otherWriters($chatId)]) as $run) {
            $state = $this->load($run['uuid']);
            $reply = null === $state?->replyMessageId ? null : $this->messages->find($state->replyMessageId);
            if (null === $state || !$reply instanceof Message || 'processing' !== $reply->getStatus() || $reply->getChatId() !== $chatId
                || !$this->writers->mayGoOn($chat, $state->userId, $state->shared)) {
                continue;
            }
            $mine = $state->userId === $readerId;
            $from = $turn === $run['uuid'] ? $after : 0;
            $seq = $from;
            // What the run said before it started working stands in the message.
            $text = !$mine && 0 === $from ? ThinkingFilter::strip($reply->getText()) : '';
            foreach ($mine ? [] : $this->events->replay($run['uuid'], $from) as $event) {
                $seq = $event['seq'];
                if (ChatRunEvents::TEXT === $event['event'] && \is_string($event['data']['text'] ?? null)) {
                    $text .= $event['data']['text'];
                }
            }

            $answer = [
                'turn' => $run['uuid'],
                'questionId' => null,
                'messageId' => $reply->getId(),
                'replyTo' => $state->userId,
                'mine' => $mine,
                // It asked its person something. The others learn that it waits, not for what.
                'paused' => Run::STATUS_WAITING === $run['status'] && ChatRunState::WAIT_MEDIA !== $run['waitReason'],
                'from' => $from,
                'seq' => $seq,
                'text' => $text,
            ];
            if (!$answer['paused']) {
                return $answer;
            }
            $paused ??= $answer;
        }

        return $paused;
    }

    private function load(string $runId): ?ChatRunState
    {
        try {
            return $this->checkpoints->load($runId);
        } catch (RunStoreUnavailable) {
            return null;
        }
    }
}
