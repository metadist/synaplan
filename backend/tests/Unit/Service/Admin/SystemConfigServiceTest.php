<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Admin;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Model\SecretPlace;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\Gate\ModuleGateConfig;
use App\Module\ModuleRegistry;
use App\Repository\ConfigRepository;
use App\Seed\ModuleGateSeeder;
use App\Service\Admin\SystemConfig\DatabaseRow;
use App\Service\Admin\SystemConfigService;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Feature\FeatureFlagEnv;
use App\Service\Message\ConversationSummaryConstants;
use App\Service\Microsoft\MicrosoftOAuthConfig;
use App\Service\Security\EncryptionService;
use App\Tests\Support\SystemConfigServiceFactory;
use App\Tests\Unit\Module\Fixture\BuildsAllModules;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Focused tests for SystemConfigService's database-backed config writes —
 * notably the multi-task routing master switch and the rolling-summary knobs,
 * which use a dbGroup/dbKey override to target a row outside the default group.
 */
final class SystemConfigServiceTest extends TestCase
{
    use BuildsAllModules;

    private ConfigRepository&MockObject $configRepository;
    private SystemConfigService $service;

    protected function setUp(): void
    {
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->service = SystemConfigServiceFactory::build(['configRepository' => $this->configRepository]);
    }

    /**
     * REGISTRATION_ENABLED is stored in BCONFIG but an explicit environment
     * variable still wins. Without the marker the page would show a toggle the
     * admin can move while nothing changes.
     */
    public function testAccessFlagIsReportedAsPinnedByTheEnvironment(): void
    {
        $envWasSet = \array_key_exists('REGISTRATION_ENABLED', $_ENV);
        $original = $envWasSet ? $_ENV['REGISTRATION_ENABLED'] : null;
        $_ENV['REGISTRATION_ENABLED'] = 'false';

        try {
            $values = $this->service->getValues();

            $this->assertTrue($values['REGISTRATION_ENABLED']['envOverride']);
            $this->assertSame('false', $values['REGISTRATION_ENABLED']['effectiveValue']);
        } finally {
            if ($envWasSet) {
                $_ENV['REGISTRATION_ENABLED'] = $original;
            } else {
                unset($_ENV['REGISTRATION_ENABLED']);
            }
        }
    }

    public function testRegistrationModeIsReportedAsPinnedByTheEnvironment(): void
    {
        $envWasSet = \array_key_exists('REGISTRATION_MODE', $_ENV);
        $original = $envWasSet ? $_ENV['REGISTRATION_MODE'] : null;
        $_ENV['REGISTRATION_MODE'] = 'admission';

        try {
            $values = $this->service->getValues();

            $this->assertTrue($values['REGISTRATION_MODE']['envOverride']);
            $this->assertSame('admission', $values['REGISTRATION_MODE']['effectiveValue']);
        } finally {
            if ($envWasSet) {
                $_ENV['REGISTRATION_MODE'] = $original;
            } else {
                unset($_ENV['REGISTRATION_MODE']);
            }
        }
    }

    public function testAnUnknownRegistrationModeIsRefusedAndLeavesTheRowAlone(): void
    {
        $this->configRepository->expects($this->never())->method('setValue');

        $result = $this->service->setValue('REGISTRATION_MODE', 'admision');

        $this->assertFalse($result['success']);
        $this->assertSame('Choose one of: open, admission.', $result['message']);
    }

    /**
     * The value goes into the IMAP mailbox string and the address shown to
     * users; a typo must be refused on save instead of breaking both later.
     */
    public function testAnInvalidSmartMailboxDomainIsRefusedOnSave(): void
    {
        $result = $this->service->setValue('SMART_MAILBOX_DOMAINS', 'example.org" OR ALL "');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('SMART_MAILBOX_DOMAINS is invalid', $result['message']);
    }

    public function testAnImapHostWithAMailboxFlagIsRefusedOnSave(): void
    {
        $result = $this->service->setValue('SMART_MAILBOX_IMAP_HOST', 'imap.example.org/novalidate-cert');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('SMART_MAILBOX_IMAP_HOST is invalid', $result['message']);
    }

    public function testAKnownRegistrationModeIsStored(): void
    {
        $this->configRepository->expects($this->once())
            ->method('setValue')
            ->with(0, 'ACCESS', 'REGISTRATION_MODE', 'admission');

        $result = $this->service->setValue('REGISTRATION_MODE', 'admission');

        $this->assertTrue($result['success']);
    }

    public function testAccessFlagWithoutAnEnvironmentVariableIsNotMarked(): void
    {
        $envWasSet = \array_key_exists('GUEST_CHAT_ENABLED', $_ENV);
        $original = $envWasSet ? $_ENV['GUEST_CHAT_ENABLED'] : null;
        unset($_ENV['GUEST_CHAT_ENABLED']);

        try {
            $values = $this->service->getValues();

            $this->assertArrayNotHasKey('envOverride', $values['GUEST_CHAT_ENABLED']);
        } finally {
            if ($envWasSet) {
                $_ENV['GUEST_CHAT_ENABLED'] = $original;
            }
        }
    }

