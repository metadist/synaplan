<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\AI\Messages\ApiSessionClient;
use App\AI\Service\AiFacade;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Api\OpenAiImageGenerationRequest;
use App\Service\Api\OpenAiImageGenerationService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\RecordedUsage;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenAiImageGenerationServiceTest extends TestCase
{
    use OpenAiGatewayDoubles;

    /** A PNG that is 3 pixels wide and 2 high. */
    private const PNG_3X2 = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgwAQAABQAAWX1h1kAAAAASUVORK5CYII=';

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $recorded = [];
    private int $limitChecks = 0;
    /** @var array<string, mixed> The options of the last provider call */
    private array $options = [];

    /**
     * @param list<array<string, mixed>> $images
     */
    private function service(array $images, ?MockHttpClient $http = null): OpenAiImageGenerationService
    {
        $model = (new Model())->setService('Test')->setName('img')->setTag('text2pic')->setProviderId('img-1')->setActive(1);

        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTagAndIdentity')->willReturn($model);

        $facade = $this->createStub(AiFacade::class);
        $facade->method('generateImage')->willReturnCallback(function (string $prompt, ?int $userId, array $options) use ($images): array {
            $this->options = $options;

            return ['images' => $images, 'provider' => 'test', 'model' => 'img-1', 'image_count' => \count($images)];
        });

        $rateLimit = $this->createStub(RateLimitService::class);
        $rateLimit->method('checkLimit')->willReturnCallback(function (): array {
            ++$this->limitChecks;

            return ['allowed' => true];
        });
        $rateLimit->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimit->method('recordUsage')->willReturnCallback(function (User $user, string $action, array $metadata): RecordedUsage {
            $this->recorded[] = [$action, $metadata];

            return new RecordedUsage('0', '0', 0, 0, 0, true);
        });

        return new OpenAiImageGenerationService(
            $facade,
            $this->gatewayModels($models, $this->createStub(ModelConfigService::class)),
            $rateLimit,
            $http ?? new MockHttpClient(static fn () => throw new \LogicException('no HTTP expected')),
            new NullLogger(),
        );
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(3);

        return $user;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): OpenAiImageGenerationRequest
    {
        return OpenAiImageGenerationRequest::fromBody($body + ['model' => 'img-1', 'prompt' => 'a cat']);
    }

    public function testDataUrlBecomesB64WithoutAFetch(): void
    {
        $result = $this->service([['url' => 'data:image/png;base64,QUJD', 'revised_prompt' => 'a cute cat']])
            ->create($this->user(), $this->request(['response_format' => 'b64_json']), false);

        self::assertSame([['b64_json' => 'QUJD', 'revised_prompt' => 'a cute cat']], $result['data']);
        self::assertSame('IMAGES', $this->recorded[0][0]);
        self::assertSame(1.0, $this->recorded[0][1]['media_usage']['images']);
        self::assertSame('1024x1024', $this->recorded[0][1]['media_usage']['size']);
    }

    public function testAPictureForTheOfficeEditorIsCountedAsOne(): void
    {
        $service = $this->service([['url' => 'data:image/png;base64,QUJD']]);
        $service->create($this->user(), $this->request([]), false);
        $service->create($this->user(), $this->request([]), false, ApiSessionClient::COLLABORA);

        self::assertSame(['OPENAI_API', 'COLLABORA'], array_column(array_column($this->recorded, 1), 'source'));
    }

    public function testHttpsUrlIsFetchedForB64(): void
    {
        $http = new MockHttpClient(new MockResponse('PNGBYTES', ['http_code' => 200]));

        $result = $this->service([['url' => 'https://cdn.example/img.png']], $http)
            ->create($this->user(), $this->request(['response_format' => 'b64_json']), false);

        self::assertSame(base64_encode('PNGBYTES'), $result['data'][0]['b64_json']);
    }

    public function testPlainHttpUrlIsNeverFetchedButTheImageIsStillMetered(): void
    {
        try {
            $this->service([['url' => 'http://169.254.169.254/latest']])
                ->create($this->user(), $this->request(['response_format' => 'b64_json']), false);
            self::fail('Expected OpenAiGatewayException');
        } catch (OpenAiGatewayException $e) {
            self::assertSame('upstream_error', $e->errorCode);
            self::assertSame(502, $e->httpStatus);
        }

        self::assertCount(1, $this->recorded);
    }

    public function testBytesOnlyProviderAnswersWithADataUrl(): void
    {
        $result = $this->service([['b64_json' => 'QUJD']])->create($this->user(), $this->request([]), false);

        self::assertSame([['url' => 'data:image/png;base64,QUJD']], $result['data']);
    }

    public function testNoImagesIsAnUpstreamErrorAndNothingIsMetered(): void
    {
        try {
            $this->service([])->create($this->user(), $this->request([]), false);
            self::fail('Expected OpenAiGatewayException');
        } catch (OpenAiGatewayException $e) {
            self::assertSame('upstream_error', $e->errorCode);
        }

        self::assertSame([], $this->recorded);
    }

    public function testGatedRequestSkipsOnlyTheHourlyCap(): void
    {
        $this->service([['url' => 'https://cdn.example/a.png']])->create($this->user(), $this->request([]), true);
        self::assertSame(0, $this->limitChecks);

        $this->service([['url' => 'https://cdn.example/a.png']])->create($this->user(), $this->request([]), false);
        self::assertSame(1, $this->limitChecks);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function bodiesWhoseSizeTheModelDidNotRender(): iterable
    {
        yield 'a size larger than the model renders' => [['size' => '2048x2048']];
        yield 'auto, where the model picks the shape' => [['size' => 'auto']];
        yield 'no size' => [[]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('bodiesWhoseSizeTheModelDidNotRender')]
    public function testAnImageWhoseBytesCameBackIsBilledByTheSizeItWasRendered(array $body): void
    {
        $this->service([['b64_json' => self::PNG_3X2], ['b64_json' => self::PNG_3X2]])->create($this->user(), $this->request($body + ['n' => 2]), false);

        self::assertSame('3x2', $this->recorded[0][1]['media_usage']['size']);
        self::assertSame(2.0, $this->recorded[0][1]['media_usage']['images']);
    }

    public function testADataUrlIsMeasuredToo(): void
    {
        $this->service([['url' => 'data:image/png;base64,'.self::PNG_3X2]])->create($this->user(), $this->request(['size' => '1024x1536']), false);

        self::assertSame('3x2', $this->recorded[0][1]['media_usage']['size']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, ?string}>
     */
    public static function requestedSizes(): iterable
    {
        yield 'none is the square default and no request for a shape' => [[], '1024x1024', null];
        yield 'a size goes on with its ratio' => [['size' => '1024x1536'], '1024x1536', '2:3'];
        yield 'an odd size keeps its ratio' => [['size' => '2528x3264'], '2528x3264', '79:102'];
        yield 'auto stays auto' => [['size' => 'auto'], 'auto', null];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('requestedSizes')]
    public function testTheSizeOfTheRequestReachesTheProviderInTheFormEveryProviderReads(array $body, string $size, ?string $ratio): void
    {
        $this->service([['url' => 'data:image/png;base64,QUJD']])->create($this->user(), $this->request($body), false);

        self::assertSame($size, $this->options['size']);
        self::assertSame($ratio, $this->options['aspect_ratio'] ?? null);
        self::assertSame('auto' === $size ? '1024x1024' : $size, $this->recorded[0][1]['media_usage']['size']);
    }
}
