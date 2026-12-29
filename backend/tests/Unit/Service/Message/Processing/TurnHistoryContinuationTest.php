<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\AI\Service\AiFacade;
use App\Entity\Message;
use App\Repository\ChatSummaryRepository;
use App\Repository\ConfigRepository;
use App\Repository\MessageRepository;
use App\Service\Message\ConversationSummaryConfigService;
use App\Service\Message\ConversationSummaryService;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\ModelConfigService;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * "Continue response" goes on from the end of the answer, so the model has to
 * read the whole answer, however long it has grown. Providers drop an
 * assistant turn that opens the conversation: its question comes with it.
 */
final class TurnHistoryContinuationTest extends TestCase
{
    private const CONTINUATION = [TurnHistoryLoader::IS_CONTINUATION => true];

    /** @return iterable<string, array{int}> */
    public static function answerLengths(): iterable
    {
        yield 'past the verbatim part next to a summary' => [9_000];
        yield 'past the history window' => [16_000];
        yield 'past what a chat loads at all' => [250_000];
    }

    #[DataProvider('answerLengths')]
    public function testTheAnswerKeepsItsQuestion(int $length): void
    {
        self::assertSame([12, 13], $this->idsFor($length, self::CONTINUATION));
    }

    public function testAnotherTurnKeepsTheCaps(): void
    {
        self::assertSame([13], $this->idsFor(16_000, []));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<int|null>
     */
    private function idsFor(int $length, array $options): array
    {
        $rows = [
            $this->row(10, 'IN', str_repeat('Q', 900)),
            $this->row(11, 'OUT', str_repeat('R', 7_900)),
            $this->row(12, 'IN', 'Write a long essay.'),
            $this->row(13, 'OUT', str_repeat('A', $length)),
        ];
        $repository = $this->createStub(MessageRepository::class);
        $repository->method('findChatHistory')->willReturnCallback(
            static fn (int $user, int $chat, int $messages, int $chars): array => $length > $chars ? [$rows[3]] : $rows,
        );
        $repository->method('countByChatId')->willReturn(\count($rows));
        $repository->method('findAllByChatId')->willReturn($rows);
        $loader = new TurnHistoryLoader($repository, $this->summaries($repository), new NullLogger(), ChatOfOnePerson::shared());
        $current = $this->row(14, 'IN', 'Continue your previous response.');

        [, $history] = $loader->applyRollingSummary($current, ['intent' => 'chat'], $options, $loader->load($current, $options));

        return array_map(static fn (Message $m): ?int => $m->getId(), $history);
    }

    private function summaries(MessageRepository $repository): ConversationSummaryService
    {
        return new ConversationSummaryService(
            $this->createStub(AiFacade::class),
            $this->createStub(ModelConfigService::class),
            new ConversationSummaryConfigService($this->createStub(ConfigRepository::class)),
            $repository,
            $this->createStub(ChatSummaryRepository::class),
            new ArrayAdapter(),
            new NullLogger(),
        );
    }

    private function row(int $id, string $direction, string $text): Message
    {
        $message = (new Message())->setUserId(7)->setChatId(3)->setDirection($direction)->setText($text);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }
}
