<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\MessagesGateway;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Feature\FeatureFlagEnv;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\MessagesGateway\MessagesGatewayFlagUpdates;
use App\Service\MessagesGateway\MessagesGatewayPins;
use App\Service\Security\SsrfGuard;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * A partner who installs with the Helm chart sets coding clients up from env
 * files. Each of the 19 settings of `MESSAGES_GATEWAY` has one variable, and
 * the variable wins over the installation's row and over a person's row.
 */
final class MessagesGatewayFromEnvTest extends TestCase
{
    private const PERSON = 7;

    /** An obvious fake, kept out of a literal address so no scanner reads one. */
    private const FAKE_PASSWORD = 'not-a-real-password';

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    public function testEverySwitchAndEveryValueIsCovered(): void
    {
        self::assertSame(MessagesGatewayConfig::SWITCHES, array_keys(self::switchReaders()));
        self::assertEqualsCanonicalizing(MessagesGatewayConfig::VALUES, array_keys(self::values()));
    }

    /** @return iterable<string, array{string}> */
    public static function switches(): iterable
    {
        foreach (MessagesGatewayConfig::SWITCHES as $setting) {
            yield $setting => [$setting];
        }
    }

    #[DataProvider('switches')]
    public function testTheVariableOfASwitchWinsOverEveryStoredRow(string $setting): void
    {
        $read = self::switchReaders()[$setting];
        $variable = 'FEATURE_MESSAGES_GATEWAY_'.$setting;

        $on = $this->config([$variable => 'true'], ['0.'.$setting => '0', self::PERSON.'.'.$setting => '0']);
        self::assertTrue($read($on), $variable.'=true lost to the stored rows.');
        self::assertSame($variable, $on->pinnedSettings()[strtolower($setting)] ?? null);

        $off = $this->config([$variable => 'false'], ['0.'.$setting => '1', self::PERSON.'.'.$setting => '1']);
        self::assertFalse($read($off), $variable.'=false lost to the stored rows.');
    }

    #[DataProvider('switches')]
    public function testASwitchHasOneVariable(string $setting): void
    {
        self::assertFalse(ConfigEnvOverride::isOverridable(MessagesGatewayConfig::CONFIG_GROUP, $setting));

        $read = self::switchReaders()[$setting];
        $config = $this->config(['CONFIG_MESSAGES_GATEWAY_'.$setting => '1'], ['0.'.$setting => '0']);

        self::assertFalse($read($config));
        self::assertSame([], $config->pinnedSettings());
    }

    #[DataProvider('switches')]
    public function testAVariableThatIsNeitherTrueNorFalseLeavesTheStoredRowInCharge(string $setting): void
    {
        $read = self::switchReaders()[$setting];
        $config = $this->config(['FEATURE_MESSAGES_GATEWAY_'.$setting => 'ture'], ['0.'.$setting => '0', self::PERSON.'.'.$setting => '1']);

        self::assertTrue($read($config), 'The person\'s row no longer beats the installation\'s row.');
        self::assertSame([], $config->pinnedSettings());
    }

    /** @return iterable<string, array{string}> */
    public static function valueSettings(): iterable
    {
        foreach (array_keys(self::values()) as $setting) {
            yield $setting => [$setting];
        }
    }

    #[DataProvider('valueSettings')]
    public function testTheVariableOfAValueWinsOverEveryStoredRow(string $setting): void
    {
        ['pinned' => $pinned, 'stored' => $stored, 'expected' => $expected, 'read' => $read] = self::values()[$setting];
        $variable = 'CONFIG_MESSAGES_GATEWAY_'.$setting;
        self::assertTrue(ConfigEnvOverride::isOverridable(MessagesGatewayConfig::CONFIG_GROUP, $setting));

        $config = $this->config([$variable => $pinned], ['0.'.$setting => $stored, self::PERSON.'.'.$setting => $stored]);

        self::assertSame($expected, $read($config), $variable.' lost to the stored rows.');
        self::assertSame([strtolower($setting) => $variable], $config->pinnedSettings());
        self::assertSame([], $this->logged);
    }

