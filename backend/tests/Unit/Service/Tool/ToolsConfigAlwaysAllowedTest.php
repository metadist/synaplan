<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Config;
use App\Repository\ConfigRepository;
use App\Service\Tool\ToolsConfig;
use PHPUnit\Framework\TestCase;

/**
 * "Always allow" is a standing permission: the person sees every one
 * they gave and takes each back alone.
 */
final class ToolsConfigAlwaysAllowedTest extends TestCase
{
    private const USER = 7;

    /** @var array<int, string> */
    private array $rows = [];

    public function testItListsOnlyWhatThisPersonAllowed(): void
    {
        $this->rows = [
            self::USER => '{"chat_run":["skill:save_to_folder","custom:crm"],"agent-1":["skill:email_me"],"empty":[],"broken":"x"}',
            0 => '{"chat_run":["skill:from_the_default"]}',
            8 => '{"chat_run":["skill:of_someone_else"]}',
        ];

        self::assertSame(
            ['chat_run' => ['skill:save_to_folder', 'custom:crm'], 'agent-1' => ['skill:email_me']],
            $this->config()->alwaysAllowed(self::USER),
        );
        self::assertSame([], $this->config()->alwaysAllowed(9), 'a default is not the person\'s own choice');
    }

    public function testTakingOneBackLeavesTheOthersAndTheToolAsksAgain(): void
    {
        $this->rows = [self::USER => '{"chat_run":["skill:save_to_folder","custom:crm"],"agent-1":["skill:save_to_folder"]}'];
        $config = $this->config();

        $config->removeAlwaysAllow(self::USER, 'chat_run', 'skill:save_to_folder');

        self::assertSame(['chat_run' => ['custom:crm'], 'agent-1' => ['skill:save_to_folder']], $config->alwaysAllowed(self::USER));
        self::assertNotContains('skill:save_to_folder', $config->alwaysAllowTools(self::USER, 'chat_run'));
        self::assertContains('skill:save_to_folder', $config->alwaysAllowTools(self::USER, 'agent-1'), 'the same tool under another key stays allowed');
    }

    public function testTheLastOneLeavesAnEmptyObjectAndAnUnknownOneChangesNothing(): void
    {
        $this->rows = [self::USER => '{"chat_run":["skill:save_to_folder"]}'];
        $config = $this->config();

        $config->removeAlwaysAllow(self::USER, 'chat_run', 'skill:never_allowed');
        self::assertSame('{"chat_run":["skill:save_to_folder"]}', $this->rows[self::USER]);

        $config->removeAlwaysAllow(self::USER, 'chat_run', 'skill:save_to_folder');
        self::assertSame('{}', $this->rows[self::USER]);

        $config->addAlwaysAllow(self::USER, 'chat_run', 'skill:save_to_folder');
        self::assertSame(['chat_run' => ['skill:save_to_folder']], $config->alwaysAllowed(self::USER), 'allowing again works after everything was taken back');
    }

    private function config(): ToolsConfig
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(fn (int $owner, string $group, string $setting): ?string => $this->rows[$owner] ?? null);
        $repository->method('setValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value): Config {
            $this->rows[$owner] = $value;

            return new Config();
        });

        return new ToolsConfig($repository);
    }
}
