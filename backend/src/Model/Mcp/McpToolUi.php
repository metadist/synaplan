<?php

declare(strict_types=1);

namespace App\Model\Mcp;

/**
 * What a tool of an MCP server says about views (MCP Apps): the view that
 * shows its result and who may call it. `_meta.ui` of a `tools/list` entry;
 * the deprecated `_meta["ui/resourceUri"]` is read as well.
 *
 * A tool whose visibility lacks `model` is called only by its view and is
 * never offered to a model.
 */
final readonly class McpToolUi
{
    public const VISIBILITY_MODEL = 'model';
    public const VISIBILITY_APP = 'app';

    public const MAX_URI_LENGTH = 512;

    private const URI_SCHEME = 'ui://';
    private const DEPRECATED_URI_KEY = 'ui/resourceUri';

    /**
     * @param list<string> $visibility a subset of model and app
     */
    public function __construct(
        public ?string $resourceUri,
        public array $visibility,
    ) {
    }

    /**
     * Null when the tool says nothing about views. A `resourceUri` that is
     * not `ui://` or longer than 512 characters is ignored.
     */
    public static function fromToolMeta(mixed $meta): ?self
    {
        if (!is_array($meta)) {
            return null;
        }
        $ui = is_array($meta['ui'] ?? null) ? $meta['ui'] : [];
        $uri = self::resourceUri($ui['resourceUri'] ?? null) ?? self::resourceUri($meta[self::DEPRECATED_URI_KEY] ?? null);
        $visibility = self::visibilityOf($ui['visibility'] ?? null);
        if (null === $uri && null === $visibility) {
            return null;
        }

        return new self($uri, $visibility ?? [self::VISIBILITY_MODEL, self::VISIBILITY_APP]);
    }

    /**
     * The cached shape ({@see toArray()}) back as a value; null for anything
     * else.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $visibility = self::visibilityOf($value['visibility'] ?? null);
        if (null === $visibility) {
            return null;
        }

        return new self(self::resourceUri($value['resourceUri'] ?? null), $visibility);
    }

    /**
     * True when a model may see and call the tool.
     */
    public function forModel(): bool
    {
        return in_array(self::VISIBILITY_MODEL, $this->visibility, true);
    }

    /**
     * @return array{resourceUri: string|null, visibility: list<string>}
     */
    public function toArray(): array
    {
        return ['resourceUri' => $this->resourceUri, 'visibility' => $this->visibility];
    }

    private static function resourceUri(mixed $uri): ?string
    {
        if (!is_string($uri) || !str_starts_with($uri, self::URI_SCHEME) || strlen($uri) > self::MAX_URI_LENGTH) {
            return null;
        }

        return $uri;
    }

    /**
     * Null when absent or not a list, so the default (both) applies.
     *
     * @return list<string>|null
     */
    private static function visibilityOf(mixed $visibility): ?array
    {
        if (!is_array($visibility) || !array_is_list($visibility)) {
            return null;
        }

        return array_values(array_filter(
            [self::VISIBILITY_MODEL, self::VISIBILITY_APP],
            static fn (string $known): bool => in_array($known, $visibility, true),
        ));
    }
}
