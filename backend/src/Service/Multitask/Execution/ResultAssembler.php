<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Message\GeneratedMediaTextRenderer;
use App\Service\Message\PlaceholderReply;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;

/**
 * Turns the executed node results into one final response: user-facing text +
 * the collected file attachments, plus per-node status for persistence.
 *
 * The reply node (`plan.replyNode`) provides the user-facing text and files. For
 * a `compose_reply` node its runner has already gathered text + attachments from
 * its dependencies. On partial failure the assembler degrades to a best-effort
 * answer (any successful text) with a short error note rather than crashing.
 */
final class ResultAssembler
{
    /**
     * Shown while a step is waiting for a decision. The tool has not run.
     */
    private const WAITING_TEXT = [
        'en' => 'Waiting for your approval. Nothing has been sent yet.',
        'de' => 'Warte auf deine Freigabe. Es wurde noch nichts gesendet.',
        'es' => 'Esperando tu aprobación. Todavía no se ha enviado nada.',
        'fr' => 'En attente de votre approbation. Rien n’a encore été envoyé.',
        'tr' => 'Onayın bekleniyor. Henüz bir şey gönderilmedi.',
    ];

    /**
     * A research step is still working. Closing the window does not stop it,
     * and nothing is waiting for a decision.
     */
    private const RESEARCH_WAITING = [
        'en' => 'Research is still running. You can close this window. The report appears in this chat, and the next step runs when it is ready.',
        'de' => 'Die Recherche läuft noch. Du kannst dieses Fenster schließen. Der Bericht erscheint in diesem Chat, und der nächste Schritt startet, wenn er fertig ist.',
        'es' => 'La investigación sigue en curso. Puedes cerrar esta ventana. El informe aparece en este chat, y el siguiente paso empieza cuando está listo.',
        'fr' => 'La recherche est encore en cours. Vous pouvez fermer cette fenêtre. Le rapport apparaît dans ce chat, et l’étape suivante démarre quand il est prêt.',
        'tr' => 'Araştırma sürüyor. Bu pencereyi kapatabilirsin. Rapor bu sohbette görünür ve hazır olunca sonraki adım çalışır.',
    ];

    /**
     * Appended by {@see bestEffort()} when the only text left is material a
     * later step was to work with (a folder read, extracted text): the answer
     * itself was not made, and the reply must say so.
     */
    private const NOT_FINISHED_TEXT = [
        'en' => 'I could not finish the answer.',
        'de' => 'Ich konnte die Antwort nicht fertigstellen.',
        'es' => 'No pude terminar la respuesta.',
        'fr' => 'Je n’ai pas pu terminer la réponse.',
        'tr' => 'Yanıtı tamamlayamadım.',
    ];

    /** Steps whose text is input for a later step, never an answer on its own. */
    private const INPUT_CAPABILITIES = [
        Capability::FolderFetch,
        Capability::ExtractText,
    ];

    /**
     * Steps whose text is written for a model, not for the person. When a
     * later step failed and says so itself, that sentence is the reply and
     * this text is left out.
     */
    private const MATERIAL_CAPABILITIES = [
        ...self::INPUT_CAPABILITIES,
        Capability::WebSearch,
        Capability::UrlFetch,
    ];

    /**
     * Appended by {@see bestEffort()} for each failed visible step when the
     * reply node produced nothing. `{label}` and `{error}` stay in this order
     * in every language so the sentence does not depend on grammar around them.
     */
    private const FAILED_STEP_TEXT = [
        'en' => 'One step could not be completed: {label}. {error}',
        'de' => 'Ein Schritt konnte nicht abgeschlossen werden: {label}. {error}',
        'es' => 'No se pudo completar un paso: {label}. {error}',
        'fr' => "Une étape n'a pas pu être terminée : {label}. {error}",
        'tr' => 'Bir adım tamamlanamadı: {label}. {error}',
    ];

