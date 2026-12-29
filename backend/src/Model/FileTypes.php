<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Every file extension Synaplan knows, declared once.
 *
 * Upload allow-lists, chat routing, WhatsApp, watched-folder reads, the
 * capability descriptor, RAG media, transcription and office MIME types
 * all read this table. An extension that is missing here is unknown:
 * it is not stored, not routed and not vectorized.
 *
 * `category` is the chat routing kind. It stays null when the extension
 * is stored or named but must not change routing (HEIC is transcoded
 * before the chat sees it; a store-only archive is never extracted).
 * `label` overrides that kind only for the conversation file list, where
 * a container such as webm is shown as video while voice notes stay audio.
 *
 * The frontend preview skip for store-only files mirrors `jar` in
 * `frontend/src/services/filePreview.ts`.
 */
final class FileTypes
{
    /**
     * @var array<string, array{
     *     extraction: FileExtraction,
     *     category?: FileCategory,
     *     label?: FileCategory,
     *     stored?: bool,
     *     vectorizable?: bool,
     *     storeOnly?: bool,
     *     whatsapp?: bool,
     *     watch?: 'document'|'image',
     *     ragMedia?: bool,
     *     transcribe?: bool,
     *     mail?: bool,
     *     group?: string,
     *     mime?: string,
     *     research?: bool,
     *     preview?: 'image'|'video'
     * }>
     */
    private const DEFINITIONS = [
        'pdf' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'documents', 'mime' => 'application/pdf'],
        'docx' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'documents', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'doc' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'documents', 'mime' => 'application/msword'],
        'xlsx' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'spreadsheets', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'xls' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'spreadsheets', 'mime' => 'application/vnd.ms-excel'],
        'pptx' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'presentations', 'mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'ppt' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'research' => true, 'group' => 'presentations', 'mime' => 'application/vnd.ms-powerpoint'],
        'txt' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Native, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'group' => 'text'],
        'md' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Native, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'group' => 'text', 'mime' => 'text/markdown'],
        'csv' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Native, 'stored' => true, 'vectorizable' => true, 'whatsapp' => true, 'watch' => 'document', 'group' => 'text', 'mime' => 'text/csv'],
        'ocnote' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Native, 'stored' => true, 'vectorizable' => true, 'watch' => 'document', 'group' => 'text'],
        'odt' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'watch' => 'document', 'group' => 'documents', 'mime' => 'application/vnd.oasis.opendocument.text'],
        'ods' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'watch' => 'document', 'group' => 'spreadsheets', 'mime' => 'application/vnd.oasis.opendocument.spreadsheet'],
        'odp' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'watch' => 'document', 'group' => 'presentations', 'mime' => 'application/vnd.oasis.opendocument.presentation'],
        'odg' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'group' => 'documents', 'mime' => 'application/vnd.oasis.opendocument.graphics'],
        'odf' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'group' => 'documents', 'mime' => 'application/vnd.oasis.opendocument.formula'],
        'rtf' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'watch' => 'document', 'mime' => 'application/rtf'],
        'pages' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'mime' => 'application/vnd.apple.pages'],
        'numbers' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'mime' => 'application/vnd.apple.numbers'],
        'key' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'mime' => 'application/vnd.apple.keynote'],
        'ics' => ['category' => FileCategory::Document, 'extraction' => FileExtraction::Office, 'stored' => true, 'vectorizable' => true, 'group' => 'calendar', 'mime' => 'text/calendar'],
        'jpg' => ['category' => FileCategory::Image, 'extraction' => FileExtraction::Image, 'stored' => true, 'whatsapp' => true, 'watch' => 'image', 'preview' => 'image', 'ragMedia' => true, 'group' => 'images'],
        'jpeg' => ['category' => FileCategory::Image, 'extraction' => FileExtraction::Image, 'stored' => true, 'whatsapp' => true, 'watch' => 'image', 'preview' => 'image', 'ragMedia' => true, 'group' => 'images'],
        'png' => ['category' => FileCategory::Image, 'extraction' => FileExtraction::Image, 'stored' => true, 'whatsapp' => true, 'watch' => 'image', 'preview' => 'image', 'ragMedia' => true, 'group' => 'images'],
        'gif' => ['category' => FileCategory::Image, 'extraction' => FileExtraction::Image, 'stored' => true, 'whatsapp' => true, 'watch' => 'image', 'preview' => 'image', 'ragMedia' => true, 'group' => 'images'],
        'webp' => ['category' => FileCategory::Image, 'extraction' => FileExtraction::Image, 'stored' => true, 'whatsapp' => true, 'watch' => 'image', 'preview' => 'image', 'ragMedia' => true, 'group' => 'images'],
        'heic' => ['extraction' => FileExtraction::Heic, 'stored' => true, 'ragMedia' => true, 'group' => 'images'],
        'heif' => ['extraction' => FileExtraction::Heic, 'stored' => true, 'ragMedia' => true, 'group' => 'images'],
        'mp3' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'stored' => true, 'whatsapp' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'audio'],
        'mp4' => ['category' => FileCategory::Video, 'extraction' => FileExtraction::Video, 'stored' => true, 'whatsapp' => true, 'preview' => 'video', 'ragMedia' => true, 'transcribe' => true, 'group' => 'video'],
        'wav' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'stored' => true, 'whatsapp' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'audio'],
        'ogg' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'stored' => true, 'whatsapp' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'audio'],
        'm4a' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'stored' => true, 'whatsapp' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'audio'],
        'webm' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'stored' => true, 'whatsapp' => true, 'preview' => 'video', 'ragMedia' => true, 'transcribe' => true, 'group' => 'video', 'label' => FileCategory::Video],
        'mov' => ['category' => FileCategory::Video, 'extraction' => FileExtraction::Video, 'stored' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'video'],
        'avi' => ['category' => FileCategory::Video, 'extraction' => FileExtraction::Video, 'stored' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'video'],
        'mkv' => ['category' => FileCategory::Video, 'extraction' => FileExtraction::Video, 'stored' => true, 'ragMedia' => true, 'transcribe' => true, 'group' => 'video'],
        'jar' => ['extraction' => FileExtraction::None, 'stored' => true, 'storeOnly' => true, 'group' => 'archives'],
        'opus' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'whatsapp' => true, 'transcribe' => true],
        'flac' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'transcribe' => true],
        'amr' => ['category' => FileCategory::Audio, 'extraction' => FileExtraction::Audio, 'whatsapp' => true, 'transcribe' => true],
        'mpeg' => ['category' => FileCategory::Video, 'extraction' => FileExtraction::Video, 'transcribe' => true],
        'mpg' => ['category' => FileCategory::Video, 'extraction' => FileExtraction::Video, 'transcribe' => true],
        '3gp' => ['extraction' => FileExtraction::None, 'whatsapp' => true],
        'markdown' => ['extraction' => FileExtraction::Native, 'watch' => 'document'],
        'aac' => ['extraction' => FileExtraction::Audio, 'transcribe' => true, 'label' => FileCategory::Audio],
        'oga' => ['extraction' => FileExtraction::None, 'label' => FileCategory::Audio],
        'm4v' => ['extraction' => FileExtraction::None, 'label' => FileCategory::Video],
        'wma' => ['extraction' => FileExtraction::Audio, 'transcribe' => true],
        'svg' => ['extraction' => FileExtraction::None, 'ragMedia' => true],
        'html' => ['extraction' => FileExtraction::Office, 'mime' => 'text/html'],
        'htm' => ['extraction' => FileExtraction::Office, 'mime' => 'text/html'],
        'eml' => ['extraction' => FileExtraction::Mail, 'mail' => true],
        'msg' => ['extraction' => FileExtraction::Mail, 'mail' => true],
    ];

    /** @var list<string> */
    private const GROUP_ORDER = [
        'text',
        'documents',
        'spreadsheets',
        'presentations',
        'images',
        'audio',
        'video',
        'calendar',
        'archives',
    ];

    /**
     * @return array<string, mixed>|null
     */
    private static function row(string $extension): ?array
    {
        $extension = strtolower(trim($extension));

        return self::DEFINITIONS[$extension] ?? null;
    }

    public static function routingCategory(string $extension): ?FileCategory
    {
        $category = self::row($extension)['category'] ?? null;

        return $category instanceof FileCategory ? $category : null;
    }

    /**
     * Kind shown on a conversation file. webm is video here and audio for
     * routing, because a voice note and a video share the container.
     */
    public static function conversationCategory(string $extension): ?FileCategory
    {
        $row = self::row($extension);
        if (null === $row) {
            return null;
        }
        $label = $row['label'] ?? null;
        if ($label instanceof FileCategory) {
            return $label;
        }
        $category = $row['category'] ?? null;

        return $category instanceof FileCategory ? $category : null;
    }

    public static function is(string $extension, FileCategory $category): bool
    {
        return self::routingCategory($extension) === $category;
    }

    public static function extraction(string $extension): ?FileExtraction
    {
        $extraction = self::row($extension)['extraction'] ?? null;

        return $extraction instanceof FileExtraction ? $extraction : null;
    }

    public static function mime(string $extension): ?string
    {
        $mime = self::row($extension)['mime'] ?? null;

        return is_string($mime) && '' !== $mime ? $mime : null;
    }

    public static function isStoreOnly(string $extension): bool
    {
        return true === (self::row($extension)['storeOnly'] ?? false);
    }

    public static function isRagMedia(string $extension): bool
    {
        return true === (self::row($extension)['ragMedia'] ?? false);
    }

    /** Whether a stored file is a picture, film or recording: by its type, or because one was generated. */
    public static function isMediaFile(string $type, string $source, ?string $originKind): bool
    {
        $type = strtolower($type);

        return \in_array($type, ['image', 'video', 'audio'], true)
            || self::isRagMedia($type)
            || ('generated' === $source && null !== $originKind && 'document' !== $originKind);
    }

    public static function isVectorizable(string $extension): bool
    {
        return true === (self::row($extension)['vectorizable'] ?? false);
    }

    public static function transcribes(string $extension): bool
    {
        return true === (self::row($extension)['transcribe'] ?? false);
    }

    /**
     * @return list<string>
     */
    public static function transcribableExtensions(): array
    {
        return self::keysWhere(static fn (array $row): bool => true === ($row['transcribe'] ?? false));
    }

    public static function isHeic(string $extension): bool
    {
        return FileExtraction::Heic === self::extraction($extension);
    }

    public static function isMail(string $extension): bool
    {
        return true === (self::row($extension)['mail'] ?? false);
    }

    public static function isResearchDocument(string $extension): bool
    {
        return true === (self::row($extension)['research'] ?? false);
    }

    /**
     * The document extension a web server's `Content-Type` names, such as
     * `pdf` for `application/pdf; charset=binary`. Null for any other type.
     */
    public static function researchExtensionForMime(?string $contentType): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $contentType)[0]));
        if ('' === $mime) {
            return null;
        }
        foreach (self::keysWhere(static fn (array $row): bool => true === ($row['research'] ?? false)) as $extension) {
            if ($mime === self::mime($extension)) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * @return 'image'|'video'|null
     */
    public static function previewKind(string $extension): ?string
    {
        $preview = self::row($extension)['preview'] ?? null;

        return 'image' === $preview || 'video' === $preview ? $preview : null;
    }

    public static function acceptsWhatsApp(string $extension): bool
    {
        return true === (self::row($extension)['whatsapp'] ?? false);
    }

    /**
     * @return 'document'|'image'|null
     */
    public static function watchKind(string $extension): ?string
    {
        $watch = self::row($extension)['watch'] ?? null;

        return 'document' === $watch || 'image' === $watch ? $watch : null;
    }

    /**
     * @return list<string>
     */
    public static function storedExtensions(): array
    {
        return self::keysWhere(static fn (array $row): bool => true === ($row['stored'] ?? false));
    }

    /**
     * @return list<string>
     */
    public static function storeOnlyExtensions(): array
    {
        return self::keysWhere(static fn (array $row): bool => true === ($row['storeOnly'] ?? false));
    }

    /**
     * @return list<string>
     */
    public static function whatsappExtensions(): array
    {
        return self::keysWhere(static fn (array $row): bool => true === ($row['whatsapp'] ?? false));
    }

    /**
     * @return list<string>
     */
    public static function mailExtensions(): array
    {
        return self::keysWhere(static fn (array $row): bool => true === ($row['mail'] ?? false));
    }

    /**
     * Capability groups for stored extensions, in the order external apps
     * already read. A stored extension with no group is reported under "other"
     * so a new type cannot disappear from the descriptor.
     *
     * @return array<string, list<string>>
     */
    public static function capabilityGroups(): array
    {
        $stored = self::storedExtensions();
        $grouped = [];
        $seen = [];

        foreach (self::GROUP_ORDER as $group) {
            $present = [];
            foreach (self::DEFINITIONS as $extension => $row) {
                if (($row['group'] ?? null) !== $group || !in_array($extension, $stored, true)) {
                    continue;
                }
                $present[] = $extension;
                $seen[$extension] = true;
            }
            if ([] !== $present) {
                $grouped[$group] = $present;
            }
        }

        $other = array_values(array_filter(
            $stored,
            static fn (string $extension): bool => !isset($seen[$extension]),
        ));
        if ([] !== $other) {
            $grouped['other'] = $other;
        }

        return $grouped;
    }

    /**
     * @return list<string>
     */
    public static function extensions(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /**
     * @param callable(array<string, mixed>): bool $predicate
     *
     * @return list<string>
     */
    private static function keysWhere(callable $predicate): array
    {
        $keys = [];
        foreach (self::DEFINITIONS as $extension => $row) {
            if ($predicate($row)) {
                $keys[] = $extension;
            }
        }

        return $keys;
    }
}
