<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Entity\Approval;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Tests\Support\ApprovalRowFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the person reads before they approve, with the real catalogs. */
final class ApprovalFieldsTest extends TestCase
{
    /** Every field a built-in action puts on its approval. */
    private const BUILT_IN = [
        'skill:email_me' => ['to', 'subject', 'body', 'files', 'file_ids', 'attachment_count'],
        'skill:share_link' => ['file', 'file_id', 'days'],
        'skill:save_to_folder' => ['files', 'destination', 'file_ids', 'channel', 'file_count'],
        'skill:send_to_platform' => ['files', 'destination', 'file_ids'],
        'skill:save_to_notion' => ['page', 'title', 'content', 'files', 'file_ids', 'file_count'],
        'skill:calendar_event' => ['summary', 'destination', 'timezone', 'events', 'title', 'start', 'end', 'channel', 'location', 'description', 'attendees', 'organizer_email', 'entries'],
        'code_run' => ['language', 'websites', 'code', 'input_file_ids', 'timeout_sec'],
    ];

    #[DataProvider('languages')]
    public function testAMailReadsInTheLanguageOfThePerson(string $locale, array $labels): void
    {
        $approval = $this->asked('skill:email_me', 'email_me', ['to' => ['ada@example.com', 'ben@example.org'], 'subject' => 'Offer', 'body' => "Hello,\n\n**draft**", 'files' => 'offer.docx', 'file_ids' => [9]]);

        self::assertSame(
            array_combine($labels, [['ada@example.com', 'ben@example.org'], ['Offer'], ["Hello,\n\n**draft**"], ['offer.docx']]),
            $this->shown($approval, $locale),
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function languages(): iterable
    {
        yield 'English' => ['en', ['To', 'Subject', 'Text', 'Files']];
        yield 'German' => ['de', ['An', 'Betreff', 'Text', 'Dateien']];
        yield 'Spanish' => ['es', ['Para', 'Asunto', 'Texto', 'Archivos']];
        yield 'French' => ['fr', ['À', 'Objet', 'Texte', 'Fichiers']];
        yield 'Turkish' => ['tr', ['Kime', 'Konu', 'Metin', 'Dosyalar']];
    }

    public function testEveryFieldOfABuiltInActionHasANameInEveryLanguage(): void
    {
        $translator = ApprovalRowFactory::translator();
        foreach (ApprovalRowFactory::LOCALES as $locale) {
            foreach (self::BUILT_IN + self::webTools() as $tool => $fields) {
                foreach ($fields as $field) {
                    self::assertTrue($translator->getCatalogue($locale)->defines('approval.field.'.$field, 'approvals'), sprintf('%s of %s has no name in approvals.%s.yaml', $field, $tool, $locale));
                }
            }
        }
    }

    /** @return array<string, list<string>> what the tools say themselves that they take */
    private static function webTools(): array
    {
        $fields = [];
        foreach ([WebSearchTool::class, WebFetchTool::class] as $class) {
            $declaration = (new \ReflectionClass($class))->newInstanceWithoutConstructor()->declaration();
            $fields[$declaration['name']] = array_keys($declaration['input_schema']['properties']);
        }

        return $fields;
    }

    public function testAnEmptyFieldOfABuiltInActionIsLeftOut(): void
    {
        $approval = $this->asked('skill:email_me', 'email_me', ['to' => ['ada@example.com'], 'subject' => 'Offer', 'body' => '  ', 'files' => '', 'file_ids' => []]);

        self::assertSame(['An' => ['ada@example.com'], 'Betreff' => ['Offer']], $this->shown($approval, 'de'));
    }

    public function testAFieldWithoutATranslationKeepsItsName(): void
    {
        self::assertSame(['An' => ['a@example.com'], 'reply_to' => ['b@example.com']], $this->shown($this->asked('skill:email_me', 'email_me', ['to' => 'a@example.com', 'reply_to' => 'b@example.com']), 'de'));
    }

    /** An empty value may be what the call does, such as clearing a text. */
    public function testAToolOfSomeoneElseKeepsItsNamesAndItsEmptyFields(): void
    {
        $approval = $this->asked('mcp:4:update_ticket', 'update_ticket', ['subject' => 'Printer', 'body' => '', 'labels' => [], 'due' => null, 'urgent' => false, 'file' => 'a.pdf', 'file_id' => 7]);

        self::assertSame(
            ['subject' => ['Printer'], 'body' => [], 'labels' => [], 'due' => [], 'urgent' => ['false'], 'file' => ['a.pdf'], 'file_id' => ['7']],
            $this->shown($approval, 'de'),
        );
    }

    public function testNothingACallWasGivenIsMissing(): void
    {
        $args = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 7.5, 'rows' => [['id' => 1, 'to' => ['x', 'y']], ['id' => 2, 'to' => []]], 'parent' => ['page' => ['id' => 'p1']]];

        self::assertSame(
            ['a' => ['1'], 'b' => ['2'], 'c' => ['3'], 'd' => ['4'], 'e' => ['5'], 'f' => ['6'], 'g' => ['7.5'], 'rows 1 · id' => ['1'], 'rows 1 · to' => ['x', 'y'], 'rows 2 · id' => ['2'], 'rows 2 · to' => [], 'parent · page · id' => ['p1']],
            $this->shown($this->asked('mcp:4:write', 'write', $args), 'de'),
        );
    }

    /** A row of a table: without its empty cell the last value would stand in another column. */
    public function testAnEmptyItemOfAListKeepsItsPlace(): void
    {
        self::assertSame(
            ['rows 1' => ['Ada', '', '42'], 'rows 2' => ['', ''], 'cells' => ['a', '', 'b']],
            $this->shown($this->asked('mcp:4:append', 'append', ['rows' => [['Ada', '', '42'], [null, ' ']], 'cells' => ['a', null, 'b']]), 'de'),
        );
    }

    public function testEventsAreListedAfterTheirOverview(): void
    {
        $approval = $this->asked('skill:calendar_event', 'calendar_event', [
            'summary' => '2026-12-30 09:00–10:00 Call; 2026-12-31 09:00–10:00 Lunch',
            'destination' => 'Work',
            'events' => [['title' => 'Call', 'start' => '2026-12-30T09:00:00+01:00', 'location' => null], ['title' => 'Lunch', 'start' => '2026-12-31T09:00:00+01:00', 'location' => 'Cafe']],
        ]);

        self::assertSame(
            ['Übersicht' => ['2026-12-30 09:00–10:00 Call; 2026-12-31 09:00–10:00 Lunch'], 'Ziel' => ['Work'], 'Termin 1 · Titel' => ['Call'], 'Termin 1 · Beginn' => ['2026-12-30T09:00:00+01:00'], 'Termin 2 · Titel' => ['Lunch'], 'Termin 2 · Beginn' => ['2026-12-31T09:00:00+01:00'], 'Termin 2 · Ort' => ['Cafe']],
            $this->shown($approval, 'de'),
        );
        self::assertSame('In deinen Kalender eintragen — Übersicht: 2026-12-30 09:00–10:00 Call; 2026-12-31 09:00–10:00 Lunch, Ziel: Work, …', $this->line($approval, 'de'));
    }

    public function testTheLanguageOfAScriptIsNotTheLanguageOfASearch(): void
    {
        self::assertSame(['Langage de programmation' => ['python'], 'Code' => ["for i in range(3):\n    print(i)"]], $this->shown($this->asked('code_run', 'File work', ['language' => 'python', 'code' => "for i in range(3):\n    print(i)"]), 'fr'));
        self::assertSame(['Recherche' => ['prix'], 'Langue' => ['fr']], $this->shown($this->asked('web_search', 'Web search', ['query' => 'prix', 'language' => 'fr']), 'fr'));
    }

    public function testNothingShowsThatTheRowHides(): void
    {
        $approval = $this->asked('mcp:4:call', 'call', ['headers' => [['name' => 'Authorization', 'value' => 'short'], ['name' => 'Accept', 'value' => 'text/plain']], 'auth' => ['password' => 'pw'], 'rows' => [[str_repeat('a1B2', 10)]]]);

        self::assertSame(
            ['headers 1 · name' => ['Authorization'], 'headers 1 · value' => [ApprovalArgsRedactor::MASK], 'headers 2 · name' => ['Accept'], 'headers 2 · value' => ['text/plain'], 'auth · password' => [ApprovalArgsRedactor::MASK], 'rows 1' => [ApprovalArgsRedactor::MASK]],
            $this->shown($approval, 'en'),
        );
    }

    /** What an earlier release stored without a mask, because it never showed it. */
    public function testARowOfAnEarlierReleaseIsMaskedByTheRulesOfToday(): void
    {
        $approval = new Approval(7, 'chat_run:1', 'mcp:4:call', 'write', time() + 3600);
        $approval->setArgs(['headers' => ['Cookie' => 'sid=abc'], 'title' => 'Printer']);

        self::assertSame(['headers · Cookie' => [ApprovalArgsRedactor::MASK], 'title' => ['Printer']], $this->shown($approval, 'en'));
    }

    /** A chat saves to Notion under the name of the connection's tool, with fields of Synaplan. */
    public function testSavingToNotionFromAChatReadsAsAnActionOfSynaplan(): void
    {
        $approval = $this->asked('mcp:4:notion-create-pages', 'notion-create-pages', ['page' => 'https://www.notion.so/1', 'title' => 'Report', 'content' => 'Text', 'files' => '', 'file_ids' => []]);

        self::assertSame(['Seite' => ['https://www.notion.so/1'], 'Titel' => ['Report'], 'Text' => ['Text']], $this->shown($approval, 'de'));
        self::assertStringStartsWith('In Notion speichern — Seite: ', $this->line($approval, 'de'));

        $direct = $this->asked('mcp:4:notion-create-pages', 'notion-create-pages', ['parent' => ['page_id' => '1'], 'pages' => []]);
        self::assertSame(['parent · page_id' => ['1'], 'pages' => []], $this->shown($direct, 'de'));
    }

    public function testTheStoredRequestAndTheSealedArgumentsAreNoFields(): void
    {
        $approval = $this->asked('custom:crm', 'Create a ticket', ['title' => 'Printer', Approval::ARGS_RESOLVED_REQUEST => ['method' => 'POST', 'url' => 'https://example.test']]);
        $approval->sealArgs('sealed');

        self::assertSame(['title' => ['Printer']], $this->shown($approval, 'en'));
    }

    public function testARowWithoutArgumentsHasNoFields(): void
    {
        $fields = ApprovalRowFactory::fields();
        $none = new Approval(7, 'chat_run:1', 'mcp:4:ping', 'write', time() + 3600);
        $publish = $this->asked('agent.publish', '[DE] Offer helper', ['agentId' => 4]);

        self::assertNull($fields->of($none, 'de'));
        self::assertNull($fields->of($publish, 'de'));
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('lines')]
    public function testOneLineNamesTheActionAndItsFields(string $tool, string $title, array $args, string $line): void
    {
        self::assertSame($line, $this->line($this->asked($tool, $title, $args), 'de'));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string}> */
    public static function lines(): iterable
    {
        yield 'a mail' => ['skill:email_me', 'email_me', ['to' => ['ada@example.com'], 'subject' => 'Offer — draft', 'body' => "Hello\nAda", 'files' => ''], 'E-Mail senden — An: ada@example.com, Betreff: Offer — draft, Text: Hello Ada'];
        yield 'a title that holds the sign that ends it' => ['custom:crm', 'CRM — ticket', ['title' => 'Printer'], 'CRM — ticket — title: Printer'];
        yield 'more than fits in one line' => ['mcp:4:write', 'write', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 7], 'write — a: 1, b: 2, c: 3, d: 4, e: 5, f: 6, …'];
        yield 'a nested value' => ['mcp:4:write', 'write', ['parent' => ['id' => 'p1']], 'write — …'];
        yield 'a long text' => ['skill:email_me', 'email_me', ['body' => str_repeat('a', 201)], 'E-Mail senden — Text: '.str_repeat('a', 200).'…'];
        yield 'an empty field of another tool' => ['mcp:4:update', 'update', ['id' => 7, 'body' => ''], 'update — id: 7, …'];
        yield 'a tool without a title' => ['custom:crm', ' ', ['title' => 'Printer'], 'Ein Tool — title: Printer'];
    }

    /**
     * The row the way {@see \App\Service\Tool\ApprovalService::request} stores it.
     *
     * @param array<string, mixed> $args
     */
    private function asked(string $tool, string $title, array $args): Approval
    {
        $redactor = new ApprovalArgsRedactor();
        $approval = new Approval(7, 'chat_run:1', $tool, 'write', time() + 3600);
        $approval->setArgs($redactor->redact($args));
        $approval->setPreview($redactor->preview($title, $args));

        return $approval;
    }

    /** @return array<string, list<string>> */
    private function shown(Approval $approval, string $locale): array
    {
        return array_column(ApprovalRowFactory::fields()->of($approval, $locale) ?? [], 'values', 'label');
    }

    private function line(Approval $approval, string $locale): string
    {
        return ApprovalRowFactory::fields()->line($approval, $locale);
    }
}
