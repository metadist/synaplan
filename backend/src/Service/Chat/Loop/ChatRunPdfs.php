<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\File\GeneratedDocumentStore;
use App\Service\File\Office\DocumentCombineException;
use App\Service\File\Office\DocumentCombineService;
use App\Service\File\Office\DocumentExportService;

/**
 * A run turns a file of its chat into a PDF, or joins several into one.
 * Both make a new file in the chat and leave the sources as they are, so
 * neither asks for approval.
 */
final readonly class ChatRunPdfs
{
    public const EXPORT = 'export_pdf';
    public const COMBINE = 'combine_pdf';
    public const NAMES = [self::EXPORT, self::COMBINE];

    public const MAX_FILES = 20;

    public const NOT_IN_CHAT = 'That file_id is not a file of this chat. Call list_files to see the files and their IDs. Nothing was created.';
    public const NO_ENGINE = 'PDF conversion is not set up on this installation. Nothing was created; say so and offer the file as it is.';
    public const NOT_CONVERTED = 'This file could not be turned into a PDF. Nothing was created; tell the person so.';
    public const ALREADY_PDF = 'That file is a PDF already. Nothing was created.';
    public const TOO_FEW = 'Pass at least two different file_ids in "file_ids". Nothing was created.';
    public const TOO_MANY = 'Too many files for one PDF. Nothing was created.';
    public const UNSUPPORTED = 'Only office files (Word, Excel, PowerPoint) and PDFs can be joined. Nothing was created.';
    public const NOT_COMBINED = 'The files could not be joined into one PDF. Nothing was created; tell the person so.';
    public const NOT_SHOWN = 'The PDF could not be put into this chat. Tell the person so.';

    public function __construct(
        private ChatFileRepository $files,
        private DocumentExportService $export,
        private DocumentCombineService $combine,
        private GeneratedDocumentStore $store,
        private ChatRunReplyFiles $reply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => self::EXPORT,
                    'description' => 'Make a PDF copy of one office file of this chat (Word, Excel, PowerPoint). The file itself stays. '
                        .'The PDF is attached to your answer by itself. Returns the PDF\'s file_id.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'file_id' => ['type' => 'integer', 'description' => 'The file to convert, from list_files or a tool result.'],
                        ],
                        'required' => ['file_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => self::COMBINE,
                    'description' => 'Join two or more files of this chat (office files and PDFs) into one PDF, in the order given. The files themselves stay. '
                        .'The PDF is attached to your answer by itself. Returns the PDF\'s file_id.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'file_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The files to join, in reading order.'],
                            'filename' => ['type' => 'string', 'description' => 'A short name for the PDF without the extension.'],
                        ],
                        'required' => ['file_ids'],
                    ],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, string $name, array $args): ChatToolResult
    {
        return self::EXPORT === $name ? $this->exportOne($scope, $state, $args) : $this->join($scope, $state, $args);
    }

    /** @param array<string, mixed> $args */
    private function exportOne(ChatRunScope $scope, ChatRunState $state, array $args): ChatToolResult
    {
        $source = $this->inChat($scope, $args['file_id'] ?? null);
        if (null === $source) {
            return ChatToolResult::failed(self::NOT_IN_CHAT);
        }
        if ('pdf' === strtolower($source->getFileType())) {
            return ChatToolResult::failed(self::ALREADY_PDF);
        }
        if (!$this->export->isEnabled()) {
            return ChatToolResult::failed(self::NO_ENGINE);
        }
        $path = $this->export->exportToPdf($source);
        $pdf = null === $path ? null : $this->store->storePdfFor($source, $path, $source->getFileText(), null !== $state->incognito, ownerId: $state->userId);
        if (null === $pdf) {
            return ChatToolResult::failed(self::NOT_CONVERTED);
        }

        return $this->made($state, $pdf);
    }

    /** @param array<string, mixed> $args */
    private function join(ChatRunScope $scope, ChatRunState $state, array $args): ChatToolResult
    {
        $raw = \is_array($args['file_ids'] ?? null) ? $args['file_ids'] : [];
        $ids = [];
        foreach ($raw as $id) {
            if (is_numeric($id) && (int) $id > 0 && !\in_array((int) $id, $ids, true)) {
                $ids[] = (int) $id;
            }
        }
        if (\count($ids) < 2) {
            return ChatToolResult::failed(self::TOO_FEW);
        }
        if (\count($ids) > self::MAX_FILES) {
            return ChatToolResult::failed(self::TOO_MANY);
        }
        // Every file is checked against the chat here: the service below only knows the owner.
        $ofOthers = [];
        foreach ($ids as $id) {
            $file = $this->inChat($scope, $id);
            if (null === $file) {
                return ChatToolResult::failed(self::NOT_IN_CHAT);
            }
            if ($file->getUserId() !== $state->userId) {
                $ofOthers[] = $file;
            }
        }

        $name = \is_string($args['filename'] ?? null) ? trim(preg_replace('/[^\p{L}\p{N} _-]+/u', ' ', $args['filename']) ?? '') : '';
        try {
            $pdf = $this->combine->combineToPdf($scope->user, $ids, '' !== $name ? mb_substr($name, 0, 80) : null, ofOthers: $ofOthers);
        } catch (DocumentCombineException $e) {
            return ChatToolResult::failed(match ($e->reason) {
                'too_few' => self::TOO_FEW,
                'too_many' => self::TOO_MANY,
                'not_found' => self::NOT_IN_CHAT,
                'unsupported' => self::UNSUPPORTED,
                'engine_required' => self::NO_ENGINE,
                default => self::NOT_COMBINED,
            });
        }

        return $this->made($state, $pdf);
    }

    private function made(ChatRunState $state, File $pdf): ChatToolResult
    {
        if (!$this->reply->attach($state, $pdf)) {
            return ChatToolResult::failed(self::NOT_SHOWN);
        }

        return ChatToolResult::text("Created in this chat:\n".ChatRunReplyFiles::line($pdf))->named($pdf->getFileName(), 'document');
    }

    private function inChat(ChatRunScope $scope, mixed $id): ?File
    {
        if (!is_numeric($id) || (int) $id <= 0) {
            return null;
        }

        return $scope->file($this->files, (int) $id);
    }
}
