<?php

declare(strict_types=1);

namespace App\Tests\Characterization\Support;

use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;

final class FixedToolSource implements ToolSourceInterface
{
    /** @param list<ToolDescriptor> $tools asked for as $source; {@see ToolRegistry::forSource()} keeps those of that kind */
    public function __construct(private array $tools, private ToolSource $source = ToolSource::Builtin)
    {
    }

    public function source(): ToolSource
    {
        return $this->source;
    }

    public function describe(int $userId, array $context = []): array
    {
        return $this->tools;
    }
}
