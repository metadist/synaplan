<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Entity\Message;
use App\Service\Agent\Policy\AssistantPlanLimits;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Exception\StreamCancelledException;
use App\Service\File\DocumentImageCatalog;
use App\Service\File\FileGenerationEnvelope;
use App\Service\File\GeneratedDocumentBundle;
use App\Service\File\GeneratedDocumentStore;
use App\Service\File\UnreadSourceGuard;
use App\Service\Message\Classification\AttachedDocumentRequest;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Execution\StepFiles;
use App\Service\Multitask\Execution\TaskFileText;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Execution\TurnStop;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;
use App\Service\Prompt\FileAsData;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Vision\VisionAttachmentEncoder;
use Psr\Log\LoggerInterface;

/**
 * `document_generation` runner — produces an Office document (DOCX/XLSX/PPTX/CSV)
 * by reusing the existing legacy generation path ({@see ChatHandler} with the
 * `officemaker` topic + {@see \App\Service\File\DocumentGeneratorService}). The
 * v1 rule holds: no new generation code, just an adapter.
 *
 * Without this runner the DAG fails a `document_generation` node ("no runner for
 * capability"), shows a FAILED task card, and only the all-failed legacy
 * fallback actually produces the file — so the user sees an error *and* gets the
 * document. This adapter makes the node succeed and surface the file directly.
 *
 * Model selection, the LLM call, the JSON→OOXML conversion and disk persistence
 * all stay inside ChatHandler (resolved for the message owner).
 *
 * The model's answer is read as a stream. A long document takes minutes to
 * write, and a call that waits for the whole answer sends no byte until the
 * end, so the provider's idle limit cut it off (60 seconds at Google). When
 * the model fails all the same, the step can be run again with another one
 * ({@see ModelFallbackRunner}).
 */
