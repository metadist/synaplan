<?php

declare(strict_types=1);

namespace App\Service\Tool\Source;

use App\Entity\CustomTool;
use App\Repository\CustomToolRepository;
use App\Service\Tool\Custom\CustomToolAccess;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;

final readonly class CustomToolSource implements ToolSourceInterface
{
    public function __construct(
        private CustomToolRepository $tools,
        private ToolsConfig $toolsConfig,
        private ?CustomToolAccess $access = null,
    ) {
    }

    public function source(): ToolSource
    {
        return ToolSource::Custom;
    }

    public function describe(int $userId, array $context = []): array
    {
        if ($userId < 1 || !$this->toolsConfig->isCustomHttpEnabled($userId)) {
            return [];
        }

        $owned = $this->tools->findEnabledByOwner($userId);
        $shared = $this->tools->findEnabledByIds($this->access?->sharedIds($userId) ?? []);
        // Owned tools come first so a shared tool that happens to carry the same
        // name is shadowed instead of blowing up the registry with a duplicate.
        $descriptors = [];
        $seenNames = [];
        foreach ([...$owned, ...$shared] as $tool) {
            $name = $tool->registryName();
            if (isset($seenNames[$name])) {
                continue;
            }
            $seenNames[$name] = true;
            $descriptors[] = $this->toDescriptor($tool, $userId);
        }

        return $descriptors;
    }

    private function toDescriptor(CustomTool $tool, int $userId): ToolDescriptor
    {
        $sideEffect = SideEffect::tryFrom($tool->getSideEffect()) ?? SideEffect::Write;
        $schema = $tool->getInputSchema() ?? ['type' => 'object', 'properties' => []];

        return new ToolDescriptor(
            name: $tool->registryName(),
            title: $tool->getTitle(),
            description: (string) $tool->getDescription(),
            inputSchema: $schema,
            sideEffect: $sideEffect,
            source: ToolSource::Custom,
            ownerId: $tool->getOwnerId(),
            meta: [
                'toolId' => $tool->getId(),
                'shared' => $tool->getOwnerId() !== $userId,
            ],
        );
    }
}
