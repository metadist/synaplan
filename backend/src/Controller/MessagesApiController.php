<?php

declare(strict_types=1);

namespace App\Controller;

use App\AI\Messages\DesktopTurnOptions;
use App\AI\Messages\GatewayAutoResearch;
use App\AI\Messages\GatewayEffortRating;
use App\AI\Messages\GatewayResearchReply;
use App\AI\Messages\MessagesGateway;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\WebFetchPolicy;
use App\Entity\User;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Anthropic Messages API-compatible gateway (Claude Code & agent CLIs).
 *
 * Distinct from Synaplan's native chat SSE at /api/v1/messages/stream.
 * Errors use Anthropic's envelope: {"type":"error","error":{"type","message"}}.
 *
 * @phpstan-import-type GatewaySuccess from MessagesGateway
 */
#[OA\Tag(name: 'Anthropic Compatible', description: 'Anthropic Messages API-compatible gateway for Claude Code')]
final class MessagesApiController extends AbstractController
{
    public function __construct(
        private readonly MessagesGateway $gateway,
        private readonly MessagesGatewayConfig $config,
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly GatewayAutoResearch $autoResearch,
    ) {
    }

    #[Route('/v1/messages', name: 'anthropic_messages', methods: ['POST'])]
    #[OA\Post(
        path: '/v1/messages',
        summary: 'Create a message (Anthropic Messages API-compatible)',
        description: 'Accepts the Anthropic Messages API request shape. Claude Code posts to /v1/messages?beta=true — match on path. Supports streaming via SSE when stream=true.',
        security: [['ApiKey' => []], ['Bearer' => []]],
        tags: ['Anthropic Compatible']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['model', 'messages', 'max_tokens'],
            properties: [
                new OA\Property(property: 'model', type: 'string', example: 'claude-sonnet-4-6', description: 'Provider id or catalog key service:providerId:tag. When present this value always wins over a pinned Assistant recipe.'),
                new OA\Property(
                    property: 'messages',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'role', type: 'string', enum: ['user', 'assistant']),
                            new OA\Property(property: 'content', description: 'String or content-block array'),
                        ]
                    )
                ),
                new OA\Property(property: 'max_tokens', type: 'integer', example: 4096),
                new OA\Property(property: 'stream', type: 'boolean', example: false),
                new OA\Property(property: 'system', description: 'String or content-block array'),
                new OA\Property(property: 'tools', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'temperature', type: 'number'),
            ]
        )
    )]
    #[OA\Parameter(name: 'x-synaplan-agent-id', in: 'header', required: false, schema: new OA\Schema(type: 'integer'), description: 'Optional Assistant id to pin this turn. Ignored when missing, invalid, or AGENTS.ENABLED is off. Does not replace the body model.')]
    #[OA\Parameter(name: 'x-synaplan-rag-group-key', in: 'header', required: false, schema: new OA\Schema(type: 'string', example: 'DESKTOP:personal'), description: 'Optional knowledge folder. Desktop sends DESKTOP:{projectId}. Combined with a pinned Assistant\'s folders; never dropped.')]
    #[OA\Parameter(name: 'x-synaplan-memories', in: 'header', required: false, schema: new OA\Schema(type: 'string', enum: ['off'], example: 'off'), description: 'Optional. `off` keeps the account\'s memories out of this turn, also where context injection is on. The knowledge search stays. Any other value is ignored: a client cannot add memories the operator did not switch on.')]
    #[OA\Parameter(name: 'x-synaplan-activity', in: 'header', required: false, schema: new OA\Schema(type: 'string', enum: ['on'], example: 'on'), description: 'Optional, for a client that reads Synaplan\'s own stream events. With `on`, a streamed turn carries a `synaplan_activity` event before and after each tool call Synaplan runs itself: `{"type":"synaplan_activity","tool":"web_search","phase":"start","detail":"…"}` and `{"type":"synaplan_activity","tool":"web_search","phase":"end","ok":true}`. `tool` is `web_search`, `web_fetch`, `knowledge_search`, `read_document`, or `tool` for any other call. `detail` is the search words or the host of the page, at most 160 characters, and is never sent for `tool`. The events carry no block index and are no part of the message. Without the header, or with any other value, the stream is unchanged. A response that is not streamed is never changed.')]
    #[OA\Parameter(name: 'x-synaplan-effort', in: 'header', required: false, schema: new OA\Schema(type: 'string', enum: ['auto', 'answer'], default: 'answer'), description: 'With `auto` the gateway rates the last user message like the chat does and may start a research instead of asking the model; the reply is then one assistant message with the notice sentence, `x-synaplan-research-run` carries the run id and `x-synaplan-effort` the rating (`research`, `lookup`, `answer`). Without the header the turn runs as always.')]
    #[OA\Response(response: 200, description: 'Message response or SSE stream. Response headers: `x-synaplan-web-search`, `x-synaplan-web-fetch`, `x-synaplan-vision`; with `x-synaplan-effort: auto` also `x-synaplan-effort`, `x-synaplan-research-run` (a research started) or `x-synaplan-research-limit` (rated research, held back: no_sources, too_many, budget, plan_limit, unavailable).')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Gateway disabled')]
    #[OA\Response(response: 404, description: 'Model not found')]
    #[OA\Response(response: 429, description: 'Rate limit or budget exceeded')]
    public function messages(Request $request, #[CurrentUser] ?User $user): Response
    {
        if (!$user) {
            return $this->anthropicError('Authentication required', 'authentication_error', 401);
        }

        $prepared = $this->gateway->prepare($request, $user);
        if (false === $prepared['ok']) {
            return $this->anthropicError(
                $prepared['message'],
                $prepared['error_type'],
                $prepared['status'],
                $prepared['headers'] ?? [],
            );
        }

        // With `x-synaplan-effort: auto` the question is rated first; a
        // research the gateway starts answers the turn with the notice sentence.
        $rating = $this->autoResearch->rate($request, $prepared, $user);
        if (null !== $rating) {
            if ($rating->startedRun()) {
                return GatewayResearchReply::respond($prepared, $rating);
            }
            $prepared['effort'] = $rating;
        }

        if ($prepared['stream']) {
            $prepared['activity'] = DesktopTurnOptions::fromRequest($request)->activity;

            return $this->streamResponse($prepared, $user);
        }

        $result = $this->gateway->executeComplete($prepared, $user);
        if (false === $result['ok']) {
            return $this->anthropicError(
                $result['message'],
                $result['error_type'],
                $result['status'],
                $result['headers'] ?? [],
            );
        }

        return $this->completeResponse($result, $prepared);
    }

    /**
     * Upstream error bodies are forwarded unmodified (Claude Code recovery
     * matches on error wording); everything else is JSON.
     *
     * @param array{status: int, body: array<string, mixed>|string|null, headers: array<string, string>} $result
     * @param GatewaySuccess                                                                             $prepared
     */
    private function completeResponse(array $result, array $prepared): Response
    {
        $status = $result['status'];
        $body = $result['body'];
        $response = $status >= 400 && \is_string($body)
            ? new Response($body, $status, ['Content-Type' => 'application/json'])
            : new JsonResponse($body, $status);

        foreach ($result['headers'] as $name => $value) {
            $response->headers->set($name, $value);
        }

        $this->addPolicyHeaders($response, $prepared);
        if (!empty($prepared['debug']) && !empty($prepared['context_hash'])) {
            $response->headers->set('x-synaplan-context-hash', (string) $prepared['context_hash']);
        }

        return $response;
    }

    /**
     * Tell the caller how the gateway's own policies touched this request.
     *
     * `x-synaplan-web-search` reports how a `web_search` declaration was handled
     * — `synaplan` (we ran the search), `passthrough` (forwarded for the upstream
     * to run) or `off`. Without it, a model answering "I cannot search the web"
     * is indistinguishable from a misconfigured gateway. `x-synaplan-effort`
     * echoes the rating when the caller asked for one.
     *
     * @param array<string, mixed> $prepared
     */
    private function addPolicyHeaders(Response $response, array $prepared): void
    {
        $mode = $prepared['web_search'] ?? null;
        if (\is_string($mode) && '' !== $mode && GatewayToolCatalog::WEB_SEARCH_NONE !== $mode) {
            $response->headers->set('x-synaplan-web-search', $mode);
        }
        if (($prepared['effort'] ?? null) instanceof GatewayEffortRating) {
            foreach ($prepared['effort']->headers() as $name => $value) {
                $response->headers->set($name, $value);
            }
        }

        $webFetch = $prepared['web_fetch'] ?? null;
        if (\is_string($webFetch) && '' !== $webFetch && WebFetchPolicy::HANDLING_NONE !== $webFetch) {
            $response->headers->set('x-synaplan-web-fetch', $webFetch);
        }

        $this->addVisionHeader($response, $prepared);
    }

    /**
     * Report how the image turn was handled: `synaplan` (rewritten onto a
     * Synaplan vision model) or `passthrough` (left on the wire), with an
     * `omitted=N` suffix when the image cap dropped older images. Without it, a
     * client that sent a screenshot and got a text-only answer cannot tell
     * gateway policy from model behaviour.
     *
     * @param array<string, mixed> $prepared
     */
    private function addVisionHeader(Response $response, array $prepared): void
    {
        $vision = $prepared['vision'] ?? null;
        if (!\is_array($vision)) {
            return;
        }

        $handling = (string) ($vision['handling'] ?? '');
        $omitted = (int) ($vision['images_omitted'] ?? 0);
        if ('' === $handling || GatewayToolCatalog::VISION_NONE === $handling) {
            return;
        }

        $response->headers->set(
            'x-synaplan-vision',
            $omitted > 0 ? sprintf('%s; omitted=%d', $handling, $omitted) : $handling,
        );
    }

    #[Route('/v1/messages/count_tokens', name: 'anthropic_count_tokens', methods: ['POST'])]
    #[OA\Post(
        path: '/v1/messages/count_tokens',
        summary: 'Count tokens (Anthropic-compatible, optional)',
        description: 'Proxied to Anthropic for Anthropic-resolved models. Returns 404 for non-Anthropic providers — Claude Code estimates locally when this endpoint is absent or 404s.',
        security: [['ApiKey' => []], ['Bearer' => []]],
        tags: ['Anthropic Compatible']
    )]
    #[OA\Response(response: 200, description: 'Token count')]
    #[OA\Response(response: 404, description: 'Not available for this model/provider')]
    public function countTokens(Request $request, #[CurrentUser] ?User $user): Response
    {
        if (!$user) {
            return $this->anthropicError('Authentication required', 'authentication_error', 401);
        }

        if (!$this->config->isEnabled($user->getId())) {
            return $this->anthropicError('Messages gateway is disabled on this Synaplan instance.', 'permission_error', 403);
        }

        $prepared = $this->gateway->prepare(
            // Reuse prepare's validation/resolve by forcing stream=false and
            // injecting a synthetic max_tokens if missing (count_tokens doesn't require it).
            $this->normalizeCountTokensRequest($request),
            $user,
        );

        // prepare requires max_tokens; count_tokens clients may omit it — handled above.
        // For count_tokens we only need model resolution + credentials; rate-limit still applies.
        if (false === $prepared['ok']) {
            // Soften "max_tokens required" — shouldn't happen after normalize.
            return $this->anthropicError(
                $prepared['message'],
                $prepared['error_type'],
                $prepared['status'],
                $prepared['headers'] ?? [],
            );
        }

        if ('anthropic' !== $prepared['resolved']['provider']) {
            return $this->anthropicError(
                'count_tokens is only available for Anthropic models. Claude Code will estimate locally.',
                'not_found_error',
                404,
            );
        }

        try {
            $upstream = rtrim($this->config->upstreamUrl(), '/').'/v1/messages/count_tokens';
            $headers = [
                'x-api-key' => $prepared['translator_context']['api_key'],
                'content-type' => 'application/json',
                'anthropic-version' => $request->headers->get('anthropic-version') ?: '2023-06-01',
            ];
            $beta = $request->headers->get('anthropic-beta');
            if (null !== $beta && '' !== $beta) {
                $headers['anthropic-beta'] = $beta;
            }

            $body = $prepared['request_body'];
            unset($body['stream'], $body['max_tokens']);

            $response = $this->httpClient->request('POST', $upstream, [
                'headers' => $headers,
                'json' => $body,
                'timeout' => 60,
            ]);

            $status = $response->getStatusCode();
            $content = $response->getContent(false);

            return new Response($content, $status, ['Content-Type' => 'application/json']);
        } catch (\Throwable $e) {
            $this->logger->error('MessagesGateway: count_tokens failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->getId(),
            ]);

            return $this->anthropicError('Token counting failed: '.$e->getMessage(), 'api_error', 502);
        }
    }

    /**
     * @param GatewaySuccess $prepared
     */
    private function streamResponse(array $prepared, User $user): StreamedResponse
    {
        $response = new StreamedResponse();
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Connection', 'keep-alive');
        foreach ($prepared['headers'] as $name => $value) {
            $response->headers->set($name, $value);
        }
        $this->addPolicyHeaders($response, $prepared);
        if (!empty($prepared['debug']) && !empty($prepared['context_hash'])) {
            $response->headers->set('x-synaplan-context-hash', (string) $prepared['context_hash']);
        }

        $response->setCallback(function () use ($prepared, $user): void {
            while (ob_get_level()) {
                ob_end_clean();
            }
            ob_implicit_flush(true);
            set_time_limit(0);
            // Keep the translator running after the client leaves so the turn
            // is still metered and stored as interrupted (#2226).
            ignore_user_abort(true);

            $buffer = '';
            $clientGone = false;
            $highestBlockIndex = -1;
            $noticeEmitted = false;
            // Tee of streamed text deltas for the async session summary —
            // capped so a long response never bloats memory or the queue.
            $responseTextTee = '';
            $teeCap = ApiSessionSummaryService::EXCERPT_MAX_CHARS;
            $collectText = function (array $decoded) use (&$responseTextTee, $teeCap): void {
                if (mb_strlen($responseTextTee) >= $teeCap) {
                    return;
                }
                if ('content_block_delta' === ($decoded['type'] ?? '')
                    && 'text_delta' === ($decoded['delta']['type'] ?? '')
                    && \is_string($decoded['delta']['text'] ?? null)
                ) {
                    $responseTextTee .= $decoded['delta']['text'];
                }
            };

            $emit = function (string|array $chunk) use (&$buffer, &$highestBlockIndex, &$noticeEmitted, &$clientGone, $collectText, $prepared, $user): void {
                set_time_limit(0);
                if (connection_aborted()) {
                    $clientGone = true;
                }

                if (\is_array($chunk)) {
                    // Synthesized event path (Phase 2+); Phase 1 passthrough uses strings.
                    $event = $chunk['event'] ?? 'message';
                    $data = $chunk['data'] ?? [];
                    if (\is_array($data) && !$clientGone) {
                        $collectText($data);
                    }
                    if ($clientGone) {
                        return;
                    }
                    echo 'event: '.$event."\n";
                    echo 'data: '.json_encode($data, \JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                    if (ob_get_level()) {
                        ob_flush();
                    }
                    flush();
                    if (connection_aborted()) {
                        $clientGone = true;
                    }

                    return;
                }

                // Tee for budget-notice splice: track content_block indices and
                // inject a trailing text block before the final message_delta.
                $buffer .= $chunk;
                $out = '';
                while (false !== ($pos = strpos($buffer, "\n"))) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);
                    $rawLine = $line;
                    $line = rtrim($line, "\r");

                    if (str_starts_with($line, 'data:')) {
                        $payload = trim(substr($line, 5));
                        $decoded = json_decode($payload, true);
                        if (\is_array($decoded) && !$clientGone) {
                            $collectText($decoded);
                            $type = $decoded['type'] ?? '';
                            if ('content_block_start' === $type && isset($decoded['index'])) {
                                $highestBlockIndex = max($highestBlockIndex, (int) $decoded['index']);
                            }
                            if ('message_delta' === $type && !$noticeEmitted) {
                                $stop = $decoded['delta']['stop_reason'] ?? null;
                                $usageArr = $decoded['usage'] ?? [];
                                $probe = new MessagesUsage(
                                    inputTokens: (int) ($usageArr['input_tokens'] ?? 0),
                                    outputTokens: (int) ($usageArr['output_tokens'] ?? 0),
                                    stopReason: \is_string($stop) ? $stop : null,
                                );
                                if ($this->gateway->shouldEmitBudgetNotice($prepared, $probe, $user->getId())) {
                                    $idx = $highestBlockIndex + 1;
                                    $text = $this->gateway->budgetNoticeText($prepared['budget']);
                                    $out .= $this->sseEvent('content_block_start', [
                                        'type' => 'content_block_start',
                                        'index' => $idx,
                                        'content_block' => ['type' => 'text', 'text' => ''],
                                    ]);
                                    $out .= $this->sseEvent('content_block_delta', [
                                        'type' => 'content_block_delta',
                                        'index' => $idx,
                                        'delta' => ['type' => 'text_delta', 'text' => "\n\n".$text],
                                    ]);
                                    $out .= $this->sseEvent('content_block_stop', [
                                        'type' => 'content_block_stop',
                                        'index' => $idx,
                                    ]);
                                    $noticeEmitted = true;
                                }
                            }
                        }
                    }

                    $out .= $rawLine."\n";
                }

                if ($clientGone || '' === $out) {
                    return;
                }
                echo $out;
                if (ob_get_level()) {
                    ob_flush();
                }
                flush();
                if (connection_aborted()) {
                    $clientGone = true;
                }
            };

            try {
                $usage = $this->gateway->executeStream($prepared, $user, $emit);
                if (connection_aborted()) {
                    $clientGone = true;
                }
                // Flush any remaining buffer (incomplete trailing line).
                if (!$clientGone && '' !== $buffer) {
                    echo $buffer;
                    if (ob_get_level()) {
                        ob_flush();
                    }
                    flush();
                }
                // Queue the debounced session summary — billable output, or
                // an interrupted turn that already produced text.
                if ($usage->outputTokens > 0 || $usage->inputTokens > 0 || ($clientGone && '' !== trim($responseTextTee))) {
                    $this->gateway->dispatchSessionSummary($prepared, $user, $responseTextTee, $clientGone);
                }
            } catch (\Throwable $e) {
                $this->logger->error('MessagesGateway: stream failed', [
                    'error' => $e->getMessage(),
                    'user_id' => $user->getId(),
                ]);
                if (connection_aborted()) {
                    return;
                }
                echo $this->sseEvent('error', [
                    'type' => 'error',
                    'error' => [
                        'type' => 'api_error',
                        'message' => $e->getMessage(),
                    ],
                ]);
                if (ob_get_level()) {
                    ob_flush();
                }
                flush();
            }
        });

        return $response;
    }

    private function normalizeCountTokensRequest(Request $request): Request
    {
        $raw = $request->getContent();
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            return $request;
        }
        if (!isset($decoded['max_tokens'])) {
            $decoded['max_tokens'] = 1;
        }
        $decoded['stream'] = false;

        return Request::create(
            $request->getRequestUri(),
            'POST',
            [],
            $request->cookies->all(),
            [],
            $request->server->all(),
            json_encode($decoded, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function sseEvent(string $event, array $data): string
    {
        return 'event: '.$event."\n".'data: '.json_encode($data, \JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
    }

    /**
     * @param array<string, string> $headers
     */
    private function anthropicError(string $message, string $type, int $status, array $headers = []): JsonResponse
    {
        $response = new JsonResponse([
            'type' => 'error',
            'error' => [
                'type' => $type,
                'message' => $message,
            ],
        ], $status);

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
