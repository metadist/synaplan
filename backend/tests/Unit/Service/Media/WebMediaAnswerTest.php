<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\AI\Exception\ProviderException;
use App\Entity\User;
use App\Model\ImageFrame;
use App\Service\Media\MediaGenerationServiceInterface;
use App\Service\Media\WebMediaAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebMediaAnswerTest extends TestCase
{
    public function testAnAsyncVideoIsAJobAndDoesNotRenderInTheRequest(): void
    {
        $user = $this->createStub(User::class);
        $media = $this->createMock(MediaGenerationServiceInterface::class);
        $media->expects(self::once())
            ->method('startVideoGeneration')
            ->with($user, 'a wave', null, '1080p')
            ->willReturn([
                'jobId' => 'abc',
                'status' => 'processing',
                'provider' => 'google',
                'model' => 'veo-3.1',
                'resolution' => '1080p',
            ]);
        $media->expects(self::never())->method('generate');

        $answer = (new WebMediaAnswer($media))->answer($user, 'a wave', 'video', null, '1080p');

        self::assertSame(202, $answer['status']);
        self::assertSame('abc', $answer['body']['jobId']);
        self::assertArrayNotHasKey('file', $answer['body']);
    }

    public function testAProviderThatCannotQueueStillReturnsTheFile(): void
    {
        $user = $this->createStub(User::class);
        $file = [
            'success' => true,
            'file' => ['url' => '/api/v1/files/uploads/clip.mp4', 'type' => 'video', 'mimeType' => 'video/mp4'],
            'provider' => 'huggingface',
            'model' => 'video',
        ];
        $media = $this->createMock(MediaGenerationServiceInterface::class);
        $media->method('startVideoGeneration')->willThrowException(
            new ProviderException('Async video generation is not supported by huggingface', 'huggingface'),
        );
        $media->expects(self::once())->method('generate')->with($user, 'a wave', 'video', null, null)->willReturn($file);

        $answer = (new WebMediaAnswer($media))->answer($user, 'a wave', 'video', null, null);

        self::assertSame(200, $answer['status']);
        self::assertSame($file, $answer['body']);
    }

    public function testAnotherProviderFailureIsNotTurnedIntoABlockingRender(): void
    {
        $user = $this->createStub(User::class);
        $media = $this->createMock(MediaGenerationServiceInterface::class);
        $media->method('startVideoGeneration')->willThrowException(new ProviderException('quota', 'google'));
        $media->expects(self::never())->method('generate');

        $this->expectException(ProviderException::class);
        (new WebMediaAnswer($media))->answer($user, 'a wave', 'video', null, null);
    }

    public function testAPictureWithoutASizeIsAskedForWithoutAFrame(): void
    {
        $user = $this->createStub(User::class);
        $media = $this->createMock(MediaGenerationServiceInterface::class);
        $media->expects(self::once())->method('generate')->with($user, 'a cat', 'image', 7, null, null)->willReturn(['success' => true]);

        $answer = (new WebMediaAnswer($media))->answer($user, 'a cat', 'image', 7, null);

        self::assertSame(200, $answer['status']);
    }

    public function testASizeOrARatioBecomesTheFrameOfThePicture(): void
    {
        $user = $this->createStub(User::class);
        $frames = [];
        $media = $this->createStub(MediaGenerationServiceInterface::class);
        $media->method('generate')->willReturnCallback(static function (User $u, string $prompt, string $type, ?int $modelId, ?string $resolution, ?ImageFrame $frame) use (&$frames): array {
            $frames[] = $frame?->options();

            return ['success' => true];
        });
        $web = new WebMediaAnswer($media);

        $web->answer($user, 'a cat', 'image', null, null, '1024x1536');
        $web->answer($user, 'a cat', 'image', null, null, null, '3:4');
        $web->answer($user, 'a cat', 'image', null, null, 'auto');

        self::assertSame([
            ['size' => '1024x1536', 'aspect_ratio' => '2:3'],
            ['size' => '880x1184', 'aspect_ratio' => '3:4'],
            ['size' => 'auto'],
        ], $frames);
    }

    /**
     * @return iterable<string, array{string, mixed, mixed, string}>
     */
    public static function refusedShapes(): iterable
    {
        yield 'both' => ['image', '1024x1024', '1:1', 'either "size" or "aspect_ratio"'];
        yield 'malformed size' => ['image', '1024', null, 'size must be'];
        yield 'size of the wrong type' => ['image', ['1024x1024'], null, 'size must be'];
        yield 'malformed ratio' => ['image', null, 'portrait', 'aspect_ratio must be'];
        yield 'a size for a film' => ['video', '1024x1536', null, 'type "image" only'];
        yield 'a ratio for a film' => [' Video ', null, '9:16', 'type "image" only'];
        yield 'a malformed size for a film' => ['video', 'huge', null, 'size must be'];
    }

    #[DataProvider('refusedShapes')]
    public function testAShapeThatCannotBeHonouredIsRefusedBeforeAnythingIsGenerated(string $type, mixed $size, mixed $aspectRatio, string $message): void
    {
        $media = $this->createMock(MediaGenerationServiceInterface::class);
        $media->expects(self::never())->method('generate');
        $media->expects(self::never())->method('startVideoGeneration');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new WebMediaAnswer($media))->answer($this->createStub(User::class), 'a cat', $type, null, null, $size, $aspectRatio);
    }
}
