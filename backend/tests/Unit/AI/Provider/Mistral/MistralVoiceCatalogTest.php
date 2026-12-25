<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Mistral;

use App\AI\Provider\Mistral\MistralVoiceCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Mistral serves its voices under `items`, in pages of at most 100 (#4144).
 * The entries below have the fields of the live answer of 2026-12-25.
 */
final class MistralVoiceCatalogTest extends TestCase
{
    private const KEY = 'test-key';
    private const MODEL = 'voxtral-mini-tts-3-0';
    private const NEWER_MODEL = 'voxtral-mini-tts-3-1';

    /** @var list<array<string, string>> the queries the catalog sent */
    private array $queries = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $warnings = [];

    public function testTheVoicesAreReadFromItems(): void
    {
        $voices = $this->catalog([$this->page(self::voices(), total: 6)])->voices(self::KEY);

        self::assertNotNull($voices);
        self::assertSame(['voice_3150', 'voice_3158', 'voice_481', 'fr_marie_neutral', 'voice_9001', 'voice_447'], array_column($voices, 'slug'));
        self::assertSame([['limit' => '100']], $this->queries, 'the largest page the API serves, and no offset on the first one');
        self::assertSame([], $this->warnings);
    }

    public function testEveryPageIsRead(): void
    {
        $first = array_map(static fn (int $n): array => self::voice('voice_'.$n, ['en_us']), range(1, 100));
        $second = array_map(static fn (int $n): array => self::voice('voice_'.$n, ['de']), range(101, 130));

        $voices = $this->catalog([$this->page($first, total: 130), $this->page($second, total: 130)])->voices(self::KEY);

        self::assertNotNull($voices);
        self::assertCount(130, $voices);
        self::assertSame('voice_130', $voices[129]['slug']);
        self::assertSame([['limit' => '100'], ['limit' => '100', 'offset' => '100']], $this->queries);
    }

    public function testAListThatNeverReachesItsTotalEndsAtAnEmptyPage(): void
    {
        $voices = $this->catalog([$this->page(self::voices(), total: 500), $this->page([], total: 500)])->voices(self::KEY);

        self::assertNotNull($voices);
        self::assertCount(6, $voices);
        self::assertCount(2, $this->queries);
    }

    public function testAListThatWasReadIsNotAskedForAgain(): void
    {
        $catalog = $this->catalog([$this->page(self::voices(), total: 6)]);

        $catalog->voices(self::KEY);
        $catalog->voices(self::KEY);
        $catalog->defaultFor('de', self::MODEL, self::KEY);

        self::assertCount(1, $this->queries);
    }

    /**
     * The key can change while a worker lives. Another key is another
     * account: its list is read, and the voices of the first one, cloned
     * ones included, are not handed to it.
     */
    public function testAListIsKeptForTheKeyItWasReadWith(): void
    {
        $asked = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$asked): MockResponse {
            $other = \in_array('Authorization: Bearer other-test-key', $options['headers'], true);
            $asked[] = $other ? 'other' : 'first';

            return $other
                ? $this->page([self::voice('voice_7001', ['de'])], total: 1)
                : $this->page(self::voices(), total: 6);
        });
        $catalog = new MistralVoiceCatalog($client, $this->logger());

        self::assertCount(6, $catalog->voices(self::KEY) ?? []);
        self::assertSame(['voice_7001'], array_column($catalog->voices('other-test-key') ?? [], 'slug'));
        self::assertSame('voice_7001', $catalog->defaultFor('de', self::MODEL, 'other-test-key'));
        self::assertSame(['first', 'other'], $asked, 'the second key is asked once, then its list is kept');

        self::assertSame('voice_481', $catalog->defaultFor('de', self::MODEL, self::KEY));
        self::assertSame(['first', 'other', 'first'], $asked, 'back on the first key its list is read again');
    }

    /** The page size Synaplan asked for until now was answered like this. */
    public function testARefusedListIsLoggedAndAskedForAgain(): void
    {
        $catalog = $this->catalog([
            new MockResponse('{"detail":[{"msg":"Input should be less than or equal to 100"}]}', ['http_code' => 422]),
            $this->page(self::voices(), total: 6),
        ]);

        self::assertNull($catalog->voices(self::KEY));
        self::assertSame([['Mistral: the voice list was refused', ['status' => 422, 'read_so_far' => 0]]], $this->warnings);

        $voices = $catalog->voices(self::KEY);
        self::assertNotNull($voices, 'a failed call is not kept as an empty list');
        self::assertCount(6, $voices);
    }

    public function testAListThatCannotBeReachedIsLoggedWithoutTheKey(): void
    {
        $catalog = new MistralVoiceCatalog(new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Could not resolve host');
        }), $this->logger());

        self::assertNull($catalog->voices(self::KEY));
        self::assertNull($catalog->defaultFor('de', self::MODEL, self::KEY));
        self::assertCount(2, $this->warnings);
        self::assertSame('Mistral: the voice list could not be read', $this->warnings[0][0]);
        self::assertStringNotContainsString(self::KEY, (string) json_encode($this->warnings));
    }

    public function testAPageThatFailsLaterLeavesNoHalfList(): void
    {
        $first = array_map(static fn (int $n): array => self::voice('voice_'.$n, ['en_us']), range(1, 100));
        $catalog = $this->catalog([$this->page($first, total: 130), new MockResponse('busy', ['http_code' => 503])]);

        self::assertNull($catalog->voices(self::KEY));
        self::assertSame([['Mistral: the voice list was refused', ['status' => 503, 'read_so_far' => 100]]], $this->warnings);
    }

    public function testOlderShapesOfTheAnswerAreStillRead(): void
    {
        $underVoices = $this->catalog([new MockResponse((string) json_encode(['voices' => [self::voice('aria', ['en_us'])]]))])->voices(self::KEY);
        $aList = $this->catalog([new MockResponse((string) json_encode([self::voice('leo', ['de']), 'not a voice']))])->voices(self::KEY);

        self::assertSame(['aria'], array_column($underVoices ?? [], 'slug'));
        self::assertSame(['leo'], array_column($aList ?? [], 'slug'));
    }

    public function testAGermanTextGetsAGermanVoiceThatWorksWithTheModel(): void
    {
        // The first German voice of the list works with the newer model only.
        self::assertSame('voice_481', $this->catalog([$this->page(self::voices(), total: 6)])->defaultFor('de', self::MODEL, self::KEY));
        self::assertSame('voice_3158', $this->catalog([$this->page(self::voices(), total: 6)])->defaultFor('de', self::NEWER_MODEL, self::KEY));
    }

    public function testTheLanguageIsMatchedOnItsFirstTwoLetters(): void
    {
        $catalog = $this->catalog([$this->page(self::voices(), total: 6)]);

        self::assertSame('voice_3150', $catalog->defaultFor('en', self::MODEL, self::KEY), 'en matches en_us');
        self::assertSame('voice_481', $catalog->defaultFor('de-AT', self::MODEL, self::KEY));
        self::assertSame('fr_marie_neutral', $catalog->defaultFor('FR', self::MODEL, self::KEY), 'a voice that names no models works with any');
    }

    public function testALanguageNoVoiceSpeaksGetsTheFirstVoiceThatWorksWithTheModel(): void
    {
        $catalog = $this->catalog([$this->page(self::voices(), total: 6)]);

        self::assertSame('voice_3150', $catalog->defaultFor('sv', self::MODEL, self::KEY));
        self::assertSame('voice_3150', $catalog->defaultFor(null, self::MODEL, self::KEY));
    }

    public function testAClonedVoiceIsListedAndNeverTheDefault(): void
    {
        $cloned = ['type' => 'custom'] + self::voice('voice_9001', ['sv']);
        $catalog = $this->catalog([$this->page([$cloned, self::voice('voice_447', ['en_us'])], total: 2)]);

        self::assertSame(['voice_9001', 'voice_447'], array_column($catalog->voices(self::KEY) ?? [], 'slug'));
        self::assertSame('voice_447', $catalog->defaultFor('sv', self::MODEL, self::KEY));
    }

    public function testNoDefaultWhenNoVoiceWorksWithTheModel(): void
    {
        $onlyNewer = self::voice('voice_3158', ['de'], [self::NEWER_MODEL]);

        self::assertNull($this->catalog([$this->page([$onlyNewer], total: 1)])->defaultFor('de', self::MODEL, self::KEY));
        self::assertNull($this->catalog([$this->page([], total: 0)])->defaultFor('de', self::MODEL, self::KEY));
    }

    /**
     * @param list<string>|null $models
     *
     * @return array<string, mixed>
     */
    private static function voice(string $slug, array $languages, ?array $models = [self::MODEL, self::NEWER_MODEL]): array
    {
        return [
            'id' => 'id-of-'.$slug,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'languages' => $languages,
            'locales' => null,
            'gender' => 'female',
            'type' => 'preset',
            'compatible_tts_models' => $models,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function voices(): array
    {
        return [
            self::voice('voice_3150', ['en_us']),
            self::voice('voice_3158', ['de'], [self::NEWER_MODEL]),
            self::voice('voice_481', ['de']),
            self::voice('fr_marie_neutral', ['fr_fr'], null),
            ['type' => 'custom'] + self::voice('voice_9001', ['de']),
            self::voice('voice_447', ['en_GB', 'en_gb']),
        ];
    }

    /** @param list<array<string, mixed>> $items */
    private function page(array $items, int $total): MockResponse
    {
        return new MockResponse((string) json_encode([
            'items' => $items,
            'total' => $total,
            'page' => 1,
            'page_size' => MistralVoiceCatalog::PAGE_SIZE,
            'total_pages' => (int) ceil($total / MistralVoiceCatalog::PAGE_SIZE),
        ]), ['response_headers' => ['content-type' => 'application/json']]);
    }

    /** @param list<MockResponse> $responses */
    private function catalog(array $responses): MistralVoiceCatalog
    {
        $this->queries = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            self::assertSame('GET', $method);
            self::assertStringStartsWith(MistralVoiceCatalog::ENDPOINT, $url);
            self::assertContains('Authorization: Bearer '.self::KEY, $options['headers']);
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $this->queries[] = $query;
            $next = array_shift($responses);
            self::assertNotNull($next, 'one request more than the test serves');

            return $next;
        });

        return new MistralVoiceCatalog($client, $this->logger());
    }

    private function logger(): AbstractLogger
    {
        $this->warnings = [];

        return new class($this->warnings) extends AbstractLogger {
            /** @param list<array{0: string, 1: array<string, mixed>}> $warnings */
            public function __construct(private array &$warnings)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ('warning' === $level) {
                    $this->warnings[] = [(string) $message, $context];
                }
            }
        };
    }
}
