<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\AI\Exception\ProviderException;
use App\Entity\User;
use App\Model\ImageFrame;

/**
 * The web media endpoint queues a video when the provider can poll.
 * Every other caller of {@see MediaGenerationService::generate()} still
 * receives the finished file, including paired desktop projects.
 */
final readonly class WebMediaAnswer
{
    public function __construct(
        private MediaGenerationServiceInterface $media,
    ) {
    }

    /**
     * `size` and `aspect_ratio` are the request's values as sent: a picture
     * takes one of them, a film takes neither.
     *
     * @return array{body: array<string, mixed>, status: int}
     *
     * @throws \InvalidArgumentException when size or aspect_ratio is malformed, or sent for a film
     */
    public function answer(User $user, string $prompt, string $type, ?int $modelId, ?string $resolution, mixed $size = null, mixed $aspectRatio = null): array
    {
        $frame = ImageFrame::fromRequest($size, $aspectRatio);
        $isVideo = 'video' === strtolower(trim($type));
        if (null !== $frame && $isVideo) {
            throw new \InvalidArgumentException('"size" and "aspect_ratio" apply to type "image" only.');
        }

        if ($isVideo) {
            try {
                $started = $this->media->startVideoGeneration($user, $prompt, $modelId, $resolution);

                return ['body' => VideoGenerationStart::accepted($started), 'status' => 202];
            } catch (ProviderException $e) {
                if (!str_starts_with($e->getMessage(), 'Async video generation is not supported')) {
                    throw $e;
                }
            }
        }

        return [
            'body' => $this->media->generate($user, $prompt, $type, $modelId, $resolution, $frame),
            'status' => 200,
        ];
    }
}
