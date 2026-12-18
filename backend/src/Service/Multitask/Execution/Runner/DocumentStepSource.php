<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Entity\Message;
use App\Model\FileCategory;
use App\Service\Document\DocumentKind;
use App\Service\File\FileTypeResolver;
use App\Service\Message\Classification\AttachedDocumentRequest;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\UpstreamHandover;
use App\Service\Multitask\Plan\TaskNode;

/**
 * What a document step writes from when earlier steps of the plan made the
 * text.
 *
 * "Summarize the attached contract and put the summary as a Word document
 * into my Dropbox": the file analysis wrote the summary, and the Word file
 * held the contract word for word. The document step got the upload again,
 * beside or instead of the summary, and the model copied the upload. Now the
 * text an earlier step made reaches the document step even when the plan did
 * not splice it in, and an upload an analysis step already read is not
 * attached a second time. A picture is still offered to embed, without the
 * text read from it. An office file the step can edit stays, unless the
 * person asked for a summary or a translation, which is a new file.
 */
final class DocumentStepSource
{
    private function __construct()
    {
    }

    /**
     * The text of every dependency that made text and no file, when the
     * prompt does not carry it yet. A step that made files (a folder read,
     * a picture) hands those over as files; its text is only a status line.
     */
    public static function earlierText(TaskNode $node, NodeContext $context, string $prompt): string
    {
        $missing = [];
        foreach ($node->dependsOn as $dependency) {
            $result = $context->getResult($dependency);
            if (null === $result || !$result->isSuccessful() || [] !== $result->files) {
                continue;
            }
            $text = trim((string) $result->text);
            if ('' !== $text && !str_contains($prompt, $text)) {
                $missing[$dependency] = $text;
            }
        }
        if ([] === $missing) {
            return '';
        }

        return "\n\n---\nText from the earlier steps of this request. Build the file from it, as the request above says."
            .UpstreamHandover::renderBlocks($missing);
    }

    /** Whether a step this one depends on already read the turn's uploads. */
    public static function uploadsRead(TaskNode $node, NodeContext $context): bool
    {
        foreach ($node->dependsOn as $dependency) {
            $result = $context->getResult($dependency);
            if (null !== $result && $result->isSuccessful() && true === ($result->metadata[FileAnalysisRunner::META_READ_UPLOADS] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * After an analysis read the uploads, only an office file the step can
     * edit in place stays attached, and not for a summary or a translation.
     */
    public static function keepsUpload(string $type, string $name, string $path, string $request): bool
    {
        return null !== DocumentKind::fromExtension(FileTypeResolver::resolveExtension($type, $name, $path))
            && !AttachedDocumentRequest::asksToSummarize($request);
    }

    /**
     * The uploaded pictures, as descriptors the document may embed.
     *
     * @return list<array{local_path: string}>
     */
    public static function pictures(Message $message): array
    {
        $pictures = [];
        foreach ($message->getFiles() as $file) {
            if (FileCategory::Image === FileTypeResolver::resolveCategory($file->getFileType() ?: '', $file->getFileName())) {
                $pictures[] = ['local_path' => $file->getFilePath()];
            }
        }
        if ($message->getFile() > 0 && FileCategory::Image === FileTypeResolver::resolveCategory($message->getFileType(), '', $message->getFilePath())) {
            $pictures[] = ['local_path' => $message->getFilePath()];
        }

        return $pictures;
    }
}
