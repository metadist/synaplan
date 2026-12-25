<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Custom;

use App\Service\Tool\Custom\CustomToolBody;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The body of a custom tool keeps its JSON objects as objects, and an empty
 * body is no body (#4143).
 */
final class CustomToolBodyTest extends TestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function emptyBodies(): iterable
    {
        yield 'an empty object, as the editor used to send it' => ['{}'];
        yield 'an empty list' => ['[]'];
        yield 'an empty text' => ['""'];
        yield 'null' => ['null'];
        yield 'the text of an empty object' => ['"{}"'];
        yield 'the text of an empty list' => ['" [ ] "'];
    }

    #[DataProvider('emptyBodies')]
    public function testAnEmptyBodyInARequestIsNoBody(string $body): void
    {
        $payload = CustomToolBody::decodeRequest('{"name":"crm_note","spec":{"method":"GET","url":"https://api.example.com/notes","body":'.$body.'}}');

        self::assertSame(['method' => 'GET', 'url' => 'https://api.example.com/notes'], $payload['spec']);
    }

    public function testAStructuredBodyIsKeptAsItsJsonText(): void
    {
        $payload = CustomToolBody::decodeRequest('{"spec":{"url":"https://api.example.com/notes","body":{"filter":{},"ids":[],"note":{"text":"{{input.text}}","tags":["a","ü/b"]}}}}');

        self::assertSame('{"filter":{},"ids":[],"note":{"text":"{{input.text}}","tags":["a","ü/b"]}}', $payload['spec']['body']);
    }

    public function testAListAsBodyKeepsTheObjectsInIt(): void
    {
        $payload = CustomToolBody::decodeRequest('{"spec":{"body":[{"id":1,"meta":{}},{"id":2}]}}');

        self::assertSame('[{"id":1,"meta":{}},{"id":2}]', $payload['spec']['body']);
    }

    public function testATextOrANumberAsBodyStaysWhatItIs(): void
    {
        self::assertSame('name={{input.name}}', CustomToolBody::decodeRequest('{"spec":{"body":"name={{input.name}}"}}')['spec']['body']);
        self::assertSame(5, CustomToolBody::decodeRequest('{"spec":{"body":5}}')['spec']['body']);
        self::assertFalse(CustomToolBody::decodeRequest('{"spec":{"body":false}}')['spec']['body']);
    }

    public function testARequestWithoutABodyOrWithoutASpecIsDecodedAsBefore(): void
    {
        self::assertSame(['name' => 'crm_note', 'spec' => ['method' => 'GET']], CustomToolBody::decodeRequest('{"name":"crm_note","spec":{"method":"GET"}}'));
        self::assertSame(['title' => 'CRM note', 'enabled' => false], CustomToolBody::decodeRequest('{"title":"CRM note","enabled":false}'));
        self::assertSame(['input' => ['filter' => []]], CustomToolBody::decodeRequest('{"input":{"filter":{}}}'));
        self::assertSame(['spec' => 'none'], CustomToolBody::decodeRequest('{"spec":"none"}'));
        self::assertSame([], CustomToolBody::decodeRequest(''));
        self::assertSame([], CustomToolBody::decodeRequest('not json'));
        self::assertSame([], CustomToolBody::decodeRequest('"text"'));
    }

    public function testAnEmptyBodyIsTakenOutOfASpec(): void
    {
        foreach ([[], '', null, '{}', '[]', " {\n} "] as $empty) {
            self::assertSame(['method' => 'GET'], CustomToolBody::withoutEmptyBody(['method' => 'GET', 'body' => $empty]));
        }
        self::assertSame(['method' => 'GET', 'body' => '{"a":{}}'], CustomToolBody::withoutEmptyBody(['method' => 'GET', 'body' => '{"a":{}}']));
        self::assertSame(['method' => 'GET', 'body' => '{{input.body}}'], CustomToolBody::withoutEmptyBody(['method' => 'GET', 'body' => '{{input.body}}']));
        self::assertSame(['method' => 'GET', 'body' => ' '], CustomToolBody::withoutEmptyBody(['method' => 'GET', 'body' => ' ']), 'a text that is no JSON is a template of the whole body');
        self::assertSame(['method' => 'GET', 'body' => 0], CustomToolBody::withoutEmptyBody(['method' => 'GET', 'body' => 0]));
        self::assertSame(['method' => 'GET', 'body' => ['a' => []]], CustomToolBody::withoutEmptyBody(['method' => 'GET', 'body' => ['a' => []]]));
        self::assertSame(['method' => 'GET'], CustomToolBody::withoutEmptyBody(['method' => 'GET']));
    }

    public function testTheEditorGetsTheObjectThatWasSent(): void
    {
        $shown = CustomToolBody::shown(['method' => 'POST', 'body' => '{"filter":{},"ids":[],"note":{"text":"{{input.text}}"}}']);

        self::assertSame('{"method":"POST","body":{"filter":{},"ids":[],"note":{"text":"{{input.text}}"}}}', json_encode($shown));
    }

    /**
     * As an object such a body would be answered with other digits (an
     * integer past 64 bits is a float in PHP, and a float holds about 17
     * digits), as another number (past the range of a float a number is
     * zero, and a zero has no sign once it is sent again) or not at all (a
     * number that is infinite, which no JSON can say).
     */
    public function testABodyWithANumberPhpCannotHoldIsShownAsItsText(): void
    {
        foreach ([
            '{"id":18446744073709551615,"filter":{}}',
            '{"id":-18446744073709551615}',
            '{"big":1e400}',
            '[{"deep":{"big":-1E400}}]',
            '{"id":18446744073709551615.0}',
            '{"id":1.8446744073709551615e19}',
            '{"id":9007199254740993.0}',
            '{"rate":0.1234567890123456789012345}',
            '{"tiny":1e-400}',
            '{"zero":-0}',
            '{"zero":-0.0}',
            '{"fine":1.5,"list":[1,2,{"off":123456789012345678901234567890}]}',
        ] as $text) {
            self::assertSame(['body' => $text], CustomToolBody::shown(['body' => $text]), $text);
        }
    }

    public function testANumberInsideAStringOrOneThatPhpHoldsDoesNotMakeABodyText(): void
    {
        foreach ([
            '{"id":9223372036854775807,"price":1.10,"small":1e-7,"neg":-12,"exp":2E3}',
            '{"id":"18446744073709551615","big":"1e400"}',
            '{"18446744073709551615":"a property name is a string too"}',
            '{"a":0,"b":0.0,"c":0e5,"d":100,"e":1.0e2,"f":-2.50,"g":1E+3,"h":0.30000000000000004,"i":-9223372036854775808}',
            '{"a":1.7976931348623157e308,"b":0.000001,"c":123456.789e-3,"d":12345678901234567}',
        ] as $text) {
            self::assertIsNotString(CustomToolBody::shown(['body' => $text])['body'], $text);
        }
    }

    /**
     * Only a text that is JSON is searched for its numbers. In a text that is
     * none, a quote need not close: every one after it would be read to the
     * end of the text, which took 13 seconds for this body.
     */
    public function testATextThatIsNoJsonIsNotSearchedForNumbers(): void
    {
        $text = 'q="'.str_repeat('\\"', 200_000);

        $start = hrtime(true);
        $shown = CustomToolBody::shown(['body' => $text]);

        self::assertSame(['body' => $text], $shown);
        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    public function testTheEditorGetsATemplateOfTheWholeBodyAsText(): void
    {
        self::assertSame(['body' => 'name={{input.name}}'], CustomToolBody::shown(['body' => 'name={{input.name}}']));
        self::assertSame(['body' => '{"count": {{input.count}}}'], CustomToolBody::shown(['body' => '{"count": {{input.count}}}']), 'no JSON until it is rendered');
        self::assertSame(['body' => '"quoted"'], CustomToolBody::shown(['body' => '"quoted"']));
    }

    public function testAToolStoredWithAnEmptyListAsBodyIsShownWithoutABody(): void
    {
        self::assertSame(['method' => 'GET'], CustomToolBody::shown(['method' => 'GET', 'body' => []]));
    }

    public function testNoBodyIsSentForAnEmptyOne(): void
    {
        $render = static fn (string $text): string => self::fail('nothing to render');

        foreach ([null, '', [], new \stdClass(), '{}', '[]'] as $empty) {
            self::assertNull(CustomToolBody::sent($empty, $render));
        }
    }

    /**
     * The template check reads a structured body text by text, as it is
     * rendered: every string value and every property name. A text that is
     * no JSON stays the one template it is.
     */
    public function testTheTemplateCheckReadsAStructuredBodyTextByText(): void
    {
        self::assertSame(
            ['method' => 'POST', 'body' => ['title', '{{input.title}}', 'tags', 'name', "a\nb", '{{input.key}}', 'three', 'filter', 'count']],
            CustomToolBody::checked(['method' => 'POST', 'body' => '{"title":"{{input.title}}","tags":[{"name":"a\\nb","{{input.key}}":"three"}],"filter":{},"count":3}']),
        );
        self::assertSame(['body' => 'title={{input.title}}'], CustomToolBody::checked(['body' => 'title={{input.title}}']));
        self::assertSame(['body' => ['a' => '{{input.a}}']], CustomToolBody::checked(['body' => ['a' => '{{input.a}}']]), 'a body stored as an array before is read as it is');
        self::assertSame(['method' => 'GET'], CustomToolBody::checked(['method' => 'GET']));
    }

    public function testAnObjectInsideABodyIsSentAsAnObject(): void
    {
        $sent = CustomToolBody::sent('{"filter":{},"ids":[],"note":{"text":"{{input.text}}","done":false,"count":3}}', self::fills(['text' => 'Call back']));

        self::assertSame('{"filter":{},"ids":[],"note":{"text":"Call back","done":false,"count":3}}', $sent);
    }

    public function testWhatATemplatePutsIntoAStructuredBodyIsEscaped(): void
    {
        $sent = CustomToolBody::sent('{"text":"{{input.text}}"}', self::fills(['text' => 'He said "no", then'."\n".'left']));

        self::assertSame(['text' => 'He said "no", then'."\n".'left'], json_decode((string) $sent, true));
    }

    /**
     * A body sent as one text had the templates in its property names filled.
     * Stored as a structure it still has, and what is put there is escaped.
     */
    public function testATemplateInAPropertyNameIsFilled(): void
    {
        $sent = CustomToolBody::sent(
            '{"{{input.field}}":"{{input.value}}","fixed":{"x-{{input.field}}":[{"{{input.field}}":1}]}}',
            self::fills(['field' => 'sta"tus', 'value' => 'open']),
        );

        self::assertSame('{"sta\\"tus":"open","fixed":{"x-sta\\"tus":[{"sta\\"tus":1}]}}', $sent);
    }

    /**
     * Only the strings of a stored JSON text are rendered. What stands
     * between them is sent as it is stored: decoding it would make a float
     * of an integer past 64 bits and drop the zero of `1.10`.
     */
    public function testAllThatIsNoStringIsSentAsItIsStored(): void
    {
        $stored = '{ "id": 18446744073709551615, "price": 1.10, "big": 1e400, "filter": {}, "ids": [ ], "note": "{{input.text}}", "ok": true, "none": null }';

        self::assertSame(
            '{ "id": 18446744073709551615, "price": 1.10, "big": 1e400, "filter": {}, "ids": [ ], "note": "Call back", "ok": true, "none": null }',
            CustomToolBody::sent($stored, self::fills(['text' => 'Call back'])),
        );
    }

    /** A string ends at its own quote: an escaped quote or a backslash before it does not end or extend it. */
    public function testAStringWithEscapesIsReadAsOneString(): void
    {
        $stored = '{"path":"C:\\\\","say":"he said \\"{{input.word}}\\" twice","caf\\u00e9":"na\\u00efve","tab":"a\\tb {{input.word}}"}';

        $sent = (string) CustomToolBody::sent($stored, self::fills(['word' => 'né"e']));

        self::assertSame(
            ['path' => 'C:\\', 'say' => 'he said "né"e" twice', 'café' => 'naïve', 'tab' => "a\tb né\"e"],
            json_decode($sent, true, 512, \JSON_THROW_ON_ERROR),
        );
        self::assertStringContainsString('"path":"C:\\\\","say":', $sent, 'a string without a template is sent as it is stored');
        self::assertStringContainsString('"caf\\u00e9":"na\\u00efve"', $sent);
    }

    public function testATemplateOfTheWholeBodyIsSentAsRendered(): void
    {
        self::assertSame('name=Ada', CustomToolBody::sent('name={{input.name}}', self::fills(['name' => 'Ada'])));
        self::assertSame('{"count": 3}', CustomToolBody::sent('{"count": {{input.count}}}', self::fills(['count' => '3'])));
    }

    public function testABodyStoredAsAnArrayIsSentAsBefore(): void
    {
        $sent = CustomToolBody::sent(['title' => '{{input.title}}', 'tags' => ['a', 'b'], 'priority' => 2], self::fills(['title' => 'Printer']));

        self::assertSame('{"title":"Printer","tags":["a","b"],"priority":2}', $sent);
    }

    public function testANumberAsBodyIsSentAsJson(): void
    {
        self::assertSame('5', CustomToolBody::sent(5, self::fills([])));
        self::assertSame('false', CustomToolBody::sent(false, self::fills([])));
    }

    /**
     * @param array<string, string> $input
     *
     * @return callable(string): string
     */
    private static function fills(array $input): callable
    {
        return static function (string $text) use ($input): string {
            foreach ($input as $name => $value) {
                $text = str_replace('{{input.'.$name.'}}', $value, $text);
            }

            return $text;
        };
    }
}
