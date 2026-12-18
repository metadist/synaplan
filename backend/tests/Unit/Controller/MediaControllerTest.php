<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\AI\Exception\ProviderException;
use App\Controller\MediaController;
use App\Entity\User;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\Media\MediaGenerationServiceInterface;
use App\Service\Media\WebMediaAnswer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

class MediaControllerTest extends TestCase
{
    private MediaGenerationServiceInterface&MockObject $mediaService;
    private MediaController $controller;

    protected function setUp(): void
    {
        $this->mediaService = $this->createMock(MediaGenerationServiceInterface::class);
        $this->controller = new MediaController($this->mediaService, new WebMediaAnswer($this->mediaService), new NullLogger());

        $container = new Container();
        $container->set('serializer', new class {
            public function serialize(mixed $data, string $format): string
            {
                return json_encode($data, JSON_THROW_ON_ERROR);
            }
        });
        $this->controller->setContainer($container);
    }

    private function createUser(): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        return $user;
    }

    private function makeRequest(array $body): Request
    {
        return Request::create('/api/v1/media/generate', 'POST', content: json_encode($body));
    }

    public function testUnauthenticatedReturns401(): void
    {
        $request = $this->makeRequest(['prompt' => 'test', 'type' => 'image']);
        $response = $this->controller->generate($request, null);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Not authenticated', $response->getContent());
    }

    public function testInvalidArgumentReturns400(): void
    {
        $this->mediaService->method('generate')
            ->willThrowException(new \InvalidArgumentException('Prompt is required'));

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => '', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(400, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame('Prompt is required', $data['error']);
    }

    public function testRateLimitReturns429(): void
    {
        $this->mediaService->method('generate')
            ->willThrowException(new RateLimitExceededException('IMAGES', 10, 10));

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => 'sunset', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(429, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertStringContainsString('Rate limit exceeded', $data['error']);
    }

    public function testNoModelReturns422(): void
    {
        $this->mediaService->method('generate')
            ->willThrowException(new NoModelAvailableException('No model available for image generation'));

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => 'sunset', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(422, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame('No model available for image generation', $data['error']);
    }

    public function testProviderExceptionReturns500(): void
    {
        $this->mediaService->method('generate')
            ->willThrowException(new ProviderException('Anthropic API error', 'anthropic'));

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => 'sunset', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(500, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame('Anthropic API error', $data['error']);
    }

    public function testRuntimeExceptionReturns500WithoutDoublePrefix(): void
    {
        $this->mediaService->method('generate')
            ->willThrowException(new \RuntimeException('Provider returned no media'));

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => 'sunset', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(500, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame('Provider returned no media', $data['error']);
        self::assertStringNotContainsString('Media generation failed:', $data['error']);
    }

    public function testSuccessfulGenerationReturns200(): void
    {
        $this->mediaService->method('generate')->willReturn([
            'success' => true,
            'file' => [
                'url' => '/api/v1/files/uploads/01/000/00001/2026/03/media_1_openai_1709000000.png',
                'type' => 'image',
                'mimeType' => 'image/png',
            ],
            'provider' => 'openai',
            'model' => 'dall-e-3',
        ]);

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => 'sunset', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertTrue($data['success']);
        self::assertSame('openai', $data['provider']);
        self::assertSame('image/png', $data['file']['mimeType']);
    }

    public function testSizeAndAspectRatioOfTheBodyReachTheServiceAsTheFrame(): void
    {
        $frames = [];
        $this->mediaService->method('generate')->willReturnCallback(static function (User $user, string $prompt, string $type, ?int $modelId, ?string $resolution, ?\App\Model\ImageFrame $frame) use (&$frames): array {
            $frames[] = $frame?->options();

            return ['success' => true, 'file' => ['url' => '/api/v1/files/uploads/a.png', 'type' => 'image', 'mimeType' => 'image/png'], 'provider' => 'openai', 'model' => 'gpt-image-2.5', 'size' => '1024x1536'];
        });

        $sized = $this->controller->generate($this->makeRequest(['prompt' => 'sunset', 'type' => 'image', 'size' => '1024x1536']), $this->createUser());
        $this->controller->generate($this->makeRequest(['prompt' => 'sunset', 'type' => 'image', 'aspect_ratio' => '3:4']), $this->createUser());
        $this->controller->generate($this->makeRequest(['prompt' => 'sunset', 'type' => 'image']), $this->createUser());

        self::assertSame([['size' => '1024x1536', 'aspect_ratio' => '2:3'], ['size' => '880x1184', 'aspect_ratio' => '3:4'], null], $frames);
        self::assertSame('1024x1536', json_decode((string) $sized->getContent(), true)['size']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedShapes(): iterable
    {
        yield 'both' => [['type' => 'image', 'size' => '1024x1024', 'aspect_ratio' => '1:1'], 'either "size" or "aspect_ratio"'];
        yield 'malformed size' => [['type' => 'image', 'size' => '1024x'], 'size must be'];
        yield 'a size that is not text' => [['type' => 'image', 'size' => ['1024x1024']], 'size must be'];
        yield 'malformed ratio' => [['type' => 'image', 'aspect_ratio' => '3/4'], 'aspect_ratio must be'];
        yield 'a size for a film' => [['type' => 'video', 'size' => '1024x1536'], 'type "image" only'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedShapes')]
    public function testAShapeThatCannotBeHonouredIs400AndGeneratesNothing(array $body, string $message): void
    {
        $this->mediaService->expects(self::never())->method('generate');
        $this->mediaService->expects(self::never())->method('startVideoGeneration');

        $response = $this->controller->generate($this->makeRequest(['prompt' => 'sunset'] + $body), $this->createUser());

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString($message, json_decode((string) $response->getContent(), true)['error']);
    }

    // ==================== Pic2pic Tests ====================

    private function createTempImage(): string
    {
        $path = sys_get_temp_dir().'/pic2pic_test_'.uniqid().'.png';
        file_put_contents($path, 'fake-png-data');

        return $path;
    }

    private function createMockUploadedFile(): \Symfony\Component\HttpFoundation\File\UploadedFile
    {
        $path = $this->createTempImage();
        $this->tempFiles[] = $path;

        return new \Symfony\Component\HttpFoundation\File\UploadedFile($path, 'test.png', 'image/png', null, true);
    }

    private function makePic2picRequest(string $prompt, array $files = [], ?int $modelId = null): Request
    {
        if (empty($files)) {
            $files = ['image1' => $this->createMockUploadedFile()];
        }

        $request = Request::create(
            '/api/v1/media/generate-from-images',
            'POST',
        );
        $request->request->set('prompt', $prompt);
        if (null !== $modelId) {
            $request->request->set('modelId', (string) $modelId);
        }
        foreach ($files as $key => $file) {
            $request->files->set($key, $file);
        }

        return $request;
    }

    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $f) {
            if (file_exists($f)) {
                unlink($f);
            }
        }
    }

    public function testPic2picUnauthenticatedReturns401(): void
    {
        $request = $this->makePic2picRequest('combine images');
        $response = $this->controller->generateFromImages($request, null);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testPic2picNoImagesReturns400(): void
    {
        $request = Request::create('/api/v1/media/generate-from-images', 'POST');
        $request->request->set('prompt', 'combine');
        $response = $this->controller->generateFromImages($request, $this->createUser());

        self::assertSame(400, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertStringContainsString('image', $data['error']);
    }

    public function testPic2picInvalidInputReturns400(): void
    {
        $this->mediaService->method('generateFromImages')
            ->willThrowException(new \InvalidArgumentException('Prompt is required'));

        $request = $this->makePic2picRequest('');
        $response = $this->controller->generateFromImages($request, $this->createUser());

        self::assertSame(400, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame('Prompt is required', $data['error']);
    }

    public function testPic2picRateLimitReturns429(): void
    {
        $this->mediaService->method('generateFromImages')
            ->willThrowException(new RateLimitExceededException('IMAGES', 10, 10));

        $request = $this->makePic2picRequest('combine');
        $response = $this->controller->generateFromImages($request, $this->createUser());

        self::assertSame(429, $response->getStatusCode());
    }

    public function testPic2picNoModelReturns422(): void
    {
        $this->mediaService->method('generateFromImages')
            ->willThrowException(new NoModelAvailableException('No model available'));

        $request = $this->makePic2picRequest('combine');
        $response = $this->controller->generateFromImages($request, $this->createUser());

        self::assertSame(422, $response->getStatusCode());
    }

    public function testPic2picSuccessReturns200(): void
    {
        $this->mediaService->method('generateFromImages')->willReturn([
            'success' => true,
            'file' => [
                'url' => '/api/v1/files/uploads/01/000/00001/2026/03/media_1_openai_1709000000.png',
                'type' => 'image',
                'mimeType' => 'image/png',
            ],
            'provider' => 'openai',
            'model' => 'gpt-image-1.5',
        ]);

        $request = $this->makePic2picRequest('put object from image 1 into scene');
        $response = $this->controller->generateFromImages($request, $this->createUser());

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertTrue($data['success']);
        self::assertSame('openai', $data['provider']);
        self::assertSame('gpt-image-1.5', $data['model']);
    }

    public function testPic2picTextOnlyReplyReachesTheErrorAndTheLog(): void
    {
        $this->mediaService->method('generateFromImages')
            ->willThrowException(ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP'));

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Pic2pic generation provider error',
            self::callback(static fn (array $context): bool => 'google' === $context['provider']
                && 'gemini-3.1-flash-image' === $context['model']
                && 'STOP' === $context['finish_reason']
                && '10' === $context['text_response']),
        );
        $controller = new MediaController($this->mediaService, new WebMediaAnswer($this->mediaService), $logger);
        $controller->setContainer($this->containerWithSerializer());

        $response = $controller->generateFromImages($this->makePic2picRequest('Wie viele Fenster hat dieses Haus?'), $this->createUser());

        self::assertSame(500, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame('Google returned text instead of an image (gemini-3.1-flash-image): "10"', $data['error']);
    }

    public function testTextOnlyReplyOfAGenerationReachesTheError(): void
    {
        $this->mediaService->method('generate')
            ->willThrowException(ProviderException::noImage('google', 'gemini-3.1-flash-image', 'I can only describe it.', 'STOP'));

        $response = $this->controller->generate(
            $this->makeRequest(['prompt' => 'a lighthouse', 'type' => 'image']),
            $this->createUser(),
        );

        self::assertSame(500, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true);
        self::assertStringContainsString('"I can only describe it."', $data['error']);
        self::assertStringNotContainsString('Provider returned no media', $data['error']);
    }

    private function containerWithSerializer(): Container
    {
        $container = new Container();
        $container->set('serializer', new class {
            public function serialize(mixed $data, string $format): string
            {
                return json_encode($data, JSON_THROW_ON_ERROR);
            }
        });

        return $container;
    }

    public function testPic2picProviderErrorReturns500(): void
    {
        $this->mediaService->method('generateFromImages')
            ->willThrowException(new ProviderException('Responses API error', 'openai'));

        $request = $this->makePic2picRequest('combine');
        $response = $this->controller->generateFromImages($request, $this->createUser());

        self::assertSame(500, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame('Responses API error', $data['error']);
    }
}