    /**
     * @return array{
     *     content: string,
     *     files: list<array<string, mixed>>,
     *     metadata: array<string, mixed>,
     *     node_statuses: array<string, string>,
     *     node_job_keys: array<string, string>,
     *     partial_failure: bool,
     *     all_failed: bool
     * }
     */
    public function assemble(TaskPlan $plan, NodeContext $context): array
    {
        $statuses = [];
        $jobKeys = [];
        $successCount = 0;
        $failureCount = 0;
        $inProgressCount = 0;
        foreach ($plan->nodes as $node) {
            $result = $context->getResult($node->id);
            $status = null !== $result ? $result->status : NodeStatus::Pending;
            $statuses[$node->id] = $status->value;
            if (null !== $result) {
                $mediaJob = $result->metadata['media_job'] ?? null;
                if (is_array($mediaJob) && is_string($mediaJob['job_id'] ?? null) && '' !== $mediaJob['job_id']) {
                    $jobKeys[$node->id] = $mediaJob['job_id'];
                }
            }
            if (NodeStatus::Done === $status || NodeStatus::Stopped === $status) {
                ++$successCount;
            } elseif (NodeStatus::Failed === $status) {
                ++$failureCount;
            } elseif (NodeStatus::Running === $status || NodeStatus::Pending === $status || NodeStatus::WaitingApproval === $status) {
                // A node still running (async media detached to a background job)
                // or pending (blocked by such a dependency) means the plan is
                // IN PROGRESS, not failed. Counting these as failures made
                // `all_failed` true for async media plans, which triggered the
                // legacy fallback and a second, duplicate generation (#1218).
                // waiting_approval is the same: the run is paused, not dead.
                ++$inProgressCount;
            }
        }

        // Only a genuinely dead plan — nothing succeeded AND nothing is still
        // in progress (every node settled as Failed/Skipped) — warrants the
        // legacy fallback. A single Running/Pending node keeps the plan alive.
        $allFailed = 0 === $successCount && 0 === $inProgressCount;
        $replyResult = $context->getResult($plan->replyNode);

        // A reply node that SUCCEEDED but produced neither text nor files (e.g.
        // an authored compose_reply without wired inputs) must not yield a
        // blank answer — recover from the other nodes like on a failure.
        $replyHasOutput = null !== $replyResult && $replyResult->isSuccessful()
            && ('' !== ($replyResult->text ?? '') || [] !== $replyResult->files);

        if ($replyHasOutput) {
            $content = $replyResult->text ?? '';
            $files = $this->withCalendarFiles($plan, $context, $replyResult->files);
            $metadata = $replyResult->metadata;
        } else {
            // Best-effort recovery: use the last successful textual node + its files.
            [$content, $files, $metadata] = $this->bestEffort($plan, $context);
        }

        $partialFailure = $failureCount > 0 || (null !== $replyResult && !$replyResult->isSuccessful());

        // `no_step_succeeded` rides along for a caller that gets the handler result only (a Saved Task run).
        $metadata['multitask'] = ['node_statuses' => $statuses, 'partial_failure' => $partialFailure, 'no_step_succeeded' => $this->noStepSucceeded($plan, $statuses, $allFailed)];

        // Issue #1197: the reply node is frequently `compose_reply`, whose
        // runner carries NO provider/model metadata, so the inference provider
        // that actually produced the answer (e.g. groq) is dropped and the chat
        // bubble falls back to a wrong/default avatar. Backfill the chat-model
        // meta from the last successful node that recorded a provider (the node
        // closest to the final answer in execution order), so StreamController
        // persists the real ai_chat_provider/model.
        if (empty($metadata['provider'])) {
            foreach ($plan->topologicalOrder() as $node) {
                $nodeResult = $context->getResult($node->id);
                if (null === $nodeResult || !$nodeResult->isSuccessful()) {
                    continue;
                }
                $nodeProvider = $nodeResult->metadata['provider'] ?? null;
                if (!is_string($nodeProvider) || '' === $nodeProvider) {
                    continue;
                }
                // Last provider-bearing node wins (do not break): it is the one
                // that produced the user-facing answer text.
                $metadata['provider'] = $nodeProvider;
                if (isset($nodeResult->metadata['model'])) {
                    $metadata['model'] = $nodeResult->metadata['model'];
                }
                if (isset($nodeResult->metadata['model_id'])) {
                    $metadata['model_id'] = $nodeResult->metadata['model_id'];
                }
            }
        }

        $metadata = NodeUsageFold::into($plan, $context, $metadata);

        // Propagate web_search results from the first successful WebSearch node
        // into the top-level metadata so StreamController can set the
        // web_search_query/count metas and populate the Sources dropdown.
        // The replyNode is typically chat/summarize/compose_reply and does NOT
        // carry search_results in its own metadata, which is why DAG turns were
        // missing the Sources dropdown (issue: QA feedback PR #1076).
        if (!isset($metadata['rag_sources'])) {
            foreach ($plan->nodes as $node) {
                $ragNodeResult = $context->getResult($node->id);
                if (null === $ragNodeResult || !$ragNodeResult->isSuccessful()) {
                    continue;
                }
                $refs = $ragNodeResult->metadata['rag_sources'] ?? null;
                if (is_array($refs) && [] !== $refs) {
                    $metadata['rag_sources'] = $refs;
                    break;
                }
            }
        }

        if (!isset($metadata['search_results'])) {
            foreach ($plan->nodes as $node) {
                if (Capability::WebSearch !== $node->capability) {
                    continue;
                }
                $searchNodeResult = $context->getResult($node->id);
                if (null === $searchNodeResult || !$searchNodeResult->isSuccessful()) {
                    continue;
                }
                $sr = $searchNodeResult->metadata['search_results'] ?? null;
                if (is_array($sr) && !empty($sr['results'])) {
                    $metadata['search_results'] = $sr;
                    break;
                }
            }
        }

        // Persist the per-node render state so the frontend can rebuild the
        // task cards on reload without another round-trip. Only non-hidden
        // nodes (uiKind !== 'hidden') produce visible cards — compose_reply
        // is the assembler and never has its own card.
        $renderCards = [];
        foreach ($plan->nodes as $node) {
            if ('hidden' === $node->capability->uiKind()) {
                continue;
            }
            $nodeResult = $context->getResult($node->id);
            $nodeStatus = null !== $nodeResult ? $nodeResult->status->value : 'pending';
            $card = [
                'nodeId' => $node->id,
                'capability' => $node->capability->value,
                'kind' => $node->capability->uiKind(),
                'state' => $nodeStatus,
                'depends_on' => $node->dependsOn,
            ];
            if (null !== $nodeResult) {
                if ('search' === $node->capability->uiKind()) {
                    // Store a compact summary (query + count) instead of the full
                    // formatted text dump. The full results are available via the
                    // Sources dropdown on the message body — showing a 10-item dump
                    // in the task card is verbose and redundant (QA feedback #1076).
                    $srMeta = $nodeResult->metadata['search_results'] ?? null;
                    $srQuery = is_string($nodeResult->metadata['query'] ?? null) ? $nodeResult->metadata['query'] : '';
                    $srCount = is_array($srMeta) && is_array($srMeta['results'] ?? null)
                        ? count($srMeta['results'])
                        : 0;
                    if ('' !== $srQuery) {
                        $card['query'] = $srQuery;
                    }
                    if ($srCount > 0) {
                        $card['resultsCount'] = $srCount;
                    }
                } elseif (null !== $nodeResult->text && '' !== $nodeResult->text) {
                    $card['text'] = $nodeResult->text;
                    // #1229 smart collapse: a text card whose prose is already
                    // contained in the final assembled answer is REDUNDANT — the
                    // body is the canonical answer surface, so the frontend
                    // collapses the card to its header. A card with unique
                    // content (the reply is just a short connector) stays open.
                    if ($this->isRedundantText($nodeResult->text, $content)) {
                        $card['redundant'] = true;
                    }
                }
                // First file from this node provides the media url/type for the card.
                $firstFile = $nodeResult->firstFile();
                if (null !== $firstFile && isset($firstFile['path'])) {
                    $card['url'] = (string) $firstFile['path'];
                    $card['type'] = isset($firstFile['type']) ? (string) $firstFile['type'] : $node->capability->uiKind();
                }
                if (null !== $nodeResult->error && '' !== $nodeResult->error) {
                    $card['error'] = $nodeResult->error;
                }
                if (true === ($nodeResult->metadata['used_workspace'] ?? false)) {
                    $card['used_workspace'] = true;
                }
                $card = $this->withNodeDiagnostics(array_merge($card, CardTrace::fromResult($nodeResult)), $nodeResult->metadata);
                $query = $nodeResult->metadata['query'] ?? null;
                if (is_string($query) && '' !== $query && !isset($card['query'])) {
                    $card['query'] = $query;
                }
                $mediaJob = $nodeResult->metadata['media_job'] ?? null;
                if (is_array($mediaJob) && is_string($mediaJob['job_id'] ?? null) && '' !== $mediaJob['job_id']) {
                    $card['job_id'] = $mediaJob['job_id'];
                }
                $askUser = $nodeResult->metadata['ask_user'] ?? null;
                if (is_array($askUser)) {
                    $card['ask_user'] = $askUser;
                }
            }
            $renderCards[] = $card;
        }

        $metadata['task_plan_render'] = [
            'reply_node' => $plan->replyNode,
            'cards' => $renderCards,
        ];

        return [
            'content' => $content,
            'files' => $files,
            'metadata' => $metadata,
            'node_statuses' => $statuses,
            'node_job_keys' => $jobKeys,
            'partial_failure' => $partialFailure,
            'all_failed' => $allFailed,
        ];
    }

