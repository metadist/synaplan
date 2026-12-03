<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;

/**
 * One tool a hub client may call, as the client sees it, with the registry
 * entry the call runs through.
 */
final readonly class HubTool
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $annotations the hints of the service's tool (MCP), passed on as they are
     * @param string               $permission  `auto` or `approve`: whether a call asks the person first
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public array $inputSchema,
        public SideEffect $sideEffect,
        public string $permission,
        public HubServiceRef $service,
        public array $annotations,
        public ToolDescriptor $descriptor,
    ) {
    }

    /**
     * The JSON shape. Empty hints stay a JSON object (`{}`), never a list.
     *
     * @return array{name: string, title: string, description: string, inputSchema: array<string, mixed>, sideEffect: string, permission: string, service: array{kind: string, id: int, name: string}, annotations: array<string, mixed>|\stdClass}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            'sideEffect' => $this->sideEffect->value,
            'permission' => $this->permission,
            'service' => $this->service->toArray(),
            'annotations' => [] === $this->annotations ? new \stdClass() : $this->annotations,
        ];
    }
}
