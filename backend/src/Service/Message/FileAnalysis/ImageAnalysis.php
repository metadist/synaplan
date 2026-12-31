<?php

declare(strict_types=1);

namespace App\Service\Message\FileAnalysis;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\ProviderException;
use App\AI\Service\AiFacade;
use App\Entity\Message;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\ModelConfigService;
use App\Service\Prompt\FileAsData;
use Psr\Log\LoggerInterface;

/**
 * Answers about images with the vision model. Vision providers take one image
 * per request and do not stream, so a multi-image upload is analysed one
 * image at a time and the descriptions are combined into one reply (#978).
 * A failed image becomes its own failure line, and so does one the model
 * wrote no answer for; only a batch where every image failed raises. An empty
 * prompt in a live thread is evidence for the previous question, not a
 * request to describe the picture.
 */
final readonly class ImageAnalysis
{
    private const MAX_TOKENS = 4000;

    /**
     * Exact strings the web and widget composers used to inject when the
     * user sent a file with no text. Treated as empty so a stale tab
     * cannot still steal the previous question.
     */
    private const GENERIC_FILE_ONLY_PROMPTS = [
        'please review the attached file.',
        'bitte prüfe die angehängte datei.',
        'bitte prüfen sie die angehängte datei.',
        'por favor, revisa el archivo adjunto.',
        'por favor revisa el archivo adjunto.',
        'veuillez examiner le fichier joint.',
        'lütfen ekteki dosyayı inceleyin.',
        'lütfen ekli dosyayı inceleyin.',
    ];

    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private FileAnalysisFailureCopy $failures,
        private LoggerInterface $logger,
        private string $uploadDir = '/var/www/backend/var/uploads',
        private ?GroupPolicyService $groupPolicy = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $images
     * @param array<int, mixed>          $thread
     *
     * @return array<string, mixed>
     */
    public function analyze(AnalysisContext $context, array $images, array $thread = []): array
    {
        $model = AnalysisModel::choose($this->modelConfigService, $this->groupPolicy, $context, 'PIC2TEXT');
        $this->logger->info('FileAnalysisHandler: Using Vision model for image(s)', $model->logContext($context) + [
            'image_count' => count($images),
        ]);

        $perImage = $this->analyzeEach($context, $images, $model, $thread);
        $this->throwIfEveryImageFailed($perImage);
        $content = $this->combine($perImage, $images);

        $context->notify('complete', 'Analysis complete.');

        $firstSuccess = null;
        foreach ($perImage as $entry) {
            if (isset($entry['content'])) {
                $firstSuccess = $entry;
                break;
            }
        }

        return $context->reply->deliver(
            $content,
            $model->metadata($firstSuccess['provider'] ?? null, $firstSuccess['model'] ?? null, $images, 'vision'),
        );
    }

    /**
     * One vision call per image; each entry carries `content` on success or
     * `error` + `message` on failure, so a partial reply can be rendered.
     *
     * @param list<array<string, mixed>> $images
     * @param array<int, mixed>          $thread
     *
     * @return list<array<string, mixed>>
     */
    private function analyzeEach(AnalysisContext $context, array $images, AnalysisModel $model, array $thread): array
    {
        $prompt = $this->visionPrompt($context, $images, $thread);
        $prompt .= ($context->filesAsData ? FileAsData::ruleForPictures() : '').$context->languageDirective();

        $results = [];
        foreach ($images as $index => $image) {
            $context->notify('analyzing', count($images) > 1
                ? sprintf('Analyzing image %d of %d...', $index + 1, count($images))
                : 'Analyzing image...');

            $fullPath = $this->uploadDir.'/'.$image['path'];
            if (!file_exists($fullPath)) {
                $this->logger->error('FileAnalysisHandler: File not found on disk', [
                    'path' => $image['path'],
                    'full_path' => $fullPath,
                    'image_index' => $index,
                ]);
                $missing = new \RuntimeException('File not found: '.$image['name']);
                $results[] = ['name' => $image['name'], 'error' => 'file_not_found', 'message' => $this->failures->forException($missing, $context->classification), 'exception' => $missing];

                continue;
            }

            try {
                $analysis = $this->aiFacade->analyzeImage($image['path'], $prompt, Message::personOf($context->message), $model->options(self::MAX_TOKENS));
                $content = (string) ($analysis['content'] ?? '');
                if ('' === trim($content)) {
                    throw $this->noAnswer($analysis);
                }
                $results[] = [
                    'name' => $image['name'],
                    'content' => $content,
                    'provider' => $analysis['provider'] ?? null,
                    'model' => $analysis['model'] ?? null,
                ];
            } catch (\Exception $e) {
                $this->logger->error('FileAnalysisHandler: Vision analysis failed', [
                    'error' => $e->getMessage(),
                    'file' => $image['name'],
                    'image_index' => $index,
                ]);
                $results[] = ['name' => $image['name'], 'error' => 'analysis_failed', 'message' => $this->failures->forException($e, $context->classification), 'exception' => $e];
            }
        }

        return $results;
    }

    /**
     * The same two failures a text answer without visible text gets.
     *
     * @param array<string, mixed> $analysis
     */
    private function noAnswer(array $analysis): ProviderException
    {
        $provider = (string) ($analysis['provider'] ?? 'unknown');
        $context = ['model' => $analysis['model'] ?? null];

        return ($analysis['answer_cut'] ?? false)
            ? new ProviderException('The model ran out of room before it finished the answer.', $provider, ['error_code' => ChatFailureClassifier::OUTPUT_LIMIT_CODE] + $context)
            : new ProviderException('The AI model returned an empty response. Please try again or select a different model.', $provider, $context);
    }

    /**
     * An empty (or formerly injected) prompt in a live thread is evidence
     * for the previous question, not a request to describe the picture.
     * A first-turn drop with no history still asks for a description.
     *
     * @param list<array<string, mixed>> $images
     * @param array<int, mixed>          $thread
     */
    private function visionPrompt(AnalysisContext $context, array $images, array $thread): string
    {
        $userPrompt = trim($context->message->getText());
        if ($this->isGenericFileOnlyPrompt($userPrompt)) {
            $userPrompt = '';
        }

        if ('' !== $userPrompt) {
            return $userPrompt;
        }

        if ($this->threadHasPriorTurns($thread)) {
            return count($images) > 1
                ? 'The user attached these images as evidence for the conversation so far. Answer the previous question using the images. Do not describe or summarise the images unless that is what they asked.'
                : 'The user attached this image as evidence for the conversation so far. Answer the previous question using the image. Do not describe or summarise the image unless that is what they asked.';
        }

        return count($images) > 1
            ? 'Please describe this image in detail. The user uploaded several images in the same message — describe each one independently.'
            : 'Please describe this image in detail.';
    }

    private function isGenericFileOnlyPrompt(string $text): bool
    {
        if ('' === $text) {
            return true;
        }

        return \in_array(mb_strtolower($text), self::GENERIC_FILE_ONLY_PROMPTS, true);
    }

    /**
     * @param array<int, mixed> $thread
     */
    private function threadHasPriorTurns(array $thread): bool
    {
        foreach ($thread as $item) {
            if ($item instanceof Message && '' !== trim($item->getText())) {
                return true;
            }
            if (\is_array($item) && '' !== trim((string) ($item['content'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * One image keeps the legacy single-description output.
     *
     * @param list<array<string, mixed>> $results
     * @param list<array<string, mixed>> $images
     */
    private function combine(array $results, array $images): string
    {
        if (1 === count($results)) {
            return $results[0]['content'] ?? $results[0]['message'] ?? $this->failures->imageFailure();
        }

        $parts = [];
        foreach ($results as $index => $entry) {
            $position = $index + 1;
            $name = $entry['name'] ?? ($images[$index]['name'] ?? 'image '.$position);
            $body = $entry['content'] ?? $entry['message'] ?? $this->failures->imageFailure();
            $parts[] = "### Image {$position}: {$name}\n\n{$body}";
        }

        return implode("\n\n---\n\n", $parts);
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    private function throwIfEveryImageFailed(array $results): void
    {
        foreach ($results as $entry) {
            if (isset($entry['content'])) {
                return;
            }
        }
        foreach ($results as $entry) {
            if (($entry['exception'] ?? null) instanceof \Throwable) {
                throw $entry['exception'];
            }
        }
    }
}
