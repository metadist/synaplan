<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\File\GeneratedDocumentStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A run writes an office or text file into its own chat. The file is built
 * by the same store the classic document turn uses and is attached to the
 * run's answer, so it shows there and later tools find it by its ID. Nothing
 * leaves the chat, so this never asks for approval.
 */
final readonly class ChatRunDocuments
{
    public const NAME = 'create_document';

    public const FORMATS = ['docx', 'xlsx', 'pptx', 'csv', 'txt', 'md'];
    /** Characters of content one call may pass; a longer text is refused, never cut. */
    public const MAX_CHARS = 200_000;

    public const NO_CONTENT = 'Pass the full text of the document in "content". Nothing was created.';
    public const TOO_LONG = 'The content is too long for one document. Split it into several documents. Nothing was created.';
    public const BAD_FORMAT = 'Unknown format. Use one of: docx, xlsx, pptx, csv, txt, md. Nothing was created.';
    public const NOT_STORED = 'The document could not be written. Nothing was created; tell the person so.';
    public const NO_PDF = 'A PDF copy could not be made here; only the file above exists.';

    private const NAME_CHARS = 80;
    private const DEFAULT_NAME = 'document';

    public function __construct(
        private GeneratedDocumentStore $store,
        private MessageRepository $messages,
        private EntityManagerInterface $em,
    ) {
    }

    /** @return array<string, mixed> */
    public function declaration(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => self::NAME,
                'description' => 'Create a file in this chat: Word (docx), Excel (xlsx), PowerPoint (pptx), CSV, plain text or Markdown. '
                    .'Write "content" as Markdown for docx, txt and md (headings, lists, tables, bold), as CSV text with a header row for xlsx and csv, '
                    .'and as Markdown for pptx where every "# " heading starts a new slide. Pass the whole text; nothing is added to it. '
                    .'The file shows under your answer by itself: do not paste the whole file there, but still answer a question the person asked in a few sentences. Returns the file_id, which other tools take.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string', 'description' => 'A short name without the extension, e.g. "Partner programme concept".'],
                        'format' => ['type' => 'string', 'enum' => self::FORMATS],
                        'content' => ['type' => 'string', 'description' => 'The full content of the file.'],
                        'also_pdf' => ['type' => 'boolean', 'description' => 'Also make a PDF copy. Only when the person asked for a PDF.'],
                    ],
                    'required' => ['filename', 'format', 'content'],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunState $state, array $args): ChatToolResult
    {
        $format = strtolower(trim(\is_string($args['format'] ?? null) ? $args['format'] : ''));
        if (!\in_array($format, self::FORMATS, true)) {
            return ChatToolResult::failed(self::BAD_FORMAT);
        }
        $content = \is_string($args['content'] ?? null) ? $args['content'] : '';
        if ('' === trim($content)) {
            return ChatToolResult::failed(self::NO_CONTENT);
        }
        if (mb_strlen($content) > self::MAX_CHARS) {
            return ChatToolResult::failed(self::TOO_LONG);
        }
        $incoming = $this->turnMessage($state, $state->incomingMessageId, 'IN');
        if (null === $incoming) {
            return ChatToolResult::failed(self::NOT_STORED);
        }

        $wantsPdf = true === ($args['also_pdf'] ?? false);
        $bundle = $this->store->store([
            'filename' => self::name($args['filename'] ?? null).'.'.$format,
            'content' => $content,
            'extension' => $format,
            // Always set: without it the store guesses from the chat's text.
            'export' => $wantsPdf ? 'pdf' : 'none',
        ], $incoming);
        if (null === $bundle) {
            return ChatToolResult::failed(self::NOT_STORED);
        }

        $shown = $this->turnMessage($state, $state->replyMessageId, 'OUT') ?? $incoming;
        $lines = [];
        foreach ($bundle->files() as $file) {
            $shown->addFile($file);
            $lines[] = self::line($file);
        }
        $this->em->flush();

        $text = "Created in this chat:\n".implode("\n", $lines);
        if ($wantsPdf && null === $bundle->export) {
            $text .= "\n".self::NO_PDF;
        }

        return ChatToolResult::text($text)->named($bundle->source->getFileName(), 'document');
    }

    /** The message of this run's turn, when it is this person's and in this chat. */
    private function turnMessage(ChatRunState $state, ?int $id, string $direction): ?Message
    {
        $message = null === $id || $id <= 0 ? null : $this->messages->find($id);
        if (!$message instanceof Message
            || $message->getUserId() !== $state->userId
            || $message->getChatId() !== $state->chatId
            || $direction !== $message->getDirection()) {
            return null;
        }

        return $message;
    }

    private static function line(File $file): string
    {
        return sprintf('- %s · file_id %d', $file->getFileName(), (int) $file->getId());
    }

    /** One line of letters, digits, spaces, `-` and `_`; anything else never reaches a path. */
    private static function name(mixed $raw): string
    {
        $name = \is_string($raw) ? $raw : '';
        $name = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', trim($name));
        $name = (string) preg_replace('/[^\p{L}\p{N} _-]+/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $name = mb_substr($name, 0, self::NAME_CHARS);

        return '' === trim($name) ? self::DEFAULT_NAME : trim($name);
    }
}
