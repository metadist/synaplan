<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Custom;

use App\Entity\CustomTool;
use App\Entity\User;
use App\Repository\CredentialRepository;
use App\Repository\CustomToolRepository;
use App\Service\Credential\CredentialVaultInterface;
use App\Service\Iam\SharedResourceIds;
use App\Service\RateLimitService;
use App\Service\Security\SsrfGuard;
use App\Service\Tool\Custom\CustomToolAccess;
use App\Service\Tool\Custom\CustomToolService;
use App\Service\Tool\Custom\CustomToolSpecValidator;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\Custom\InvalidToolTemplateException;
use App\Service\Tool\Custom\OpenApiImporter;
use App\Service\Tool\Custom\TemplateRenderer;
use App\Service\Tool\ToolsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The headers of a custom tool: an object in the "Try" response also when
 * there are none, and never saved as a list (#4074).
 */
final class CustomToolServiceTest extends TestCase
{
    private const OWNER_ID = 7;

    private const URL = 'https://api.example.com/tickets';

    public function testTheTryOfAToolWithoutHeadersAnswersWithAnObject(): void
    {
        $tool = new CustomTool(self::OWNER_ID, 'create_ticket', 'Create ticket');
        $tool->setSpec(['method' => 'POST', 'url' => self::URL, 'body' => ['title' => '{{input.title}}']]);

        $result = $this->service()->try($tool, ['title' => 'Printer'], $this->owner());

        self::assertFalse($result['sent'], 'A write-class tool is resolved and not sent.');
        self::assertSame(
            '{"headers":{},"method":"POST","url":"https:\/\/api.example.com\/tickets","body":"{\"title\":\"Printer\"}"}',
            json_encode($result['request']),
        );
    }

    public function testTheTryShowsHeadersStoredAsLinesByTheirNames(): void
    {
        $tool = new CustomTool(self::OWNER_ID, 'create_ticket', 'Create ticket');
        $tool->setSpec(['method' => 'POST', 'url' => self::URL, 'headers' => ['X-Tenant: acme']]);

        $result = $this->service()->try($tool, [], $this->owner());

        self::assertStringContainsString('"headers":{"X-Tenant":"acme"}', (string) json_encode($result['request']));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function lists(): iterable
    {
        yield 'headers' => ['headers', ['X-Tenant: acme']];
        yield 'query' => ['query', ['q=1']];
    }

    #[DataProvider('lists')]
    public function testCreateRefusesAListOfHeadersOrQuery(string $field, mixed $value): void
    {
        $tools = $this->createMock(CustomToolRepository::class);
        $tools->expects(self::never())->method('save');

        $this->expectException(InvalidToolTemplateException::class);
        $this->expectExceptionMessage(sprintf('"%s" must be a map of names to values', $field));

        $this->service($tools)->create($this->owner(), [
            'name' => 'create_ticket',
            'sideEffect' => 'write',
            'spec' => ['method' => 'POST', 'url' => self::URL, $field => $value],
        ]);
    }

    #[DataProvider('lists')]
    public function testUpdateRefusesAListOfHeadersOrQuery(string $field, mixed $value): void
    {
        $tool = new CustomTool(self::OWNER_ID, 'create_ticket', 'Create ticket');
        $tool->setSpec(['method' => 'POST', 'url' => self::URL]);
        $tools = $this->createMock(CustomToolRepository::class);
        $tools->expects(self::never())->method('save');

        $this->expectException(InvalidToolTemplateException::class);
        $this->expectExceptionMessage(sprintf('"%s" must be a map of names to values', $field));

        $this->service($tools)->update($tool, ['spec' => ['method' => 'POST', 'url' => self::URL, $field => $value]], self::OWNER_ID);
    }

    /** The owner can still rename or switch off a tool that was saved with lines before the rule. */
    public function testAnUpdateWithoutASpecKeepsAToolSavedWithLines(): void
    {
        $tool = new CustomTool(self::OWNER_ID, 'create_ticket', 'Create ticket');
        $tool->setSpec(['method' => 'POST', 'url' => self::URL, 'headers' => ['X-Tenant: acme']]);
        $tools = $this->createMock(CustomToolRepository::class);
        $tools->expects(self::once())->method('save')->with($tool);

        $this->service($tools)->update($tool, ['title' => 'Open a ticket', 'enabled' => false], self::OWNER_ID);

        self::assertSame('Open a ticket', $tool->getTitle());
        self::assertFalse($tool->isEnabled());
        self::assertSame(['X-Tenant: acme'], $tool->getSpec()['headers']);
    }

    private function service(?CustomToolRepository $tools = null): CustomToolService
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isCustomHttpEnabled')->willReturn(true);
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $templates = new TemplateRenderer();

        return new CustomToolService(
            $tools ?? $this->createStub(CustomToolRepository::class),
            new CustomToolSpecValidator($templates),
            new HttpToolExecutor(
                $this->createStub(HttpClientInterface::class),
                new SsrfGuard(),
                $templates,
                $config,
                $this->createStub(CredentialVaultInterface::class),
                new NullLogger(),
                new CustomToolAccess($this->createStub(SharedResourceIds::class)),
            ),
            $this->createStub(OpenApiImporter::class),
            $config,
            $this->createStub(CredentialRepository::class),
            $rateLimits,
        );
    }

    private function owner(): User
    {
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(self::OWNER_ID);

        return $owner;
    }
}
