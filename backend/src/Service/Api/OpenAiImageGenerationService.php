<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\Messages\ApiSessionClient;
use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Model\ImageFrame;
use App\Model\ImageTokenUsage;
use App\Service\Media\RenderedImageSize;
use App\Service\RateLimitService;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * POST /v1/images/generations: resolve the TEXT2PIC model, generate, meter
 * the images as IMAGES and answer in the OpenAI shape.
 *
 * Nothing is written to this server's storage: `b64_json` carries the bytes,
 * `url` carries the provider URL (or a `data:` URL when the provider only
 * returned bytes). A provider URL is fetched only for `b64_json`, only over
 * https, without redirects, with a size and time limit. The images are metered
 * as soon as the provider returned them, even if delivery fails afterwards.
 */
final readonly class OpenAiImageGenerationService
{
    private const MAX_IMAGE_BYTES = 20 * 1024 * 1024;
    private const FETCH_TIMEOUT_SECONDS = 60;

    public function __construct(
        private AiFacade $aiFacade,
        private OpenAiGatewayModels $models,
        private RateLimitService $rateLimitService,
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool   $gated  the Synaplan Demo gate already applied its own limits
     * @param string $client a client id of {@see ApiSessionClient}
     *
     * @return array{created: int, data: list<array<string, string>>}
     */
    public function create(User $user, OpenAiImageGenerationRequest $request, bool $gated, string $client = ApiSessionClient::OPENAI_API): array
    {
        $userId = (int) $user->getId();
        OpenAiGatewayAdmission::check($this->rateLimitService, $user, 'IMAGES', $gated);

        $model = $this->models->resolve('text2pic', 'TEXT2PIC', $request->model, $userId);
        $provider = strtolower($model->getService());
        $options = [
            'provider' => $provider,
            'model' => $model->getProviderId(),
            'model_id' => (int) $model->getId(),
            'usage_source' => ApiSessionClient::usageSource($client),
            'modelConfig' => $model->getJson(),
            'n' => $request->n,
            'size' => OpenAiImageGenerationRequest::DEFAULT_SIZE,
            // The size the caller named, in the form every provider reads:
            // one renders the nearest size it supports, one the nearest ratio.
            ...($request->frame?->options() ?? []),
        ];
        if (null !== $request->quality) {
            $options['quality'] = $request->quality;
        }

        try {
            $result = $this->aiFacade->generateImage($request->prompt, $userId, $options);
        } catch (\Throwable $e) {
            $this->logger->error('OpenAI-compatible image generation failed', ['user_id' => $userId, 'provider' => $provider, 'error' => $e->getMessage()]);
            throw OpenAiGatewayException::upstream('image');
        }
        $images = \is_array($result['images'] ?? null) ? array_values($result['images']) : [];
        if ([] !== $images) {
            $this->recordUsage($user, $provider, $model->getProviderId(), (int) $model->getId(), $images, $options);
        }

        try {
            $data = $this->toOpenAiItems($images, $request->responseFormat);
        } catch (\Throwable $e) {
            $this->logger->error('OpenAI-compatible image delivery failed', ['user_id' => $userId, 'provider' => $provider, 'error' => $e->getMessage()]);
            throw OpenAiGatewayException::upstream('image');
        }
        if ([] === $data) {
            throw OpenAiGatewayException::upstream('image');
        }

        return ['created' => time(), 'data' => $data];
    }

    /**
     * @param array<mixed> $images provider items `{url?, b64_json?, revised_prompt?}`
     *
     * @return list<array<string, string>>
     */
    private function toOpenAiItems(array $images, string $format): array
    {
        $items = [];
        foreach ($images as $image) {
            if (!\is_array($image)) {
                continue;
            }
            $url = \is_string($image['url'] ?? null) ? $image['url'] : '';
            $b64 = $this->base64Of($image);

            if ('b64_json' === $format) {
                $item = ['b64_json' => '' !== $b64 ? $b64 : $this->fetchBase64($url)];
            } elseif ('' !== $url) {
                $item = ['url' => $url];
            } elseif ('' !== $b64) {
                $item = ['url' => 'data:image/png;base64,'.$b64];
            } else {
                continue;
            }
            if (\is_string($image['revised_prompt'] ?? null) && '' !== $image['revised_prompt']) {
                $item['revised_prompt'] = $image['revised_prompt'];
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * The bytes a provider item carries, as base64: its `b64_json`, or the
     * payload of a `data:` URL. Empty when it carries only a remote URL.
     */
    private function base64Of(mixed $image): string
    {
        if (!\is_array($image)) {
            return '';
        }
        if (\is_string($image['b64_json'] ?? null) && '' !== $image['b64_json']) {
            return $image['b64_json'];
        }
        $url = \is_string($image['url'] ?? null) ? $image['url'] : '';

        return str_starts_with($url, 'data:') ? substr($url, (int) strpos($url, ',') + 1) : '';
    }

    /**
     * The size the images are billed by. Nothing is stored here, so the
     * first image is measured where the provider returned its bytes: a model
     * renders the nearest size it supports, which may be smaller or larger
     * than the requested one. Without bytes it is the requested size, and
     * "auto", which has no price of its own, is the default size.
     *
     * @param list<mixed> $images
     */
    private function billedSize(array $images, mixed $requested): string
    {
        $bytes = base64_decode($this->base64Of($images[0] ?? null), true);
        $rendered = \is_string($bytes) ? RenderedImageSize::ofBytes($bytes) : null;
        if (null !== $rendered) {
            return $rendered;
        }

        return \is_string($requested) && ImageFrame::AUTO !== $requested ? $requested : OpenAiImageGenerationRequest::DEFAULT_SIZE;
    }

    private function fetchBase64(string $url): string
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('Image provider returned neither bytes nor an https URL.');
        }

        $response = $this->httpClient->request('GET', $url, [
            'timeout' => self::FETCH_TIMEOUT_SECONDS,
            'max_duration' => self::FETCH_TIMEOUT_SECONDS,
            'max_redirects' => 0,
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new \RuntimeException(sprintf('Image download answered HTTP %d.', $response->getStatusCode()));
        }

        $bytes = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $bytes .= $chunk->getContent();
            if (\strlen($bytes) > self::MAX_IMAGE_BYTES) {
                $response->cancel();
                throw new \RuntimeException('Image download exceeded the size limit.');
            }
        }

        return base64_encode($bytes);
    }

    /**
     * @param list<mixed>          $images
     * @param array<string, mixed> $options
     */
    private function recordUsage(User $user, string $provider, string $modelName, int $modelId, array $images, array $options): void
    {
        try {
            \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'IMAGES', [
                'provider' => $provider,
                'model' => $modelName,
                'model_id' => $modelId,
                'media_usage' => array_filter([
                    'images' => (float) \count($images),
                    'quality' => $options['quality'] ?? null,
                    'size' => $this->billedSize($images, $options['size'] ?? null),
                ], static fn ($value) => null !== $value) + ImageTokenUsage::mediaUsageOf($images),
                'source' => $options['usage_source'] ?? null,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('OpenAI-compatible images: recordUsage failed', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }
}
