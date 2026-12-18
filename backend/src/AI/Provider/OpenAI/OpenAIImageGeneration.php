<?php

namespace App\AI\Provider\OpenAI;

use App\AI\Exception\ProviderException;
use App\Model\ImageFrame;
use App\Model\ImageTokenUsage;
use OpenAI\Exceptions\ErrorException;
use Psr\Log\LoggerInterface;

/**
 * OpenAI image generation for OpenAIProvider: DALL-E on the Images API, the
 * gpt-image family on the generations endpoint (native cURL, the quality
 * mapped to what the model accepts), edits of attached images on the
 * Responses API with the image tool, variations and masked edits; an answer
 * in prose instead of an image is a NoImageException that keeps the text.
 */
final class OpenAIImageGeneration
{
    /** OpenAI error codes that mean its moderation refused the request. */
    private const MODERATION_CODES = ['moderation_blocked', 'content_policy_violation'];

    private const DEFAULT_SIZE = '1024x1024';
    /** The sizes every gpt-image model takes. */
    private const GPT_IMAGE_SIZES = ['1024x1024', '1024x1536', '1536x1024'];
    private const DALLE_3_SIZES = ['1024x1024', '1024x1792', '1792x1024'];

    /**
     * Free WIDTHxHEIGHT sizes of gpt-image-2 and later (Images API reference,
     * `size`): both edges a multiple of 16 and at most 3840, a shape between
     * 1:3 and 3:1, 655,360 to 8,294,400 pixels in total.
     */
    private const FREE_SIZE_MODELS = '/^gpt-image-(?:[2-9]|\d{2,})(?:[.-]|$)/D';
    private const FREE_SIZE_MULTIPLE = 16;
    private const FREE_SIZE_MAX_EDGE = 3840;
    private const FREE_SIZE_MAX_RATIO = 3.0;
    private const FREE_SIZE_MIN_PIXELS = 655_360;
    private const FREE_SIZE_MAX_PIXELS = 8_294_400;

