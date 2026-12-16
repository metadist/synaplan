<?php

declare(strict_types=1);

namespace App\Service\Connection;

use App\Service\PlatformLink\PickupService;

/**
 * The "Connected channels" list of the planner prompt: every connected
 * channel, and every linked cloud Synaplan may read.
 *
 * A linked cloud has no connection of its own and takes no files here, so it
 * stays out of {@see PlannerChannelCatalog::forUser()}, which delivery uses
 * too. It is listed for `folder_fetch` only, under the name that step resolves.
 */
final readonly class PlannerChannelList
{
    private const NONE = '(none)';

    public function __construct(
        private PlannerChannelCatalog $channels,
        private PickupService $pickups,
    ) {
    }

    public function render(?int $ownerId): string
    {
        if (null === $ownerId || $ownerId <= 0) {
            return self::NONE;
        }

        $lines = [];
        $used = [];
        foreach ($this->channels->forUser($ownerId) as $channel) {
            $used[] = $channel->key;
            $lines[] = self::line($channel->key, $channel->kind, $channel->label, implode(' / ', $channel->capabilities));
        }
        foreach ($this->pickups->readableLinks($ownerId, $used) as $link) {
            $lines[] = self::line($link['channel'], PlannerChannel::KIND_FOLDER, $link['host'].', read only', 'folder_fetch');
        }

        return [] === $lines ? self::NONE : implode("\n", $lines);
    }

    private static function line(string $key, string $kind, string $label, string $capabilities): string
    {
        return sprintf('- "%s": %s — %s. Use params.channel="%s" with %s.', $key, $kind, $label, $key, $capabilities);
    }
}