    public function testWithNoVariableThePersonsRowBeatsTheInstallationsRow(): void
    {
        $config = $this->config([], [
            '0.ENABLED' => '0',
            self::PERSON.'.ENABLED' => '1',
            '0.WEB_SEARCH_MODE' => 'off',
            self::PERSON.'.WEB_SEARCH_MODE' => 'passthrough',
            '0.UPSTREAM_URL' => 'https://stored.example/',
            '0.MODEL_ALIASES' => '{"stored-alias":"stored-model"}',
        ]);

        self::assertTrue($config->isEnabled(self::PERSON));
        self::assertFalse($config->isEnabled(null));
        self::assertSame(MessagesGatewayConfig::WEB_SEARCH_PASSTHROUGH, $config->webSearchMode(self::PERSON));
        self::assertSame(MessagesGatewayConfig::WEB_SEARCH_OFF, $config->webSearchMode(null));
        self::assertSame('https://stored.example', $config->upstreamUrl());
        self::assertSame(['stored-alias' => 'stored-model'], $config->modelAliases());
        self::assertSame([], $config->pinnedSettings());
    }

    public function testWithNoVariableAndNoRowTheOlderUpstreamVariableStillApplies(): void
    {
        self::assertSame('http://127.0.0.1:8099', $this->config([], [])->upstreamUrl());
    }

    public function testThePinnedUpstreamBeatsTheOlderUpstreamVariable(): void
    {
        $config = $this->config(['CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL' => 'http://models.internal:4000']);

        self::assertSame('http://models.internal:4000', $config->upstreamUrl());
    }

    /** @return iterable<string, array{string, string}> */
    public static function unusableUpstreams(): iterable
    {
        yield 'credentials in the address' => ['https://someone:'.self::FAKE_PASSWORD.'@models.example', 'it carries credentials'];
        yield 'a user without a password' => ['https://someone@models.example', 'it carries credentials'];
        yield 'no scheme' => ['models.example/v1', 'it is not an absolute http or https address'];
        yield 'another scheme' => ['ftp://models.example', 'it is not an absolute http or https address'];
    }

    #[DataProvider('unusableUpstreams')]
    public function testAnUpstreamVariableThatCannotBeUsedLeavesTheStoredAddressInCharge(string $pinned, string $reason): void
    {
        $config = $this->config(['CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL' => $pinned], ['0.UPSTREAM_URL' => 'https://stored.example']);

        self::assertSame('https://stored.example', $config->upstreamUrl());
        self::assertSame([], $config->pinnedSettings());
        self::assertNull($config->pinnedRefusal(MessagesGatewayConfig::KEY_UPSTREAM_URL));
        self::assertNotSame([], $this->logged);
        foreach ($this->logged as [$message, $context]) {
            self::assertSame(['variable' => 'CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL', 'reason' => $reason], $context);
            self::assertStringNotContainsString(self::FAKE_PASSWORD, $message);
        }
    }

    public function testAnAliasVariableThatIsNotJsonLeavesTheStoredMapInCharge(): void
    {
        $config = $this->config(
            ['CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES' => '{claude-x: model-y'],
            ['0.MODEL_ALIASES' => '{"stored-alias":"stored-model"}'],
        );

        self::assertSame(['stored-alias' => 'stored-model'], $config->modelAliases());
        self::assertSame([], $config->pinnedSettings());
        self::assertSame(
            [['variable' => 'CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES', 'reason' => 'it is not a JSON object']],
            array_values(array_unique(array_column($this->logged, 1), \SORT_REGULAR)),
        );
    }

    public function testAnEmptyAliasObjectPinsNoAliases(): void
    {
        $config = $this->config(
            ['CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES' => '{}'],
            ['0.MODEL_ALIASES' => '{"stored-alias":"stored-model"}'],
        );

        self::assertSame([], $config->modelAliases());
        self::assertSame(['model_aliases' => 'CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES'], $config->pinnedSettings());
    }

    public function testAPinnedUpstreamRefusesAWriteAndStoresNothing(): void
    {
        $repository = $this->repository(['CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL' => 'https://pinned.example'], []);
        $config = $this->configOver($repository, []);

        try {
            $config->setUpstreamUrl('https://other.example', 1);
            self::fail('The write of a pinned upstream was accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(
                'upstream_url is set by the environment variable CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL, so this change was not saved. Change or remove that variable in your deployment to manage the setting here.',
                $e->getMessage(),
            );
        }

        self::assertSame([], $repository->writes);
        self::assertSame('https://pinned.example', $config->upstreamUrl());
    }

