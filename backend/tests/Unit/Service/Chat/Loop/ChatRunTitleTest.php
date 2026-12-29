<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Chat\ChatTitleService;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunTitle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** A run that posts its answer names a person's web chat, and nothing else. */
final class ChatRunTitleTest extends TestCase
{
    private const OWNER = 7;

    /** @var list<array{int, int}> the chat and the person of each title call */
    private array $titled = [];

    public function testAPostedAnswerNamesThePersonsWebChat(): void
    {
        $this->step($this->person())->afterAnswer($this->finished(), $this->chat());

        self::assertSame([[21, self::OWNER]], $this->titled);
    }

    public function testAChatOfAnotherChannelIsLeftAsItIs(): void
    {
        $this->step($this->person())->afterAnswer($this->finished(), $this->chat()->setSource('whatsapp'));

        self::assertSame([], $this->titled);
    }

    public function testAGuestsChatIsLeftAsItIs(): void
    {
        $guest = (new User())->setMail(GuestSessionService::PROCESSING_USER_EMAIL)->setProviderId('guest')->setUserDetails(['system' => true]);

        $this->step($guest)->afterAnswer($this->finished(), $this->chat());

        self::assertSame([], $this->titled);
    }

    public function testAnAccountThatIsGoneNamesNothing(): void
    {
        $this->step(null)->afterAnswer($this->finished(), $this->chat());

        self::assertSame([], $this->titled);
    }

    public function testAFailingTitleCallDoesNotFailTheDelivery(): void
    {
        $titles = $this->createStub(ChatTitleService::class);
        $titles->method('titleWebChatIfNeeded')->willThrowException(new \RuntimeException('model down'));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->person());

        (new ChatRunTitle($titles, $users, new NullLogger()))->afterAnswer($this->finished(), $this->chat());

        $this->addToAssertionCount(1);
    }

    private function step(?User $user): ChatRunTitle
    {
        $titles = $this->createStub(ChatTitleService::class);
        $titles->method('titleWebChatIfNeeded')->willReturnCallback(function (Chat $chat, int $userId): string {
            $this->titled[] = [(int) $chat->getId(), $userId];

            return 'A title';
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        return new ChatRunTitle($titles, $users, new NullLogger());
    }

    private function person(): User
    {
        return (new User())->setMail('person@example.com');
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::OWNER);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, 21);

        return $chat;
    }

    private function finished(): ChatRunState
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::OWNER, 21, null, 'anthropic', 'm', 'en', '', [], 1);
        $state->finish(ChatRunEnd::Finished, 'The answer.');

        return $state;
    }
}
