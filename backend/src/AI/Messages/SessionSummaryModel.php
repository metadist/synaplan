<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\Message\SummarizeApiSessionCommand;
use App\Service\MessagesGateway\MessagesGatewayConfig;

/**
 * Who writes the summary of a `/v1/messages` session.
 *
 * The model a person picked in a coding client also says which provider reads
 * their code, so it is that model. A summary is an ordinary call of Synaplan,
 * with the installation's key and, for Claude, to Anthropic itself. Where the
 * request went another way, no model reads the session: it ran on the
 * person's own key, or the operator sends Claude to an address of their own.
 *
 * @phpstan-import-type GatewaySuccess from MessagesGateway
 */
final class SessionSummaryModel
{
    /**
     * @param GatewaySuccess $prepared
     *
     * @return int|null as {@see SummarizeApiSessionCommand} takes it
     */
    public static function of(array $prepared): ?int
    {
        if (!ApiSessionClient::isCodingClient($prepared['session_client'])) {
            return null;
        }
        $isAnthropic = 'anthropic' === strtolower($prepared['resolved']['provider']);
        $wentElsewhere = 'user' === $prepared['key_source']
            || ($isAnthropic && MessagesGatewayConfig::DEFAULT_UPSTREAM_URL !== ($prepared['translator_context']['upstream_url'] ?? null));

        return $wentElsewhere ? SummarizeApiSessionCommand::NO_MODEL : $prepared['resolved']['model_id'];
    }
}
