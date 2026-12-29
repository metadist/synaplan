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
use App\Service\Tool\Custom\CustomToolBody;
use App\Service\Tool\Custom\CustomToolService;
use App\Service\Tool\Custom\CustomToolSpecValidator;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\Custom\InvalidToolTemplateException;
use App\Service\Tool\Custom\OpenApiImporter;
use App\Service\Tool\Custom\TemplateRenderer;
use App\Service\Tool\ToolsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /** The editor used to send `{}` for a body nobody typed (#4143). */
    public function testAToolSavedWithAnEmptyBodyHasNoneAndSendsNone(): void
    {
        $tool = $this->service()->create($this->owner(), CustomToolBody::decodeRequest(
            '{"name":"list_tickets","sideEffect":"write","spec":{"method":"GET","url":"'.self::URL.'","body":{}}}',
        ));

        self::assertSame(['method' => 'GET', 'url' => self::URL], $tool->getSpec());
        self::assertNull($this->service()->try($tool, [], $this->owner())['request']['body']);
    }

    /** Stored before the change: `{}` had become `[]` and went out as the body of every call. */
    public function testAToolStoredWithAnEmptyListAsBodySendsNoBody(): void
    {
        $tool = new CustomTool(self::OWNER_ID, 'list_tickets', 'List tickets');
        $tool->setSpec(['method' => 'GET', 'url' => self::URL, 'body' => []]);
        $tool->setSideEffect('write');

        self::assertNull($this->service()->try($tool, [], $this->owner())['request']['body']);
        self::assertArrayNotHasKey('body', $this->service()->toArray($tool)['spec']);
    }

    public function testAnUpdateWithoutASpecDropsAStoredEmptyBody(): void
    {
        $tool = new CustomTool(self::OWNER_ID, 'list_tickets', 'List tickets');
        $tool->setSpec(['method' => 'GET', 'url' => self::URL, 'body' => []]);

        $this->service()->update($tool, ['title' => 'All tickets'], self::OWNER_ID);

        self::assertSame(['method' => 'GET', 'url' => self::URL], $tool->getSpec());
    }

    public function testAnObjectInsideABodyStaysAnObjectFromTheRequestToTheWire(): void
    {
        $tool = $this->service()->create($this->owner(), CustomToolBody::decodeRequest(
            '{"name":"find_tickets","sideEffect":"write","spec":{"method":"POST","url":"'.self::URL.'","body":{"filter":{},"ids":[],"title":"{{input.title}}"}}}',
        ));

        self::assertSame('{"filter":{},"ids":[],"title":"{{input.title}}"}', $tool->getSpec()['body'], 'stored as the text that was sent');
        self::assertSame(
            '{"filter":{},"ids":[],"title":"{{input.title}}"}',
            json_encode($this->service()->toArray($tool)['spec']['body']),
            'the editor gets the object back',
        );
        self::assertSame(
            '{"filter":{},"ids":[],"title":"Printer"}',
            $this->service()->try($tool, ['title' => 'Printer'], $this->owner())['request']['body'],
        );
    }

    public function testABundleCarriesTheBodyAsItIsStored(): void
    {
        $withObjects = new CustomTool(self::OWNER_ID, 'find_tickets', 'Find tickets');
        $withObjects->setSpec(['method' => 'POST', 'url' => self::URL, 'body' => '{"filter":{}}']);
        $emptied = new CustomTool(self::OWNER_ID, 'list_tickets', 'List tickets');
        $emptied->setSpec(['method' => 'GET', 'url' => self::URL, 'body' => []]);
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('findByOwner')->willReturn([$withObjects, $emptied]);

        $exported = $this->service($tools)->exportFor($this->owner());

        self::assertSame('{"filter":{}}', $exported[0]['spec']['body'], 'text survives the decode of a bundle; an object in an array would not');
        self::assertArrayNotHasKey('body', $exported[1]['spec']);
        self::assertSame('find_tickets', $exported[0]['name']);
    }

    #[TestWith(['{}'])]
    #[TestWith(['[]'])]
    #[TestWith(['["title"]'])]
    public function testAToolWhoseInputSchemaIsNoObjectIsReadAsOneWithout(string $schema): void
    {
        $tool = $this->service()->create($this->owner(), CustomToolBody::decodeRequest(
            '{"name":"list_tickets","sideEffect":"read","spec":{"method":"GET","url":"'.self::URL.'"},"inputSchema":'.$schema.'}',
        ));

        self::assertNull($this->service()->toArray($tool)['inputSchema'], 'a list instead of an object makes the app drop every tool');
    }

    public function testATemplateInAStoredBodyTextIsCheckedLikeAnyOther(): void
    {
        $this->expectException(InvalidToolTemplateException::class);

        $this->service()->create($this->owner(), CustomToolBody::decodeRequest(
            '{"name":"find_tickets","sideEffect":"write","spec":{"method":"POST","url":"'.self::URL.'","body":{"title":"{{secret.token}}"}}}',
        ));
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