    public function __construct(
        private readonly OpenAIApiClient $api,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function generateImage(string $prompt, array $options = []): array
    {
        if (null === $this->api->sdk()) {
            throw ProviderException::missingApiKey('openai', 'OPENAI_API_KEY');
        }

        try {
            $model = $options['model'] ?? 'dall-e-3';
            $inputImages = $options['images'] ?? [];

            switch ($this->selectImageApi($model, $inputImages)) {
                case 'responses':
                    return $this->generateImageWithResponsesApi($prompt, $inputImages, $options);
                case 'gpt_image':
                    return $this->generateImageWithGptImage1($prompt, $options, $model);
            }

            // DALL-E models use Images API
            $requestOptions = [
                'model' => $model,
                'prompt' => $prompt,
                'n' => $options['n'] ?? 1,
                'size' => $this->dalleSize($model, $options),
            ];

            // DALL-E 3 specific options
            if ('dall-e-3' === $model) {
                $requestOptions['quality'] = $options['quality'] ?? 'standard'; // standard or hd
                $requestOptions['style'] = $options['style'] ?? 'vivid'; // vivid or natural
            }

            $this->logger->info('OpenAI: Generating image', [
                'model' => $model,
                'prompt_length' => strlen($prompt),
            ]);

            $response = $this->api->sdk()->images()->create($requestOptions);

            $images = [];
            foreach ($response['data'] as $image) {
                $images[] = [
                    'url' => $image['url'] ?? null,
                    'b64_json' => $image['b64_json'] ?? null,
                    'revised_prompt' => $image['revised_prompt'] ?? null,
                ];
            }

            return $images;
        } catch (ProviderException $e) {
            // A text-only reply (and any other provider outcome) already
            // carries its context. Wrapping it here drops the quoted reply
            // and the model, so the chat shows the generic generation error.
            throw $e;
        } catch (\Exception $e) {
            // A moderation refusal is the request, not an outage: same
            // outcome as on the gpt-image path, so the circuit stays closed.
            $code = $e instanceof ErrorException ? $e->getErrorCode() : null;
            if (is_string($code) && in_array($code, self::MODERATION_CODES, true)) {
                throw ProviderException::requestBlocked('openai', (string) ($options['model'] ?? 'dall-e-3'), $code);
            }
            if (false !== stripos($e->getMessage(), 'content_policy')
                || false !== stripos($e->getMessage(), 'safety')) {
                throw new ProviderException('Content policy violation: The prompt was rejected by OpenAI safety system', 'openai', ['prompt' => substr($prompt, 0, 100)]);
            }

            throw new ProviderException('OpenAI image generation error: '.$e->getMessage(), 'openai');
        }
    }

    /**
     * Generate image using gpt-image-* family via Image Generations API.
     *
     * @see https://platform.openai.com/docs/guides/image-generation
     */
    private function generateImageWithGptImage1(string $prompt, array $options, string $model): array
    {
        try {
            $this->logger->info('OpenAI: Generating image with '.$model, [
                'prompt_length' => strlen($prompt),
            ]);

            $requestBody = [
                'model' => $model,
                'prompt' => $prompt,
                'n' => $options['n'] ?? 1,
                'size' => $this->gptImageSize($model, $options),
            ];

            $quality = $this->gptImageQuality($model, $options['quality'] ?? null);
            if (null !== $quality) {
                $requestBody['quality'] = $quality;
            }
            if (isset($options['background'])) {
                $requestBody['background'] = $options['background'];
            }

            $key = $this->api->key();

            [$responseBody, $httpCode, $curlError] = $this->api->curlPostJson('https://api.openai.com/v1/images/generations', $key, json_encode($requestBody), 120);

            if ($curlError) {
                throw new \Exception('cURL error: '.$curlError);
            }

            if (200 !== $httpCode) {
                $this->logger->error('OpenAI '.$model.': HTTP error', [
                    'http_code' => $httpCode,
                    'response' => substr((string) $responseBody, 0, 500),
                ]);
                throw $this->httpError($httpCode, (string) $responseBody, (string) $model);
            }

            $response = json_decode((string) $responseBody, true);
            if (!$response || !isset($response['data'])) {
                throw new \Exception('Failed to parse JSON response');
            }

            $images = [];
            foreach ($response['data'] as $item) {
                $base64 = $item['b64_json'] ?? null;
                $url = $item['url'] ?? null;

                if (!$url && $base64) {
                    $url = 'data:image/png;base64,'.$base64;
                }

                $images[] = [
                    'url' => $url,
                    'b64_json' => $base64,
                    'revised_prompt' => $item['revised_prompt'] ?? null,
                ];
            }

            if (empty($images)) {
                $this->logger->error('OpenAI '.$model.': No images in response', [
                    'response' => $responseBody,
                ]);
                throw new ProviderException($model.' returned no images. Response format may have changed.', 'openai');
            }

            return $this->withTokenUsage($images, ImageTokenUsage::fromImagesApi($response['usage'] ?? null), $model);
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new ProviderException('OpenAI '.$model.' error: '.$e->getMessage(), 'openai');
        }
    }

    /**
     * The `size` a gpt-image model accepts for the requested one: "auto"
     * stays "auto", a size the model takes is sent as it is, any other is
     * moved to the nearest one the model takes. A caller's string is never
     * forwarded unchecked.
     *
     * @param array<mixed> $options
     */
    private function gptImageSize(string $model, array $options): string
    {
        $size = $options['size'] ?? self::DEFAULT_SIZE;
        if (ImageFrame::AUTO === $size || \in_array($size, self::GPT_IMAGE_SIZES, true)) {
            return $size;
        }
        $frame = $this->frameOf($options);
        if (null === $frame) {
            return self::DEFAULT_SIZE;
        }

        return 1 === preg_match(self::FREE_SIZE_MODELS, $model)
            ? $frame->fitted(self::FREE_SIZE_MULTIPLE, self::FREE_SIZE_MAX_EDGE, self::FREE_SIZE_MAX_RATIO, self::FREE_SIZE_MIN_PIXELS, self::FREE_SIZE_MAX_PIXELS)
            : $frame->nearestSize(self::GPT_IMAGE_SIZES);
    }

    /**
     * DALL-E has no "auto". DALL-E 3 takes three sizes; an older model keeps
     * the size it was sent when that is a WIDTHxHEIGHT. Anything else is the
     * default size.
     *
     * @param array<mixed> $options
     */
    private function dalleSize(string $model, array $options): string
    {
        $frame = $this->frameOf($options);
        if (null === $frame || $frame->auto) {
            return self::DEFAULT_SIZE;
        }

        return 'dall-e-3' === $model ? $frame->nearestSize(self::DALLE_3_SIZES) : $frame->size();
    }

    /**
     * The frame of the options. A bare WIDTHxHEIGHT without the ratio a
     * caller's frame carries still counts as one here: this API takes sizes.
     *
     * @param array<mixed> $options
     */
    private function frameOf(array $options): ?ImageFrame
    {
        $frame = ImageFrame::fromOptions($options);
        if (null !== $frame) {
            return $frame;
        }
        try {
            return ImageFrame::ofSize($options['size'] ?? null);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Decide which OpenAI image endpoint to dispatch a request to.
     *
     * - `responses`  : Responses API with the `image_generation` tool (pic2pic with reference images).
     * - `gpt_image`  : Images Generations API for the gpt-image-* family (1, 1.5, 2, …).
     * - `dalle`      : Legacy Images API via the OpenAI PHP client (dall-e-2, dall-e-3).
     *
     * @param string[] $inputImages Absolute paths to reference images, empty for text-to-image
     */
    private function selectImageApi(string $model, array $inputImages): string
    {
        if (!empty($inputImages) && $this->supportsResponsesApi($model)) {
            return 'responses';
        }

        if (str_starts_with($model, 'gpt-image-')) {
            return 'gpt_image';
        }

        return 'dalle';
    }

    private function supportsResponsesApi(string $model): bool
    {
        if (str_starts_with($model, 'gpt-image-')) {
            return true;
        }

        $responsesModels = ['gpt-5', 'gpt-5-mini', 'gpt-5.2', 'gpt-4.1', 'gpt-4o'];

        foreach ($responsesModels as $prefix) {
            if (str_starts_with($model, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate image using OpenAI Responses API with input images (pic2pic).
     *
     * @param string   $prompt     Text instruction
     * @param string[] $imagePaths Absolute paths to input images
     *
     * @see https://developers.openai.com/api/docs/guides/image-generation
     */
    private function generateImageWithResponsesApi(string $prompt, array $imagePaths, array $options = []): array
    {
        try {
            $model = $options['model'] ?? 'gpt-image-2.5-flare';
            $responsesModel = $this->pickResponsesModel($model);

            $imageDataUrls = [];
            foreach ($imagePaths as $imgPath) {
                $data = file_get_contents($imgPath);
                if (false === $data) {
                    throw new \Exception('Failed to read image: '.basename($imgPath));
                }
                $mime = mime_content_type($imgPath) ?: 'image/png';
                $imageDataUrls[] = 'data:'.$mime.';base64,'.base64_encode($data);
            }

            $requestBody = $this->buildImageEditRequest($prompt, $model, $imageDataUrls, $options);

            $this->logger->info('OpenAI: Pic2pic via Responses API', [
                'model' => $responsesModel,
                'image_model' => $model,
                'image_count' => \count($imagePaths),
                'prompt_length' => \strlen($prompt),
                'quality' => $requestBody['tools'][0]['quality'] ?? null,
            ]);

            $key = $this->api->key();

            $response = $this->api->postJson('https://api.openai.com/v1/responses', $requestBody, $key, 180);
            $httpCode = $response->getStatusCode();
            $responseBody = $response->getContent(false);

            if (200 !== $httpCode) {
                $this->logger->error('OpenAI Responses API: HTTP error', [
                    'http_code' => $httpCode,
                    'response' => substr((string) $responseBody, 0, 500),
                ]);
                throw $this->httpError($httpCode, (string) $responseBody, (string) $model);
            }

            $response = json_decode((string) $responseBody, true);
            if (!$response || !isset($response['output'])) {
                throw new \Exception('Failed to parse Responses API response');
            }

            $images = [];
            foreach ($response['output'] as $output) {
                if ('image_generation_call' === ($output['type'] ?? null) && !empty($output['result'])) {
                    $images[] = [
                        'url' => 'data:image/png;base64,'.$output['result'],
                        'b64_json' => $output['result'],
                        'revised_prompt' => $output['revised_prompt'] ?? $prompt,
                        // What the model rendered, e.g. 1536x1024: an edit
                        // without an asked shape leaves the size to the model.
                        'size' => is_string($output['size'] ?? null) ? $output['size'] : null,
                    ];
                }
            }

            if (empty($images)) {
                $exception = ProviderException::noImage('openai', (string) $model, $this->responsesMessageText($response['output']), null);
                $this->logger->error('OpenAI Responses API: No images in output', [
                    'output_types' => array_column($response['output'] ?? [], 'type'),
                ] + $exception->logContext());
                throw $exception;
            }

            return $this->withTokenUsage($images, ImageTokenUsage::fromResponses($response, $responsesModel), $model);
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new ProviderException('OpenAI Responses API pic2pic error: '.$e->getMessage(), 'openai');
        }
    }

    /**
     * A refused request is the provider's moderation answering, not a
     * failure of the service: OpenAI says so with a structured error code.
     */
    private function httpError(int $httpCode, string $responseBody, string $model): \Exception
    {
        $decoded = json_decode($responseBody, true);
        $code = is_array($decoded) && is_array($decoded['error'] ?? null) ? ($decoded['error']['code'] ?? null) : null;
        if (is_string($code) && in_array($code, self::MODERATION_CODES, true)) {
            return ProviderException::requestBlocked('openai', $model, $code);
        }

        return new \Exception('HTTP '.$httpCode.': '.$responseBody);
    }

    /**
     * The request's token usage rides on the first image: OpenAI reports it
     * once per request, and the billing sites read it from there. A missing
     * usage leaves the per-image fallback price, worth a warning because that
     * price is an estimate.
     *
     * @param list<array<string, mixed>> $images
     *
     * @return list<array<string, mixed>>
     */
    private function withTokenUsage(array $images, ?ImageTokenUsage $usage, string $model): array
    {
        if (null === $usage) {
            $this->logger->warning('OpenAI '.$model.': no token usage in the image response, billing falls back to the per-image price');

            return $images;
        }

        $images[0]['token_usage'] = $usage->toArray();

        return $images;
    }

    /**
     * Text of the assistant `message` output item: what the model said when
     * it answered in prose instead of calling the image tool.
     *
     * @param array<mixed> $output Responses API `output` list
     */
    private function responsesMessageText(array $output): ?string
    {
        foreach ($output as $item) {
            if (!is_array($item) || 'message' !== ($item['type'] ?? null)) {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (is_array($part) && is_string($part['text'] ?? null) && '' !== trim($part['text'])) {
                    return $part['text'];
                }
            }
        }

        return null;
    }

    /**
     * Responses API body for an edit of attached images. Pure: the caller
     * reads and encodes the images.
     *
     * `size` is sent only for a shape the caller asked for; without one the
     * model keeps the orientation of the photo.
     * No `input_fidelity` either: gpt-image-2 and later always edit at high
     * input fidelity and must not get the key.
     *
     * @param list<string>         $imageDataUrls `data:` URLs of the attached images
     * @param array<string, mixed> $options       quality, size, aspect_ratio
     *
     * @return array{model: string, input: list<array<string, mixed>>, tools: list<array<string, mixed>>}
     */
    private function buildImageEditRequest(string $prompt, string $model, array $imageDataUrls, array $options): array
    {
        $content = [['type' => 'input_text', 'text' => $prompt]];
        foreach ($imageDataUrls as $dataUrl) {
            $content[] = ['type' => 'input_image', 'image_url' => $dataUrl];
        }

        // GPT Image 2.5 must be named on the tool; omitting `model` lets the
        // Responses API pick a default that is not the catalog row the user
        // selected.
        $tool = ['type' => 'image_generation', 'model' => $model];
        $quality = $this->gptImageQuality($model, $options['quality'] ?? null);
        if (null !== $quality) {
            $tool['quality'] = $quality;
        }
        $frame = ImageFrame::fromOptions($options);
        if (null !== $frame && !$frame->auto) {
            $tool['size'] = $this->gptImageSize($model, $options);
        }

        return [
            'model' => $this->pickResponsesModel($model),
            'input' => [['role' => 'user', 'content' => $content]],
            'tools' => [$tool],
        ];
    }

    /**
     * The quality tier to send to a gpt-image model, or null when the caller
     * asked for none. Legacy values map onto the gpt-image tiers
     * (standard → medium, hd → high); a tier the model does not accept is
     * sent as high, the tier media billing assumes for an unknown value.
     */
    private function gptImageQuality(string $model, mixed $requested): ?string
    {
        if (null === $requested) {
            return null;
        }

        $quality = strtolower((string) $requested);
        $quality = match ($quality) {
            'standard' => 'medium',
            'hd' => 'high',
            default => $quality,
        };

        if (!in_array($quality, $this->allowedGptImageQualities($model), true)) {
            $this->logger->warning('OpenAI '.$model.': Unsupported quality value, defaulting to high', [
                'provided' => $requested,
            ]);

            return 'high';
        }

        return $quality;
    }

    /**
     * Quality values the Images API accepts for this gpt-image model.
     * GPT Image 2.5 and 2.6 add `xhigh` / `max`; earlier rows only accept
     * low / medium / high / auto. Sending a 2.5-only tier to gpt-image-1
     * is a provider 400, so those stay off the older allow-list.
     *
     * @return list<string>
     */
    private function allowedGptImageQualities(string $model): array
    {
        if (str_starts_with($model, 'gpt-image-2.5') || str_starts_with($model, 'gpt-image-2.6')) {
            return ['low', 'medium', 'high', 'xhigh', 'max', 'auto'];
        }

        return ['low', 'medium', 'high', 'auto'];
    }

    /**
     * Pick the mainline model to use with the Responses API image generation tool.
     * Image-specific models (gpt-image-*) need a mainline model wrapper.
     *
     * The wrapper is GPT-6.1 Terra, the successor ModelCatalog::RETIREMENTS
     * records for gpt-4.1 and GPT-5.6 Terra: a wrapper the catalog no longer
     * carries bills tokens against a model with no price row.
     */
    private function pickResponsesModel(string $imageModel): string
    {
        if (str_starts_with($imageModel, 'gpt-image-')) {
            return 'gpt-6.1-terra';
        }

        return $imageModel;
    }

    public function createVariations(string $imageUrl, int $count = 1): array
    {
        if (null === $this->api->sdk()) {
            throw ProviderException::missingApiKey('openai', 'OPENAI_API_KEY');
        }

        try {
            // A remote URL goes through the shared HTTP client. A local path
            // is the file the caller already has, which file_get_contents reads.
            $imageContent = $this->imageBytes($imageUrl);
            if (false === $imageContent) {
                throw new \Exception('Failed to download image from URL');
            }

            $tmpFile = tmpfile();
            fwrite($tmpFile, $imageContent);
            $tmpPath = stream_get_meta_data($tmpFile)['uri'];

            $response = $this->api->sdk()->images()->variation([
                'image' => fopen($tmpPath, 'r'),
                'n' => $count,
                'size' => '1024x1024',
            ]);

            fclose($tmpFile);

            $variations = [];
            foreach ($response['data'] as $image) {
                $variations[] = [
                    'url' => $image['url'] ?? null,
                    'b64_json' => $image['b64_json'] ?? null,
                ];
            }

            return $variations;
        } catch (\Exception $e) {
            throw new ProviderException('OpenAI image variations error: '.$e->getMessage(), 'openai');
        }
    }

    /**
     * Bytes of an image the caller named. An http(s) URL is fetched through
     * the shared client. Anything else is a path on disk.
     */
    private function imageBytes(string $location): string|false
    {
        if (1 === preg_match('#\Ahttps?://#i', $location)) {
            try {
                return $this->api->getBytes($location);
            } catch (\Throwable) {
                return false;
            }
        }

        return file_get_contents($location);
    }
}
