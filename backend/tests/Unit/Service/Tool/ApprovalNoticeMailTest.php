<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Email\MailerConfig;
use App\Service\Iam\AuditLogWriter;
use App\Service\Multitask\Plan\Capability;
use App\Service\Tool\ApprovalActionName;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalNoticeMail;
use App\Service\Tool\ApprovalRealtimeNotifier;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\ChatRunSendToolSource;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ApprovalRowFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;

/** The notice as it goes out, with the real mail catalogs. */
final class ApprovalNoticeMailTest extends TestCase
{
    /** The languages the approval mail is written in. */
    private const CATALOGS = ['en', 'de', 'es', 'fr', 'tr'];

    /** @var list<Email> */
    private array $sent = [];

    private bool $mailFails = false;

    #[DataProvider('tools')]
    public function testTheMailNamesTheActionTheWayAPersonDoes(ToolDescriptor $tool, string $locale, string $sentence): void
    {
        $this->notice()->send($this->owner($locale), $tool);

        self::assertCount(1, $this->sent);
        $text = (string) $this->sent[0]->getTextBody();
        self::assertSame($sentence, explode("\n", $text)[0]);
        self::assertStringNotContainsString($tool->name, $text);
        self::assertStringNotContainsString($tool->name, (string) $this->sent[0]->getHtmlBody());
    }

    /** @return iterable<string, array{ToolDescriptor, string, string}> */
    public static function tools(): iterable
    {
        yield 'skill, German' => [self::tool('skill:email_me', 'email_me', ToolSource::Skill), 'de', 'E-Mail senden wartet auf deine Freigabe.'];
        yield 'skill, English' => [self::tool('skill:email_me', 'email_me', ToolSource::Skill), 'en', 'Send a mail is waiting for your approval.'];
        yield 'skill, French' => [self::tool('skill:email_me', 'email_me', ToolSource::Skill), 'fr', '« Envoyer un e-mail » attend votre approbation.'];
        yield 'file work' => [self::tool('code_run', 'File work', ToolSource::Compute), 'de', 'Dateien mit Code bearbeiten wartet auf deine Freigabe.'];
        yield 'connection' => [self::tool('mcp:17:search-flight', 'search-flight', ToolSource::Mcp), 'de', 'search-flight wartet auf deine Freigabe.'];
        yield 'custom tool' => [self::tool('custom:create_ticket', "Ticket  im\nHelpdesk anlegen", ToolSource::Custom), 'de', 'Ticket im Helpdesk anlegen wartet auf deine Freigabe.'];
        yield 'custom tool without a title' => [self::tool('custom:create_ticket', ' ', ToolSource::Custom), 'de', 'Ein Tool wartet auf deine Freigabe.'];
        yield 'a title that is the internal name' => [self::tool('mcp:17:search-flight', 'mcp:17:search-flight', ToolSource::Mcp), 'de', 'Ein Tool wartet auf deine Freigabe.'];
        yield 'a skill the catalog does not name' => [self::tool('skill:brand_new', 'brand_new', ToolSource::Skill), 'de', 'Ein Tool wartet auf deine Freigabe.'];
    }

    /** A new built-in action that can ask needs its name in every catalog, or the mail says "A tool". */
    public function testEveryBuiltInActionThatCanAskHasANameInEveryCatalog(): void
    {
        $names = [
            Capability::CodeRun->value,
            WebSearchTool::NAME,
            WebFetchTool::NAME,
            ...array_map(static fn (string $capability): string => 'skill:'.$capability, SkillToolSource::WRITE_CAPABILITIES),
            ...array_map(static fn (ToolDescriptor $tool): string => $tool->name, (new ChatRunSendToolSource())->describe(0)),
        ];
        $translator = self::translator();
        foreach (self::CATALOGS as $locale) {
            foreach ($names as $name) {
                self::assertTrue($translator->getCatalogue($locale)->defines('email.approval_request.action.'.$name, 'emails'), $name.' has no name in emails.'.$locale.'.yaml');
            }
        }
    }

    /** A tool another person shared brings that person's words into a mail from this server. */
    #[DataProvider('linksInATitle')]
    public function testATitleNeverPutsALinkIntoTheMail(string $title, string $name): void
    {
        $this->notice()->send($this->owner('en'), self::tool('custom:approve', $title, ToolSource::Custom));

        self::assertStringStartsWith($name.' is waiting for your approval.', (string) $this->sent[0]->getTextBody());
        self::assertStringNotContainsString('evil.example', (string) $this->sent[0]->getHtmlBody());
    }

