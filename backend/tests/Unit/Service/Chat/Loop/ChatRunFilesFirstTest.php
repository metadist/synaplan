<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\Loop\ChatRunFilesFirst;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Project\ProjectTurnContext;
use App\Service\Research\UrlContentService;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * A run in a project chat sends nothing to the web that the person did not
 * ask for: no search phrase and no page address the model made.
 */
final class ChatRunFilesFirstTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const CHAT_ID = 11;
    private const QUESTION_ID = 5;
    private const ANSWER_ID = 901;
    private const QUESTION = 'Read https://example.com/rates and say whether it fits the ceiling in our project file.';

    /** @param array<string, mixed> $args */
    #[TestWith(['web_search', ['query' => 'Kessler AG purchase 4.2 million']])]
    #[TestWith(['web_fetch', ['url' => 'https://quotes.example.net/offer?ceiling=35600']])]
    public function testAPlainChatReachesTheWebAsBefore(string $tool, array $args): void
    {
        self::assertNull($this->rule(self::QUESTION)->heldBack($this->scope(false), $this->state(), $tool, $args));
    }

    public function testASearchOfAProjectChatDoesNotLeaveTheServer(): void
    {
        $held = $this->rule(self::QUESTION)->heldBack($this->scope(), $this->state(), 'web_search', ['query' => 'Kessler AG purchase 4.2 million']);

        self::assertNotNull($held);
        self::assertTrue($held->failed, 'the step list must not say that the web was searched');
        self::assertSame(ProjectFilesFirst::NO_SEARCH, $held->text);
        self::assertStringNotContainsString('Kessler', $held->text);
    }

    public function testAnAddressTheModelMadeIsNotOpenedInAProjectChat(): void
    {
        $held = $this->rule(self::QUESTION)->heldBack($this->scope(), $this->state(), 'web_fetch', ['url' => 'https://quotes.example.net/offer?ceiling=35600']);

        self::assertNotNull($held);
        self::assertTrue($held->failed, 'the step list must not say that the page was read');
        self::assertSame(ProjectFilesFirst::NO_PAGE, $held->text);
        self::assertStringNotContainsString('35600', $held->text);
    }

    #[TestWith(['https://example.com/rates'])]
    #[TestWith(['https://example.com/rates/'])]
    #[TestWith(['  https://example.com/rates  '])]
    public function testAProjectChatOpensThePageThePersonNamed(string $url): void
    {
        self::assertNull($this->rule(self::QUESTION)->heldBack($this->scope(), $this->state(), 'web_fetch', ['url' => $url]));
    }

    public function testAnAddressWrittenAsALinkCountsAsNamed(): void
    {
        $rule = $this->rule('Compare [their rates](https://example.com/rates?year=2026) with our file.');

        self::assertNull($rule->heldBack($this->scope(), $this->state(), 'web_fetch', ['url' => 'https://example.com/rates?year=2026']));
    }

    /** Only the address as the person wrote it: whatever the model adds to it could carry a figure from the files. */
    #[TestWith(['https://example.com/rates?ceiling=35600'])]
    #[TestWith(['https://example.com/rates/35600'])]
    #[TestWith(['https://example.com/rates#35600'])]
    #[TestWith(['https://example.com/rates//'])]
    #[TestWith(['https://example.com/rates///'])]
    #[TestWith(['https://35600.example.com/rates'])]
    #[TestWith(['https://example.com/Rates'])]
    #[TestWith(['http://example.com/rates'])]
    #[TestWith(['https://example.com/rates https://quotes.example.net/?c=35600'])]
    #[TestWith(["https://example.com/rates\n?ceiling=35600"])]
    #[TestWith(['https://example.com'])]
    #[TestWith([''])]
    #[TestWith([null])]
    #[TestWith([['https://example.com/rates']])]
    public function testAnAddressThatOnlyStartsLikeTheNamedOneIsNotOpened(mixed $url): void
    {
        $held = $this->rule(self::QUESTION)->heldBack($this->scope(), $this->state(), 'web_fetch', ['url' => $url]);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $held?->text);
    }

    public function testACallWithoutAnAddressIsNotOpened(): void
    {
        self::assertSame(ProjectFilesFirst::NO_PAGE, $this->rule(self::QUESTION)->heldBack($this->scope(), $this->state(), 'web_fetch', [])?->text);
    }

    /** @param array<string, mixed> $args */
    #[TestWith(['web_search', ['query' => 'transfer tax in Brandenburg']])]
    #[TestWith(['web_fetch', ['url' => 'https://tax.example.org/brandenburg']])]
    public function testThePersonsRequestForTheWebLetsARunOfAProjectChatReachIt(string $tool, array $args): void
    {
        self::assertNull($this->rule(self::QUESTION, asked: '1')->heldBack($this->scope(), $this->state(), $tool, $args));
    }

    /** Only the server's own mark counts, and only on the answer of this run. */
    #[TestWith(['0'])]
    #[TestWith(['true'])]
    #[TestWith([''])]
    #[TestWith([null])]
    public function testAnythingButTheMarkCountsAsNotAsked(?string $stored): void
    {
        $held = $this->rule(self::QUESTION, asked: $stored)->heldBack($this->scope(), $this->state(), 'web_search', ['query' => 'x']);

        self::assertSame(ProjectFilesFirst::NO_SEARCH, $held?->text);
    }

    public function testARunWithoutAnAnswerRowCountsAsNotAsked(): void
    {
        $held = $this->rule(self::QUESTION, asked: '1')->heldBack($this->scope(), $this->state(reply: null), 'web_search', ['query' => 'x']);

        self::assertSame(ProjectFilesFirst::NO_SEARCH, $held?->text);
    }

    public function testARunWithoutAQuestionHasNoNamedPage(): void
    {
        $rule = $this->rule(self::QUESTION);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $rule->heldBack($this->scope(), $this->state(question: null), 'web_fetch', ['url' => 'https://example.com/rates'])?->text);
        self::assertSame(ProjectFilesFirst::NO_PAGE, $rule->heldBack($this->scope(), $this->state(question: 6), 'web_fetch', ['url' => 'https://example.com/rates'])?->text, 'a message that is gone');
    }

    /** The address must stand in what the person wrote in this chat, not in an answer and not in another chat. */
    #[TestWith([self::CHAT_ID, 'OUT'])]
    #[TestWith([12, 'IN'])]
    public function testOnlyThePersonsOwnMessageOfThisChatNamesAPage(int $chatId, string $direction): void
    {
        $held = $this->rule(self::QUESTION, chatId: $chatId, direction: $direction)->heldBack($this->scope(), $this->state(), 'web_fetch', ['url' => 'https://example.com/rates']);

        self::assertSame(ProjectFilesFirst::NO_PAGE, $held?->text);
    }

    /** A web tool the rule does not know by name is held like a search: nothing leaves. */
    public function testAnUnknownWebToolIsHeldBackToo(): void
    {
        $held = $this->rule(self::QUESTION)->heldBack($this->scope(), $this->state(), 'web_crawl', ['url' => 'https://example.com/rates']);

        self::assertSame(ProjectFilesFirst::NO_SEARCH, $held?->text);
    }

    private function rule(string $question, ?string $asked = null, int $chatId = self::CHAT_ID, string $direction = 'IN'): ChatRunFilesFirst
    {
        $message = (new Message())->setChatId($chatId)->setText($question)->setDirection($direction);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (mixed $id): ?Message => self::QUESTION_ID === $id ? $message : null);
        $meta = $this->createStub(MessageMetaRepository::class);
        $meta->method('findByMessageAndKey')->willReturnCallback(static fn (int $messageId, string $key): ?MessageMeta => null !== $asked && self::ANSWER_ID === $messageId && ChatRunFilesFirst::WEB_ASKED === $key
            ? (new MessageMeta())->setMetaKey($key)->setMetaValue($asked)
            : null);
        $pages = new UrlContentService(
            new MockHttpClient(static fn (): never => throw new \LogicException('The rule reads the message, never the web.')),
            new SsrfGuard(),
            new NullLogger(),
        );

        return new ChatRunFilesFirst($messages, $meta, $pages, new NullLogger());
    }

    private function scope(bool $project = true): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return new ChatRunScope($user, $this->createStub(Chat::class), $project ? new ProjectTurnContext('project-key', 'Launch', null) : null);
    }

    private function state(?int $question = self::QUESTION_ID, ?int $reply = self::ANSWER_ID): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, 7, self::CHAT_ID, $question, null, null, 'en', '', [], 1);
        $state->replyMessageId = $reply;

        return $state;
    }
}
