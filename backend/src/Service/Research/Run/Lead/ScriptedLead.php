<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Lead;

use App\Service\Research\Run\Stage\ResearchLeadCaller;
use App\Service\Research\Run\Stage\ResearchLeadTurn;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Recorded lead turns for the conformance suite. No provider is called. */
#[Exclude]
final class ScriptedLead implements ResearchLeadCaller
{
    /** @var list<ResearchLeadTurn> */
    public array $script = [];

    /** @var list<list<array<string, mixed>>> */
    public array $seen = [];

    /** @var list<string|null> */
    public array $cacheKeys = [];

    public function turn(int $userId, int $modelId, array $messages, array $tools, ?\Closure $onText = null, ?string $cacheKey = null): ResearchLeadTurn
    {
        $this->seen[] = $messages;
        $this->cacheKeys[] = $cacheKey;
        $turn = array_shift($this->script) ?? ResearchLeadTurn::failed();
        if ($onText instanceof \Closure && '' !== $turn->text) {
            $onText($turn->text);
        }

        return $turn;
    }
}
