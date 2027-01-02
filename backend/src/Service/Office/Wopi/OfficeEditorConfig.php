<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

/**
 * Where the browser loads Collabora, where Collabora calls back, and where
 * the backend asks Collabora what it can edit (its discovery document).
 *
 * The editor and the converter are often one Collabora, but not always: a
 * dedicated office server, or the Collabora of a Nextcloud or OpenCloud, is
 * the editor, while thumbnails and PDF export stay with the sidecar next to
 * the backend. Discovery describes the editor, so it comes from the editor.
 *
 * In Docker on one machine the browser uses a published port on localhost,
 * which the backend's container cannot reach. There, and only there, the
 * backend asks the sidecar instead: it is the same Collabora under its
 * service name. Whatever the source, the result is rewritten onto the
 * public URL, because coolwsd stamps its own hostname into `urlsrc`.
 */
final readonly class OfficeEditorConfig
{
    private const array LOOPBACK_HOSTS = ['localhost', '[::1]'];

    public function __construct(
        private string $publicUrl,
        private string $wopiUrl,
        private string $convertUrl,
        private string $frontendUrl,
        private string $discoveryUrl = '',
    ) {
    }

    public static function usable(string $url): bool
    {
        $url = trim($url);

        return '' !== $url && 'disabled' !== strtolower($url);
    }

    public function isEnabled(): bool
    {
        return self::usable($this->publicUrl) && self::usable($this->wopiUrl);
    }

    public function publicUrl(): string
    {
        return rtrim(trim($this->publicUrl), '/');
    }

    /**
     * Base URL the backend uses to fetch `/hosting/discovery`:
     * `OFFICE_DISCOVERY_URL` when the operator set one, the convert sidecar
     * when the public URL is on this machine's loopback, else the public URL.
     */
    public function discoverySource(): string
    {
        if (self::usable($this->discoveryUrl)) {
            return rtrim(trim($this->discoveryUrl), '/');
        }
        if ($this->isPublicUrlOnLoopback() && self::usable($this->convertUrl)) {
            return rtrim(trim($this->convertUrl), '/');
        }

        return $this->publicUrl();
    }

    /**
     * A published port of a container on the same machine: localhost, a name
     * under `.localhost`, or an address in 127.0.0.0/8 or ::1.
     */
    private function isPublicUrlOnLoopback(): bool
    {
        $host = parse_url($this->publicUrl(), PHP_URL_HOST);
        if (!is_string($host) || '' === $host) {
            return false;
        }
        $host = strtolower($host);

        return in_array($host, self::LOOPBACK_HOSTS, true)
            || str_ends_with($host, '.localhost')
            || 1 === preg_match('/^127(\.\d{1,3}){3}$/', $host);
    }

    public function wopiSrc(int $fileId): string
    {
        return $this->gatewayUrl().'/api/v1/wopi/files/'.$fileId;
    }

    /**
     * Where Collabora's server reaches Synaplan. Its AI requests go out from
     * there too, so the model gateway is at the same address.
     */
    public function gatewayUrl(): string
    {
        return rtrim(trim($this->wopiUrl), '/');
    }

    /**
     * Origin of the page that embeds the editor iframe. Collabora refuses
     * postMessage from anywhere else.
     */
    public function postMessageOrigin(): string
    {
        $parts = parse_url(trim($this->frontendUrl));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $origin = $parts['scheme'].'://'.$parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    /**
     * The address of the editor page for a path taken from discovery.
     *
     * A Collabora behind a path prefix (`https://cloud.example.com/collabora`)
     * names that prefix in its own discovery already; a sidecar asked under
     * its service name does not. Either way the prefix stands once.
     */
    public function editorUrl(string $path, string $wopiSrc): string
    {
        $base = $this->publicUrl();
        $basePath = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
        if ('' !== $basePath && str_starts_with($path, $basePath.'/')) {
            $path = substr($path, strlen($basePath));
        }
        $url = $base.$path;
        if (!str_ends_with($url, '?') && !str_ends_with($url, '&')) {
            $url .= str_contains($url, '?') ? '&' : '?';
        }

        return $url.'WOPISrc='.rawurlencode($wopiSrc);
    }
}
