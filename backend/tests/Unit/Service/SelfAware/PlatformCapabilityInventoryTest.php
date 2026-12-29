<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SelfAware;

use App\AI\Credential\ChatReadinessService;
use App\Entity\User;
use App\Module\Channel\WhatsappModule;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\ModuleRegistry;
use App\Module\Sidecar\OfficeConvertModule;
use App\Module\Sidecar\PiperTtsModule;
use App\Repository\ConnectionRepository;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Billing\BillingService;
use App\Service\Capability\CapabilityService;
use App\Service\Compute\ComputeConfig;
use App\Service\Desktop\DesktopAgentConfig;
use App\Service\Email\MailerConfig;
use App\Service\Iam\IamConfig;
use App\Service\Mcp\McpClientConfig;
use App\Service\ModelConfigService;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Plugin\PluginManager;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\Search\BraveSearchService;
use App\Service\SelfAware\CapabilityState;
use App\Service\SelfAware\PlatformCapabilityInventory;
use App\Service\Tool\ToolsConfig;
use App\Service\Update\UpdateStatusService;
use App\Tests\Support\WebSearchGatewayFactory;
use App\Tests\Unit\Module\Fixture\FakeSidecarHealthProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class PlatformCapabilityInventoryTest extends TestCase
{
    /** @var array<string, array{list<mixed>, list<mixed>, string|false}> what `$_ENV`, `$_SERVER` and the process held before: a list with the value, or an empty one */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        $this->restoreEnv();
        parent::tearDown();
    }

    /** Puts back every variable {@see setEnv()} changed, to what it was before the test. */
    private function restoreEnv(): void
    {
        foreach ($this->envBackup as $key => [$env, $server, $process]) {
            if ([] === $env) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env[0];
            }
            if ([] === $server) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server[0];
            }
            putenv(false === $process ? $key : $key.'='.$process);
        }
        $this->envBackup = [];
    }

    public function testNoKeysInstallMarksChatAndSearchAsNeedsSetup(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $report = $this->inventory(
            chatReady: false,
            models: [],
            brave: false,
            billing: false,
        )->build(2);

        $chat = $report->fact('chat');
        $this->assertNotNull($chat);
        $this->assertSame(CapabilityState::NeedsSetup, $chat->state);

        $pdf = $report->fact('pdf_export');
        $this->assertNotNull($pdf);
        $this->assertSame(CapabilityState::NeedsSetup, $pdf->state);
        $this->assertNotNull($pdf->alternative);

        $memories = $report->fact('memories');
        $this->assertNotNull($memories);
        $this->assertSame(CapabilityState::NeedsSetup, $memories->state);

        $documents = $report->fact('document_generation');
        $this->assertNotNull($documents);
        $this->assertSame(CapabilityState::Available, $documents->state);
        foreach (PlatformCapabilityInventory::KNOWN_ABSENT as $row) {
            $fact = $report->fact($row['id']);
            $this->assertNotNull($fact);
            $this->assertSame(CapabilityState::Absent, $fact->state);
            $this->assertNotNull($fact->alternative);
        }
        $this->assertSame('original lyrics in that style', $report->fact('music_generation')?->alternative);
        $this->assertFalse($report->billingEnabled);
    }

    public function testNoEngineInstallHasChatAndImagesButNotPdfOrVideo(): void
    {
        $this->setEnv('QDRANT_URL', 'http://qdrant:6333');

        $report = $this->inventory(
            chatReady: true,
            models: ['PIC2TEXT' => 1, 'VECTORIZE' => 2, 'TEXT2PIC' => 3, 'SOUND2TEXT' => 4],
            brave: true,
            billing: false,
            officeUrl: '',
            ttsUrl: '',
        )->build(2);

        $this->assertSame(CapabilityState::Available, $report->fact('chat')?->state);
        $this->assertSame(CapabilityState::Available, $report->fact('image_generation')?->state);
        $this->assertSame(CapabilityState::Available, $report->fact('memories')?->state);
        $this->assertSame(CapabilityState::Available, $report->fact('web_search')?->state);
        $this->assertSame(CapabilityState::NeedsSetup, $report->fact('video_generation')?->state);
        $this->assertSame(CapabilityState::NeedsSetup, $report->fact('pdf_export')?->state);
        $this->assertStringNotContainsString('PDF', (string) $report->fact('document_generation')?->detail);
        $this->assertSame(CapabilityState::NeedsSetup, $report->fact('text_to_speech')?->state);
        $this->assertSame('original lyrics in that style', $report->fact('music_generation')?->alternative);
    }

    public function testFullInstallMarksPdfAndTtsAvailableAndUpgradesMusicAlternative(): void
    {
        $this->setEnv('QDRANT_URL', 'http://qdrant:6333');

        $report = $this->inventory(
            chatReady: true,
            models: [
                'PIC2TEXT' => 1,
                'VECTORIZE' => 2,
                'TEXT2PIC' => 3,
                'TEXT2VID' => 5,
                'TEXT2SOUND' => 6,
                'SOUND2TEXT' => 4,
            ],
            brave: true,
            billing: true,
            officeUrl: 'http://office:8080',
            ttsUrl: 'http://tts:8090',
        )->build(2);

        $this->assertSame(CapabilityState::Available, $report->fact('pdf_export')?->state);
        $this->assertStringContainsString('PDF', (string) $report->fact('document_generation')?->detail);
        $this->assertSame(CapabilityState::Available, $report->fact('text_to_speech')?->state);
        $this->assertSame(CapabilityState::Available, $report->fact('video_generation')?->state);
        $this->assertSame('original lyrics, read aloud as MP3', $report->fact('music_generation')?->alternative);
        $this->assertTrue($report->billingEnabled);
        $this->assertSame('4.2.1', $report->version);
    }

    public function testFullInstallReportsAssistantsApprovalsCustomToolsAndSharing(): void
    {
        $this->setEnv('QDRANT_URL', 'http://qdrant:6333');

        $report = $this->inventory(chatReady: true, models: [], brave: false, billing: false)->build(2);

        $assistants = $report->fact('assistants');
        $this->assertNotNull($assistants);
        $this->assertSame(CapabilityState::Available, $assistants->state);
        $this->assertSame('assistants', $assistants->docsSlug);

        $approvals = $report->fact('approvals');
        $this->assertNotNull($approvals);
        $this->assertSame(CapabilityState::Available, $approvals->state);
        $this->assertSame('tools-and-approvals', $approvals->docsSlug);

        $customTools = $report->fact('custom_tools');
        $this->assertNotNull($customTools);
        $this->assertSame(CapabilityState::Available, $customTools->state);
        $this->assertSame('tools-and-approvals', $customTools->docsSlug);

        $sharing = $report->fact('sharing');
        $this->assertNotNull($sharing);
        $this->assertSame(CapabilityState::Available, $sharing->state);
        $this->assertSame('people-and-groups', $sharing->docsSlug);
    }

    public function testDisabledWaveFlagsMarkNewFactsAsNeedsSetupWithAlternatives(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $report = $this->inventory(
            chatReady: false,
            models: [],
            brave: false,
            billing: false,
            agents: false,
            approvals: false,
            customTools: false,
            sharing: false,
        )->build(2);

        foreach (['assistants', 'approvals', 'custom_tools', 'sharing'] as $id) {
            $fact = $report->fact($id);
            $this->assertNotNull($fact);
            $this->assertSame(CapabilityState::NeedsSetup, $fact->state, $id);
            $this->assertNotNull($fact->alternative, $id);
            $this->assertNotNull($fact->adminHint, $id);
        }
    }

    public function testCustomToolsStayOffWhenTheRegistryKillSwitchIsOff(): void
    {
        $this->setEnv('QDRANT_URL', '');

        // Custom HTTP on, registry off: the tools are neither listed nor
        // runnable, so the report must not claim them as available.
        $report = $this->inventory(
            chatReady: true,
            models: [],
            brave: false,
            billing: false,
            customTools: true,
            registry: false,
        )->build(2);

        $fact = $report->fact('custom_tools');
        $this->assertNotNull($fact);
        $this->assertSame(CapabilityState::NeedsSetup, $fact->state);
    }

    public function testCustomTopicHintFollowsTheAssistantBuilderFlag(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $withAgents = $this->inventory(chatReady: false, models: [], brave: false, billing: false, agents: true)->build(2);
        $this->assertStringContainsString('Manage → Assistants', (string) $withAgents->fact('custom_topics')?->alternative);

        $withoutAgents = $this->inventory(chatReady: false, models: [], brave: false, billing: false, agents: false)->build(2);
        $this->assertStringContainsString('AI Instructions', (string) $withoutAgents->fact('custom_topics')?->alternative);
    }

    public function testAConnectedDropboxIsAFolderAndAMissingOneIsThePersonsOwnSetup(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $with = $this->inventory(chatReady: true, models: [], brave: false, billing: false, ownedConnections: [new \App\Entity\Connection(2, 'dropbox', 'Dropbox')])->build(2)->fact('save_to_folder');
        $this->assertNotNull($with);
        $this->assertSame(CapabilityState::Available, $with->state, 'a person with Dropbox is never told to connect a folder');
        $this->assertFalse($with->selfService);

        $without = $this->inventory(chatReady: true, models: [], brave: false, billing: false, ownedConnections: [])->build(2)->fact('save_to_folder');
        $this->assertNotNull($without);
        $this->assertSame(CapabilityState::NeedsSetup, $without->state);
        $this->assertTrue($without->selfService);
        $this->assertStringContainsString('Settings → Connections', (string) $without->detail);
    }

    public function testSaveToFolderNamesOpenCloudAndWebSearchDropsTheBraveOnlyWording(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $report = $this->inventory(
            chatReady: true,
            models: [],
            brave: false,
            billing: false,
            ownedConnections: [new \App\Entity\Connection(2, 'webdav', 'OpenCloud')],
        )->build(2);

        $saveToFolder = $report->fact('save_to_folder');
        $this->assertNotNull($saveToFolder);
        $this->assertSame(CapabilityState::Available, $saveToFolder->state);
        $this->assertStringContainsString('OpenCloud', (string) $saveToFolder->detail);

        $webSearch = $report->fact('web_search');
        $this->assertNotNull($webSearch);
        $this->assertSame(CapabilityState::NeedsSetup, $webSearch->state);
        $this->assertStringNotContainsString('Brave', (string) $webSearch->detail);
        $this->assertSame(
            'Admin → System configuration → Web search (/admin/config?tab=web_search)',
            $webSearch->adminHint,
        );
    }

    public function testAdminHintsNameTheMenuPeopleSee(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $report = $this->inventory(chatReady: true, models: [], brave: true, billing: false, agents: true)->build(2);

        foreach ($report->facts as $fact) {
            $this->assertStringNotContainsString(
                'Operate →',
                (string) $fact->adminHint,
                $fact->id.' still names a menu that is not on screen',
            );
        }
    }

    public function testUploadFormatsStayCompactWithOverflowCount(): void
    {
        $this->setEnv('QDRANT_URL', '');

        $report = $this->inventory(chatReady: false, models: [], brave: false, billing: false)->build(2);

        $formats = $report->fact('upload_formats');
        $this->assertNotNull($formats);
        $this->assertSame(CapabilityState::Available, $formats->state);
        $this->assertStringContainsString('PDF', (string) $formats->detail);
        $this->assertStringContainsString('DOCX', (string) $formats->detail);
        $this->assertMatchesRegularExpression('/\+\d+ more/', (string) $formats->detail);
        $this->assertLessThanOrEqual(140, strlen((string) $formats->detail));
    }

    /** CS5: code_execution leaves KNOWN_ABSENT only when compute is on. */
    public function testCodeExecutionStaysAbsentWhenComputeIsOff(): void
    {
        $config = $this->createStub(ComputeConfig::class);
        $config->method('isEnabled')->willReturn(false);

        $fact = $this->inventory(true, [], false, false, compute: $config)->build(2)->fact('code_execution');

        $this->assertNotNull($fact);
        $this->assertSame(CapabilityState::Absent, $fact->state);
        $this->assertSame('Running arbitrary code', $fact->label);
    }

    public function testCodeExecutionBecomesAvailableWhenComputeIsOn(): void
    {
        $config = $this->createStub(ComputeConfig::class);
        $config->method('isEnabled')->willReturn(true);

        $fact = $this->inventory(true, [], false, false, compute: $config)->build(2)->fact('code_execution');

        $this->assertNotNull($fact);
        $this->assertSame(CapabilityState::Available, $fact->state);
        $this->assertSame('File work', $fact->label);
    }

    /**
     * Building the inventory empties `MAILER_DSN` for the test. The value
     * the run started with is back when the test ends: a leaked `''` broke
     * mail tests that ran later in the same process (#4146).
     */
    public function testATestLeavesTheMailerDsnAsItFoundIt(): void
    {
        $before = [$_ENV['MAILER_DSN'] ?? null, $_SERVER['MAILER_DSN'] ?? null, getenv('MAILER_DSN')];
        $this->assertNotSame('', $before[2], 'phpunit.xml.dist sets a mailer DSN for every test');

        $this->inventory(true, [], false, false);
        $this->assertSame('', getenv('MAILER_DSN'));

        $this->restoreEnv();

        $this->assertSame($before, [$_ENV['MAILER_DSN'] ?? null, $_SERVER['MAILER_DSN'] ?? null, getenv('MAILER_DSN')]);
    }

    /** The three places a variable lives in need not agree: each gets its own value back, and one that had none has none again. */
    public function testEachPlaceOfAVariableIsPutBackToItsOwnValue(): void
    {
        $key = 'SYNAPLAN_TEST_ENV_'.bin2hex(random_bytes(4));
        $other = $key.'_OTHER';
        $_ENV[$key] = 'in env';
        putenv($key.'=in the process');
        $_SERVER[$other] = 'in server';
        try {
            $this->setEnv($key, 'changed');
            $this->setEnv($key, 'changed again');
            $this->setEnv($other, 'changed');
            $this->restoreEnv();

            $this->assertSame('in env', $_ENV[$key] ?? null);
            $this->assertArrayNotHasKey($key, $_SERVER);
            $this->assertSame('in the process', getenv($key));
            $this->assertArrayNotHasKey($other, $_ENV);
            $this->assertSame('in server', $_SERVER[$other] ?? null);
            $this->assertFalse(getenv($other));
        } finally {
            unset($_ENV[$key], $_SERVER[$key], $_ENV[$other], $_SERVER[$other]);
            putenv($key);
            putenv($other);
        }
    }

    /**
     * @param array<string, int>                $models
     * @param list<\App\Entity\Connection>|null $ownedConnections
     */
    protected function inventory(bool $chatReady, array $models, bool $brave, bool $billing, string $officeUrl = '', string $ttsUrl = '', ?ComputeConfig $compute = null, bool $agents = true, bool $approvals = true, bool $customTools = true, bool $sharing = true, ?array $ownedConnections = null, bool $registry = true): PlatformCapabilityInventory
    {
        $chatReadiness = $this->createMock(ChatReadinessService::class);
        $chatReadiness->method('isChatReady')->willReturn($chatReady);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturnCallback(
            static fn (string $capability, ?int $userId): ?int => $models[$capability] ?? null,
        );

        $vectorStorage = $this->createMock(VectorStorageFacade::class);
        $vectorStorage->method('getProviderName')->willReturn('qdrant');

        $braveSearch = $this->createMock(BraveSearchService::class);
        $braveSearch->method('isEnabled')->willReturn($brave);

        $routing = $this->createMock(MultitaskRoutingConfig::class);
        $routing->method('isFeatureEnabled')->willReturnCallback(
            static fn (string $setting, ?int $userId, bool $default): bool => $default,
        );

        $this->setEnv('MAILER_DSN', '');
        $mailer = new MailerConfig();

        $savedTasks = $this->createMock(SavedTaskConfig::class);
        $savedTasks->method('isEnabled')->willReturn(true);

        $desktop = $this->createMock(DesktopAgentConfig::class);
        $desktop->method('isEnabled')->willReturn(false);

        $mcp = $this->createMock(McpClientConfig::class);
        $mcp->method('isClientEnabled')->willReturn(false);

        $plugins = $this->createMock(PluginManager::class);
        $plugins->method('listInstalledPlugins')->willReturn([]);

        $update = $this->createMock(UpdateStatusService::class);
        $update->method('getStatus')->willReturn([
            'currentVersion' => '4.2.1',
            'latestVersion' => null,
            'updateAvailable' => false,
        ]);

        $billingService = $this->createMock(BillingService::class);
        $billingService->method('isEnabled')->willReturn($billing);

        $connections = $this->createMock(ConnectionRepository::class);
        $connections->method('findByOwner')->willReturn($ownedConnections ?? []);

        $prompts = $this->createMock(PromptRepository::class);
        $prompts->method('getTopicsWithDescriptions')->willReturn([]);

        $user = $this->createMock(User::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('hasVerifiedPhone')->willReturn(false);
        $user->method('getUserDetails')->willReturn([]);

        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn($user);

        $agentConfig = $this->createMock(AgentConfig::class);
        $agentConfig->method('isEnabled')->willReturn($agents);

        $toolsConfig = $this->createMock(ToolsConfig::class);
        $toolsConfig->method('isApprovalsEnabled')->willReturn($approvals);
        $toolsConfig->method('isCustomHttpEnabled')->willReturn($customTools);
        $toolsConfig->method('isRegistryEnabled')->willReturn($registry);

        $iamConfig = $this->createMock(IamConfig::class);
        $iamConfig->method('isSharingEnabled')->willReturn($sharing);

        return new PlatformCapabilityInventory(
            $chatReadiness,
            $modelConfig,
            $vectorStorage,
            WebSearchGatewayFactory::fromBrave($braveSearch),
            $routing,
            $mailer,
            $savedTasks,
            $desktop,
            $mcp,
            $plugins,
            new CapabilityService(),
            $prompts,
            $update,
            $billingService,
            $connections,
            $users,
            $this->modules($officeUrl, $ttsUrl),
            $agentConfig,
            $toolsConfig,
            $iamConfig,
            $compute,
        );
    }

    /**
     * The three modules that own capabilities this inventory reports
     * (pdf_export, text_to_speech, channel_whatsapp), never probing.
     */
    private function modules(string $officeUrl, string $ttsUrl): ModuleRegistry
    {
        $probe = new FakeSidecarHealthProbe();
        $modules = [
            OfficeConvertModule::ID => new OfficeConvertModule($probe, $officeUrl),
            PiperTtsModule::ID => new PiperTtsModule($probe, $ttsUrl),
            WhatsappModule::ID => new WhatsappModule(false, '', '', ''),
        ];

        $factories = [];
        foreach ($modules as $id => $module) {
            $factories[$id] = static fn (): FeatureModuleInterface => $module;
        }

        return new ModuleRegistry(new ServiceLocator($factories));
    }

    private function setEnv(string $key, string $value): void
    {
        // The three places a variable lives in can differ: each is put back to its own value.
        if (!array_key_exists($key, $this->envBackup)) {
            $this->envBackup[$key] = [
                array_key_exists($key, $_ENV) ? [$_ENV[$key]] : [],
                array_key_exists($key, $_SERVER) ? [$_SERVER[$key]] : [],
                getenv($key),
            ];
        }
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
}
