<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Message\Routing\RoutingHandoffResolver;
use App\Service\ModelConfigService;
use App\Service\Vision\VisionModelResolver;

/**
 * Whether one streamed web chat turn runs on the loop.
 *
 * Only a plain turn of a signed-in person in a chat they may write in, whose
 * chat model calls tools ({@see ChatLoopModels}), does; an incognito turn too,
 * when its tab sent the session that will own the run ({@see INCOGNITO_SESSION}),
 * and a guest's turn in the guest's chat (PJ84). "Again with" another
 * model runs on the loop when that model calls tools; it answers the same
 * question again with the same tools. The widget, agents, saved tasks,
 * "Continue", document
 * replies and a deferred routing decision keep today's path, as does every
 * turn while the loop is off. The answer does not change within a turn: the
 * auto-research gate, the search, the task planner and the chat handler all
 * ask, and all get the answer the first one got.
 */
final readonly class ChatLoopGate
{
    /** Set by the web chat stream on the options of a streamed turn. */
    public const OPTION = 'chat_loop_stream';

    /** The SHA-256 of the incognito session of the tab that sent an incognito turn. */
    public const INCOGNITO_SESSION = 'incognito_session';

    private const EXCLUDING_OPTIONS = ['is_widget_mode', 'is_continuation', 'agentId', 'saved_task_id'];

    /** Classic, its reply is a machine-readable file envelope. On the loop the run makes the file with a tool. */
    private const DOCUMENT_TOPIC = 'officemaker';

    private const FILE_INTENT = 'file_analysis';

    /** Classic, the media handler makes the one file and nothing else. On the loop the run makes it with a tool, beside whatever else was asked. */
    private const MEDIA_INTENTS = ['image_generation', 'video_generation', 'text2sound'];

    private const CHAT_TOPIC = 'general';

    /** @var \WeakMap<Message, bool> forgotten with the message, so a worker never reuses an answer */
    private \WeakMap $decided;

    public function __construct(
        private ChatLoopConfig $config,
        private ModelConfigService $models,
        private ChatLoopModels $loopModels,
        private ModelRepository $modelRows,
        private ChatRunStartBudget $budget,
        private ?VisionModelResolver $vision = null,
    ) {
        $this->decided = new \WeakMap();
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    public function forTurn(Message $message, array $options, array $classification): bool
    {
        return $this->decided[$message] ??= $this->decide($message, $options, $classification);
    }

    /**
     * A loop turn with files is a chat turn (§0 #166): the run gets the
     * files by ID and reads them itself, so the file analysis handler does
     * not answer it. A loop turn that asks for a document is one too
     * (§0 #186): the run makes, changes, converts and joins files with its
     * tools, so it reads the chat prompt and not the file envelope's. So is
     * a turn that asks for a picture, a film or speech: "a picture in a Word
     * file" would lose the file on the media handler.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     *
     * @return array<string, mixed>
     */
    public function classified(Message $message, array $options, array $classification): array
    {
        $intent = $classification['intent'] ?? null;
        $rerouted = self::FILE_INTENT === $intent || self::DOCUMENT_TOPIC === ($classification['topic'] ?? null)
            || \in_array($intent, self::MEDIA_INTENTS, true);
        if (!$rerouted || !$this->forTurn($message, $options, $classification)) {
            return $classification;
        }

        return ['topic' => self::CHAT_TOPIC, 'intent' => 'chat'] + $classification;
    }

    /**
     * The limit that keeps the payer from paying for a long answer (its first
     * call and the wrap-up reserve), or null. Asked once the turn is on the loop.
     *
     * @param list<array<string, mixed>> $messages
     */
    public function holdsBack(User $payer, ?Model $model, array $messages): ?ChatRunEnd
    {
        return $this->budget->holdsBack($payer, $model, $messages);
    }

    /** The price a run of this model estimates its calls with. */
    public function rates(?Model $model): ?ChatRunRates
    {
        return $this->budget->rates($model);
    }

    /**
     * A loop turn's pictures go to the vision model through a tool when one is set.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    public function picturesByTool(Message $message, array $options, array $classification): bool
    {
        return $this->forTurn($message, $options, $classification) && true === $this->vision?->isAvailable(Message::personOf($message));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    private function decide(Message $message, array $options, array $classification): bool
    {
        if (true !== ($options[self::OPTION] ?? false) || 'IN' !== $message->getDirection()
            || !self::ownsWhere($message, $options)
            || RoutingHandoffResolver::isDeferred($classification)) {
            return false;
        }
        foreach (self::EXCLUDING_OPTIONS as $option) {
            if (!empty($options[$option])) {
                return false;
            }
        }
        if (!$this->config->allows(Message::personOf($message))) {
            return false;
        }

        return $this->loopModels->loops($this->model($message, $options));
    }

    /**
     * The person's own chat, or for an incognito turn no chat and the tab's session.
     *
     * @param array<string, mixed> $options
     */
    private static function ownsWhere(Message $message, array $options): bool
    {
        if (!empty($options['incognito'])) {
            return null === $message->getChat() && null === $message->getId()
                && IncognitoSecret::isHash($options[self::INCOGNITO_SESSION] ?? null);
        }

        return null !== $message->getChat() && $message->getChat()->getUserId() === $message->getUserId();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function model(Message $message, array $options): ?Model
    {
        $modelId = $options['override_model_id'] ?? $options['model_id'] ?? null;
        if (!\is_int($modelId) || $modelId < 1) {
            $modelId = $this->models->getDefaultModel('CHAT', $this->models->getEffectiveUserIdForMessage($message));
        }

        return null === $modelId ? null : $this->modelRows->find($modelId);
    }
}
