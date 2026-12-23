<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Research\LinkReader;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use App\Service\UrlWatch\UrlWatchCompareResult;
use App\Service\UrlWatch\UrlWatchService;
use Psr\Log\LoggerInterface;

/**
 * `url_fetch` runner — "load this URL and read the content" as a planner-placed
 * DAG node (release-4.0 plan 09 §3.1, the first external DATA node).
 *
 * Thin adapter over the existing {@see UrlContentService}: SSRF-guarded,
 * robots.txt + noindex compliant, size-capped. No new fetch code. A plain
 * read goes through {@see LinkReader}, so a PDF or Office link is read as
 * its text.
 *
 * Reuse-first: when MessageProcessor step 2.7 already fetched the same turn's
 * URLs (topic prompt with `tool_url_screenshot`), the pre-formatted block in
 * `classification['url_content']` is reused instead of re-fetching — the same
 * pattern WebSearchRunner uses for pre-fetched search results.
 *
 * Uniform data-node contract (plan 09 §2): planner-placed, timeout-bounded,
 * read-only, isolated failure (`NodeResult::failed()` — never throws), output
 * is formatted citable text downstream nodes consume via `$nX.text`.
 */
final readonly class UrlFetchRunner implements TaskRunner
{
    /** Hard cap on the formatted node output (token control, plan 09 §3.1). */
    private const MAX_OUTPUT_CHARS = 12000;

    public function __construct(
        private UrlContentService $urlContentService,
        private LinkReader $links,
        private MultitaskRoutingConfig $routingConfig,
        private LoggerInterface $logger,
        private ?UrlWatchService $urlWatchService = null,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::UrlFetch];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(
                Capability::UrlFetch,
                'Fetch and read the content of specific URL(s) the user named in the message (inputs.urls, falls back to URLs in the message text). Set inputs.compare to true to save one snapshot per URL and return the difference versus the last fetch. Use when the answer depends on that page\'s content; prefer web_search when no concrete URL is given.',
                enabledFlag: MultitaskRoutingConfig::KEY_URL_FETCH_ENABLED,
                // Validated in plan-09 S2 verification — rollout default ON
                // (S6). Operators can still disable via BCONFIG.
                enabledDefault: true,
            ),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        // Defense in depth: the SkillCatalog already hides this block from the
        // planner when the flag is off; a stale/hallucinated plan still must
        // not fetch.
        if (!$this->routingConfig->isFeatureEnabled(
            MultitaskRoutingConfig::KEY_URL_FETCH_ENABLED,
            $context->userId,
            true,
        )) {
            return NodeResult::failed('url_fetch is disabled');
        }

        $urls = $this->resolveUrls($node, $context);
        if ([] === $urls) {
            return NodeResult::failed('no URL found to fetch');
        }
        // An address the planner wrote can carry the files' names in its path
        // or query. In a project chat only an address from the message is opened.
        if (ProjectFilesFirst::holds($context->options, $context->classification, $context->message->getText())) {
            $urls = $this->namedInMessage($urls, (string) $context->message->getText());
            if ([] === $urls) {
                $this->logger->info('UrlFetchRunner: held back, project chat opens only pages the person named');

                return NodeResult::ok(ProjectFilesFirst::NO_PAGE, [], [
                    'url_fetch' => false,
                    ProjectFilesFirst::META_HELD_BACK => ProjectFilesFirst::REASON,
                ]);
            }
        }

        // An incognito chat keeps no snapshot and reads none it kept before.
        $compare = empty($context->options['incognito']) && $this->wantsCompare($node, $context);

        // Reuse step 2.7's fetch when it already ran for this turn and this
        // node has no narrower URL selection than the message itself.
        // Compare mode must fetch + snapshot, so it never reuses the pre-fetch.
        $preFetched = $context->classification['url_content'] ?? null;
        if (!$compare && is_string($preFetched) && '' !== trim($preFetched)
            && $urls === $this->urlContentService->extractUrls((string) $context->message->getText())) {
            $this->logger->info('UrlFetchRunner: reusing pre-fetched URL content (step 2.7)');

            return NodeResult::ok($preFetched, [], [
                'url_fetch' => true,
                'query' => implode(', ', $this->hostnames($urls)),
                'urls' => $urls,
                'reused_prefetched' => true,
            ]);
        }

        // Plain reads follow redirects/shortlink interstitials and report login
        // walls (reader mode); compare mode keeps the robots-compliant crawl
        // because its snapshots are stored and re-fetched over time.
        $results = [];
        foreach ($urls as $url) {
            $results[] = $compare
                ? $this->urlContentService->fetchForCrawling($url)
                : $this->links->read($url, UrlContentService::DEFAULT_READ_TEXT_LENGTH, $context->userId);
        }

        $successful = array_values(array_filter($results, static fn (UrlContentResult $r): bool => $r->success));
        if ([] === $successful) {
            $first = $results[0];
            $firstError = match ($first->blockedReason) {
                'login_wall' => 'the page requires a login',
                'bot_blocked' => 'the site refused automated access',
                'unsupported_content' => 'the link is not a readable web page',
                'unreadable' => 'the document has no text that could be extracted',
                'too_large' => 'the file is too large to read',
                default => $first->error ?? 'fetch failed',
            };

            return NodeResult::failed('could not read the page: '.$firstError);
        }

        $watchService = $this->urlWatchService;
        if ($compare && null !== $watchService && null !== $context->userId) {
            return $this->compareAndSave($watchService, $successful, $urls, $context->userId);
        }

        $text = $this->urlContentService->formatForPrompt($successful);
        if (mb_strlen($text) > self::MAX_OUTPUT_CHARS) {
            $text = mb_substr($text, 0, self::MAX_OUTPUT_CHARS).'…';
        }

        $this->logger->info('UrlFetchRunner: fetched URL content', [
            'requested' => count($urls),
            'successful' => count($successful),
            'chars' => mb_strlen($text),
        ]);

        return NodeResult::ok($text, [], [
            'url_fetch' => true,
            'query' => implode(', ', $this->hostnames($urls)),
            'urls' => $urls,
            'titles' => array_map(static fn (UrlContentResult $r): string => $r->title, $successful),
        ]);
    }

    /**
     * @param list<UrlContentResult> $successful
     * @param list<string>           $urls
     */
    private function compareAndSave(UrlWatchService $watchService, array $successful, array $urls, int $userId): NodeResult
    {
        $parts = [];
        $statuses = [];
        foreach ($successful as $result) {
            $compare = $watchService->remember(
                $userId,
                $result->url,
                $result->title,
                $result->extractedText,
            );
            $parts[] = $compare->promptText;
            $statuses[] = $compare->status;
        }

        $text = implode("\n\n", $parts);
        if (mb_strlen($text) > self::MAX_OUTPUT_CHARS) {
            $text = mb_substr($text, 0, self::MAX_OUTPUT_CHARS).'…';
        }

        $this->logger->info('UrlFetchRunner: compared URL watch', [
            'requested' => count($urls),
            'successful' => count($successful),
            'statuses' => $statuses,
        ]);

        return NodeResult::ok($text, [], [
            'url_fetch' => true,
            'url_watch_compare' => true,
            'compare_status' => $statuses[0] ?? UrlWatchCompareResult::FIRST,
            'query' => implode(', ', $this->hostnames($urls)),
            'urls' => $urls,
            'titles' => array_map(static fn (UrlContentResult $r): string => $r->title, $successful),
        ]);
    }

    private function wantsCompare(TaskNode $node, NodeContext $context): bool
    {
        $inputs = $context->resolveInputs($node);
        $flag = $inputs['compare'] ?? false;
        if (true === $flag || 1 === $flag || '1' === $flag || 'true' === $flag) {
            return true;
        }

        $text = (string) $context->message->getText();

        return 1 === preg_match(
            '/\b(compare|compared|comparing|difference|differences|vorherig\w*|vergleich\w*|unterschied\w*|letzte version|last (version|fetch|saved)|previously saved|saved version)\b/iu',
            $text,
        );
    }

    /**
     * URLs from the planner's `inputs.urls` / `inputs.url` (literal or list),
     * falling back to URLs embedded in the user message. Capped at 3
     * (UrlContentService's per-message limit).
     *
     * @return list<string>
     */
    private function resolveUrls(TaskNode $node, NodeContext $context): array
    {
        $inputs = $context->resolveInputs($node);

        $candidates = [];
        foreach (['urls', 'url'] as $key) {
            $value = $inputs[$key] ?? null;
            if (is_string($value)) {
                $candidates = array_merge($candidates, $this->urlContentService->extractUrls($value));
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item)) {
                        $candidates = array_merge($candidates, $this->urlContentService->extractUrls($item));
                    }
                }
            }
        }

        if ([] === $candidates) {
            $candidates = $this->urlContentService->extractUrls((string) $context->message->getText());
        }

        return array_slice(array_values(array_unique($candidates)), 0, 3);
    }

    /**
     * The addresses the person wrote themselves. A trailing slash does not
     * make it another page.
     *
     * @param list<string> $urls
     *
     * @return list<string>
     */
    private function namedInMessage(array $urls, string $messageText): array
    {
        $named = array_map(
            static fn (string $url): string => rtrim($url, '/'),
            $this->urlContentService->extractUrls($messageText),
        );

        return array_values(array_filter(
            $urls,
            static fn (string $url): bool => in_array(rtrim($url, '/'), $named, true),
        ));
    }

    /**
     * @param list<string> $urls
     *
     * @return list<string>
     */
    private function hostnames(array $urls): array
    {
        $hosts = [];
        foreach ($urls as $url) {
            $host = parse_url($url, \PHP_URL_HOST);
            if (is_string($host) && '' !== $host) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }
}
