<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

/**
 * What the app shows a person who wants to connect a coding client: the login
 * command, the address for a client that is set up by hand, and the models.
 */
final readonly class CodingClientSetup
{
    public function __construct(
        private CodingClientConfig $config,
        private CodingModels $models,
    ) {
    }

    /**
     * @return array{command: string, apiBaseUrl: string, model: ?string, sideJobModel: ?string, models: list<array{id: string, name: string, provider: string, contextWindow: int, workingWindow: int, maxOutput: int, vision: bool}>}
     */
    public function forUser(int $userId): array
    {
        $models = $this->models->forUser($userId);
        $main = $this->models->main($models, $userId);

        return [
            'command' => $this->config->loginCommand(),
            'apiBaseUrl' => $this->config->apiBaseUrl(),
            'model' => $main['id'] ?? null,
            'sideJobModel' => null === $main ? null : $this->models->small($models, $main)['id'],
            'models' => array_map(static function (array $entry): array {
                $limits = CodingModelLimits::of($entry['model']);

                return [
                    'id' => $entry['id'],
                    'name' => $entry['model']->getName(),
                    'provider' => $entry['model']->getService(),
                    'contextWindow' => $limits->context,
                    'workingWindow' => $limits->working(),
                    'maxOutput' => $limits->output,
                    'vision' => $entry['model']->hasFeature('vision'),
                ];
            }, $models),
        ];
    }
}
