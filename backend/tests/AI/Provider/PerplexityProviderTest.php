<?php

declare(strict_types=1);

namespace App\Tests\AI\Provider;

use App\AI\Exception\ProviderException;
use App\AI\Provider\PerplexityProvider;
use App\Model\ModelCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PerplexityProviderTest extends TestCase
{
    public function testMetadataAndKeyStatus(): void
    {
        $withKey = new PerplexityProvider(new NullLogger(), 'test-key');
        $this->assertSame('perplexity', $withKey->getName());
        $this->assertSame('Perplexity', $withKey->getDisplayName());
        $this->assertContains('chat', $withKey->getCapabilities());
        $this->assertSame([], $withKey->getDefaultModels(), 'the Sonar rows are retired, so no model is the default');
        $this->assertTrue($withKey->isAvailable());
        $this->assertTrue($withKey->getStatus()['healthy']);
        $this->assertArrayHasKey('PERPLEXITY_API_KEY', $withKey->getRequiredEnvVars());

        $without = new PerplexityProvider(new NullLogger());
        $this->assertFalse($without->isAvailable());
        $this->assertFalse($without->getStatus()['healthy']);
        $this->assertStringContainsString('not configured', (string) $without->getStatus()['error']);
    }

    /**
     * Both Sonar rows are retired and the catalog has no other Perplexity
     * chat row. The provider then recommends no model, and its key, which
     * still serves the web search, does not count as a chat key.
     */
    public function testRecommendsNoModelAndItsKeyServesNoChat(): void
    {
        $descriptor = PerplexityProvider::descriptor();

        $this->assertNull($descriptor->defaults);
        $this->assertFalse($descriptor->key?->servesChat);
        foreach (ModelCatalog::findByService('Perplexity') as $row) {
            $this->assertSame(0, $row['active'], $row['providerId'].' is retired');
        }
    }

    public function testChatWithoutKeyThrows(): void
    {
        $provider = new PerplexityProvider(new NullLogger());

        $this->expectException(ProviderException::class);
        $provider->chat([['role' => 'user', 'content' => 'hi']], ['model' => 'sonar']);
    }

    public function testChatRequiresModel(): void
    {
        $provider = new PerplexityProvider(new NullLogger(), 'test-key');

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Model must be specified');
        $provider->chat([['role' => 'user', 'content' => 'hi']]);
    }
}
