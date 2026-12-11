<?php

declare(strict_types=1);

namespace App\Service\Tool\Source;

use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;

/**
 * Sends a chat run makes that no planner skill covers: a public link to a
 * file and a copy into a linked cloud. They exist so the approval policy
 * can decide on them; the loop runs them itself and never offers them as
 * connected tools.
 */
final readonly class ChatRunSendToolSource implements ToolSourceInterface
{
    public const SHARE_LINK = 'skill:share_link';
    public const SEND_TO_PLATFORM = 'skill:send_to_platform';

    /** A public link reaches anyone who has it, so its approval is never turned into "Always allow". */
    public const ASKS_EVERY_TIME = [self::SHARE_LINK];

    public function source(): ToolSource
    {
        return ToolSource::Skill;
    }

    public function describe(int $userId, array $context = []): array
    {
        return [
            new ToolDescriptor(
                name: self::SHARE_LINK,
                title: 'share_link',
                description: 'Make a public link to a file of the chat.',
                inputSchema: ['type' => 'object', 'properties' => []],
                sideEffect: SideEffect::Write,
                source: ToolSource::Skill,
                ownerId: 0,
                meta: ['chat_run' => true],
            ),
            new ToolDescriptor(
                name: self::SEND_TO_PLATFORM,
                title: 'send_to_platform',
                description: 'Copy a file of the chat into a linked cloud.',
                inputSchema: ['type' => 'object', 'properties' => []],
                sideEffect: SideEffect::Write,
                source: ToolSource::Skill,
                ownerId: 0,
                meta: ['chat_run' => true],
            ),
        ];
    }

    public static function asksEveryTime(string $tool): bool
    {
        return \in_array($tool, self::ASKS_EVERY_TIME, true);
    }
}
