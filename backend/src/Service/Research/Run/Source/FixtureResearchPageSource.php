<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Source;

use App\Service\Research\Run\Stage\ResearchPage;
use App\Service\Research\Run\Stage\ResearchPageSource;

/**
 * The pages a research run opens in the test environment: fixture pages
 * only, through {@see FixtureSourceReader}, as text the way the live reader
 * hands a page on. Registered only in the test environment; any other host
 * stays refused without a network call.
 */
final readonly class FixtureResearchPageSource implements ResearchPageSource
{
    public function __construct(private FixtureSourceReader $pages)
    {
    }

    public function open(string $url): ResearchPage
    {
        $read = $this->pages->read($url);
        $text = trim(html_entity_decode(strip_tags($read->text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return new ResearchPage($read->blocked, $text, $read->reason, []);
    }
}
