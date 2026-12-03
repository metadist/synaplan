<?php

declare(strict_types=1);

namespace App\Service\Voice;

/**
 * What a person asks during a live call. Most questions are spoken. A typed
 * one comes from the composer while the call runs and may carry files the
 * person uploaded first; it may also be files alone, with no text.
 */
final readonly class VoiceLiveQuestion
{
    /** The longest typed message, in characters. The sidecar refuses a longer one. */
    public const MAX_TEXT_LENGTH = 32000;

    public const MAX_FILES = 10;

    /**
     * @param list<int> $fileIds
     */
    private function __construct(
        public string $text,
        public bool $typed = false,
        public array $fileIds = [],
    ) {
    }

    public static function spoken(string $text): self
    {
        return new self(trim($text));
    }

    /**
     * Reads the sidecar's request. File ids are only taken from a typed
     * message, and only as positive whole numbers: whether a file belongs to
     * the person is checked where it is attached.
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

        return new self(mb_substr($text, 0, self::MAX_TEXT_LENGTH), true, $fileIds);
    }

    public function isEmpty(): bool
    {
        return '' === $this->text && [] === $this->fileIds;
    }
}
