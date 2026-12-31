<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Message\MessageProcessor;
use App\Service\Multitask\Execution\ReplyLanguage;
use App\Service\Multitask\TaskPlanExecutor;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Prompt\FileAsData;
use App\Service\RateLimitService;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\FacadeMeteredChat;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Executes a Saved Task as the owner. Constructor has no Security / OIDC
 * dependency so cron and webhook runs share this path.
 */
final readonly class SavedTaskRunner
{
    /**
     * Topic prefix the chat's "Schedule this" gives the prompt it saves the
     * instruction under (TaskPlanBubble.vue). Everything else is a Task Prompt
     * the user authored as an assistant.
     */
    public const CHAT_INSTRUCTION_TOPIC_PREFIX = 'saved-';

    public function __construct(
        private SavedTaskConfig $config,
        private SavedTaskRepository $tasks,
        private SavedTaskRunRepository $runs,
        private PromptRepository $prompts,
        private UserRepository $users,
        private ChatRepository $chats,
        private EntityManagerInterface $em,
        private MessageProcessor $processor,
        private RateLimitService $rateLimits,
        private TaskPlanStore $planStore,
        private SavedTaskReplyFiles $replyFiles,
        private SavedTaskResultMail $resultMail,
        private LoggerInterface $logger,
        private SavedTaskOutcomeNarrator $outcomeNarrator,
    ) {
    }

    /**
     * Runs the task as its owner. `$messageText` is an OPTIONAL extra
     * instruction for this one run — when blank, the task's stored instruction
     * is used ({@see SavedTaskInstruction}), so "Run now" and scheduled runs
     * never need a synthetic message.
     *
     * A task that is turned off starts by hand only ("Run now" tries a task
     * before it is turned on, or after it was paused). Every automatic start
     * is refused, whatever picked the task: a schedule, a webhook, a mailbox,
     * a watched page or folder.
     *
     * @param array<string, mixed>                $triggerPayload JSON body from an inbound webhook, if any
     * @param list<File>                          $files          files the run works on, attached like files in a chat
     * @param (\Closure(SavedTaskRun): void)|null $started        called once the run is stored, before its first step
     *
     * @return array{run: SavedTaskRun, task: SavedTask}
     *
     * @throws SavedTaskDisabledException when Saved Tasks are off, the task is turned off and the start is automatic, or its agent is paused or archived
     * @throws SavedTaskNotFoundException
     */
    public function run(int $ownerId, int $taskId, string $messageText = '', string $trigger = 'manual', array $triggerPayload = [], array $files = [], ?\Closure $started = null): array
    {
        if (!$this->config->isEnabled($ownerId)) {
            throw new SavedTaskDisabledException();
        }

        $task = $this->tasks->findByIdAndOwner($taskId, $ownerId);
        if (null === $task) {
            throw new SavedTaskNotFoundException();
        }
        if (!$task->isEnabled() && SavedTask::TRIGGER_MANUAL !== $trigger) {
            throw new SavedTaskDisabledException(SavedTaskDisabledException::TASK_OFF);
        }

        $user = $this->ownerWhoCanRun($task, $ownerId);

        $run = $this->open($task, $trigger, $started);

        $limit = $this->rateLimits->checkLimit($user, 'MESSAGES');
        if (empty($limit['allowed'])) {
            return $this->fail($task, $run, $this->outcomeNarrator->notStarted('usage_limit', $user->getLocale()));
        }

        $prompt = $this->prompts->find($task->getPromptId());
        if (!$prompt instanceof Prompt || !$prompt->isEnabled()) {
            return $this->fail($task, $run, $this->outcomeNarrator->notStarted('instruction_missing', $user->getLocale()));
        }

        $text = SavedTaskInstruction::forRun($task, $prompt, $messageText, $trigger);
        if ('' === $text) {
            return $this->fail($task, $run, $this->outcomeNarrator->notStarted('instruction_empty', $user->getLocale()));
        }

        $messageId = null;
        try {
            $chat = $this->ensureChat($task, $user);
            $message = $this->instruction($ownerId, $chat, $text, $files);
            if (SavedTaskInstruction::holdsBroughtText($messageText, $trigger)) {
                $message->setMeta(MessageMeta::KEY_BROUGHT_TEXT, '1');
            }
            $this->em->persist($message);
            $this->em->flush();
            $messageId = $message->getId();

            $result = $this->processor->process($message, $this->processorOptions($task, $prompt, $user, (int) $run->getId(), $triggerPayload));

            $ok = !empty($result['success']);
            $snapshot = null !== $messageId ? $this->planStore->loadCards($messageId) : [];

            // Like the web stream: the IN row records what the sorter decided.
            $classification = is_array($result['classification'] ?? null) ? $result['classification'] : [];
            if (is_string($classification['topic'] ?? null) && '' !== $classification['topic']) {
                $message->setTopic($classification['topic']);
            }
            if (is_string($classification['language'] ?? null) && '' !== $classification['language']) {
                $message->setLanguage($classification['language']);
            }
            $message->setStatus($ok ? 'complete' : Message::STATUS_FAILED);
            $this->em->flush();

            if (!$ok) {
                $error = is_string($result['error'] ?? null) ? $result['error'] : null;
                $reason = $this->outcomeNarrator->failureMessage($result, $snapshot, $error, $user->getLocale());

                return $this->fail($task, $run, $reason, $messageId, $snapshot);
            }

            $this->persistReply($message, $chat, $result);

            $waitingNode = $this->waitingNodeFromResult($result, $snapshot);
            if (null !== $waitingNode) {
                $run->markWaitingApproval($waitingNode, $messageId, $this->waitingSnapshot($task, $result, $snapshot, $triggerPayload));
                $this->runs->save($run);

                return ['run' => $run, 'task' => $task];
            }

            return $this->completeRun($task, $run, $user, $result, $chat, $text, $messageId, $snapshot);
        } catch (\Throwable $e) {
            $this->logger->warning('SavedTaskRunner: run failed', [
                'task_id' => $task->getId(),
                'owner_id' => $ownerId,
                'error' => $e->getMessage(),
            ]);

            // Steps may already have run before the exception; say so instead of
            // claiming nothing happened.
            $snapshot = $this->cardsAfterCrash($messageId);

            return $this->fail(
                $task,
                $run,
                $this->outcomeNarrator->failureMessage([], $snapshot, null, $user->getLocale()),
                $messageId,
                [] !== $snapshot ? $snapshot : null,
            );
        }
    }

    /** @param (\Closure(SavedTaskRun): void)|null $started */
    private function open(SavedTask $task, string $trigger, ?\Closure $started): SavedTaskRun
    {
        $run = new SavedTaskRun((int) $task->getId(), $trigger);
        $this->runs->save($run);
        if (null !== $started) {
            $started($run);
        }
        $run->markRunning();
        $this->runs->save($run);

        return $run;
    }

    /**
     * @param list<File> $files
     */
    private function instruction(int $ownerId, Chat $chat, string $text, array $files): Message
    {
        $now = time();
        $message = new Message();
        $message->setUserId($ownerId);
        $message->setChat($chat);
        $message->setTrackingId($now);
        // Every channel stamps its own rows; without these the task chat
        // rendered the run under "01.01.1970" (BUNIXTIMES defaults to 0).
        $message->setUnixTimestamp($now);
        $message->setDateTime(date('YmdHis', $now));
        $message->setProviderIndex('WEB');
        $message->setMessageType('WEB');
        $message->setTopic('CHAT');
        $message->setText($text);
        $message->setDirection('IN');
        $message->setStatus('processing');
        foreach ($files as $file) {
            $message->addFile($file);
        }

        return $message;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cardsAfterCrash(?int $messageId): array
    {
        if (null === $messageId) {
            return [];
        }
        try {
            return $this->planStore->loadCards($messageId);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * A run must behave like the turn the user typed, tool calls included.
     *
     * "Schedule this" saves the chat instruction under a `saved-*` prompt. Such
     * a run goes through the AI sorter exactly like the original turn — web
     * search vote, memories, language, multi-step vote — and TaskPlanExecutor
     * replays the task's pinned steps by `saved_task_id`. Pinning the prompt
     * as a fixed topic instead skipped the sorter, so the rerun lost the web
     * search and memory lookups the manual request had.
     *
     * A task built on a real Task Prompt (an assistant) keeps the fixed topic:
     * there the prompt IS the behaviour the user wants to run. A schedule of
     * such an assistant orders a web search (`schedule_search`); the
     * assistant's internet opt-out and media topics still refuse it.
     * `saved_task` keeps the run plannable (multi-step tasks must run their
     * DAG, not degrade to chat).
     *
     * @param array<string, mixed> $triggerPayload
     *
     * @return array<string, mixed>
     */
    private function processorOptions(SavedTask $task, Prompt $prompt, User $owner, ?int $runId = null, array $triggerPayload = []): array
    {
        $options = [
            'saved_task' => true,
            'saved_task_id' => (int) $task->getId(),
            'saved_task_name' => $task->getName(),
            FileAsData::OPTION => true,
            AiChatUsageMeter::USAGE_SOURCE => 'SAVED_TASK',
        ] + ReplyLanguage::optionFor($owner->getPreferredLanguage());
        if ([] !== $triggerPayload) {
            $options['trigger_payload'] = $triggerPayload;
        }
        $options += SavedTaskAgentPin::startOptions($task, $prompt);
        $agentId = (int) ($options['agentId'] ?? 0);
        // A schedule is an order, not a chat turn the sorter may shrug off.
        // Internet still off on the assistant blocks the search later; media
        // topics never search. A chat "schedule this" has no assistant id
        // and keeps the sorter's vote.
        if (SavedTask::TRIGGER_SCHEDULE === $task->getTriggerType() && $agentId > 0) {
            $options['schedule_search'] = true;
        }
        if (null !== $runId) {
            $options['saved_task_run_id'] = $runId;
        }
        $options['allow_unattended'] = $task->allowsUnattended();

        return $options;
    }

    private function ownerWhoCanRun(SavedTask $task, int $ownerId): User
    {
        $agent = $this->em->getRepository(Agent::class)->findOneBy([
            'promptId' => $task->getPromptId(),
            'ownerId' => $ownerId,
        ]);
        if ($agent instanceof Agent && $agent->isPaused()) {
            throw new SavedTaskDisabledException(SavedTaskDisabledException::AGENT_PAUSED);
        }
        // Archiving turns off the tasks the agent's triggers made. Its owner
        // can still press "Run now" on one, turn it on again, or have another
        // task on the same prompt: none of them starts while it is archived.
        if ($agent instanceof Agent && $agent->isArchived()) {
            throw new SavedTaskDisabledException(SavedTaskDisabledException::AGENT_ARCHIVED);
        }

        $user = $this->users->find($ownerId);
        if (!$user instanceof User || !$user->isActive()) {
            $task->setEnabled(false);
            $this->tasks->save($task);
            throw new SavedTaskDisabledException(SavedTaskDisabledException::NO_ACCOUNT);
        }

        return $user;
    }

    /**
     * @param list<array<string, mixed>>|array<string, mixed>|null $snapshot
     *
     * @return array{run: SavedTaskRun, task: SavedTask}
     */
    private function fail(SavedTask $task, SavedTaskRun $run, string $error, ?int $messageId = null, ?array $snapshot = null): array
    {
        $wasEnabled = $task->isEnabled();
        $run->markFailed($error, $messageId, null !== $snapshot ? ['cards' => $snapshot] : null);
        $task->recordFailure();
        $this->runs->save($run);
        $this->tasks->save($task);

        if (null !== $messageId) {
            $message = $this->em->find(Message::class, $messageId);
            if ($message instanceof Message && in_array($message->getStatus(), ['processing', 'queued'], true)) {
                $message->setStatus(Message::STATUS_FAILED);
                $this->em->flush();
            }
        }

        // The owner hears when this failure paused the task, not on every
        // try of a task that is paused already.
        if ($wasEnabled && $task->isAutoPaused()) {
            $this->notifyPaused($task, $error);
        }

        return ['run' => $run, 'task' => $task];
    }

    /**
     * Persists the assistant reply into the task's chat. Every channel persists
     * its own OUT message (web streaming, WhatsApp, queue worker) — without
     * this, the task chat showed the incoming instruction and nothing else.
     *
     * @param array<string, mixed> $result
     */
    private function persistReply(Message $incoming, Chat $chat, array $result): void
    {
        $response = is_array($result['response'] ?? null) ? $result['response'] : [];
        $content = is_string($response['content'] ?? null) ? trim($response['content']) : '';
        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $file = is_array($metadata['file'] ?? null) ? $metadata['file'] : null;

        // Persist as long as there is ANY output — a generated file without
        // accompanying text must still show up in the task's chat.
        if ('' === $content && null === $file) {
            return;
        }
        $classification = is_array($result['classification'] ?? null) ? $result['classification'] : [];
        $language = is_string($classification['language'] ?? null) && '' !== $classification['language']
            ? $classification['language']
            : 'en';

        $now = time();
        $out = new Message();
        $out->setUserId($incoming->getUserId());
        $out->setChat($chat);
        $out->setTrackingId($incoming->getTrackingId());
        $out->setUnixTimestamp($now);
        $out->setDateTime(date('YmdHis', $now));
        $out->setProviderIndex('WEB');
        $out->setMessageType('WEB');
        $out->setTopic('CHAT');
        $out->setLanguage($language);
        $out->setText($content);
        $out->setDirection('OUT');
        $out->setStatus('complete');
        $this->replyFiles->putOn($out, $file);
        $this->em->persist($out);
        // MessageMeta copies the message id on setMeta(), so the OUT message
        // must be flushed (id assigned) BEFORE any metadata is attached.
        $this->em->flush();

        if (!empty($metadata['provider'])) {
            $out->setMeta('ai_chat_provider', (string) $metadata['provider']);
        }
        if (!empty($metadata['model'])) {
            $out->setMeta('ai_chat_model', (string) $metadata['model']);
        }
        if (!empty($metadata['model_id'])) {
            $out->setMeta('ai_chat_model_id', (string) $metadata['model_id']);
        }
        if (!empty($classification['sorting_model_name'])) {
            $out->setMeta('ai_sorting_model', (string) $classification['sorting_model_name']);
        }
        $this->persistTaskPlanMeta($out, $metadata);
        $this->persistWebSearchMeta($incoming, $out, $result, $metadata);

        $this->em->flush();

        $files = is_array($metadata['files'] ?? null) && [] !== $metadata['files'] ? $metadata['files'] : [$file];
        $this->replyFiles->register($out, $files, is_string($metadata['provider'] ?? null) ? $metadata['provider'] : null);
    }

    /**
     * Mirror StreamController: the Sources dropdown reads
     * `web_search_query` / `web_search_results_count` from the message. The
     * results themselves are already in BSEARCHRESULTS (saved by the
     * processor or WebSearchRunner); without these metas the task chat showed
     * the run without the sources the manual turn had.
     *
     * @param array<string, mixed> $result   processor result
     * @param array<string, mixed> $metadata handler response metadata
     */
    private function persistWebSearchMeta(Message $incoming, Message $out, array $result, array $metadata): void
    {
        $searchResults = RunWebSearch::found($metadata, $result['search_results'] ?? null);
        if (null === $searchResults) {
            return;
        }

        $query = is_string($searchResults['query'] ?? null) ? $searchResults['query'] : '';
        $count = (string) count($searchResults['results']);
        foreach ([$incoming, $out] as $row) {
            $row->setMeta('web_search_query', $query);
            $row->setMeta('web_search_results_count', $count);
        }
    }

    /**
     * Mirror what the web stream persists for a DAG turn: the per-step render
     * cards (`task_plan`), the multitask flag and the executed definition.
     * Without these the task chat showed the run as a bare text answer even
     * though every step ran — indistinguishable from a degraded chat reply,
     * and "Schedule this" from the task chat could not pin the steps again.
     *
     * @param array<string, mixed> $metadata handler response metadata
     */
    private function persistTaskPlanMeta(Message $out, array $metadata): void
    {
        $render = $metadata['task_plan_render'] ?? null;
        if (is_array($render) && is_array($render['cards'] ?? null) && [] !== $render['cards']) {
            $encoded = json_encode($render, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            if (false !== $encoded) {
                $out->setMeta('multitask', '1');
                $out->setMeta('task_plan', $encoded);
            }
        }

        $definition = $metadata[TaskPlanExecutor::PLAN_DEFINITION_KEY] ?? null;
        if (is_array($definition) && is_array($definition['tasks'] ?? null) && [] !== $definition['tasks']) {
            $encoded = json_encode($definition, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            if (false !== $encoded) {
                $out->setMeta(TaskPlanExecutor::PLAN_DEFINITION_META, $encoded);
            }
        }
    }

    /**
     * What the resume needs besides the step cards. It re-resolves step
     * inputs, so a webhook-started run needs its starting event again or
     * `from: trigger` values come back null. A task without steps of its own
     * ran the plan the planner made for this run, which the task cannot
     * rebuild, so the run keeps that plan.
     *
     * @param array<string, mixed>       $result
     * @param list<array<string, mixed>> $snapshot
     * @param array<string, mixed>       $triggerPayload
     *
     * @return array<string, mixed>
     */
    private function waitingSnapshot(SavedTask $task, array $result, array $snapshot, array $triggerPayload): array
    {
        $waiting = [] !== $snapshot ? ['cards' => $snapshot] : [];
        if ([] !== $triggerPayload) {
            $waiting['trigger_payload'] = $triggerPayload;
        }
        // The steps after the pause run with the agent of the steps before
        // it, and without one when those had none.
        $waiting += SavedTaskAgentPin::runAgent(is_array($result['classification'] ?? null) ? $result['classification'] : []);
        $definition = $result['response']['metadata'][TaskPlanExecutor::PLAN_DEFINITION_KEY] ?? null;
        if (null === $task->getGraph() && is_array($definition) && [] !== ($definition['tasks'] ?? [])) {
            $waiting[SavedTaskPlanFactory::RUN_PLAN] = $definition;
        }

        return $waiting;
    }

    /**
     * @param array<string, mixed>                            $result
     * @param list<array<string, mixed>>|array<string, mixed> $snapshot
     */
    private function waitingNodeFromResult(array $result, array $snapshot): ?string
    {
        $response = is_array($result['response'] ?? null) ? $result['response'] : [];
        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $multitask = is_array($metadata['multitask'] ?? null) ? $metadata['multitask'] : [];
        $statuses = is_array($multitask['node_statuses'] ?? null) ? $multitask['node_statuses'] : [];
        foreach ($statuses as $nodeId => $status) {
            if ('waiting_approval' === $status && is_string($nodeId)) {
                return $nodeId;
            }
        }
        $cards = is_array($snapshot['cards'] ?? null) ? $snapshot['cards'] : $snapshot;
        foreach ($cards as $card) {
            if (is_array($card) && 'waiting_approval' === ($card['state'] ?? null) && is_string($card['nodeId'] ?? $card['node_id'] ?? null)) {
                return (string) ($card['nodeId'] ?? $card['node_id']);
            }
        }

        return null;
    }

    private function ensureChat(SavedTask $task, User $user): Chat
    {
        if (null !== $task->getChatId()) {
            $existing = $this->chats->find($task->getChatId());
            if ($existing instanceof Chat && $existing->getUserId() === $user->getId()) {
                return $existing;
            }
        }

        $chat = new Chat();
        $chat->setUserId((int) $user->getId());
        $chat->setTitle($task->getName());
        $chat->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();
        $chatId = $chat->getId();
        if (null === $chatId) {
            throw new \RuntimeException('Chat persist did not assign an id');
        }
        $task->setChatId($chatId);
        $this->tasks->save($task);

        return $chat;
    }

    /**
     * The model call is already on the usage log when the facade metered it.
     * This row only counts the run against the message allowance. A call the
     * facade did not see is recorded in full, from the processor metadata.
     *
     * @param array<string, mixed> $result
     */
    private function recordRun(User $user, array $result, Chat $chat, string $text): void
    {
        $metadata = is_array($result['response']['metadata'] ?? null) ? $result['response']['metadata'] : [];
        \App\Service\Usage\LegacyUsageWriter::record($this->rateLimits, $user, 'MESSAGES', FacadeMeteredChat::messages(
            $metadata,
            'SAVED_TASK',
            $text,
            (string) ($result['response']['content'] ?? ''),
            ['chat_id' => $chat->getId()],
        ));
    }

    /**
     * Counts the run, delivers the reply when the task chose email, and
     * closes the books. A result that should have been mailed but could not
     * be is a failed run, never a silent success, and so is a run in which
     * no step succeeded.
     *
     * @param array<string, mixed>                            $result
     * @param list<array<string, mixed>>|array<string, mixed> $snapshot
     *
     * @return array{run: SavedTaskRun, task: SavedTask}
     */
    private function completeRun(SavedTask $task, SavedTaskRun $run, User $user, array $result, Chat $chat, string $text, ?int $messageId, array $snapshot): array
    {
        // The run was served, whatever its steps did: it counts against the
        // message allowance like every other run.
        $this->recordRun($user, $result, $chat, $text);

        // The reply in the chat already says what went wrong. The run itself
        // must not read as a success: it counts toward the auto-pause.
        $nothingSucceeded = $this->outcomeNarrator->nothingSucceeded($result, $snapshot, $user->getLocale());
        if (null !== $nothingSucceeded) {
            return $this->fail($task, $run, $nothingSucceeded, $messageId, $snapshot);
        }

        $content = $result['response']['content'] ?? null;
        $metadata = $result['response']['metadata'] ?? null;
        $mailError = $this->resultMail->deliver($task, $user, is_string($content) ? $content : '', RunWebSearch::found(is_array($metadata) ? $metadata : [], $result['search_results'] ?? null));
        if (null !== $mailError) {
            return $this->fail($task, $run, $mailError, $messageId, $snapshot);
        }

        $run->markCompleted($messageId, [] !== $snapshot ? ['cards' => $snapshot] : null);
        $task->recordSuccess();
        $this->runs->save($run);
        $this->tasks->save($task);
        if (null !== $task->getId()) {
            $this->runs->prune($task->getId(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        }

        return ['run' => $run, 'task' => $task];
    }

    private function notifyPaused(SavedTask $task, string $reason): void
    {
        $user = $this->users->find($task->getOwnerId());
        if ($user instanceof User) {
            $this->resultMail->pauseNotice($task, $user, $reason);
        }
    }
}
