<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Service\Tool\Exception\DuplicateToolNameException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class ToolRegistry
{
    /**
     * @param iterable<ToolSourceInterface> $sources
     */
    public function __construct(
        #[AutowireIterator('app.tool.source')]
        private iterable $sources,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<ToolDescriptor>
     */
    public function forUser(int $userId, array $context = []): array
    {
        return $this->collect(null, $userId, $context);
    }

    /**
     * The tools of one kind only. Only the sources of that kind are asked,
     * so a caller that needs one kind of tool does not reach a connection
     * that describes its tools over the network (MCP).
     *
     * @param array<string, mixed> $context
     *
     * @return list<ToolDescriptor>
     */
    public function forSource(ToolSource $source, int $userId, array $context = []): array
    {
        return $this->collect($source, $userId, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function get(int $userId, string $name, array $context = []): ?ToolDescriptor
    {
        return $this->find($this->forUser($userId, $context), $name);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function getFromSource(ToolSource $source, int $userId, string $name, array $context = []): ?ToolDescriptor
    {
        return $this->find($this->forSource($source, $userId, $context), $name);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<ToolDescriptor>
     */
    private function collect(?ToolSource $only, int $userId, array $context): array
    {
        $byName = [];
        $byCallName = [];
        foreach ($this->sources as $source) {
            if (null !== $only && $only !== $source->source()) {
                continue;
            }
            foreach ($source->describe($userId, $context) as $descriptor) {
                if (null !== $only && $only !== $descriptor->source) {
                    continue;
                }
                if (isset($byName[$descriptor->name])) {
                    throw new DuplicateToolNameException($descriptor->name);
                }
                $callName = $descriptor->callName();
                if ($callName !== $descriptor->name && isset($byCallName[$callName])) {
                    throw new DuplicateToolNameException($callName);
                }
                $byName[$descriptor->name] = $descriptor;
                $byCallName[$callName] = $descriptor;
            }
        }

        return array_values($byName);
    }

    /**
     * @param list<ToolDescriptor> $descriptors
     */
    private function find(array $descriptors, string $name): ?ToolDescriptor
    {
        foreach ($descriptors as $descriptor) {
            if ($descriptor->name === $name || $descriptor->callName() === $name || $this->matchesNamedMcp($descriptor, $name)) {
                return $descriptor;
            }
        }

        return null;
    }

    private function matchesNamedMcp(ToolDescriptor $descriptor, string $name): bool
    {
        if (1 !== preg_match('/^mcp:([^:]+):(.+)$/', $name, $wanted) || ctype_digit($wanted[1])) {
            return false;
        }
        $serverName = $descriptor->meta['serverName'] ?? null;
        $tool = $descriptor->meta['tool'] ?? null;

        return is_string($serverName) && $serverName === $wanted[1]
            && is_string($tool) && $tool === $wanted[2];
    }

    /**
     * Universe of registered names (no user filter). Used by
     * {@see \App\Service\Agent\Policy\RegistryToolPolicy}.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->forUser(0) as $descriptor) {
            $names[] = $descriptor->name;
        }

        return array_values(array_unique($names));
    }
}
