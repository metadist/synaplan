<?php

declare(strict_types=1);

namespace App\Service\Voice;

/**
 * What a person asks during a live call. Most questions are spoken. A typed
 * one comes from the composer while the call runs and may carry files the
 * person uploaded first; it may also be files alone, with no text. It can
 * quote a passage of the chat and name the knowledge folder to search.
 */
final readonly class VoiceLiveQuestion
{
    /** The longest typed message, in characters. The sidecar refuses a longer one. */
    public const MAX_TEXT_LENGTH = 32000;

    public const MAX_FILES = 10;

    /** The longest quoted passage, the same limit a typed chat turn has. */
    public const MAX_QUOTE_LENGTH = 1000;

    public const MAX_FOLDER_LENGTH = 128;

    /**
     * @param list<int> $fileIds
     */
    private function __construct(
        public string $text,
        public bool $typed = false,
        public array $fileIds = [],
        public ?string $quotedText = null,
        public ?int $quotedMessageId = null,
        public ?string $ragGroupKey = null,
    ) {
    }

    public static function spoken(string $text): self
    {
        return new self(trim($text));
    }

    /**
     * Reads the sidecar's request. Files, a quote and a folder are only taken
     * from a typed message. Ids must be positive whole numbers: whether a file
     * or a quoted message belongs to the person is checked where it is used.
     *
     * @param array<string, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $text = trim(is_string($body['question'] ?? null) ? $body['question'] : '');
        if (true !== ($body['typed'] ?? false)) {
            return new self($text);
        }

        $fileIds = [];
        foreach (is_array($body['fileIds'] ?? null) ? $body['fileIds'] : [] as $id) {
            if (is_int($id) && $id > 0 && !in_array($id, $fileIds, true) && count($fileIds) < self::MAX_FILES) {
                $fileIds[] = $id;
            }
        }

        $quote = is_array($body['quote'] ?? null) ? $body['quote'] : [];
        $quoted = trim(is_string($quote['text'] ?? null) ? $quote['text'] : '');
        $quotedId = $quote['messageId'] ?? null;
        $folder = $body['folder'] ?? null;

        return new self(
            mb_substr($text, 0, self::MAX_TEXT_LENGTH),
            true,
            $fileIds,
            '' !== $quoted ? mb_substr($quoted, 0, self::MAX_QUOTE_LENGTH) : null,
            '' !== $quoted && is_int($quotedId) && $quotedId > 0 ? $quotedId : null,
            self::folder($folder),
        );
    }

    private static function folder(mixed $folder): ?string
    {
        if (!is_string($folder) || '' === $folder || mb_strlen($folder) > self::MAX_FOLDER_LENGTH) {
            return null;
        }

        return 1 === preg_match('/[\x00-\x1f\x7f]/', $folder) ? null : $folder;
    }

    public function isEmpty(): bool
    {
        return '' === $this->text && [] === $this->fileIds;
    }
}