    public function testAWriteOfAPinnedSettingIsRefusedAndNamesTheVariable(): void
    {
        $config = $this->config([
            'FEATURE_MESSAGES_GATEWAY_ENABLED' => 'true',
            'CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE' => 'off',
        ]);
        $pinned = $config->pinnedSettings();

        self::assertSame(
            ['enabled' => 'FEATURE_MESSAGES_GATEWAY_ENABLED', 'web_search_mode' => 'CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE'],
            $pinned,
        );
        self::assertSame(
            ['MCP_MAX_ITERATIONS' => 4],
            MessagesGatewayFlagUpdates::collect(['mcp_max_iterations' => 4], true, true, $pinned),
        );

        foreach ([['enabled' => false], ['ENABLED' => false], ['mcp_max_iterations' => 4, 'web_search_mode' => 'auto']] as $body) {
            try {
                MessagesGatewayFlagUpdates::collect($body, true, true, $pinned);
                self::fail('A pinned setting was accepted: '.json_encode($body, \JSON_THROW_ON_ERROR));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('_MESSAGES_GATEWAY_', $e->getMessage());
                self::assertStringContainsString('so this change was not saved', $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, \Closure(MessagesGatewayConfig): bool>
     */
    private static function switchReaders(): array
    {
        return [
            MessagesGatewayConfig::KEY_ENABLED => static fn (MessagesGatewayConfig $c): bool => $c->isEnabled(self::PERSON),
            MessagesGatewayConfig::KEY_ALLOW_OPERATOR_KEY => static fn (MessagesGatewayConfig $c): bool => $c->allowOperatorKey(self::PERSON),
            MessagesGatewayConfig::KEY_MCP_TOOLS_ENABLED => static fn (MessagesGatewayConfig $c): bool => $c->isMcpToolsEnabled(self::PERSON),
            MessagesGatewayConfig::KEY_MCP_TOOLS_WITH_CLIENT_TOOLS => static fn (MessagesGatewayConfig $c): bool => $c->allowMcpToolsWithClientTools(self::PERSON),
            MessagesGatewayConfig::KEY_CONTEXT_INJECTION_ENABLED => static fn (MessagesGatewayConfig $c): bool => $c->isContextInjectionEnabled(self::PERSON),
            MessagesGatewayConfig::KEY_BUDGET_NOTICE_ENABLED => static fn (MessagesGatewayConfig $c): bool => $c->isBudgetNoticeEnabled(self::PERSON),
            MessagesGatewayConfig::KEY_SESSION_SUMMARY_ENABLED => static fn (MessagesGatewayConfig $c): bool => $c->isSessionSummaryEnabled(self::PERSON),
        ];
    }

    /**
     * Setting → the variable's value, a different stored value, and what the gateway reads.
     *
     * @return array<string, array{pinned: string, stored: string, expected: mixed, read: \Closure(MessagesGatewayConfig): mixed}>
     */
    private static function values(): array
    {
        return [
            MessagesGatewayConfig::KEY_UPSTREAM_URL => ['pinned' => 'http://models.internal:4000/', 'stored' => 'https://stored.example', 'expected' => 'http://models.internal:4000', 'read' => static fn (MessagesGatewayConfig $c): string => $c->upstreamUrl()],
            MessagesGatewayConfig::KEY_MODEL_ALIASES => ['pinned' => '{"claude-x":"model-y"}', 'stored' => '{"stored-alias":"stored-model"}', 'expected' => ['claude-x' => 'model-y'], 'read' => static fn (MessagesGatewayConfig $c): array => $c->modelAliases()],
            MessagesGatewayConfig::KEY_MCP_MAX_ITERATIONS => ['pinned' => '12', 'stored' => '3', 'expected' => 12, 'read' => static fn (MessagesGatewayConfig $c): int => $c->mcpMaxIterations(self::PERSON)],
            MessagesGatewayConfig::KEY_WEB_SEARCH_MODE => ['pinned' => 'off', 'stored' => 'synaplan', 'expected' => 'off', 'read' => static fn (MessagesGatewayConfig $c): string => $c->webSearchMode(self::PERSON)],
            MessagesGatewayConfig::KEY_WEB_SEARCH_MAX_ROUNDS => ['pinned' => '6', 'stored' => '1', 'expected' => 6, 'read' => static fn (MessagesGatewayConfig $c): int => $c->webSearchMaxRounds(self::PERSON)],
            MessagesGatewayConfig::KEY_WEB_FETCH_MODE => ['pinned' => 'passthrough', 'stored' => 'off', 'expected' => 'passthrough', 'read' => static fn (MessagesGatewayConfig $c): string => $c->webFetchMode(self::PERSON)],
            MessagesGatewayConfig::KEY_WEB_FETCH_MAX_PER_TURN => ['pinned' => '0', 'stored' => '5', 'expected' => 0, 'read' => static fn (MessagesGatewayConfig $c): int => $c->webFetchMaxPerTurn(self::PERSON)],
            MessagesGatewayConfig::KEY_KNOWLEDGE_TOOLS => ['pinned' => 'all', 'stored' => 'off', 'expected' => 'all', 'read' => static fn (MessagesGatewayConfig $c): string => $c->knowledgeTools(self::PERSON)],
            MessagesGatewayConfig::KEY_VISION_MODE => ['pinned' => 'passthrough', 'stored' => 'off', 'expected' => 'passthrough', 'read' => static fn (MessagesGatewayConfig $c): string => $c->visionMode(self::PERSON)],
            MessagesGatewayConfig::KEY_VISION_IMAGE_DETAIL => ['pinned' => 'low', 'stored' => 'high', 'expected' => 'low', 'read' => static fn (MessagesGatewayConfig $c): string => $c->visionImageDetail(self::PERSON)],
            MessagesGatewayConfig::KEY_VISION_MAX_IMAGES => ['pinned' => '7', 'stored' => '50', 'expected' => 7, 'read' => static fn (MessagesGatewayConfig $c): int => $c->visionMaxImages(self::PERSON)],
            MessagesGatewayConfig::KEY_CODING_MODEL => ['pinned' => 'moonshotai/kimi-k2.6', 'stored' => 'stored-model', 'expected' => 'moonshotai/kimi-k2.6', 'read' => static fn (MessagesGatewayConfig $c): string => $c->codingModel()],
        ];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $rows "<owner id>.<SETTING>" → stored value
     */
    private function config(array $env, array $rows = []): MessagesGatewayConfig
    {
        return $this->configOver($this->repository($env, $rows), $env);
    }

    /**
     * @param array<string, string> $env
     */
    private function configOver(ConfigRepository $repository, array $env): MessagesGatewayConfig
    {
        $logged = &$this->logged;
        $logger = new class($logged) extends AbstractLogger {
            /** @param list<array{string, array<string, mixed>}> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = [(string) $message, $context];
            }
        };

        return new MessagesGatewayConfig(
            $repository,
            $this->createStub(SsrfGuard::class),
            $logger,
            'http://127.0.0.1:8099',
            null,
            new MessagesGatewayPins($repository, $logger, new FeatureFlagEnv($env)),
        );
    }

    /**
     * The real repository over a fixed environment and fixed rows: the pin
     * is applied by the code under test, not by the double.
     *
     * @param array<string, string> $env
     * @param array<string, string> $rows
     *
     * @return ConfigRepository&object{writes: list<string>}
     */
    private function repository(array $env, array $rows): ConfigRepository
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new class($registry, new ConfigEnvOverride($env), $rows) extends ConfigRepository {
            /** @var list<string> */
            public array $writes = [];

            /** @param array<string, string> $rows */
            public function __construct(ManagerRegistry $registry, ConfigEnvOverride $envOverride, private readonly array $rows)
            {
                parent::__construct($registry, $envOverride);
            }

            public function findOneBy(array $criteria, ?array $orderBy = null): ?Config
            {
                $value = $this->rows[$criteria['ownerId'].'.'.$criteria['setting']] ?? null;
                if (null === $value || MessagesGatewayConfig::CONFIG_GROUP !== $criteria['group']) {
                    return null;
                }

                return (new Config())
                    ->setOwnerId((int) $criteria['ownerId'])
                    ->setGroup((string) $criteria['group'])
                    ->setSetting((string) $criteria['setting'])
                    ->setValue($value);
            }

            public function setValue(int $ownerId, string $group, string $setting, string $value): Config
            {
                $this->writes[] = $setting;

                return new Config();
            }
        };
    }
}