    /**
     * The multi-task master switch is exposed under the flat admin key
     * MULTITASK_ROUTING_ENABLED but MUST write to the BCONFIG row that
     * MultitaskRoutingConfig reads: group MULTITASK / setting ROUTING_ENABLED
     * (not the default QDRANT_SEARCH group). This is the dbGroup/dbKey override.
     */
    public function testMultitaskRoutingWritesToTheMultitaskGroupRow(): void
    {
        $this->configRepository->expects($this->once())
            ->method('setValue')
            ->with(0, 'MULTITASK', 'ROUTING_ENABLED', 'true');

        $result = $this->service->setValue('MULTITASK_ROUTING_ENABLED', 'true', 7);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['requiresRestart']);
    }

    /**
     * A database-backed secret must never reach BCONFIG in plain text — the row
     * is readable by anyone with DB access and by every other config reader.
     */
    public function testM365ClientSecretIsEncryptedBeforeItIsStored(): void
    {
        $stored = null;
        $this->configRepository->expects($this->once())
            ->method('setValue')
            ->willReturnCallback(function (int $owner, string $group, string $setting, string $value) use (&$stored) {
                self::assertSame(0, $owner);
                self::assertSame(MicrosoftOAuthConfig::CONFIG_GROUP, $group);
                self::assertSame(MicrosoftOAuthConfig::KEY_CLIENT_SECRET, $setting);
                $stored = $value;

                return new Config();
            });

        $result = $this->service->setValue('M365_CLIENT_SECRET', 'super-secret');

        self::assertTrue($result['success']);
        self::assertIsString($stored);
        self::assertNotSame('super-secret', $stored);
        self::assertSame(
            'super-secret',
            (new EncryptionService('test-secret', new NullLogger()))->decrypt(
                $stored,
                SecretPlace::config(0, MicrosoftOAuthConfig::CONFIG_GROUP, MicrosoftOAuthConfig::KEY_CLIENT_SECRET),
            ),
        );
    }

    public function testM365ClientSecretIsMaskedWhenRead(): void
    {
        $this->configRepository->expects($this->atLeastOnce())->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => MicrosoftOAuthConfig::CONFIG_GROUP === $group
                && MicrosoftOAuthConfig::KEY_CLIENT_SECRET === $setting
                    ? 'some-ciphertext'
                    : null
        );

        $secret = $this->service->getValues()['M365_CLIENT_SECRET'];

        self::assertTrue($secret['isSet']);
        self::assertTrue($secret['isMasked']);
        self::assertStringNotContainsString('some-ciphertext', $secret['value']);
    }

    /**
     * Existing users were grandfathered to an explicit per-user OFF row that
     * overrides the global flag. When an admin toggles the global switch we
     * drop their own per-user override so the value applies to them too.
     */
    public function testEnablingClearsActingAdminPerUserOverride(): void
    {
        $this->configRepository->expects($this->once())
            ->method('deleteValue')
            ->with(7, 'MULTITASK', 'ROUTING_ENABLED');

        $this->service->setValue('MULTITASK_ROUTING_ENABLED', 'true', 7);
    }

    public function testDisablingAlsoClearsActingAdminPerUserOverride(): void
    {
        $this->configRepository->expects($this->once())
            ->method('deleteValue')
            ->with(7, 'MULTITASK', 'ROUTING_ENABLED');

        $this->service->setValue('MULTITASK_ROUTING_ENABLED', 'false', 7);
    }

    public function testMultitaskWriteWithoutActingUserDoesNotDeleteAnything(): void
    {
        $this->configRepository->expects($this->never())->method('deleteValue');

        $this->service->setValue('MULTITASK_ROUTING_ENABLED', 'true');
    }

    public function testMcpClientWritesToTheMcpGroupRow(): void
    {
        $this->configRepository->expects($this->once())
            ->method('setValue')
            ->with(0, 'MCP', 'CLIENT_ENABLED', 'true');

        $result = $this->service->setValue('MCP_CLIENT_ENABLED', 'true', 7);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['requiresRestart']);
    }

    public function testEnablingMcpClientClearsActingAdminPerUserOverride(): void
    {
        $this->configRepository->expects($this->once())
            ->method('deleteValue')
            ->with(7, 'MCP', 'CLIENT_ENABLED');

        $this->service->setValue('MCP_CLIENT_ENABLED', 'true', 7);
    }

    /**
     * Reads must also resolve through the dbGroup/dbKey override so the admin
     * UI reflects the actual MultitaskRoutingConfig row.
     */
    public function testGetValuesReadsMultitaskFlagFromTheMultitaskGroup(): void
    {
        $this->configRepository->expects($this->atLeastOnce())
            ->method('getValue')
            ->willReturnCallback(
                static fn (int $owner, string $group, string $setting): ?string => 'MULTITASK' === $group && 'ROUTING_ENABLED' === $setting ? 'false' : null
            );

        $values = $this->service->getValues();

        $this->assertSame('false', $values['MULTITASK_ROUTING_ENABLED']['value']);
        $this->assertTrue($values['MULTITASK_ROUTING_ENABLED']['isSet']);
    }

    public function testGetValuesExposesActingAdminsEffectiveRoutingOverride(): void
    {
        $this->configRepository->expects($this->atLeastOnce())
            ->method('getValue')
            ->willReturnCallback(
                static function (int $owner, string $group, string $setting): ?string {
                    if ('MULTITASK' !== $group || 'ROUTING_ENABLED' !== $setting) {
                        return null;
                    }

                    return 7 === $owner ? 'false' : 'true';
                }
            );

        $values = $this->service->getValues(7);
        $routing = $values['MULTITASK_ROUTING_ENABLED'];

        $this->assertSame('true', $routing['value']);
        $this->assertTrue($routing['hasPersonalOverride']);
        $this->assertSame('false', $routing['effectiveForMe']);
    }

    public function testGetValuesFallsBackToGlobalRoutingValueWithoutPersonalOverride(): void
    {
        $this->configRepository->expects($this->atLeastOnce())
            ->method('getValue')
            ->willReturnCallback(
                static fn (int $owner, string $group, string $setting): ?string => 0 === $owner
                    && 'MULTITASK' === $group
                    && 'ROUTING_ENABLED' === $setting
                        ? 'true'
                        : null
            );

        $values = $this->service->getValues(7);
        $routing = $values['MULTITASK_ROUTING_ENABLED'];

        $this->assertSame('true', $routing['value']);
        $this->assertFalse($routing['hasPersonalOverride']);
        $this->assertSame('true', $routing['effectiveForMe']);
    }

    /**
     * The rolling-summary knobs are exposed under flat CONVERSATION_SUMMARY_*
     * admin keys but must land in the BCONFIG rows
     * ConversationSummaryConfigService reads: group CONVERSATION_SUMMARY with
     * the bare setting name.
     */
    public function testConversationSummaryWritesToTheSummaryGroupRow(): void
    {
        $this->configRepository->expects($this->once())
            ->method('setValue')
            ->with(0, ConversationSummaryConstants::CONFIG_GROUP, 'RECENT_VERBATIM_CHARS', '6000');

        $result = $this->service->setValue('CONVERSATION_SUMMARY_RECENT_VERBATIM_CHARS', '6000', 7);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['requiresRestart']);
    }

    /**
     * ConversationSummaryConfigService discards a non-positive value and uses
     * its constant default, so storing one would be a silent no-op.
     */
    public function testConversationSummaryRejectsNonPositiveSizes(): void
    {
        $this->configRepository->expects($this->never())->method('setValue');

        $result = $this->service->setValue('CONVERSATION_SUMMARY_TIERS', '0', 7);

        $this->assertFalse($result['success']);
    }

    /**
     * The deep-memory knobs are exposed under flat DIGEST_* admin keys but
     * must land in the BCONFIG rows MessageDigestConfig reads: group DIGEST
     * with the bare setting name, ownerId 0.
     */
    public function testDigestKnobWritesToTheDigestGroupRow(): void
    {
        $this->configRepository->expects($this->once())
            ->method('setValue')
            ->with(0, MessageDigestConfig::CONFIG_GROUP, 'RECENCY_HALF_LIFE_DAYS', '90');

        $result = $this->service->setValue('DIGEST_RECENCY_HALF_LIFE_DAYS', '90', 7);

        $this->assertTrue($result['success']);
        $this->assertFalse($result['requiresRestart']);
    }

    public function testDigestScoreKnobsRejectOutOfRangeValues(): void
    {
        $this->configRepository->expects($this->never())->method('setValue');

        $this->assertFalse($this->service->setValue('DIGEST_MIN_SCORE', '1.5', 7)['success']);
        $this->assertFalse($this->service->setValue('DIGEST_PULL_MIN_SCORE', '-0.1', 7)['success']);
    }

    public function testDigestScoreKnobsAcceptFractions(): void
    {
        $this->configRepository->expects($this->exactly(2))->method('setValue');

        $this->assertTrue($this->service->setValue('DIGEST_MIN_SCORE', '0.55', 7)['success']);
        $this->assertTrue($this->service->setValue('DIGEST_PULL_MIN_SCORE', '0.7', 7)['success']);
    }

    public function testDigestCountKnobsRejectNonPositiveValuesButPullTopNAllowsZero(): void
    {
        $written = [];
        $this->configRepository->method('setValue')
            ->willReturnCallback(static function (int $ownerId, string $group, string $key, string $value) use (&$written): Config {
                $written[] = $key;

                return new Config();
            });

        $this->assertFalse($this->service->setValue('DIGEST_BATCH_SIZE', '0', 7)['success']);
        $this->assertFalse($this->service->setValue('DIGEST_MAX_PER_USER', '2.5', 7)['success']);
        $this->assertFalse($this->service->setValue('DIGEST_PULL_TOP_N', '-1', 7)['success']);

        // 0 is a valid PULL_TOP_N: it disables verbatim pulling.
        $this->assertTrue($this->service->setValue('DIGEST_PULL_TOP_N', '0', 7)['success']);
        $this->assertSame(['PULL_TOP_N'], $written);
    }

    public function testDigestDefaultsMirrorTheConfigClass(): void
    {
        $this->configRepository->method('getValue')->willReturn(null);

        $values = $this->service->getValues();

        $this->assertFalse($values['DIGEST_ENABLED']['isSet']);
        $this->assertSame(
            var_export(MessageDigestConfig::DEFAULT_ENABLED, true),
            $values['DIGEST_ENABLED']['value'],
        );
        $this->assertSame(
            (string) MessageDigestConfig::DEFAULT_MAX_PER_USER,
            $values['DIGEST_MAX_PER_USER']['value'],
        );
        $this->assertSame(
            (string) MessageDigestConfig::DEFAULT_MIN_SCORE,
            $values['DIGEST_MIN_SCORE']['value'],
        );
        $this->assertSame(
            (string) MessageDigestConfig::DEFAULT_RECENCY_HALF_LIFE_DAYS,
            $values['DIGEST_RECENCY_HALF_LIFE_DAYS']['value'],
        );
    }

    public function testIamFlagsWriteToTheIamGroupRow(): void
    {
        $calls = [];
        $this->configRepository->expects($this->exactly(2))
            ->method('setValue')
            ->willReturnCallback(
                static function (int $owner, string $group, string $setting, string $value) use (&$calls): Config {
                    $calls[] = [$owner, $group, $setting, $value];

                    return new Config();
                }
            );

        $groups = $this->service->setValue('FEATURE_IAM_GROUPS_ENABLED', 'true', 1);
        $sharing = $this->service->setValue('FEATURE_IAM_SHARING_ENABLED', 'true', 1);

        $this->assertTrue($groups['success']);
        $this->assertFalse($groups['requiresRestart']);
        $this->assertTrue($sharing['success']);
        $this->assertSame([
            [0, 'IAM', 'GROUPS_ENABLED', 'true'],
            [0, 'IAM', 'SHARING_ENABLED', 'true'],
        ], $calls);
    }

    public function testIamFlagOneIsShownAsEnabled(): void
    {
        $this->configRepository->expects($this->atLeastOnce())
            ->method('getValue')
            ->willReturnCallback(
                static fn (int $owner, string $group, string $setting): ?string => 0 === $owner
                    && 'IAM' === $group
                    && 'GROUPS_ENABLED' === $setting
                        ? '1'
                        : null
            );

        $values = $this->service->getValues();

        $this->assertSame('true', $values['FEATURE_IAM_GROUPS_ENABLED']['value']);
        $this->assertTrue($values['FEATURE_IAM_GROUPS_ENABLED']['isSet']);
    }

    /**
     * Every toggle on the Features tab is keyed by the environment variable
     * that pins it, so the "locked by {key}" hint names a variable that exists
     * and docs/FEATURE_FLAGS.md can be derived from the schema.
     */
    public function testFeatureTabKeysAreTheirOwnEnvironmentVariable(): void
    {
        $schema = $this->service->getSchema();

        $this->assertArrayHasKey('features', $schema['tabs']);

        $seen = [];
        foreach ($schema['tabs']['features']['sections'] as $section) {
            foreach ($section['fields'] as $key) {
                $field = $schema['fields'][$key];
                $this->assertSame('features', $field['tab'], $key);
                $this->assertSame('boolean', $field['type'], $key);
                $this->assertSame('database', $field['source'] ?? null, $key);
                $this->assertSame(FeatureFlagEnv::envVarFor($field['dbGroup'] ?? '', $field['dbKey'] ?? ''), $key);
                $seen[] = $key;
            }
        }

        foreach ([
            'FEATURE_IAM_GROUPS_ENABLED', 'FEATURE_IAM_SHARING_ENABLED', 'FEATURE_IAM_GROUP_POLICIES_ENABLED',
            'FEATURE_IAM_DIRECTORY_SYNC_ENABLED', 'FEATURE_AGENTS_ENABLED', 'FEATURE_AGENTS_ROUTABLE_ENABLED',
            'FEATURE_BUNDLE_ENABLED', 'FEATURE_WORKFLOWS_BUILDER_ENABLED', 'FEATURE_MULTITASK_URL_FETCH_ENABLED',
            'FEATURE_TOOLS_REGISTRY_ENABLED', 'FEATURE_TOOLS_APPROVALS_ENABLED', 'FEATURE_TOOLS_CUSTOM_HTTP_ENABLED',
            'FEATURE_DOCUMENT_TOOLS_ENABLED', 'FEATURE_DESKTOP_AGENT_ENABLED', 'FEATURE_PLATFORM_LINKS_ENABLED',
            'FEATURE_SEARCH_AI_ENABLED',
        ] as $expected) {
            $this->assertContains($expected, $seen);
            $this->assertSame('true', $schema['fields'][$expected]['default'], $expected.' ships ON');
        }
    }

    public function testFeatureFlagPinnedByTheEnvironmentIsReportedAsLocked(): void
    {
        $this->configRepository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'WORKFLOWS' === $group ? '1' : null
        );
        $service = SystemConfigServiceFactory::build([
            'configRepository' => $this->configRepository,
            'featureFlagEnv' => new FeatureFlagEnv(['FEATURE_WORKFLOWS_BUILDER_ENABLED' => 'false']),
        ]);

        $values = $service->getValues();

        $this->assertTrue($values['FEATURE_WORKFLOWS_BUILDER_ENABLED']['envOverride']);
        $this->assertSame('false', $values['FEATURE_WORKFLOWS_BUILDER_ENABLED']['effectiveValue']);
        $this->assertSame('true', $values['FEATURE_WORKFLOWS_BUILDER_ENABLED']['value'], 'the stored row is still shown');
        $this->assertArrayNotHasKey('envOverride', $values['FEATURE_AGENTS_ENABLED']);
    }

    public function testConversationSummaryDefaultsMirrorTheConstants(): void
    {
        // No BCONFIG rows exist by default (there is no seeder), so what the
        // admin UI shows has to be what the code actually falls back to.
        $this->configRepository->method('getValue')->willReturn(null);

        $values = $this->service->getValues();

        $this->assertFalse($values['CONVERSATION_SUMMARY_ENABLED']['isSet']);
        $this->assertSame(
            var_export(ConversationSummaryConstants::ENABLED, true),
            $values['CONVERSATION_SUMMARY_ENABLED']['value'],
        );
        $this->assertSame(
            (string) ConversationSummaryConstants::RECENT_VERBATIM_CHARS,
            $values['CONVERSATION_SUMMARY_RECENT_VERBATIM_CHARS']['value'],
        );
        $this->assertSame(
            (string) ConversationSummaryConstants::TIERS,
            $values['CONVERSATION_SUMMARY_TIERS']['value'],
        );
    }

    public function testDoclingFieldsLiveOnTheProcessingTabNextToTika(): void
    {
        $schema = $this->service->getSchema();

        self::assertSame(
            ['DOCLING_BASE_URL', 'DOCLING_TIMEOUT_MS', 'DOCLING_MAX_BYTES'],
            $schema['tabs']['processing']['sections']['docling']['fields'],
        );
        self::assertSame('processing', $schema['fields']['DOCLING_BASE_URL']['tab']);
        self::assertSame('url', $schema['fields']['DOCLING_BASE_URL']['type']);
        self::assertSame('docling', $schema['fields']['DOCLING_TIMEOUT_MS']['section']);
    }

    public function testQdrantApiKeyIsMaskedAndNeverReturned(): void
    {
        $this->configRepository->method('getValue')->willReturn(null);
        $_ENV['QDRANT_API_KEY'] = 'super-secret-qdrant-key';
        $_SERVER['QDRANT_API_KEY'] = 'super-secret-qdrant-key';

        try {
            $values = $this->service->getValues(null, ['QDRANT_API_KEY']);
            $schema = $this->service->getSchema();

            self::assertSame('password', $schema['fields']['QDRANT_API_KEY']['type']);
            self::assertTrue($schema['fields']['QDRANT_API_KEY']['sensitive']);
            self::assertTrue($values['QDRANT_API_KEY']['isMasked']);
            self::assertTrue($values['QDRANT_API_KEY']['isSet']);
            self::assertSame('••••••••', $values['QDRANT_API_KEY']['value']);
            self::assertStringNotContainsString('super-secret-qdrant-key', (string) json_encode($values));
        } finally {
            unset($_ENV['QDRANT_API_KEY'], $_SERVER['QDRANT_API_KEY']);
        }
    }

    public function testQdrantConnectionTestSendsTheApiKeyAndNamesARejection(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = [$url, $options['headers'] ?? []];
            if (str_ends_with($url, '/healthz')) {
                return new MockResponse('healthz check passed', ['http_code' => 200]);
            }

            return new MockResponse('Invalid API key or JWT', ['http_code' => 401]);
        });
        $service = SystemConfigServiceFactory::build([
            'configRepository' => $this->configRepository,
            'http' => $http,
        ]);
        $_ENV['QDRANT_URL'] = 'http://qdrant:6333';
        $_ENV['QDRANT_API_KEY'] = 'super-secret-qdrant-key';

        try {
            $result = $service->testConnection('qdrant');
        } finally {
            unset($_ENV['QDRANT_URL'], $_ENV['QDRANT_API_KEY']);
        }

        self::assertFalse($result['success']);
        self::assertStringContainsString('rejected the API key', $result['message']);
        self::assertStringNotContainsString('super-secret-qdrant-key', $result['message']);
        self::assertCount(2, $seen);
        $flat = (string) json_encode($seen);
        self::assertStringContainsString('api-key', $flat);
        self::assertStringContainsString('super-secret-qdrant-key', $flat);
    }

    public function testDoclingConnectionTestFailsWhenUrlIsEmpty(): void
    {
        $envWasSet = \array_key_exists('DOCLING_BASE_URL', $_ENV);
        $original = $envWasSet ? $_ENV['DOCLING_BASE_URL'] : null;
        $_ENV['DOCLING_BASE_URL'] = '';

        try {
            $result = $this->service->testConnection('docling');

            self::assertFalse($result['success']);
            self::assertStringContainsString('DOCLING_BASE_URL', $result['message']);
        } finally {
            if ($envWasSet) {
                $_ENV['DOCLING_BASE_URL'] = $original;
            } else {
                unset($_ENV['DOCLING_BASE_URL']);
            }
        }
    }

    /**
     * Assistants, the workflow builder and bundle export write their own
     * BCONFIG group, not the default QDRANT_SEARCH group. The Features-tab
     * keys are the FEATURE_* pins that #1827 introduced.
     */
    public function testProductFeatureFlagsWriteToTheirOwnGroupRow(): void
    {
        $calls = [];
        $this->configRepository->expects($this->exactly(4))
            ->method('setValue')
            ->willReturnCallback(
                static function (int $owner, string $group, string $setting, string $value) use (&$calls): Config {
                    $calls[] = [$owner, $group, $setting, $value];

                    return new Config();
                }
            );

        foreach ([
            'FEATURE_AGENTS_ENABLED',
            'FEATURE_AGENTS_ROUTABLE_ENABLED',
            'FEATURE_BUNDLE_ENABLED',
            'FEATURE_WORKFLOWS_BUILDER_ENABLED',
        ] as $key) {
            $this->assertTrue($this->service->setValue($key, 'true', 1)['success'], $key);
        }

        $this->assertSame([
            [0, 'AGENTS', 'ENABLED', 'true'],
            [0, 'AGENTS', 'ROUTABLE_ENABLED', 'true'],
            [0, 'BUNDLE', 'ENABLED', 'true'],
            [0, 'WORKFLOWS', 'BUILDER_ENABLED', 'true'],
        ], $calls);
    }

    /**
     * AgentConfig resolves the per-user row before the global one, and a per-user
     * row is exactly how these features were enabled while there was no UI. An
     * admin who has one would otherwise not see their own change.
     */
    public function testEnablingAssistantsClearsActingAdminPerUserOverride(): void
    {
        $this->configRepository->expects($this->once())
            ->method('deleteValue')
            ->with(7, 'AGENTS', 'ENABLED');

        $this->service->setValue('FEATURE_AGENTS_ENABLED', 'true', 7);
    }

    public function testBundleFlagWriteWithoutActingUserDoesNotDeleteAnything(): void
    {
        $this->configRepository->expects($this->never())->method('deleteValue');

        $this->service->setValue('FEATURE_BUNDLE_ENABLED', 'true');
    }

    public function testAssistantsAndWorkflowFlagsLiveOnTheFeaturesTab(): void
    {
        $schema = $this->service->getSchema();

        self::assertSame(
            ['FEATURE_AGENTS_ENABLED', 'FEATURE_AGENTS_ROUTABLE_ENABLED', 'FEATURE_BUNDLE_ENABLED'],
            $schema['tabs']['features']['sections']['assistants']['fields'],
        );
        self::assertContains(
            'FEATURE_WORKFLOWS_BUILDER_ENABLED',
            $schema['tabs']['features']['sections']['tasks']['fields'],
        );
        self::assertSame('true', $schema['fields']['FEATURE_AGENTS_ENABLED']['default']);
        self::assertSame('boolean', $schema['fields']['FEATURE_BUNDLE_ENABLED']['type']);
        self::assertArrayNotHasKey('assistants', $schema['tabs']['routing']['sections']);
        self::assertArrayNotHasKey('portability', $schema['tabs']['interface']['sections']);
    }

    /**
     * A field naming a tab or section that does not exist is invisible in the
     * admin UI while still looking configured in the schema — the exact state
     * the assistants flags were in before they were listed here.
     */
    public function testEveryFieldIsRenderedByAnExistingTabSection(): void
    {
        $schema = $this->service->getSchema();

        $placed = [];
        foreach ($schema['tabs'] as $tabId => $tab) {
            foreach ($tab['sections'] as $sectionId => $section) {
                foreach ($section['fields'] as $field) {
                    self::assertArrayHasKey($field, $schema['fields'], \sprintf('%s.%s lists unknown field %s', $tabId, $sectionId, $field));
                    $placed[$field] = true;
                }
            }
        }

        foreach ($schema['fields'] as $key => $field) {
            self::assertArrayHasKey($field['tab'], $schema['tabs'], $key.' points at an unknown tab');
            self::assertArrayHasKey(
                $field['section'],
                $schema['tabs'][$field['tab']]['sections'],
                $key.' points at an unknown section',
            );
            self::assertArrayHasKey($key, $placed, $key.' is defined but no tab section lists it');
        }
    }

    /**
     * NV05 (D2): instance provider keys have one editor — Providers & keys. The
     * legacy field stays readable but a write is refused and the message
     * names the new home, so an API client learns where to go.
     */
    public function testManagedByFieldsRefuseSave(): void
    {
        $this->configRepository->expects(self::never())->method('setValue');

        foreach (['OPENAI_API_KEY', 'HIGGSFIELD_API_SECRET', 'THEHIVE_API_KEY'] as $key) {
            $result = $this->service->setValue($key, 'sk-new-value');

            self::assertFalse($result['success'], $key.' must not be writable here');
            self::assertSame(ProviderKeyCatalog::MANAGED_BY, $result['managedBy'] ?? null);
            $message = $result['message'] ?? '';
            self::assertStringContainsString('Providers & keys', $message);
            self::assertStringContainsString($key, $message);
        }
    }

    /**
     * The coverage lock: a provider key added to system config without a
     * catalog entry would silently reopen a second editor. Every managed env
     * var must be flagged, and every `*_API_KEY` / `*_API_SECRET` password
     * field on the AI tab must be managed — tokens (Cloudflare, Vertex) are the
     * documented exceptions because they are not provider keys.
     */
    public function testEveryCatalogEnvVarIsMarkedManagedInSystemConfig(): void
    {
        $fields = $this->service->getSchema()['fields'];

        foreach ((new ProviderKeyCatalog(ProviderCatalog::builtIn()))->managedEnvVars() as $envVar) {
            if (!isset($fields[$envVar])) {
                continue; // aliases like GEMINI_API_KEY have no config field
            }
            self::assertSame(ProviderKeyCatalog::MANAGED_BY, $fields[$envVar]['managedBy'] ?? null, $envVar.' must be managed by Providers & keys');
            self::assertSame('database', $fields[$envVar]['source'] ?? null, $envVar.' is stored by the key store, not .env');
        }

        foreach ($fields as $key => $field) {
            if ('ai' !== $field['tab'] || 'password' !== $field['type']) {
                continue;
            }
            if (!str_ends_with($key, '_API_KEY') && !str_ends_with($key, '_API_SECRET')) {
                continue;
            }
            self::assertArrayHasKey('managedBy', $field, $key.' is a provider key without a ProviderKeyCatalog entry — add it to the catalog instead of a second editor');
        }
    }

    /**
     * Reading stays possible so the response shape does not change: the
     * status comes from the store, and the secret half of a pair reports its
     * own presence instead of copying the key's.
     */
    public function testManagedFieldsReportTheStoreStatus(): void
    {
        $values = $this->service->getValues();

        self::assertFalse($values['OPENAI_API_KEY']['isSet']);
        self::assertSame('none', $values['OPENAI_API_KEY']['keySource'] ?? null);
        self::assertFalse($values['HIGGSFIELD_API_SECRET']['isSet']);

        $encryption = new EncryptionService('test-secret', new NullLogger());
        $store = new ProviderKeyStore(
            $this->configRepository,
            $encryption,
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            ['higgsfield' => 'hf-key-from-env'],
            ['higgsfield' => 'hf-secret-from-env'],
        );
        $service = SystemConfigServiceFactory::build([
            'configRepository' => $this->configRepository,
            'providerKeyStore' => $store,
            'encryption' => $encryption,
        ]);

        $values = $service->getValues();
        self::assertTrue($values['HIGGSFIELD_API_KEY']['isSet']);
        self::assertTrue($values['HIGGSFIELD_API_KEY']['isMasked']);
        self::assertSame('env', $values['HIGGSFIELD_API_KEY']['keySource'] ?? null);
        self::assertTrue($values['HIGGSFIELD_API_SECRET']['isSet']);
        self::assertStringNotContainsString('hf-key-from-env', $values['HIGGSFIELD_API_KEY']['value']);

        // After the store imports the env pair into BCONFIG, the card must
        // still say "environment / Helm", not "UI override".
        self::assertSame('hf-key-from-env', $store->getKey('higgsfield'));
        $afterImport = $service->getValues();
        self::assertSame('env', $afterImport['HIGGSFIELD_API_KEY']['keySource'] ?? null);
        self::assertSame('env', $afterImport['HIGGSFIELD_API_SECRET']['keySource'] ?? null);
    }

    /**
     * FM21: with a module registry the Features tab must expose the
     * MODULES.GATE_<ID> field of every module that owns routes and use the
     * seeder's new-install default. A module without routes has nothing the
     * gate could close and gets no switch. The setUp() service omits
     * $modules, so this path is not covered there.
     */
    public function testModuleGateSchemaDefaultsFollowTheSeeder(): void
    {
        $modules = $this->allModules();
        $factories = [];
        foreach ($modules as $id => $module) {
            $factories[$id] = static fn (): FeatureModuleInterface => $module;
        }

        $service = SystemConfigServiceFactory::build([
            'configRepository' => $this->configRepository,
            'modules' => new ModuleRegistry(new ServiceLocator($factories)),
        ]);

        $fields = $service->getSchema()['fields'];
        $withRoutes = 0;
        foreach ($modules as $id => $module) {
            $key = FeatureFlagEnv::envVarFor(ModuleGateConfig::GROUP, ModuleGateConfig::settingFor($id));
            if ([] === $module->routeNames()) {
                $this->assertArrayNotHasKey($key, $fields, $id);
                continue;
            }
            ++$withRoutes;
            $this->assertArrayHasKey($key, $fields, $id);
            $expected = '1' === ModuleGateSeeder::defaultValue($id) ? 'true' : 'false';
            $this->assertSame($expected, $fields[$key]['default'], $key);
            $this->assertSame(ModuleGateConfig::GROUP, $fields[$key]['dbGroup']);
            $this->assertSame(ModuleGateConfig::settingFor($id), $fields[$key]['dbKey']);
        }
        $this->assertGreaterThan(0, $withRoutes);
    }

    /**
     * Reading a secret returns the mask, so a form submitted unchanged sends
     * it back. Storing that would destroy a working secret, in BCONFIG or in
     * .env alike.
     */
    public function testTheMaskSentBackForASecretIsRefusedAndNothingIsStored(): void
    {
        $this->configRepository->expects($this->never())->method('setValue');
        $this->configRepository->expects($this->never())->method('deleteValue');

        foreach (['M365_CLIENT_SECRET', 'RECAPTCHA_SECRET_KEY'] as $key) {
            $result = $this->service->setValue($key, '••••••••');

            $this->assertFalse($result['success'], $key);
            $this->assertStringContainsString('masked placeholder', $result['message'] ?? '', $key);
        }
    }

    public function testEmptyBrandColorDeletesTheStoredRow(): void
    {
        $this->configRepository->expects($this->once())
            ->method('deleteValue')
            ->with(0, 'BRANDING', 'BRAND_PRIMARY_COLOR');
        $this->configRepository->expects($this->never())
            ->method('setValue');

        $result = $this->service->setValue('BRAND_PRIMARY_COLOR', '');

        $this->assertTrue($result['success']);
        $this->assertFalse($result['requiresRestart']);
    }

    public function testEmptyBooleanIsRejected(): void
    {
        $this->configRepository->expects($this->never())->method('deleteValue');
        $this->configRepository->expects($this->never())->method('setValue');

        $result = $this->service->setValue('REGISTRATION_ENABLED', '');

        $this->assertFalse($result['success']);
    }

    public function testResetBrandingStyleClearsColorsAndFontsButKeepsIdentity(): void
    {
        $deleted = [];
        $this->configRepository->expects($this->exactly(9))
            ->method('deleteValue')
            ->willReturnCallback(function (int $ownerId, string $group, string $setting) use (&$deleted): bool {
                $this->assertSame(0, $ownerId);
                $this->assertSame('BRANDING', $group);
                $deleted[] = $setting;

                return true;
            });

        $result = $this->service->resetBrandingStyle();

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['failed']);
        $this->assertFalse($result['requiresRestart']);
        $this->assertSame([
            'BRAND_PRIMARY_COLOR',
            'BRAND_SECONDARY_COLOR',
            'BRAND_ACCENT_COLOR',
            'BRAND_PRIMARY_COLOR_DARK',
            'BRAND_SECONDARY_COLOR_DARK',
            'BRAND_ACCENT_COLOR_DARK',
            'BRAND_FONT_FAMILY',
            'BRAND_HEADING_FONT_FAMILY',
            'BRAND_FONT_URL',
        ], $result['reset']);
        $this->assertSame($result['reset'], $deleted);
    }

    public function testResetBrandingStyleReportsWhatDidAndDidNotReset(): void
    {
        $this->configRepository->method('deleteValue')
            ->willReturnCallback(function (int $ownerId, string $group, string $setting): bool {
                if ('BRAND_FONT_URL' === $setting) {
                    throw new \RuntimeException('db down');
                }

                return true;
            });

        $result = $this->service->resetBrandingStyle();

        $this->assertFalse($result['success']);
        $this->assertSame(['BRAND_FONT_URL'], $result['failed']);
        $this->assertCount(8, $result['reset']);
        $this->assertNotContains('BRAND_FONT_URL', $result['reset']);
    }

    public function testSettingPinnedByConfigEnvIsReportedAsLockedWithItsVariable(): void
    {
        $this->configRepository->expects($this->atLeastOnce())->method('getValue')->willReturn(null);
        $service = $this->serviceWithEnv(new ConfigEnvOverride([
            'CONFIG_IAM_DIRECTORY_GROUPS_CLAIM' => 'roles',
            'CONFIG_TOOLS_POLICY_WRITE' => 'block',
        ]));

        $values = $service->getValues();

        $this->assertTrue($values['IAM_DIRECTORY_GROUPS_CLAIM']['envOverride']);
        $this->assertSame('roles', $values['IAM_DIRECTORY_GROUPS_CLAIM']['effectiveValue']);
        $this->assertSame('CONFIG_IAM_DIRECTORY_GROUPS_CLAIM', $values['IAM_DIRECTORY_GROUPS_CLAIM']['envVar']);
        $this->assertSame('block', $values['TOOLS_POLICY_WRITE']['effectiveValue']);
        $this->assertSame('CONFIG_TOOLS_POLICY_WRITE', $values['TOOLS_POLICY_WRITE']['envVar']);
        $this->assertArrayNotHasKey('envOverride', $values['IAM_EVERYONE_SHARES']);
    }

    public function testWritingASettingPinnedByConfigEnvIsRefusedAndNamesTheVariable(): void
    {
        $this->configRepository->expects($this->never())->method('setValue');
        $service = $this->serviceWithEnv(new ConfigEnvOverride(['CONFIG_BRANDING_BRAND_NAME' => 'VS-AP']));

        $result = $service->setValue('BRAND_NAME', 'Something else');

        $this->assertFalse($result['success']);
        $this->assertFalse($result['requiresRestart']);
        $message = $result['message'] ?? '';
        $this->assertStringContainsString('CONFIG_BRANDING_BRAND_NAME', $message);
        $this->assertStringContainsString('not saved', $message);
    }

    public function testFeaturePinWinsOverConfigPinOnTheFeaturesTab(): void
    {
        $this->configRepository->expects($this->atLeastOnce())->method('getValue')->willReturn(null);
        $service = $this->serviceWithEnv(
            new ConfigEnvOverride(['CONFIG_WORKFLOWS_BUILDER_ENABLED' => 'true']),
            new FeatureFlagEnv(['FEATURE_WORKFLOWS_BUILDER_ENABLED' => 'false']),
        );

        $values = $service->getValues();

        $this->assertSame('false', $values['FEATURE_WORKFLOWS_BUILDER_ENABLED']['effectiveValue']);
        $this->assertSame('FEATURE_WORKFLOWS_BUILDER_ENABLED', $values['FEATURE_WORKFLOWS_BUILDER_ENABLED']['envVar']);
    }

    /**
     * The promise to operators is "every setting on this page can come from the
     * environment". A new database-backed field in a group ConfigEnvOverride
     * does not know would silently break it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testEveryDatabaseFieldOnThePageCanBePinnedExceptEncryptedSecrets(): void
    {
        foreach ($this->service->getSchema()['fields'] as $key => $field) {
            if ('database' !== ($field['source'] ?? 'env') || isset($field['managedBy'])) {
                continue;
            }
            $group = $field['dbGroup'] ?? DatabaseRow::DEFAULT_GROUP;
            $setting = $field['dbKey'] ?? $key;

            if (true === ($field['encrypted'] ?? false)) {
                $this->assertFalse(ConfigEnvOverride::isOverridable($group, $setting), $key.' is stored encrypted');
                continue;
            }
            $this->assertTrue(ConfigEnvOverride::isOverridable($group, $setting), $key.' ('.$group.'.'.$setting.') cannot be pinned');
        }
    }

    private function serviceWithEnv(ConfigEnvOverride $configEnv, ?FeatureFlagEnv $featureEnv = null): SystemConfigService
    {
        return SystemConfigServiceFactory::build([
            'configRepository' => $this->configRepository,
            'configEnvOverride' => $configEnv,
            'featureFlagEnv' => $featureEnv ?? new FeatureFlagEnv([]),
        ]);
    }
}
