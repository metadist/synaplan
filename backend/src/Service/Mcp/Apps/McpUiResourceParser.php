<?php

declare(strict_types=1);

namespace App\Service\Mcp\Apps;

use App\Model\Mcp\McpUiResource;
use App\Service\Mcp\McpClientException;

/**
 * Reads a view out of a `resources/read` answer (MCP Apps): the first
 * content item of type `text/html;profile=mcp-app`, from `text` or a base64
 * `blob`, and what its `_meta.ui` asks of the host. That `_meta.ui` comes
 * from the content item, otherwise from the `resources/list` entry.
 */
final readonly class McpUiResourceParser
{
    public const MIME_TYPE = 'text/html;profile=mcp-app';

    private const PERMISSIONS = ['camera', 'microphone', 'geolocation', 'clipboardWrite'];
    private const MAX_DOMAINS = 64;
    private const MAX_DOMAIN_LENGTH = 512;

    /**
     * @param list<array<string, mixed>> $contents   the `contents` of `resources/read`
     * @param array<string, mixed>|null  $listedMeta the `_meta` of the resource's `resources/list` entry
     *
     * @throws McpClientException when no item is a view, the view is too large, or its blob is not base64
     */
    public function parse(string $uri, array $contents, int $maxHtmlBytes, ?array $listedMeta = null): McpUiResource
    {
        $item = $this->viewItem($contents);
        if (null === $item) {
            throw new McpClientException(sprintf('The resource %s holds no view.', $uri));
        }
        $html = $this->html($uri, $item, $maxHtmlBytes);
        $ui = self::ownUi($item) ?? (is_array($listedMeta['ui'] ?? null) ? $listedMeta['ui'] : []);
        $csp = is_array($ui['csp'] ?? null) ? $ui['csp'] : [];
        $domain = is_string($ui['domain'] ?? null) ? trim($ui['domain']) : '';

        return new McpUiResource(
            uri: $uri,
            html: $html,
            sha256: hash('sha256', $html),
            csp: [
                'connectDomains' => self::domains($csp['connectDomains'] ?? null),
                'resourceDomains' => self::domains($csp['resourceDomains'] ?? null),
                'frameDomains' => self::domains($csp['frameDomains'] ?? null),
                'baseUriDomains' => self::domains($csp['baseUriDomains'] ?? null),
            ],
            permissions: self::permissions($ui['permissions'] ?? null),
            domain: '' !== $domain ? $domain : null,
            prefersBorder: is_bool($ui['prefersBorder'] ?? null) ? $ui['prefersBorder'] : null,
        );
    }

    /**
     * True when the view's own item carries no `_meta.ui`, so the
     * `resources/list` entry has to be read for it.
     *
     * @param list<array<string, mixed>> $contents
     */
    public function needsListedMeta(array $contents): bool
    {
        $item = $this->viewItem($contents);

        return null !== $item && null === self::ownUi($item);
    }

    /**
     * `text/html;profile=mcp-app` in any casing, spacing or quoting.
     */
    public static function isViewMimeType(mixed $mimeType): bool
    {
        if (!is_string($mimeType)) {
            return false;
        }
        $parts = array_map('trim', explode(';', strtolower($mimeType)));
        if ('text/html' !== array_shift($parts)) {
            return false;
        }
        foreach ($parts as $parameter) {
            [$name, $value] = array_pad(array_map('trim', explode('=', $parameter, 2)), 2, '');
            if ('profile' === $name && 'mcp-app' === trim($value, '"')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $contents
     *
     * @return array<string, mixed>|null
     */
    private function viewItem(array $contents): ?array
    {
        foreach ($contents as $item) {
            if (self::isViewMimeType($item['mimeType'] ?? null)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The size is checked before a blob is decoded.
     *
     * @param array<string, mixed> $item
     */
    private function html(string $uri, array $item, int $maxBytes): string
    {
        if (is_string($item['text'] ?? null)) {
            $html = $item['text'];
        } elseif (is_string($item['blob'] ?? null)) {
            $blob = preg_replace('/\s+/', '', $item['blob']) ?? '';
            if (strlen($blob) > 4 * (int) ceil($maxBytes / 3)) {
                throw $this->tooLarge($uri, $maxBytes);
            }
            $html = base64_decode($blob, true);
            if (false === $html) {
                throw new McpClientException(sprintf('The view %s is not valid base64.', $uri));
            }
        } else {
            throw new McpClientException(sprintf('The view %s has no content.', $uri));
        }
        if (strlen($html) > $maxBytes) {
            throw $this->tooLarge($uri, $maxBytes);
        }

        return $html;
    }

    private function tooLarge(string $uri, int $maxBytes): McpClientException
    {
        return new McpClientException(sprintf('The view %s is larger than %d KiB.', $uri, intdiv($maxBytes, 1024)));
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>|null
     */
    private static function ownUi(array $item): ?array
    {
        $meta = $item['_meta'] ?? null;

        return is_array($meta) && is_array($meta['ui'] ?? null) ? $meta['ui'] : null;
    }

    /**
     * @return list<string>
     */
    private static function domains(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $domains = [];
        foreach ($list as $domain) {
            $domain = is_string($domain) ? trim($domain) : '';
            if ('' !== $domain && strlen($domain) <= self::MAX_DOMAIN_LENGTH) {
                $domains[$domain] = true;
            }
        }

        return array_slice(array_keys($domains), 0, self::MAX_DOMAINS);
    }

    /**
     * The spec's object (`{"camera": {}}`); a plain list of names is read too.
     *
     * @return list<string>
     */
    private static function permissions(mixed $permissions): array
    {
        if (!is_array($permissions)) {
            return [];
        }
        $named = array_is_list($permissions) ? $permissions : array_keys($permissions);

        return array_values(array_filter(self::PERMISSIONS, static fn (string $known): bool => in_array($known, $named, true)));
    }
}