    /**
     * True when no step a person sees finished and none is still running.
     * The hidden reply step does not count: it also runs to explain a step
     * whose remote system answered with an error, and a run that only
     * explains its own failure has not done what was asked. The same holds
     * for a step the person sees that answers in words (`chat`, `summarize`,
     * `translate`, `rag_query`) and had only failed steps to work with
     * ({@see AnswerSteps::onlyExplainsFailure()}). A plan without a visible
     * step is judged by all its nodes.
     *
     * @param array<string, string> $statuses node id => status value
     */
    private function noStepSucceeded(TaskPlan $plan, array $statuses, bool $allFailed): bool
    {
        $steps = 0;
        foreach ($plan->nodes as $node) {
            if ('hidden' === $node->capability->uiKind()) {
                continue;
            }
            ++$steps;
            $status = NodeStatus::tryFrom($statuses[$node->id] ?? '');
            if (NodeStatus::Failed !== $status && NodeStatus::Skipped !== $status && !AnswerSteps::onlyExplainsFailure($plan, $node, $statuses)) {
                return false;
            }
        }

        return $steps > 0 || $allFailed;
    }

    /**
     * The reply's files, plus each calendar file a step made that the reply
     * does not carry. The planner often leaves `attachments` off the reply
     * step of an appointment, although the .ics is what the person asked for
     * and only a file on the reply can be downloaded later. It goes after the
     * reply's own files, because the first one is the answer's main file.
     *
     * Calendar steps only. The file of another step may be material for the
     * next one (a picture for a document), and the planner names those.
     *
     * @param list<array<string, mixed>> $files
     *
     * @return list<array<string, mixed>>
     */
    private function withCalendarFiles(TaskPlan $plan, NodeContext $context, array $files): array
    {
        $carried = array_column($files, 'path');
        foreach ($plan->nodes as $node) {
            $result = Capability::CalendarEvent === $node->capability ? $context->getResult($node->id) : null;
            if (null === $result || !$result->isSuccessful()) {
                continue;
            }
            foreach ($result->files as $file) {
                if (!in_array($file['path'] ?? null, $carried, true)) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    private function waitingSentence(TaskPlan $plan, NodeContext $context, string $language): string
    {
        foreach ($plan->nodes as $node) {
            $result = $context->getResult($node->id);
            if (null !== $result && $result->isWaitingApproval() && Capability::Research === $node->capability) {
                return self::RESEARCH_WAITING[$language] ?? self::RESEARCH_WAITING['en'];
            }
        }

        return self::WAITING_TEXT[$language] ?? self::WAITING_TEXT['en'];
    }

    private function isWaitingForApproval(TaskPlan $plan, NodeContext $context): bool
    {
        foreach ($plan->nodes as $node) {
            $result = $context->getResult($node->id);
            if (null !== $result && $result->isWaitingApproval()) {
                return true;
            }
        }

        return false;
    }

    /**
     * A node still running (async media) or never started (blocked by one)
     * means the reply is not a failure — do not use the degraded fallback.
     */
    private function isInProgress(TaskPlan $plan, NodeContext $context): bool
    {
        foreach ($plan->nodes as $node) {
            $result = $context->getResult($node->id);
            if (null === $result || $result->isRunning() || NodeStatus::Pending === $result->status) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prefer the single-task generating token so reload, history and channels
     * share one placeholder. Non-media in-progress steps stay empty — the
     * task card is the surface.
     */
    private function inProgressContent(TaskPlan $plan, NodeContext $context): string
    {
        foreach ($plan->topologicalOrder() as $node) {
            $result = $context->getResult($node->id);
            if (null === $result || !$result->isRunning()) {
                continue;
            }
            $type = $this->mediaTypeFrom($node, $result);
            if (null !== $type) {
                return GeneratedMediaTextRenderer::generatingMarker($type);
            }
        }

        return '';
    }

    private function mediaTypeFrom(TaskNode $node, NodeResult $result): ?string
    {
        $mediaJob = $result->metadata['media_job'] ?? null;
        if (is_array($mediaJob) && is_string($mediaJob['type'] ?? null) && '' !== $mediaJob['type']) {
            $type = strtolower($mediaJob['type']);
            if (in_array($type, ['image', 'video', 'audio'], true)) {
                return $type;
            }
        }
        $kind = $node->capability->uiKind();
        if (in_array($kind, ['image', 'video', 'audio'], true)) {
            return $kind;
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $files
     */
    private function markerForFiles(array $files): ?string
    {
        foreach ($files as $file) {
            $type = is_string($file['type'] ?? null) ? strtolower($file['type']) : '';
            if (in_array($type, ['image', 'video', 'audio'], true)) {
                return GeneratedMediaTextRenderer::storageMarker($type);
            }
        }

        return null;
    }

    /**
     * Whether a card's prose already appears (verbatim, whitespace-normalized)
     * inside the final answer text (#1229). Containment — not equality — so a
     * compose_reply that wraps the card text in a connector sentence still
     * marks the card redundant.
     */
    private function isRedundantText(string $cardText, string $finalText): bool
    {
        $normalize = static fn (string $s): string => trim((string) preg_replace('/\s+/u', ' ', $s));

        $card = $normalize($cardText);
        $final = $normalize($finalText);
        if ('' === $card || '' === $final) {
            return false;
        }

        return str_contains($final, $card);
    }

    /**
     * @return array{0: string, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    private function bestEffort(TaskPlan $plan, NodeContext $context): array
    {
        $text = '';
        $textFrom = null;
        $files = [];
        $metadata = [];

        foreach ($plan->topologicalOrder() as $node) {
            $result = $context->getResult($node->id);
            if (null === $result || !$result->isSuccessful() || SharedChatPlanSteps::keepsBack($node->capability, $context)) {
                continue;
            }
            if (null !== $result->text && '' !== $result->text) {
                $text = $result->text;
                $textFrom = $node->capability;
            }
            foreach ($result->files as $file) {
                $files[] = $file;
            }
            $metadata = array_merge($metadata, $result->metadata);
        }

        $language = ReplyLanguage::of($context);
        if ('' === $text && $this->isWaitingForApproval($plan, $context)) {
            $text = $this->waitingSentence($plan, $context, $language);

            return [$text, $files, $metadata];
        }
        if ('' === $text && $this->isInProgress($plan, $context)) {
            $text = $this->inProgressContent($plan, $context);

            return [$text, $files, $metadata];
        }
        $explained = $this->explainedFailures($plan, $context);
        if ([] !== $explained) {
            // Tells the caller that the reply is the steps' own account of
            // the failure, so a plan without a successful step is not run
            // again through the legacy router.
            $metadata[NodeResult::META_EXPLAINED] = true;
            $kept = '' !== $text && !in_array($textFrom, self::MATERIAL_CAPABILITIES, true) ? rtrim($text) : '';
            $added = [];
            foreach ($explained as $sentence) {
                // A reply step may already have written the sentence, for
                // example before a later spoken-answer step failed.
                if ('' === $kept || !$this->isRedundantText($sentence, $kept)) {
                    $added[] = $sentence;
                }
            }
            $parts = '' !== $kept ? [$kept] : [];

            return [implode("\n\n", array_merge($parts, $added)), $files, $metadata];
        }
        if ('' === $text) {
            $mediaMarker = $this->markerForFiles($files);
            if (null !== $mediaMarker) {
                $text = $mediaMarker;
            } else {
                $text = PlaceholderReply::fallbackFor($language);
                // Only when nothing else wrote an answer. A recovered summary or
                // tool result stays as it is — the failed step is already on its
                // card, and appending "provider 500" would rewrite that reply.
                $notes = $this->failedStepNotes($plan, $context, $language);
                if ([] !== $notes) {
                    $text = rtrim($text)."\n".implode("\n", $notes);
                }
            }
        } elseif (in_array($textFrom, self::INPUT_CAPABILITIES, true)) {
            $note = $this->notFinished($plan, $context, $language);
            $text = null !== $note ? rtrim($text)."\n\n".$note : $text;
        }

        return [$text, $files, $metadata];
    }

    /**
     * The sentences of the steps that failed and say so themselves
     * ({@see NodeResult::explainedFailure()}), each once, in plan order.
     *
     * @return list<string>
     */
    private function explainedFailures(TaskPlan $plan, NodeContext $context): array
    {
        $sentences = [];
        foreach ($plan->topologicalOrder() as $node) {
            $result = $context->getResult($node->id);
            $sentence = null !== $result && $result->isExplainedFailure() ? trim((string) $result->error) : '';
            if ('' !== $sentence && !in_array($sentence, $sentences, true)) {
                $sentences[] = $sentence;
            }
        }

        return $sentences;
    }

    /**
     * "I could not finish the answer." with the first failed step's own
     * sentence, so the reply says what did not happen and why. Only for a run
     * that ended with a failure: a step still running or waiting for approval,
     * or a condition that stopped the run on purpose, leaves the text as it is.
     */
    private function notFinished(TaskPlan $plan, NodeContext $context, string $language): ?string
    {
        $failure = null;
        foreach ($plan->topologicalOrder() as $node) {
            $result = $context->getResult($node->id);
            if (null === $result || $result->isRunning() || $result->isWaitingApproval() || NodeStatus::Pending === $result->status) {
                return null;
            }
            if (NodeStatus::Failed !== $result->status) {
                continue;
            }
            $error = 'hidden' !== $node->capability->uiKind() ? trim((string) $result->error) : '';
            if (null === $failure || ('' === $failure && '' !== $error)) {
                $failure = $error;
            }
        }
        if (null === $failure) {
            return null;
        }
        $sentence = self::NOT_FINISHED_TEXT[$language] ?? self::NOT_FINISHED_TEXT['en'];

        return '' !== $failure ? $sentence.' '.$failure : $sentence;
    }

    /**
     * One plain sentence per failed visible step. Hidden nodes (compose_reply)
     * are the assembler and have no card, so they are not named here.
     *
     * @return list<string>
     */
    private function failedStepNotes(TaskPlan $plan, NodeContext $context, string $language): array
    {
        $template = self::FAILED_STEP_TEXT[$language] ?? self::FAILED_STEP_TEXT['en'];
        $notes = [];
        foreach ($plan->nodes as $node) {
            if ('hidden' === $node->capability->uiKind()) {
                continue;
            }
            $result = $context->getResult($node->id);
            if (null === $result || NodeStatus::Failed !== $result->status) {
                continue;
            }
            $error = trim((string) $result->error);
            if ('' === $error) {
                continue;
            }
            $query = $result->metadata['query'] ?? null;
            $label = is_string($query) && '' !== trim($query) ? trim($query) : $node->capability->value;
            $notes[] = str_replace(['{label}', '{error}'], [$label, $error], $template);
        }

        return $notes;
    }

    /**
     * @param array<string, mixed> $card
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private function withNodeDiagnostics(array $card, array $metadata): array
    {
        $debug = $metadata['chat_error_debug'] ?? null;
        if (is_string($debug) && '' !== trim($debug)) {
            $card['errorDebug'] = mb_substr(trim($debug), 0, 4000);
        }

        return $card;
    }
}
