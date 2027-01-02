<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\File\DocumentImageCatalog;
use App\Service\File\GeneratedDocumentBundle;
use App\Service\File\GeneratedDocumentStore;

/**
 * A run writes an office or text file into its own chat. The file is built
 * by the same store the classic document turn uses and is attached to the
 * run's answer, so it shows there and later tools find it by its ID. Nothing
 * leaves the chat, so this never asks for approval. A Word or PowerPoint file
 * takes pictures of this chat by their file ID; a picture the run may not
 * see refuses the file, so the person never gets one without the picture
 * the answer promises.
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
    public const FOREIGN = 'The content holds blocks that are not part of a document (tags such as <system_…> or <user_…>). Pass only the text the person should read in the file. Nothing was created.';
    public const NO_PDF = 'A PDF copy could not be made here; only the file above exists.';
    public const NOT_A_PICTURE = 'file_id %d is not a picture in this chat. Use the file_id of a picture listed in this chat or one you made in this run. Nothing was created.';
    public const PICTURES_ONLY_IN_OFFICE = 'Pictures go only into docx or pptx. Remove the {{IMAGE:…}} lines or choose docx or pptx. Nothing was created.';
    public const PICTURES_LEFT_OUT = 'The file does NOT show this picture: %s. A web address stands in it as a link. Your answer must say that the picture is missing. It gets in when the person attaches the picture itself here; do not ask them for an address.';
    public const PICTURE_BY_ID = 'Name a picture of this chat by its number, as {{IMAGE:file:<file_id>}}, and one the person gave as a web address as ![name](address). Nothing was created.';

    /** The formats a picture can be placed in. */
    private const PICTURE_FORMATS = ['docx', 'pptx'];
    private const PICTURE_MARKER = '/\{\{IMAGE:(?:file:(\d+)}})?/i';

    /** What a new document can take the place of: an earlier one or its PDF copy, never a picture that stands in it. */
    private const DRAFT_FORMATS = [...self::FORMATS, 'pdf'];

    private const NAME_CHARS = 80;
    /**
     * A pair of tags that speaks as the system, the person or the assistant
     * (`<system_acknowledgement>…</system_acknowledgement>`): text a model
     * made up around its answer, never a line of a document. A plain
     * `<system>` in a text about markup is left alone, and so is a tag the
     * person wrote in this chat themselves.
     */
    private const FOREIGN_BLOCK = '/<((?:system|user|assistant|human)[_-][a-z_-]{2,40})>.*?<\/\1>/is';
    private const DEFAULT_NAME = 'document';

    public function __construct(
        private GeneratedDocumentStore $store,
        private ChatRunReplyFiles $reply,
        private ChatFileRepository $files,
        private DocumentImageCatalog $pictures,
        private ChatRunDrafts $drafts,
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
                    .'To place a picture of this chat in a docx or pptx (one you made with create_image too), write {{IMAGE:file:<file_id>}} on its own line where it goes. '
                    .'A picture the person gave as a web address goes into a docx as ![name](address), never as {{IMAGE:…}}. '
                    .'The file is attached to your answer by itself: do not paste the whole file there, but still answer a question the person asked in a few sentences. Returns the file_id, which other tools take. '
                    .'Not for a changed or translated version of a Word, Excel or PowerPoint file of this chat: edit_document, when it is listed, makes that copy and keeps how the file looks. '
                    .'When you write a file of this same answer anew, name the earlier one in "replaces_file_ids": it is removed and only the new one shows.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string', 'description' => 'A short name without the extension, e.g. "Partner programme concept".'],
                        'format' => ['type' => 'string', 'enum' => self::FORMATS],
                        'content' => ['type' => 'string', 'description' => 'The full content of the file.'],
                        'also_pdf' => ['type' => 'boolean', 'description' => 'Also make a PDF copy. Only when the person asked for a PDF.'],
                        'replaces_file_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'description' => 'Files you made earlier in this answer that this one takes the place of; name a PDF copy of them too. Leave out a file the person wants to keep and one you already sent, saved or shared. A file of the person is never removed.',
                        ],
                    ],
                    'required' => ['filename', 'format', 'content'],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, array $args): ChatToolResult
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
        if (self::foreign($content, self::asked($state))) {
            return ChatToolResult::failed(self::FOREIGN);
        }
        $refused = $this->refusedPicture($scope, $format, $content);
        if (null !== $refused) {
            return ChatToolResult::failed($refused);
        }
        $incoming = $this->reply->incoming($state);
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
            'typed' => $state->typed,
        ], $incoming, null !== $state->incognito);
        if (null === $bundle) {
            return ChatToolResult::failed(self::NOT_STORED);
        }

        $this->reply->attach($state, ...$bundle->files());
        foreach ($bundle->files() as $made) {
            $state->made[] = (int) $made->getId();
        }
        $lines = array_map(ChatRunReplyFiles::line(...), $bundle->files());

        $text = "Created in this chat:\n".implode("\n", $lines);
        if ($wantsPdf && null === $bundle->export) {
            $text .= "\n".self::NO_PDF;
        }
        if ([] !== $bundle->picturesLeftOut) {
            $text .= "\n".\sprintf(self::PICTURES_LEFT_OUT, implode(', ', $bundle->picturesLeftOut));
        }
        foreach ($this->replaced($scope, $state, $args['replaces_file_ids'] ?? null, $bundle) as $line) {
            $text .= "\n".$line;
        }

        return ChatToolResult::text($text)->named($bundle->source->getFileName(), 'document');
    }

    /**
     * Drafts of this run that the new file takes the place of. A call of the
     * same reply that still names a draft works on the new file of its kind:
     * the PDF for a PDF.
     *
     * @return list<string> a line for each one that is gone
     */
    private function replaced(ChatRunScope $scope, ChatRunState $state, mixed $ids, GeneratedDocumentBundle $new): array
    {
        $drafts = array_diff($state->made, array_map(static fn (File $file): int => (int) $file->getId(), $new->files()));
        $lines = [];
        foreach (\is_array($ids) ? $ids : [$ids] as $raw) {
            $id = is_numeric($raw) ? (int) $raw : 0;
            $draft = \in_array($id, $drafts, true) ? $scope->file($this->files, $id) : null;
            $format = strtolower(pathinfo((string) $draft?->getFileName(), \PATHINFO_EXTENSION));
            if (null === $draft || !\in_array($format, self::DRAFT_FORMATS, true)) {
                continue;
            }
            $line = $this->drafts->giveWay($state, $draft);
            if (null === $line) {
                continue;
            }
            $lines[] = $line;
            $by = 'pdf' === $format ? $new->export : $new->source;
            if (null !== $by) {
                $state->changed[$id] = ['to' => (int) $by->getId(), 'step' => $state->steps];
            }
        }

        return $lines;
    }

    /** Why a picture named in the content may not go into this file, or null when every one may. */
    private function refusedPicture(ChatRunScope $scope, string $format, string $content): ?string
    {
        if (!preg_match_all(self::PICTURE_MARKER, $content, $markers, \PREG_SET_ORDER)) {
            return null;
        }
        if (!\in_array($format, self::PICTURE_FORMATS, true)) {
            return self::PICTURES_ONLY_IN_OFFICE;
        }
        foreach ($markers as $match) {
            $id = $match[1] ?? '';
            if ('{{IMAGE:file:'.$id.'}}' !== $match[0]) {
                return self::PICTURE_BY_ID;
            }
            $file = $scope->file($this->files, (int) $id);
            if (!$file instanceof File || null === $this->pictures->absolutePath($file)) {
                return \sprintf(self::NOT_A_PICTURE, (int) $id);
            }
        }

        return null;
    }

    /** Whether a text meant for a file holds a block that speaks as the system, the person or the assistant. */
    public static function foreign(string $text, string $asked = ''): bool
    {
        preg_match_all(self::FOREIGN_BLOCK, $text, $blocks);
        foreach ($blocks[1] as $tag) {
            // A tag the person typed is theirs to put into a file.
            if (false === stripos($asked, '<'.$tag.'>')) {
                return true;
            }
        }

        return false;
    }

    /** What the person wrote in this run: the lines a tool result or the model wrote are not theirs. */
    public static function asked(ChatRunState $state): string
    {
        $asked = [];
        foreach ($state->messages as $message) {
            if ('user' === ($message['role'] ?? null) && \is_string($message['content'] ?? null)) {
                $asked[] = $message['content'];
            }
        }

        return implode("\n", $asked);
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
