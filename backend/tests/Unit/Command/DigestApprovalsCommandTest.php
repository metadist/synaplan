<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\DigestApprovalsCommand;
use App\Entity\Approval;
use App\Entity\User;
use App\Service\Email\InternalEmailService;
use App\Service\Tool\ApprovalActionName;
use App\Service\Tool\ApprovalExpiryService;
use App\Service\Tool\ToolsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;

/** The daily digest as it goes out, from rows as they are stored, with the real mail catalogs. */
final class DigestApprovalsCommandTest extends TestCase
{
    /** @var list<Email> */
    private array $sent = [];

    #[DataProvider('stored')]
    public function testEachLineNamesTheActionTheWayAPersonDoes(string $tool, string $preview, string $locale, string $line): void
    {
        $this->digest($this->owner($locale), [[$tool, $preview]]);

        self::assertCount(1, $this->sent);
        self::assertStringContainsString("\n".$line."\n", (string) $this->sent[0]->getTextBody());
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function stored(): iterable
    {
        yield 'skill, German' => ['skill:email_me', 'email_me — to: ada@example.com, subject: Offer — draft', 'de', '- E-Mail senden — to: ada@example.com, subject: Offer — draft'];
        yield 'skill, English' => ['skill:email_me', 'email_me — to: ada@example.com', 'en', '- Send a mail — to: ada@example.com'];
        yield 'skill, French has no approval mail yet' => ['skill:email_me', 'email_me — to: ada@example.com', 'fr', '- Send a mail — to: ada@example.com'];
        yield 'skill without details' => ['skill:save_to_folder', 'save_to_folder', 'de', '- In deinem Ordner speichern'];
        yield 'file work' => ['code_run', 'File work — language: python', 'de', '- Dateien mit Code bearbeiten — language: python'];
        yield 'a skill the catalog does not name' => ['skill:brand_new', 'brand_new — a: 1', 'de', '- Ein Tool — a: 1'];
        yield 'connection' => ['mcp:17:search-flight', 'search-flight — to: Berlin', 'de', '- search-flight — to: Berlin'];
        yield 'custom tool' => ['custom:create_ticket', 'Create a ticket (help desk) — title: Printer', 'de', '- Create a ticket (help desk) — title: Printer'];
        yield 'a title that is the internal name' => ['mcp:17:search-flight', 'mcp:17:search-flight — to: Berlin', 'de', '- Ein Tool — to: Berlin'];
        yield 'an agent to publish' => ['agent.publish', '[DE] Offer helper', 'de', '- [DE] Offer helper'];
    }

    /** A title is the text of whoever made the tool: it shows as it stands, on one line. */
    public function testATitleIsPlainText(): void
    {
        $this->digest($this->owner('en'), [
            ['custom:a', "Ticket — [Open]\n(https://example.org/a) **now** <b>x</b> — id: 7"],
            ['agent.publish', '[DE] Offer helper https://example.org/b'],
        ]);

        $html = (string) $this->sent[0]->getHtmlBody();
        self::assertStringContainsString("<li>Ticket — [Open] (https://example.org/a) **now** &lt;b&gt;x&lt;/b&gt; — id: 7</li>\n<li>[DE] Offer helper https://example.org/b</li>", $html);
        self::assertStringNotContainsString('href="https://example.org', $html);
        self::assertStringContainsString('/channels/approvals"', $html, 'the way to the approvals stays a link');
        self::assertStringContainsString("\n- Ticket — [Open] (https://example.org/a) **now** <b>x</b> — id: 7\n- [DE]", (string) $this->sent[0]->getTextBody());
    }

    public function testTheMailCountsEveryWaitingAction(): void
    {
        $this->digest($this->owner('de'), [
            ['skill:email_me', 'email_me — to: ada@example.com'],
            ['skill:save_to_notion', 'save_to_notion — title: Offer'],
        ]);

        self::assertSame('2 Aktionen warten auf deine Freigabe', $this->sent[0]->getSubject());
        self::assertStringContainsString(
            "- E-Mail senden — to: ada@example.com\n- In Notion speichern — title: Offer\n",
            (string) $this->sent[0]->getTextBody(),
        );
    }

    /** @param list<array{string, string}> $rows tool and stored preview */
    private function digest(User $owner, array $rows): void
    {
        $approvals = [];
        foreach ($rows as [$tool, $preview]) {
            $approval = new Approval(7, 'chat_run:1', $tool, 'write', time() + 3600);
            $approval->setPreview($preview);
            $approvals[] = $approval;
        }
        $expiry = $this->createStub(ApprovalExpiryService::class);
        $expiry->method('pendingForDigest')->willReturn([['user' => $owner, 'approvals' => $approvals]]);
        $config = $this->createStub(ToolsConfig::class);
        $config->method('notifyMode')->willReturn(ToolsConfig::NOTIFY_DIGEST);
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(function ($email): void {
            self::assertInstanceOf(Email::class, $email);
            $this->sent[] = $email;
        });
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'de', 'fr'] as $locale) {
            $translator->addResource('yaml', dirname(__DIR__, 3).'/translations/emails.'.$locale.'.yaml', $locale, 'emails');
        }

        $exit = (new CommandTester(new DigestApprovalsCommand(
            $expiry,
            $config,
            new InternalEmailService($mailer, $this->createStub(Environment::class), $translator, $this->createStub(LoggerInterface::class)),
            new LockFactory(new InMemoryStore()),
            new ApprovalActionName($translator),
        )))->execute([]);

        self::assertSame(0, $exit);
    }

    private function owner(string $locale): User
    {
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(7);
        $owner->method('getMail')->willReturn('owner@example.com');
        $owner->method('getLocale')->willReturn($locale);

        return $owner;
    }
}