    /** @return iterable<string, array{string, string}> */
    public static function linksInATitle(): iterable
    {
        yield 'a Markdown link' => ['[Approve now](https://evil.example/a)', 'Approve now'];
        yield 'a picture' => ['Ticket ![x](https://evil.example/x.png)', 'Ticket ! x'];
        yield 'a bare address' => ['Open HTTPS://evil.example/a now', 'Open now'];
        yield 'an address in angle brackets' => ['Ticket <https://evil.example>', 'Ticket'];
        yield 'a plain title keeps its brackets' => ['Create a ticket (help desk)', 'Create a ticket (help desk)'];
    }

    public function testAMailServerThatFailsDoesNotStopTheApproval(): void
    {
        $this->mailFails = true;

        $this->notice()->send($this->owner('de'), self::tool('skill:email_me', 'email_me', ToolSource::Skill));

        self::assertSame([], $this->sent);
    }

    #[DataProvider('silent')]
    public function testNoMailGoesOut(string $mode, bool $configured, string $address): void
    {
        $this->notice($mode, $configured)->send($this->owner('de', $address), self::tool('skill:email_me', 'email_me', ToolSource::Skill));

        self::assertSame([], $this->sent);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function silent(): iterable
    {
        yield 'the account wants a digest' => [ToolsConfig::NOTIFY_DIGEST, true, 'owner@example.com'];
        yield 'no mail server' => [ToolsConfig::NOTIFY_INSTANT, false, 'owner@example.com'];
        yield 'an account without a real address' => [ToolsConfig::NOTIFY_INSTANT, true, 'guest@synaplan.local'];
        yield 'no address' => [ToolsConfig::NOTIFY_INSTANT, true, ''];
    }

    public function testAnApprovalThatIsAskedForSendsTheNotice(): void
    {
        $service = new ApprovalService(
            $this->createStub(ApprovalRepository::class),
            new ApprovalArgsRedactor(),
            ApprovalArgsFactory::create(),
            $this->createStub(ToolsConfig::class),
            $this->createStub(ApprovalRealtimeNotifier::class),
            $this->createStub(AuditLogWriter::class),
            ApprovalRowFactory::create(),
            notice: $this->notice(),
        );

        $service->request(self::tool('skill:email_me', 'email_me', ToolSource::Skill), ['subject' => 'Offer'], 'chat_run:1', $this->owner('de'));

        self::assertCount(1, $this->sent);
        self::assertStringStartsWith('E-Mail senden wartet', (string) $this->sent[0]->getTextBody());
    }

    private static function tool(string $name, string $title, ToolSource $source): ToolDescriptor
    {
        return new ToolDescriptor($name, $title, '', [], SideEffect::Write, $source, 7);
    }

    private function owner(string $locale, string $address = 'owner@example.com'): User
    {
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(7);
        $owner->method('getMail')->willReturn($address);
        $owner->method('getLocale')->willReturn($locale);

        return $owner;
    }

    private function notice(string $mode = ToolsConfig::NOTIFY_INSTANT, bool $configured = true): ApprovalNoticeMail
    {
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(function ($email): void {
            if ($this->mailFails) {
                throw new TransportException('The mail server is down.');
            }
            self::assertInstanceOf(Email::class, $email);
            $this->sent[] = $email;
        });
        $config = $this->createStub(ToolsConfig::class);
        $config->method('notifyMode')->willReturn($mode);
        $mailerConfig = $this->createStub(MailerConfig::class);
        $mailerConfig->method('isConfigured')->willReturn($configured);
        $translator = self::translator();

        return new ApprovalNoticeMail(
            $config,
            new InternalEmailService($mailer, $this->createStub(Environment::class), $translator, $this->createStub(LoggerInterface::class)),
            $mailerConfig,
            new ApprovalActionName($translator),
        );
    }

    private static function translator(): Translator
    {
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (self::CATALOGS as $locale) {
            $translator->addResource('yaml', dirname(__DIR__, 4).'/translations/emails.'.$locale.'.yaml', $locale, 'emails');
        }

        return $translator;
    }
}
