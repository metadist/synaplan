<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\DTO\CostResult;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Repository\UserRepository;
use App\Service\Message\Chat\ChatReplyGenerator;
use App\Service\Message\MessageProcessor;
use App\Service\ModelConfigService;
use App\Service\RAG\ChatKnowledgeContextLoader;
use App\Service\Usage\CostCalculationService;
use Psr\Log\LoggerInterface;

/**
 * One spoken question goes through the user's normal chat pipeline.
 * The answer is added to the live-voice usage row. A spoken answer is not a
 * MESSAGES row: the assistant speaks it, and the spoken transcript is the one
 * reply the chat keeps, so a delegated answer never shows up twice.
 * A picture, video, audio or document cannot be spoken, so that one becomes
 * the same assistant message the typed chat shows ({@see VoiceLiveArtifact}).
 */
final readonly class VoiceLiveDelegationService
{
    private const UNREACHABLE = 'I could not reach the answer. Please try again.';

    public function __construct(
        private MessageProcessor $processor,
        private VoiceLiveUsageService $usage,
        private VoiceTranscriptWriter $transcripts,
        private CostCalculationService $costs,
        private ModelConfigService $modelConfig,
        private UserRepository $users,
        private LoggerInterface $logger,
        private VoiceReplyStamp $replies = new VoiceReplyStamp(),
        private ?VoiceLiveArtifact $artifacts = null,
        private ?VoiceLiveAttachments $attachments = null,
    ) {
    }

    /**
     * With `$say`, each finished sentence of a plain answer is handed over
     * while the model still writes, and the returned text is only what is
     * left to say. Without it the whole answer comes back at once.
     *
     * @param (\Closure(string): void)|null $say
     *
     * @return array{text: string, facts: list<string>, artifact: array<string, mixed>|null, messageId?: int}
     */
    public function answer(VoiceSession $session, VoiceLiveQuestion $question, ?\Closure $say = null): array
    {
        if ($question->isEmpty() || 'ended' === $session->getStatus()) {
            return $this->reply('');
        }

        $user = $this->users->find($session->getUserId());
        if (!$user instanceof User) {
            return $this->reply(self::UNREACHABLE);
        }

        $incognito = $this->usage->isIncognito($session);
        $skipSavedContext = $this->usage->skipsSavedContext($session);
        $message = $this->incoming($session, $user, $question, $incognito);
        $asked = $question->typed && null !== $message->getId() ? ['messageId' => $message->getId()] : [];

        $sentences = null !== $say ? new SpokenSentenceStream($say) : null;

        try {
            $result = $this->processor->process($message, [
                'incognito' => $incognito,
                'disable_memories' => $skipSavedContext,
                'disable_knowledge' => $skipSavedContext,
                'source' => 'live_voice',
                // The caller waits in silence, so the answering model also
                // decides the route: a picture, video or document request
                // hands off to its handler, anything else is answered at once.
                'defer_routing' => true,
                // Without the sorter nobody picks the document route, so the
                // user's own library is searched on every real question.
                ChatKnowledgeContextLoader::SEARCH_USER_KNOWLEDGE => true,
                // A picture or video is billed the moment the provider bills
                // it, exactly like the typed chat.
                'record_media_usage' => true,
                ChatReplyGenerator::ANSWER_LISTENER => null !== $sentences ? $sentences->push(...) : null,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Live voice delegation failed', [
                'session_id' => $session->getId(),
                'error' => $e::class,
            ]);

            return $asked + $this->reply(self::UNREACHABLE);
        }

        if (true !== ($result['success'] ?? false)) {
            return $asked + $this->reply(self::UNREACHABLE);
        }

        $response = is_array($result['response'] ?? null) ? $result['response'] : [];
        $text = trim((string) ($response['content'] ?? ''));
        $cost = $this->charge($session, $user, $response);
        $pending = $incognito ? [] : $this->replies->fromProcess(
            $result,
            $this->usage->chargedAmount($session, $cost->totalCost),
            false !== ($cost->priceSnapshot['price_known'] ?? true),
        );

        $made = $this->artifacts?->capture($session, $message, $result, $pending, $incognito);
        if (null !== $made) {
            return $asked + $this->reply($made['spoken'], $made['artifact']);
        }

        if ('' === $text) {
            return $asked + $this->reply(self::UNREACHABLE);
        }
        if (!$incognito) {
            $this->usage->savePendingReply($session, $pending);
        }

        return $asked + $this->reply($sentences?->rest($text) ?? SpokenSentenceStream::spoken($text));
    }

    /**
     * @param array<string, mixed>|null $artifact
     *
     * @return array{text: string, facts: list<string>, artifact: array<string, mixed>|null}
     */
    private function reply(string $text, ?array $artifact = null): array
    {
        return ['text' => $text, 'facts' => [], 'artifact' => $artifact];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function charge(VoiceSession $session, User $user, array $response): CostResult
    {
        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $prompt = $this->tokens($usage, 'prompt_tokens', 'input_tokens');
        $completion = $this->tokens($usage, 'completion_tokens', 'output_tokens');
        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $modelId = is_numeric($metadata['model_id'] ?? null)
            ? (int) $metadata['model_id']
            : $this->modelConfig->getDefaultModel('CHAT', (int) $user->getId());
        $cost = $this->costs->calculateCost($prompt, $completion, 0, 0, $modelId);
        $this->usage->addAnswer($session, $cost->totalCost, $prompt, $completion);

        return $cost;
    }

    /**
     * @param array<string, mixed> $usage
     */
    private function tokens(array $usage, string $primary, string $fallback): int
    {
        $value = $usage[$primary] ?? $usage[$fallback] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * The row the answer is written for. A spoken question is stored the way
     * the transcript stores it; a typed one is its own row and carries the
     * person's files. An incognito call stores nothing.
     */
    private function incoming(VoiceSession $session, User $user, VoiceLiveQuestion $question, bool $incognito): Message
    {
        $message = null;
        if (!$incognito) {
            $message = $question->typed
                ? $this->transcripts->recordTyped($session, $question->text)
                : $this->transcripts->record($session, [[
                    'role' => 'user',
                    'text' => $question->text,
                    'startMs' => 0,
                    'endMs' => 0,
                ]], title: false);
        }
        $message ??= $this->transient($session, $user, $question->text);
        $this->attachments?->attach($message, $user, $question->fileIds, $incognito || null === $message->getId());

        return $message;
    }

    private function transient(VoiceSession $session, User $user, string $question): Message
    {
        $locale = substr($user->getLocale(), 0, 2);

        return (new Message())
            ->setUserId((int) $user->getId())
            ->setChatId($session->getChatId())
            ->setTrackingId((int) (microtime(true) * 1000))
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WEB')
            ->setTopic('CHAT')
            ->setLanguage(2 === strlen($locale) ? $locale : 'en')
            ->setText($question)
            ->setDirection('IN')
            ->setStatus('processing');
    }
}
