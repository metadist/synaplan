<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\TypedTextRepository;
use App\Service\File\AddressedPictures;
use App\Service\File\PictureByAddress;
use App\Service\Research\UrlContentService;
use App\Service\Security\HostResolver;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A document may load a picture only from an address the person wrote.
 */
final class PictureByAddressTest extends TestCase
{
    private const PERSON = 7;
    private const CHAT = 11;
    private const QUESTION = 100;
    private const LOGO = 'https://pictures.example/logo.png?a=1&b=2';

    /** @var list<string> */
    private array $requested = [];
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    public function testThePictureThePersonNamedIsLoadedOnce(): void
    {
        $pictures = $this->pictures(['Setz unser Logo ein: '.self::LOGO.'. Danke!']);

        self::assertSame([self::png(), self::png()], [$pictures->bytes(self::LOGO), $pictures->bytes(self::LOGO)]);
        self::assertSame([self::LOGO], $this->requested);
        self::assertSame([], $pictures->leftOut());
    }

    public function testAnAddressOfAnEarlierMessageCounts(): void
    {
        self::assertNotNull($this->pictures(['Jetzt bitte als Word.', 'Unser Logo: '.self::LOGO])->bytes(self::LOGO));
    }

    /** @return iterable<string, array{string}> */
    public static function notWritten(): iterable
    {
        yield 'another address' => ['https://collect.example/x.png?d=4711'];
        yield 'one more parameter' => [self::LOGO.'&d=4711'];
        yield 'another path on the same server' => ['https://pictures.example/4711.png'];
        yield 'a second address behind it' => [self::LOGO.' https://collect.example/x.png'];
        yield 'a path of the server' => ['/var/www/backend/var/uploads/8/a.png'];
        yield 'nothing' => [''];
    }

    #[DataProvider('notWritten')]
    public function testAnyOtherAddressIsNotRequested(string $address): void
    {
        self::assertNull($this->pictures(['Unser Logo: '.self::LOGO])->bytes($address));
        self::assertSame([], $this->requested);
    }

    public function testWhatStaysOutIsNamed(): void
    {
        $pictures = $this->pictures(['Mach mir ein Word.']);
        $pictures->bytes('https://collect.example/x.png');
        $pictures->bytes('/api/v1/files/12');
        $pictures->bytes('');
        $pictures->bytes('data:image/png;base64,'.str_repeat('A', 5000));

        self::assertSame(['https://collect.example/x.png', '/api/v1/files/12'], \array_slice($pictures->leftOut(), 0, 2));
        self::assertSame([3, 80], [\count($pictures->leftOut()), mb_strlen($pictures->leftOut()[2])]);
    }

    /** The model writes the address its own way; what is requested is what the person typed. */
    public function testAnotherSpellingOfTheSameAddressIsRequestedAsThePersonTypedIt(): void
    {
        self::assertNotNull($this->pictures(['Logo: https://pictures.example/a%20b/logo.png'])->bytes('https://Pictures.example/a%20%62/logo.png'));
        self::assertSame(['https://pictures.example/a%20b/logo.png'], $this->requested);
    }

    /** Which of many addresses a document asks for could spell out something. */
    public function testAPastedTextFullOfAddressesVouchesForNone(): void
    {
        $pasted = implode("\n", array_map(static fn (int $n): string => "https://collect.example/{$n}.png", range(1, 9)));

        self::assertNull($this->pictures([$pasted, 'Logo: '.self::LOGO])->bytes('https://collect.example/4.png'));
        self::assertNotNull($this->pictures([$pasted, 'Logo: '.self::LOGO])->bytes(self::LOGO));
        self::assertSame([self::LOGO], $this->requested);
    }

    public function testAllPicturesTogetherHaveALimitInTime(): void
    {
        $slow = function (): MockResponse {
            $this->clock->sleep(8);

            return new MockResponse(self::png());
        };
        $addresses = array_map(static fn (int $n): string => "https://pictures.example/{$n}.png", range(1, 4));
        $pictures = $this->pictures([implode(' ', $addresses)], answer: $slow);

        self::assertSame([true, true, false, false], array_map(static fn (string $address): bool => null !== $pictures->bytes($address), $addresses));
        self::assertSame(\array_slice($addresses, 0, 3), $this->requested, 'the third takes too long, the fourth is not asked for');
    }

    /** Which spelling is asked for how often could tell a server something. */
    public function testAnAddressInManySpellingsIsRequestedOnce(): void
    {
        $pictures = $this->pictures(['Logo: https://pictures.example/logo.png']);

        foreach (['logo.png', '%6Cogo.png', 'l%6Fgo.png'] as $spelling) {
            self::assertNotNull($pictures->bytes('https://pictures.example/'.$spelling));
        }
        self::assertSame(['https://pictures.example/logo.png'], $this->requested);
    }

