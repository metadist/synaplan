<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\AI\Messages\Tools\GatewayRunInterrupted;
use App\Entity\User;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Psr\Log\LoggerInterface;

/**
 * The one usage row of a `/v1/messages` request.
 *
 * A request that ran several rounds of a tool loop has one row for all of
 * them. A run a later round failed in has that row too, for the rounds that
 * were answered, with `status: interrupted` in its metadata (#4140). A row
 * that cannot be written never fails the request.
 */
final class MessagesUsageRow
{
    private function __construct()
    {
    }

    /**
     * @param array{provider: string, providerModelId: string, model_id: int, ...} $resolved    the model the request ran on
     * @param string                                                               $keySource   `user` for a run on the person's own provider key: metered at no cost
     * @param string|null                                                          $turnId      the turn the pipeline's hook collected the rounds under
     * @param bool                                                                 $interrupted a later round failed; the usage is what the rounds before it took
     */
    public static function write(
        RateLimitService $rateLimits,
        LoggerInterface $logger,
        User $user,
        array $resolved,
        string $keySource,
        MessagesUsage $usage,
        string $inputText,
        string $responseText,
        ?string $turnId,
        bool $interrupted = false,
    ): void {
        $metadata = [
            'provider' => $resolved['provider'],
            'model' => $resolved['providerModelId'],
            'model_id' => $resolved['model_id'],
            'usage' => $usage->toRateLimitUsage(),
            'response_text' => $responseText,
            'input_text' => $inputText,
            'source' => 'MESSAGES_API',
            'key_source' => $keySource,
        ];
        if (null !== $turnId) {
            $metadata['turn_id'] = $turnId;
        }
        if ('user' === $keySource) {
            $metadata['zero_cost'] = true;
        }
        if ($interrupted) {
            $metadata['status'] = GatewayRunInterrupted::ROW_STATUS;
        }

        try {
            LegacyUsageWriter::record($rateLimits, $user, 'MESSAGES', $metadata);
        } catch (\Throwable $e) {
            $logger->error('MessagesGateway: recordUsage failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->getId(),
            ]);
        }
    }
}
