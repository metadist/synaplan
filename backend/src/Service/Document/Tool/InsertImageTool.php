<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\WordBlock;

final class InsertImageTool extends AbstractDocumentTool
{
    /** What the Word writer takes; any other format makes it throw. */
    private const WRITABLE = [IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_PNG];

    public function __construct(
        private readonly DocumentFileAccess $access,
    ) {
    }

    public function name(): string
    {
        return 'insert_image';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Insert an image of the person. Word: a block. Slides: image reference on a slide.', [
            'reference' => ['type' => 'string', 'description' => 'file:ID of an image from the list of available images'],
            'slide' => ['type' => 'integer'],
        ], ['reference']);
    }

    public function appliesTo(): array
    {
        return [DocumentKind::DOCX, DocumentKind::PPTX];
    }

    public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        if (null !== $session->word()) {
            $path = $this->imagePath($session, $input['reference'] ?? null);
            if (null === $path) {
                return DocumentToolResult::error('Nothing was inserted: this image is not available. Use a file:ID from the list of available images.', 'processing.documentStepFailed', ['name' => $this->name()]);
            }
            $session->word()->blocks[] = new WordBlock(uniqid('img_', true), WordBlock::TYPE_IMAGE, ['path' => $path]);

            return DocumentToolResult::ok('Image block added', 'processing.documentStepInsertImage');
        }
        $deck = $session->deck();
        if (null === $deck) {
            return DocumentToolResult::error('Not a document that accepts images', 'processing.documentStepWrongKind');
        }
        $index = (int) ($input['slide'] ?? 0);
        if (!isset($deck->slides[$index])) {
            return DocumentToolResult::error('Unknown slide', 'processing.documentStepUnknownSlide');
        }
        $refs = $deck->slides[$index]['imageReferences'] ?? [];
        if (!is_array($refs)) {
            $refs = [];
        }
        $refs[] = (string) ($input['reference'] ?? '');
        $deck->slides[$index]['imageReferences'] = $refs;

        return DocumentToolResult::ok('Image added to slide', 'processing.documentStepInsertImage');
    }

    /** The document stores a path, so it is only ever one that was looked up here. */
    private function imagePath(DocumentSession $session, mixed $reference): ?string
    {
        if (!is_string($reference) || 1 !== preg_match('/^(?:\{\{IMAGE:)?file:(\d+)(?:\}\})?$/', trim($reference), $match)) {
            return null;
        }
        $file = $this->access->find($session, (int) $match[1]);
        $path = null !== $file ? $this->access->path($file) : null;

        return null !== $path && in_array(@exif_imagetype($path), self::WRITABLE, true) ? $path : null;
    }
}