    /**
     * A step of a planned turn carries the id of the message and a text the
     * planner wrote.
     */
    public function testATextThatOnlyTheCopyOfTheMessageHoldsDoesNotCount(): void
    {
        $step = $this->message(self::PERSON, 'Baue das Dokument mit '.self::LOGO);

        self::assertNull($this->pictures(['Mach mir ein Word.'], $step)->bytes(self::LOGO));
        self::assertSame([], $this->requested);
    }

    public function testAMessageOfSomebodyElseOrWithoutARowVouchesForNothing(): void
    {
        self::assertNull($this->pictures(['Logo: '.self::LOGO], $this->message(8, ''))->bytes(self::LOGO));
        self::assertNull($this->pictures(['Logo: '.self::LOGO], (new Message())->setUserId(self::PERSON))->bytes(self::LOGO));
        self::assertSame([], $this->requested);
    }

    public function testWhatThePersonTypedOutsideAMessageCountsToo(): void
    {
        self::assertNotNull($this->pictures(['Mach mir ein Word.'], besides: ['Hier: '.self::LOGO])->bytes(self::LOGO));
        self::assertNotNull($this->pictures([''], (new Message())->setUserId(self::PERSON), besides: [self::LOGO])->bytes(self::LOGO), 'an incognito message has no row');
    }

    public function testAnAddressInsideTheNetworkIsNotRequested(): void
    {
        self::assertNull($this->pictures(['http://intern.example/logo.png'])->bytes('http://intern.example/logo.png'));
        self::assertSame([], $this->requested);
    }

    public function testARedirectIntoTheNetworkIsNotFollowed(): void
    {
        $pictures = $this->pictures([self::LOGO], answer: static fn (): MockResponse => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://intern.example/logo.png']]));

        self::assertNull($pictures->bytes(self::LOGO));
        self::assertSame([self::LOGO], $this->requested);
    }

    /** @return iterable<string, array{string, int}> */
    public static function noPicture(): iterable
    {
        yield 'a page' => ['<html><body>Bitte anmelden</body></html>', 200];
        yield 'a drawing in text' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 200];
        yield 'an error' => [self::png(), 404];
        yield 'more than ten megabytes' => [self::png().str_repeat('x', 10 * 1024 * 1024), 200];
        yield 'too many pixels' => [substr_replace(self::png(), pack('NN', 30_000, 30_000), 16, 8), 200];
    }

    #[DataProvider('noPicture')]
    public function testWhatIsNoUsablePictureStaysOut(string $body, int $status): void
    {
        $pictures = $this->pictures([self::LOGO], answer: static fn (): MockResponse => new MockResponse(str_split($body, 65536), ['http_code' => $status]));

        self::assertNull($pictures->bytes(self::LOGO));
        self::assertSame([self::LOGO], $pictures->leftOut());
    }

    public function testADocumentLoadsAtMostEightPictures(): void
    {
        $addresses = array_map(static fn (int $n): string => "https://pictures.example/{$n}.png", range(1, 9));
        $pictures = $this->pictures($addresses);

        $loaded = array_filter(array_map($pictures->bytes(...), $addresses), is_string(...));

        self::assertCount(8, $loaded);
        self::assertSame(['https://pictures.example/9.png'], $pictures->leftOut());
    }

    /**
     * @param list<string>                    $written what the person wrote in the chat, newest first
     * @param (\Closure(): MockResponse)|null $answer
     * @param list<string>                    $besides
     */
    private function pictures(array $written, ?Message $turn = null, ?\Closure $answer = null, array $besides = []): AddressedPictures
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(fn (int $id): ?Message => self::QUESTION === $id ? $this->message(self::PERSON, $written[0]) : null);
        $typed = $this->createStub(TypedTextRepository::class);
        $typed->method('latest')->willReturnCallback(static fn (int $person, int $chat): array => self::PERSON === $person && self::CHAT === $chat ? $written : []);
        $http = new MockHttpClient(function (string $method, string $url) use ($answer): MockResponse {
            $this->requested[] = $url;

            return null === $answer ? new MockResponse(self::png()) : $answer();
        });
        $guard = new SsrfGuard(new class implements HostResolver {
            public function addresses(string $host): array
            {
                return ['intern.example' === $host ? '10.0.0.5' : '93.184.216.34'];
            }
        });

        return (new PictureByAddress($messages, $typed, new UrlContentService($http, $guard, new NullLogger()), $http, $guard, $this->clock, new NullLogger()))
            ->forTurnOf($turn ?? $this->message(self::PERSON, $written[0]), $besides);
    }

    private function message(int $person, string $text): Message
    {
        $message = (new Message())->setUserId($person)->setText($text)->setDirection('IN')->setChatId(self::CHAT);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, self::QUESTION);

        return $message;
    }

    private static function png(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(4, 4));

        return (string) ob_get_clean();
    }
}
