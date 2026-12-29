<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plug;

use App\AI\Credential\ProviderKeyStore;
use App\Plug\PlugConfigService;
use App\Plug\PlugDescriptor;
use App\Plug\PlugHealth;
use App\Plug\PlugKeyStore;
use App\Plug\WebSearch\SearchResultSet;
use App\Plug\WebSearch\WebSearchAdminHealth;
use App\Plug\WebSearch\WebSearchAdminService;
use App\Plug\WebSearch\WebSearchCapabilities;
use App\Plug\WebSearch\WebSearchHealthCache;
use App\Plug\WebSearch\WebSearchProviderInterface;
use App\Plug\WebSearch\WebSearchQuery;
use App\Plug\WebSearch\WebSearchRegistry;
use App\Repository\ConfigRepository;
use App\Service\Search\BraveSearchService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * The admin Web search tab reads one status for every provider. A plugin
 * adapter written for an older plug contract must not take that status,
 * and with it the save that returns it, down.
 */
final class WebSearchAdminServiceStatusTest extends TestCase
{
    private const NO_CAPABILITIES = [
        'freshness' => false,
        'country' => false,
        'language' => false,
        'siteFilter' => false,
        'fullContent' => false,
        'answer' => false,
    ];

    public function testAnAdapterThatCannotReportCapabilitiesIsListedWithNone(): void
    {
        $logger = new BufferingLogger();
        $service = $this->service([$this->adapter('exa'), $this->adapter('legacy', brokenCapabilities: true)], $logger);

        $providers = $this->byKey($service->status()['providers']);

        self::assertSame(['exa', 'legacy'], array_keys($providers));
        self::assertSame(self::NO_CAPABILITIES, $providers['legacy']['capabilities']);
        self::assertSame(
            [...WebSearchCapabilities::exa()->toArray(), 'answer' => false],
            $providers['exa']['capabilities'],
            'One broken adapter does not change what the others report.',
        );

        $warnings = array_values(array_filter(
            $logger->cleanLogs(),
            static fn (array $record): bool => 'warning' === $record[0],
        ));
        self::assertCount(1, $warnings);
        self::assertSame('legacy', $warnings[0][2]['provider']);
        self::assertStringContainsString('Unknown named parameter $answer', $warnings[0][2]['error']);
    }

    public function testSavingTheSelectionAnswersWithABrokenAdapterInstalled(): void
    {
        $service = $this->service([$this->adapter('exa'), $this->adapter('legacy', brokenCapabilities: true)]);

        $status = $service->save('exa', 'exa', true);

        self::assertCount(2, $status['providers']);
    }

    public function testOlderAppBundlesStillFindTheRetiredAnswerFields(): void
    {
        $service = $this->service([$this->adapter('exa')]);

        foreach ($service->status()['providers'] as $provider) {
            self::assertFalse($provider['capabilities']['answer']);
        }

        $found = $service->test('exa', 'synaplan');
        $this->assertAnswerIsNull($found);

        $failed = $this->service([$this->adapter('exa', searchFails: true)])->test('exa', 'synaplan');
        $this->assertAnswerIsNull($failed);
        self::assertNotNull($failed['error']);
    }

    /**
     * @param array<string, mixed> $testResult
     */
    private function assertAnswerIsNull(array $testResult): void
    {
        self::assertArrayHasKey('answer', $testResult);
        self::assertNull($testResult['answer']);
    }

    /**
     * @param list<array<string, mixed>> $providers
     *
     * @return array<string, array<string, mixed>>
     */
    private function byKey(array $providers): array
    {
        $byKey = [];
        foreach ($providers as $provider) {
            self::assertIsString($provider['key']);
            $byKey[$provider['key']] = $provider;
        }

        return $byKey;
    }

    /**
     * @param list<WebSearchProviderInterface> $adapters
     */
    private function service(array $adapters, LoggerInterface $logger = new NullLogger()): WebSearchAdminService
    {
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturn(null);
        $config = new PlugConfigService($repo);
        $plugKeys = $this->createStub(PlugKeyStore::class);
        $plugKeys->method('supports')->willReturn(false);

        return new WebSearchAdminService(
            new WebSearchRegistry($adapters, $config),
            $config,
            $plugKeys,
            $this->createStub(ProviderKeyStore::class),
            $this->createStub(BraveSearchService::class),
            new WebSearchAdminHealth(new WebSearchHealthCache()),
            $logger,
        );
    }

    private function adapter(
        string $key,
        bool $brokenCapabilities = false,
        bool $searchFails = false,
    ): WebSearchProviderInterface {
        return new class($key, $brokenCapabilities, $searchFails) implements WebSearchProviderInterface {
            public function __construct(
                private string $providerKey,
                private bool $brokenCapabilities,
                private bool $searchFails,
            ) {
            }

            public function key(): string
            {
                return $this->providerKey;
            }

            public function descriptor(): PlugDescriptor
            {
                return new PlugDescriptor($this->providerKey, $this->providerKey, '', [], 'test');
            }

            public function capabilities(): WebSearchCapabilities
            {
                if ($this->brokenCapabilities) {
                    // What a plugin written before the answer capability was
                    // removed still does: PHP refuses the unknown argument.
                    $arguments = [...WebSearchCapabilities::exa()->toArray(), 'answer' => true];

                    return (new \ReflectionClass(WebSearchCapabilities::class))->newInstanceArgs($arguments);
                }

                return WebSearchCapabilities::exa();
            }

            public function search(WebSearchQuery $query): SearchResultSet
            {
                if ($this->searchFails) {
                    throw new \RuntimeException('Exa search returned HTTP 401');
                }

                return SearchResultSet::fromLegacyArray([
                    'query' => $query->query,
                    'results' => [['title' => 'Synaplan', 'url' => 'https://synaplan.com']],
                    'query_metadata' => ['provider' => $this->providerKey],
                ]);
            }

            public function health(): PlugHealth
            {
                return PlugHealth::available();
            }
        };
    }
}
