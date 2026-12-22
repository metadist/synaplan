<?php

declare(strict_types=1);

namespace App\Service\Mcp\Notion;

use App\Service\Multitask\MultitaskRoutingConfig;

/**
 * Whether the act switch and the connection of this account let a "Save to
 * Notion" step run, in the order the step itself checks them
 * ({@see \App\Service\Multitask\Execution\Runner\SaveToNotionRunner}). The
 * permission of the connection and the Skills page are left to the run.
 *
 * The step editor offers the step while it is ready and otherwise names the
 * reason at a step the task already holds. The switch for connected tools has
 * no state here: while it is off, the whole Notion app answers 404.
 */
final readonly class NotionSaveStep
{
    public const READY = 'ready';
    public const ACT_OFF = 'act_off';
    public const NOT_CONNECTED = 'not_connected';

    public function __construct(
        private MultitaskRoutingConfig $routing,
        private NotionGateway $gateway,
    ) {
    }

    /** @return self::* */
    public function state(int $userId): string
    {
        if (!$this->routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $userId, false)) {
            return self::ACT_OFF;
        }

        return null === $this->gateway->writable($userId) ? self::NOT_CONNECTED : self::READY;
    }
}
