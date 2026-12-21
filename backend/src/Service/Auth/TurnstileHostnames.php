<?php

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * The host names a Turnstile token may have been solved on.
 *
 * Cloudflare reports the host name of the page the check ran on. One widget
 * often covers more than this installation (a marketing site, every
 * subdomain of the same domain), so a token counts only when it was solved
 * on one of the app's own names: the hosts of `FRONTEND_URL` and `APP_URL`
 * (the phone app solves its check on a page of the API host), plus the names
 * in `TURNSTILE_HOSTNAMES` for an installation that answers under more. A
 * `*` in that setting stands for every name: the comparison is off, for an
 * installation whose names cannot be listed.
 *
 * Names are compared in their ASCII form. A browser reports an international
 * name such as `bücher.example` as `xn--bcher-kva.example`, so a name written
 * with its own letters in a setting counts as that form.
 */
final readonly class TurnstileHostnames
{
    public const SETTING = 'TURNSTILE_HOSTNAMES';
    public const ANY = '*';

    /** Letters, digits, dots and hyphens: what a host name in ASCII form is made of. Anything else is no name. */
    private const HOST_NAME = '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D';

    private const ASCII_ONLY = '/^[\x00-\x7f]*$/D';

    /** @var list<string> */
    private array $names;
    private bool $any;

    public function __construct(string $frontendUrl, string $appUrl, string $extraHostnames)
    {
        $extra = array_map(trim(...), explode(',', $extraHostnames));
        $names = [];
        foreach ([$frontendUrl, $appUrl, ...$extra] as $value) {
            $name = self::hostOf($value);
            if ('' !== $name && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $this->names = $names;
        $this->any = in_array(self::ANY, $extra, true);
    }

    /** @param string|null $hostname the name Cloudflare reported; null when its answer names none */
    public function allows(?string $hostname): bool
    {
        if ($this->any) {
            return true;
        }
        $name = self::normalize($hostname ?? '');

        return '' !== $name && in_array($name, $this->names, true);
    }

    /**
     * The names that count, for a log line; `*` alone when every name counts.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return $this->any ? [self::ANY] : $this->names;
    }

    /** The host of an address or of a bare name; a port and a path are dropped. */
    private static function hostOf(string $value): string
    {
        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        $host = parse_url(str_contains($value, '://') ? $value : '//'.$value, PHP_URL_HOST);
        $name = is_string($host) ? self::normalize($host) : '';

        return 1 === preg_match(self::HOST_NAME, $name) ? $name : '';
    }

    /**
     * Lower case, no trailing dot, and the ASCII form of an international
     * name. A name that has no ASCII form stays as it is and matches nothing.
     */
    private static function normalize(string $name): string
    {
        $name = rtrim(strtolower(trim($name)), '.');
        if ('' === $name || 1 === preg_match(self::ASCII_ONLY, $name)) {
            return $name;
        }
        $ascii = idn_to_ascii($name, \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);

        return false === $ascii ? $name : strtolower($ascii);
    }
}
