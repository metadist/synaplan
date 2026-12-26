<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Custom;

use App\Service\Tool\Custom\CustomToolSpecValidator;
use App\Service\Tool\Custom\InvalidToolTemplateException;
use App\Service\Tool\Custom\TemplateRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomToolSpecValidatorTest extends TestCase
{
    public function testAcceptsTemplatesInPathAndQueryOnly(): void
    {
        $spec = $this->validator()->validate([
            'method' => 'get',
            'url' => 'https://api.example.com/tickets/{{input.id}}?verbose={{input.verbose}}',
            'query' => ['q' => '{{input.q}}'],
            'headers' => ['X-Auth' => '{{credential.header}}'],
        ], 'read', 'lookup_ticket');
        $this->assertSame('GET', $spec['method']);
    }

    /**
     * @return list<list<string>>
     */
    public static function rejectedUrls(): array
    {
        return [
            ['{{input.url}}'],
            ['https://{{input.host}}/x'],
            ['https://api.{{input.tenant}}.example.com/x'],
            ['ftp://example.com/x'],
            ['https://user:pw@example.com/x'],
            ['example.com/x'],
        ];
    }

    #[DataProvider('rejectedUrls')]
    public function testRejectsUrlsWithoutLiteralOrigin(string $url): void
    {
        $this->expectException(InvalidToolTemplateException::class);
        $this->validator()->validate(['method' => 'GET', 'url' => $url], 'read', 'lookup');
    }

    public function testRejectsUnknownSpecKeysMethodsAndNames(): void
    {
        $validator = $this->validator();
        $ok = ['method' => 'GET', 'url' => 'https://example.com/'];
        $this->expectException(InvalidToolTemplateException::class);
        $validator->validate($ok + ['proxy' => 'x'], 'read', 'lookup');
    }

    public function testRejectsNonMapQuery(): void
    {
        $this->expectException(InvalidToolTemplateException::class);
        $this->validator()->validate(['method' => 'GET', 'url' => 'https://example.com/', 'query' => 'a=b'], 'read', 'lookup');
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function lists(): iterable
    {
        yield 'headers as lines' => ['headers', ['X-Tenant: acme']];
        yield 'headers as a list of pairs' => ['headers', [['X-Tenant', 'acme']]];
        yield 'query as lines' => ['query', ['q=1']];
    }

    #[DataProvider('lists')]
    public function testRejectsAListWhereNamesAreExpected(string $field, mixed $value): void
    {
        $this->expectException(InvalidToolTemplateException::class);
        $this->expectExceptionMessage(sprintf('"%s" must be a map of names to values', $field));

        $this->validator()->validate(['method' => 'GET', 'url' => 'https://example.com/', $field => $value], 'read', 'lookup');
    }

    public function testAcceptsNoHeadersAndNoQuery(): void
    {
        $spec = $this->validator()->validate(['method' => 'GET', 'url' => 'https://example.com/', 'headers' => [], 'query' => []], 'read', 'lookup');

        self::assertSame([], $spec['headers']);
        self::assertSame([], $spec['query']);
    }

    /** A tool saved before the rule is still renamed or switched off; the list is refused when it is sent again. */
    /** `{}` and `[]` decode alike, and neither is a body to send (#4143). */
    public function testAnEmptyBodyIsNotPartOfTheSpec(): void
    {
        $validator = new CustomToolSpecValidator(new TemplateRenderer());

        foreach ([[], '', null, '{}', '[]'] as $empty) {
            $spec = $validator->validate(['method' => 'get', 'url' => 'https://api.example.com/notes', 'body' => $empty], 'read', 'list_notes');
            self::assertSame(['method' => 'GET', 'url' => 'https://api.example.com/notes'], $spec);
        }

        $spec = $validator->validate(['method' => 'POST', 'url' => 'https://api.example.com/notes', 'body' => '{"filter":{}}'], 'write', 'find_notes');
        self::assertSame('{"filter":{}}', $spec['body']);
    }

    public function testATemplateInABodyKeptAsTextIsChecked(): void
    {
        $validator = new CustomToolSpecValidator(new TemplateRenderer());

        $this->expectException(InvalidToolTemplateException::class);
        $validator->validate(['method' => 'POST', 'url' => 'https://api.example.com/notes', 'body' => '{"title":"{{secret.token}}"}'], 'write', 'find_notes');
    }

    /**
     * Each value of a structured body is rendered by itself, so each is
     * checked by itself: a credential other than the header is refused when
     * the tool is saved, not on every call, wherever in the body it stands.
     */
    public function testEveryValueOfAStructuredBodyIsChecked(): void
    {
        $validator = new CustomToolSpecValidator(new TemplateRenderer());
        $url = 'https://api.example.com/notes';

        $spec = $validator->validate(['method' => 'POST', 'url' => $url, 'body' => '{"title":"{{input.title}}","auth":"{{credential.header}}","note":"line one\\n\\tline two {{input.note}}"}'], 'write', 'find_notes');
        self::assertSame('{"title":"{{input.title}}","auth":"{{credential.header}}","note":"line one\\n\\tline two {{input.note}}"}', $spec['body'], 'the stored text is not changed by the check');

        foreach ([
            '{"title":"{{input.title}}","auth":"{{credential.token}}"}',
            '{"title":"{{input.title}}","nested":{"list":[{"auth":"{{credential.token}}"}]}}',
            '[{"title":"{{input.title}}"},"{{secret.token}}"]',
            '{"title":"{{input.title}}","{{credential.token}}":"a property name is a text of the body too"}',
            '{"list":[{"{{input.title | upper}}":1}]}',
        ] as $body) {
            try {
                $validator->validate(['method' => 'POST', 'url' => $url, 'body' => $body], 'write', 'find_notes');
                self::fail('accepted: '.$body);
            } catch (InvalidToolTemplateException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testASavedSpecWithLinesIsKeptByAnUpdateThatBringsNone(): void
    {
        $saved = ['method' => 'GET', 'url' => 'https://example.com/', 'headers' => ['X-Tenant: acme'], 'query' => ['q=1']];

        $spec = $this->validator()->validate($saved, 'read', 'lookup', stored: true);

        self::assertSame(['X-Tenant: acme'], $spec['headers']);
        // Everything else is still checked.
        $this->expectException(InvalidToolTemplateException::class);
        $this->validator()->validate(['url' => 'https://{{input.host}}/'] + $saved, 'read', 'lookup', stored: true);
    }

    private function validator(): CustomToolSpecValidator
    {
        return new CustomToolSpecValidator(new TemplateRenderer());
    }
}
