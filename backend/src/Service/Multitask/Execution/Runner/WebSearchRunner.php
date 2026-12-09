<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Plug\WebSearch\WebSearchGateway;
use App\Repository\SearchResultRepository;
use App\Service\Agent\Policy\AssistantPlanLimits;
use App\Service\Message\ReadPagesPolicy;
use App\Service\Message\SearchQueryGenerator;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Research\WebResearchService;
use App\Service\Runtime\RuntimeProfile;
use Psr\Log\LoggerInterface;

/**
 * `web_search` runner — reuses the existing {@see SearchQueryGenerator} (to turn
 * the request into an optimized query) + {@see WebSearchGateway} (the live web
 * search) instead of adding new search code.
 *
 * The node output is the formatted, source-cited results block
 * ({@see WebSearchGateway::formatResultsForAI()}), deepened by
 * {@see WebResearchService} with the condensed text of the top result pages
 * (`params.read_pages: false` opts a node out). A downstream `chat`/
 * `summarize` node typically consumes `$nX.text` to write the final answer; when
 * web_search is the reply node, the user sees the result list directly. The raw
 * structured results also ride in metadata for any later consumer.
 */
final readonly class WebSearchRunner implements TaskRunner
{
    public function __construct(
        private SearchQueryGenerator $queryGenerator,
        private WebSearchGateway $webSearch,
        private LoggerInterface $logger,
        private ?SearchResultRepository $searchResultRepository = null,
        private ?WebResearchService $webResearch = null,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::WebSearch];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(Capability::WebSearch, 'Search the web for current information. For research questions that need figures, named companies or quotes (and the user did not paste a URL), set params.read_pages to 2 or 3 so the top result pages are fetched and dumped into the answering prompt. Set params.read_pages to 0 when snippets suffice (weather, ticker, simple yes/no).'),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        // A plan is written from the question and the files. In a project chat
        // its search phrase would carry the files' names out, so the step is
        // held back unless the person asked for the web, before any other exit:
        // the steps after it run and answer from the files.
        if (ProjectFilesFirst::holds($context->options, $context->classification, $context->message->getText())) {
            $this->logger->info('WebSearchRunner: held back, project chat answers from its files');

            return NodeResult::ok(ProjectFilesFirst::NO_SEARCH, [], [
                'web_search' => false,
                ProjectFilesFirst::META_HELD_BACK => ProjectFilesFirst::REASON,
            ]);
        }
        if (AssistantPlanLimits::internetDisabled($this->profile($context))) {
            return NodeResult::failed('This assistant is not allowed to search the web.');
        }
        if (!$this->webSearch->isEnabled($context->userId)) {
            return NodeResult::failed('web search is not configured');
        }

        $inputs = $context->resolveInputs($node);
        $request = $this->stringInput($inputs['query'] ?? $inputs['prompt'] ?? $inputs['text'] ?? null)
            ?? (string) $context->message->getText();
        if ('' === trim($request)) {
            return NodeResult::failed('no query for web_search');
        }

        // MessageProcessor (step 2.5) may have already searched for this turn —
        // it runs BEFORE the planner, so a classifier `BWEBSEARCH` vote plus a
        // planned web_search node would otherwise hit Brave twice for the same
        // message. Reuse the pre-fetched results, but only when this node is
        // searching the whole message (no planner-narrowed sub-query).
        $preFetched = $context->options['search_results'] ?? null;
        if (
            is_array($preFetched)
            && !empty($preFetched['results'])
            && trim($request) === trim((string) $context->message->getText())
        ) {
            $this->logger->info('WebSearchRunner: reusing pre-fetched search results', [
                'query' => $preFetched['query'] ?? null,
            ]);

            return NodeResult::ok($this->webSearch->formatResultsForAI($preFetched), [], [
                'web_search' => true,
                'query' => is_string($preFetched['query'] ?? null) ? $preFetched['query'] : '',
                'search_results' => $preFetched,
                'reused_prefetched' => true,
            ]);
        }

        $language = is_string($context->classification['language'] ?? null)
            ? $context->classification['language']
            : ($context->message->getLanguage() ?: 'en');
        if ('auto' === $language || '' === $language) {
            $language = $context->message->getLanguage() ?: 'en';
        }
        $language = strtolower($language);

        $query = $this->queryGenerator->generate($request, $context->userId);

        try {
            $results = $this->webSearch->search($query, [
                'search_lang' => $language,
                'country' => $language,
            ], $context->userId);
        } catch (\Throwable $e) {
            $this->logger->warning('WebSearchRunner: search failed', [
                'error' => $e->getMessage(),
            ]);

            return NodeResult::failed('web_search failed: '.$e->getMessage());
        }

        $results = $this->readTopPages($results, $request, $node, $context);
        $text = $this->webSearch->formatResultsForAI($results);

        // Persist the structured results to the DB so MessageApiFormatter can
        // build the Sources dropdown on reload — mirrors what MessageProcessor
        // does on the single-task path. The reused_prefetched branch above skips
        // this because MessageProcessor has already saved the rows.
        if (null !== $this->searchResultRepository && !empty($results['results'])) {
            try {
                $this->searchResultRepository->saveSearchResults($context->message, $results, $query);
            } catch (\Throwable $e) {
                $this->logger->warning('WebSearchRunner: failed to persist search results (ignored)', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return NodeResult::ok($text, [], [
            'web_search' => true,
            'query' => $query,
            'search_results' => $results,
            'pages_read' => (int) ($results['pages_read'] ?? 0),
        ]);
    }

    private function profile(NodeContext $context): ?RuntimeProfile
    {
        $profile = $context->options['runtime_profile'] ?? $context->classification['runtime_profile'] ?? null;

        return $profile instanceof RuntimeProfile ? $profile : null;
    }

    /**
     * Read the top result pages so the node output carries evidence, not
     * just teasers. Best-effort: any failure keeps the snippet-only results.
     *
     * @param array<string, mixed> $results
     *
     * @return array<string, mixed>
     */
    private function readTopPages(array $results, string $request, TaskNode $node, NodeContext $context): array
    {
        if (null === $this->webResearch || !$this->webResearch->isDeepSearchEnabled() || empty($results['results'])) {
            return $results;
        }
        $maxPages = $this->resolveReadPages($node, $context);
        if ($maxPages <= 0) {
            return $results;
        }

        try {
            return $this->webResearch->deepen(
                $results,
                $request,
                $context->userId,
                static function (string $status, string $message, array $meta) use ($node, $context): void {
                    $context->emitProgress($node->id, ['status' => $status, 'message' => $message] + $meta);
                },
                $maxPages,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('WebSearchRunner: reading result pages failed (ignored)', [
                'error' => $e->getMessage(),
            ]);

            return $results;
        }
    }

    /**
     * Planner `params.read_pages` wins when set (0 / 2 / 3 / false).
     * Otherwise the sorter's BREADPAGES vote decides.
     */
    private function resolveReadPages(TaskNode $node, NodeContext $context): int
    {
        $flag = $node->params['read_pages'] ?? null;
        if (false === $flag || 0 === $flag || '0' === $flag || 'false' === $flag) {
            return 0;
        }
        if (is_numeric($flag) && (int) $flag > 0) {
            return ReadPagesPolicy::clamp((int) $flag);
        }
        if (true === $flag || 'true' === $flag) {
            return ReadPagesPolicy::SHORT;
        }

        $vote = $context->classification['read_pages'] ?? null;

        return ReadPagesPolicy::pagesToRead(
            is_int($vote) ? $vote : null,
            ($context->classification['url_pages_read'] ?? 0) >= 1,
            false,
        );
    }

    private function stringInput(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            $parts = array_filter($value, 'is_string');

            return [] === $parts ? null : implode("\n\n", $parts);
        }

        return null;
    }
}