final readonly class DocumentGenerationRunner implements TaskRunner, ModelFallbackRunner
{
    /** A document illustrated by a whole gallery is not what the planner means. */
    private const MAX_UPSTREAM_IMAGES = 4;

    /** Names no format the detectors read: "Word file" is none of their phrases. */
    public const NO_QUESTION = 'Nobody can answer a question from this step of a plan, so do not ask which format to use: take the format the request names, or write a Word file if it names none.';

    public function __construct(
        private ChatHandler $handler,
        private LoggerInterface $logger,
        private UnreadSourceGuard $unreadSourceGuard,
        private ?InputFileText $fileText = null,
        private ?GeneratedDocumentStore $documents = null,
        private DocumentFailure $failures = new DocumentFailure(),
        private ?TurnStop $stop = null,
        private ?VisionAttachmentEncoder $vision = null,
    ) {
    }

    public function supportedCapabilities(): array
    {
        return [Capability::DocumentGeneration];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(Capability::DocumentGeneration, 'Generate a file the user asked to receive (CSV/XLSX/DOCX/PPTX/TXT/MD), including "save it into a text file". Word documents support a real table of contents — when the user asks for one, keep that wish in the prompt input (e.g. "with a table of contents").'),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        return $this->attempt($node, $context, null);
    }

    public function runWithModel(TaskNode $node, NodeContext $context, int $modelId): NodeResult
    {
        return $this->attempt($node, $context, $modelId);
    }

    /**
     * @param int|null $modelId the model to use; null leaves the choice to the handler
     */
    private function attempt(TaskNode $node, NodeContext $context, ?int $modelId): NodeResult
    {
        $inputs = $context->resolveInputs($node);
        $prompt = $this->stringInput($inputs['prompt'] ?? $inputs['text'] ?? null) ?? (string) $context->message->getText();
        if ('' === trim($prompt)) {
            return NodeResult::failed('no prompt for document_generation');
        }
        $prompt .= DocumentStepSource::earlierText($node, $context, $prompt);

        [$prompt, $documentBody] = $this->promptFor($prompt, $context);

        $language = is_string($context->classification['language'] ?? null)
            ? $context->classification['language']
            : ($context->message->getLanguage() ?: 'en');

        $refusal = $this->unreadSourceGuard->refusalFor(
            (string) $context->message->getText(),
            $context->classification['url_pages_read'] ?? null,
            $language,
        );
        if (null !== $refusal) {
            return NodeResult::ok($refusal, [], [
                'document_generation' => [
                    'created' => false,
                    'reason' => 'source_unread',
                ],
            ]);
        }

        $copied = $this->copyAttachedText($context, $language);
        if (null !== $copied) {
            return $copied;
        }

        return $this->fromModel($node, $context, $prompt, $documentBody, $language, $inputs, $modelId);
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private function fromModel(TaskNode $node, NodeContext $context, string $prompt, string $documentBody, string $language, array $inputs, ?int $modelId): NodeResult
    {
        $uploadsRead = DocumentStepSource::uploadsRead($node, $context);
        $synthetic = $this->syntheticMessage($context, $prompt, $language, $uploadsRead);
        $unread = $this->attachStepFiles($synthetic, $node, $context, $inputs);
        if ([] !== $unread && '' === trim($synthetic->getAllFilesText())) {
            return NodeResult::failed('Synaplan found no text in '.InputFileText::listNames($unread).'. No document was made.');
        }
        $this->withoutAQuestion($synthetic);

        // Force the officemaker topic so ChatHandler loads the file-generation
        // prompt (the one that emits {"BFILEPATH":...,"BFILETEXT":...}) and the
        // DocumentGeneratorService turns it into a real OOXML file.
        $classification = [
            'topic' => 'officemaker',
            'intent' => 'document_generation',
            'language' => $language,
        ];
        if (null !== $modelId) {
            $classification['model_id'] = $modelId;
        }

        $options = [
            'disable_memories' => true,
            'document_body' => $documentBody,
            FileAsData::OPTION => TaskFileText::isUnattended($context),
            // The document of an incognito chat stays as ephemeral as the session.
            'incognito' => !empty($context->options['incognito']),
            // A heartbeat makes the handler read the answer as a stream, so
            // a long document never sits silent past the provider's idle
            // limit. Each beat asks whether the person pressed Stop: nothing
            // of this answer is shown, so no relay would notice it. The
            // document tool loop beats after each tool step and before it
            // stores the file.
            'heartbeat' => function () use ($context): void {
                $this->stop?->check($context);
            },
        ];
        $upstreamImages = $this->upstreamImagePaths($node, $context, $inputs, $uploadsRead ? DocumentStepSource::pictures($context->message) : []);
        if ([] !== $upstreamImages) {
            // Hand the pictures produced by an upstream node to the officemaker
            // prompt, so a document can embed the image the same turn generated
            // instead of guessing a marker for it (#1382).
            $options['document_images'] = $upstreamImages;
        }

        try {
            // disable_memories: an intermediate generation node must not trigger
            // memory extraction on the synthetic prompt.
            $result = $this->handler->handle($synthetic, $context->thread, $classification, null, $options);
        } catch (StreamCancelledException $e) {
            // Stop ends the whole turn. It is not a failure of this step.
            throw $e;
        } catch (\Throwable $e) {
            // A provider may wrap what the stream callback threw into an
            // error of its own. Stop is still Stop.
            $this->stop?->check($context);
            $this->logger->warning('DocumentGenerationRunner: handler threw', [
                'error' => $e->getMessage(),
                'model_id' => $modelId,
            ]);

            return $this->seeing($synthetic, $this->failures->thrown($e, $language, $modelId));
        }

        $metadata = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
        $usedModelId = is_int($metadata['model_id'] ?? null) ? $metadata['model_id'] : null;
        if (!($result['success'] ?? true)) {
            $this->logger->warning('DocumentGenerationRunner: handler failed', [
                'error' => is_string($result['error'] ?? null) ? $result['error'] : '',
                'model_id' => $usedModelId ?? $modelId,
            ]);

            return $this->seeing($synthetic, $this->failures->noFile($language, $modelId, $usedModelId));
        }

        $descriptor = $this->fileDescriptor($metadata);
        if (null === $descriptor) {
            // The handler returned success but carried no usable file — e.g. a
            // prose-wrapped or malformed envelope that could not be salvaged.
            // Surface why in the worker log instead of failing the node
            // silently (#1406), mirroring MediaGenerationRunner.
            $this->logger->warning('DocumentGenerationRunner: node produced no file', [
                'node_id' => $node->id,
                'metadata_error' => is_scalar($metadata['error'] ?? null) ? $metadata['error'] : null,
                'metadata_keys' => array_keys($metadata),
            ]);

            return $this->seeing($synthetic, $this->withoutFile($metadata, $language, $modelId, $usedModelId));
        }

        $filename = is_string($metadata['generated_file']['filename'] ?? null) ? $metadata['generated_file']['filename'] : 'document';

        return NodeResult::ok($this->createdText($filename, $unread), [$descriptor], $metadata);
    }

    /**
     * Files an earlier step read from a folder reach the document like
     * uploads: attached, with their text. Returns the ones whose text could
     * not be read.
     *
     * @param array<string, mixed> $inputs already-resolved node inputs
     *
     * @return list<string>
     */
    private function attachStepFiles(Message $message, TaskNode $node, NodeContext $context, array $inputs): array
    {
        return $this->fileText?->attachTo($message, StepFiles::of($node, $context, $inputs), imagesAsText: true) ?? [];
    }

    /**
     * @param list<string> $unread files left out because no text was found
     */
    private function createdText(string $filename, array $unread): string
    {
        $text = 'Document created: '.$filename;

        return [] === $unread ? $text : $text.'. No text was found in '.InputFileText::listNames($unread).', so it is not in the document.';
    }

    /**
     * Build a node file descriptor from the handler metadata. ChatHandler
     * reports the file under `generated_file` (relative path); fall back to the
     * legacy `file` channel (already an API path) for robustness.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array{path: string, type: string, local_path: string|null}|null
     */
    private function fileDescriptor(array $metadata): ?array
    {
        $generated = $metadata['generated_file'] ?? null;
        if (is_array($generated) && is_string($generated['path'] ?? null) && '' !== $generated['path']) {
            return [
                'path' => '/api/v1/files/uploads/'.$generated['path'],
                'type' => 'document',
                'local_path' => $generated['path'],
            ];
        }

        $file = $metadata['file'] ?? null;
        if (is_array($file) && is_string($file['path'] ?? null) && '' !== $file['path']) {
            return [
                'path' => $file['path'],
                'type' => is_string($file['type'] ?? null) ? $file['type'] : 'document',
                'local_path' => is_string($metadata['local_path'] ?? null) ? $metadata['local_path'] : null,
            ];
        }

        return null;
    }

    /**
     * Upload-dir-relative paths of the images this node may embed: the ones the
     * planner wired explicitly (`inputs.images` / `inputs.image`) plus every
     * image any node it depends on produced.
     *
     * @param array<string, mixed>       $inputs   already-resolved node inputs
     * @param list<array<string, mixed>> $pictures uploaded pictures that are no longer attached
     *
     * @return list<string>
     */
    private function upstreamImagePaths(TaskNode $node, NodeContext $context, array $inputs, array $pictures = []): array
    {
        $descriptors = $pictures;
        foreach (['images', 'image'] as $key) {
            $value = $inputs[$key] ?? null;
            if (is_array($value)) {
                $descriptors = array_merge($descriptors, isset($value['path']) ? [$value] : $value);
            }
        }

        foreach ($node->dependsOn as $dependencyId) {
            $result = $context->getResult($dependencyId);
            if (null !== $result) {
                $descriptors = array_merge($descriptors, $result->files);
            }
        }

        $paths = [];
        foreach ($descriptors as $descriptor) {
            if (!is_array($descriptor)) {
                continue;
            }

            $relative = $this->relativeImagePath($descriptor);
            if (null !== $relative && !in_array($relative, $paths, true)) {
                $paths[] = $relative;
            }
        }

        return array_slice($paths, 0, self::MAX_UPSTREAM_IMAGES);
    }

    /**
     * @param array<string, mixed> $descriptor node file descriptor
     */
    private function relativeImagePath(array $descriptor): ?string
    {
        $relative = is_string($descriptor['local_path'] ?? null) ? $descriptor['local_path'] : null;
        if (null === $relative || '' === trim($relative)) {
            $relative = is_string($descriptor['path'] ?? null) ? $descriptor['path'] : null;
        }

        if (null === $relative || '' === trim($relative)) {
            return null;
        }

        $servePrefix = '/api/v1/files/uploads/';
        if (str_starts_with($relative, $servePrefix)) {
            $relative = substr($relative, strlen($servePrefix));
        }

        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($extension, DocumentImageCatalog::SUPPORTED_EXTENSIONS, true)) {
            return null;
        }

        return ltrim($relative, '/');
    }

    /**
     * Format rules and assistant instructions are for the model only.
     * Recovery copies `$documentBody`, the plan before those additions.
     *
     * @return array{0: string, 1: string}
     */
    private function promptFor(string $prompt, NodeContext $context): array
    {
        $documentBody = $prompt;
        // A format named in the original request ("als Excel") wins even when
        // the planner's prompt no longer mentions it (#2051).
        $namedFormat = FileGenerationEnvelope::requestedFormat((string) $context->message->getText());
        if (null !== $namedFormat) {
            $prompt .= "\n\nThe file MUST be a .{$namedFormat} file (the user explicitly asked for this format).";
        }

        return [$this->withAssistantInstructions($prompt, $context), $documentBody];
    }

    /**
     * Asked for a file without a format the step can read ("als Datei") and
     * with nothing attached, the document model asks which format to use. A
     * question from a step of a plan reaches nobody: the step fails without a
     * file, and so does every other model tried after it. The step therefore
     * tells the model not to ask. The sentence names no format the detectors
     * read, so a wish they do not know ("als PDF", "als txt") still decides.
     */
    private function withoutAQuestion(Message $synthetic): void
    {
        if (!$synthetic->getFiles()->isEmpty() || '' !== $synthetic->getFilePath()
            || null !== FileGenerationEnvelope::requestedFormat((string) $synthetic->getText())) {
            return;
        }

        $synthetic->setText($synthetic->getText()."\n\n".self::NO_QUESTION);
    }

    /**
     * Keep the officemaker envelope contract, and still hand the assistant's
     * template to the model that writes the file body.
     */
    private function withAssistantInstructions(string $prompt, NodeContext $context): string
    {
        $profile = $context->options['runtime_profile'] ?? $context->classification['runtime_profile'] ?? null;
        $instructions = AssistantPlanLimits::instructions($profile instanceof RuntimeProfile ? $profile : null);
        if (null === $instructions) {
            return $prompt;
        }

        return $prompt."\n\nFollow these assistant instructions for the file content. Still answer with the file envelope only.\n".$instructions;
    }

    /**
     * @param bool $uploadsRead an earlier step already read the uploads
     *                          ({@see DocumentStepSource::keepsUpload()})
     */
    private function syntheticMessage(NodeContext $context, string $prompt, string $language, bool $uploadsRead): Message
    {
        $source = $context->message;
        $request = (string) $source->getText();
        $m = new Message();
        $m->forTurnOf($source);
        $m->setText($prompt);
        $m->setLanguage($language);
        $m->setDirection('IN');
        if (!$uploadsRead || DocumentStepSource::keepsUpload($source->getFileType(), '', $source->getFilePath(), $request)) {
            $m->setFile($source->getFile());
            $m->setFilePath($source->getFilePath());
            $m->setFileType($source->getFileType());
            $m->setFileText($source->getFileText());
        }
        foreach ($source->getFiles() as $file) {
            if (!$uploadsRead || DocumentStepSource::keepsUpload($file->getFileType() ?: '', $file->getFileName(), '', $request)) {
                $m->addFile($file);
            }
        }

        // ChatHandler builds the output filename from the message id and needs a
        // non-null int. This synthetic message is never persisted, so assign a
        // unique pseudo-id (reflection; entity has no setId) to keep filenames
        // unique across concurrent nodes.
        $realId = $context->message->getId();
        try {
            $ref = new \ReflectionProperty(Message::class, 'id');
            $ref->setValue($m, $realId ?? random_int(1, 2_000_000_000));
        } catch (\Throwable) {
            // If reflection ever fails, the handler will surface a clear error.
        }

        return $m;
    }

    private function stringInput(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            $parts = array_filter($value, 'is_string');

            return [] === $parts ? null : implode("\n\n", $parts);
        }

        return null;
    }

    /**
     * A document that includes an image is made again only by a model that
     * can see. A text-only model would be replaced by the configured image
     * model, which may be the one that just stalled.
     */
    private function seeing(Message $message, NodeResult $result): NodeResult
    {
        if (null === $this->vision || !$this->vision->hasAttachedImages($message)) {
            return $result;
        }
        $failure = $result->metadata[ModelFallbackRunner::META_FAILURE] ?? null;
        if (!\is_array($failure)) {
            return $result;
        }
        $failure['features'] = ['vision'];

        return new NodeResult(
            $result->status,
            $result->text,
            $result->files,
            array_merge($result->metadata, [ModelFallbackRunner::META_FAILURE => $failure]),
            $result->error,
        );
    }

    /**
     * The model's document could not be written: that is our error, and
     * another model would run into it too. Anything else without a file is
     * an answer the model got wrong, and another model may get it right.
     *
     * @param array<string, mixed> $metadata the handler's metadata
     */
    private function withoutFile(array $metadata, string $language, ?int $modelId, ?int $usedModelId): NodeResult
    {
        $reason = is_array($metadata['document_generation'] ?? null) ? ($metadata['document_generation']['reason'] ?? null) : null;

        return ChatDocumentOutput::REASON_NOT_STORED === $reason
            ? $this->failures->notWritten($language)
            : $this->failures->noFile($language, $modelId, $usedModelId);
    }

    /**
     * A long attached document is already the file. Retyping it in the model
     * times out or keeps a fragment, so the extracted text is written directly.
     */
    private function copyAttachedText(NodeContext $context, string $language): ?NodeResult
    {
        if (null === $this->documents) {
            return null;
        }
        $message = $context->message;
        $this->ensureDocumentText($message);
        $action = AttachedDocumentRequest::copyAction($message);
        if ('skip' === $action) {
            return null;
        }
        if ('empty' === $action) {
            return NodeResult::failed('The attached document has no readable text, so no new file was created.');
        }

        $body = AttachedDocumentRequest::sourceText($message);
        $base = $this->sourceBaseName($message);
        $fileData = [
            'filename' => $base.'.docx',
            'content' => $body,
            'extension' => 'docx',
        ];
        if (AttachedDocumentRequest::wantsPdf((string) $message->getText())) {
            $fileData['export'] = 'pdf';
        }
        $this->logger->info('DocumentGenerationRunner: writing the attached document text without retyping it', [
            'chars' => mb_strlen($body),
        ]);
        $bundle = $this->documents->store($fileData, $message);
        if (null === $bundle) {
            return $this->failures->notWritten($language);
        }

        return $this->resultFromBundle($bundle);
    }

    private function ensureDocumentText(Message $message): void
    {
        if (null === $this->fileText) {
            return;
        }
        foreach ($message->getFiles() as $file) {
            $this->fileText->ensure($file);
        }
    }

    private function sourceBaseName(Message $message): string
    {
        foreach ($message->getFiles() as $file) {
            $name = pathinfo($file->getFileName(), PATHINFO_FILENAME);
            if ('' !== $name) {
                $safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $name) ?? '';

                return '' !== $safe ? $safe : 'document';
            }
        }

        return 'document';
    }

    private function resultFromBundle(GeneratedDocumentBundle $bundle): NodeResult
    {
        $primary = $bundle->primary();
        $relative = ltrim($primary->getFilePath(), '/');

        return NodeResult::ok('Document created: '.$primary->getFileName(), [[
            'path' => '/api/v1/files/uploads/'.$relative,
            'type' => 'document',
            'local_path' => $relative,
        ]], [
            'generated_file' => [
                'filename' => $primary->getFileName(),
                'path' => $primary->getFilePath(),
                'type' => $primary->getFileType(),
            ],
            'document_generation' => ['created' => true, 'source' => 'attached_text'],
        ]);
    }
}
