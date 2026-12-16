<?php

declare(strict_types=1);

namespace App\Seed;

use App\Service\Chat\Loop\ChatLoopConfig;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Idempotent seeder for the chat loop switch (BCONFIG, ownerId=0).
 *
 * Insert-if-missing only: a stored value is never touched. Seeds ON (`1`),
 * so a database whose rows were loaded after the migrations (fixtures on a
 * dev or test stack) has the loop on like an install that ran
 * Version20261216150000. `LOOP_ENABLED` in the environment still wins.
 */
#[AsTaggedItem(priority: 145)]
final readonly class ChatLoopConfigSeeder implements SeederInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function label(): string
    {
        return 'chat-loop';
    }

    public function description(): string
    {
        return 'BCONFIG, group=LOOP, ownerId=0 — default ON';
    }

    public function seed(): SeedResult
    {
        return BConfigSeeder::insertIfMissing($this->connection, 'chat_loop_config', [
            ['ownerId' => 0, 'group' => ChatLoopConfig::GROUP, 'setting' => ChatLoopConfig::ENABLED, 'value' => '1'],
        ]);
    }
}
