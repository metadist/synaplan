<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * Decides, from Tika's answers alone, what a mail is made of: its headers,
 * its text, which parts become files and which are left out, and why.
 *
 * Input is Tika's `/rmeta/text` list (the mail first, then every part with
 * its depth and path) and the entries of its `/unpack` zip (the parts at
 * depth 1, as bytes). Nothing here touches a disk or the network.
 */
final class MailPartPlanner
{
    private const MAIL_TYPES = ['message/rfc822', 'application/vnd.ms-outlook'];
    private const SIGNATURE_TYPES = ['application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-signature'];
    private const ENCRYPTED_TYPES = ['application/pkcs7-mime', 'application/x-pkcs7-mime', 'application/pgp-encrypted'];
    /** Name of a picture the mail gives no name. */
    private const PICTURE = 'picture';
    private const UUID_PREFIX = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}-(.+)$/';

    /**
     * @param list<array<string, mixed>>           $tree
     * @param list<array{name: string, size: int}> $zip
     */
    public static function plan(array $tree, array $zip, int $depth, int $maxDepth, int $maxAttachments): MailPlan
    {
        $root = $tree[0] ?? [];
        $outlook = 'application/vnd.ms-outlook' === self::type($root);
        if (!$outlook && 'message/rfc822' !== self::type($root)) {
            return new MailPlan(ParsedMail::UNREADABLE);
        }

        $children = array_values(array_filter(
            $tree,
            static fn (array $part): bool => '1' === self::str($part['X-TIKA:embedded_depth'] ?? ''),
        ));
        $headers = self::headers($root, $outlook);
        if ([] === $headers && [] === $children) {
            return new MailPlan(ParsedMail::UNREADABLE);
        }
        $subject = self::str($root['dc:title'] ?? '');
        $body = self::body(self::str($root['X-TIKA:content'] ?? ''), $subject, $outlook, $children);
        if (self::isEncrypted($children, $body)) {
            return new MailPlan(ParsedMail::ENCRYPTED);
        }

        $used = [];
        $parts = [];
        $leftOut = [];
        $htmlBodies = [];
        foreach ($children as $child) {
            $type = self::type($child);
            $path = self::str($child['X-TIKA:embedded_resource_path'] ?? '');
            $rawName = self::str($child['resourceName'] ?? '');
            $zipIndex = self::match($path, $zip, $used);

            if ('text/html' === $type && '' === $rawName) {
                $htmlBodies[] = self::str($child['X-TIKA:content'] ?? '');
                continue;
            }

            $decision = self::decide($child, $type, $rawName, $zipIndex, $zip, $subject, $outlook, $depth, $maxDepth);
            if ($decision instanceof LeftOut) {
                $leftOut[] = $decision;
            } elseif (\count($parts) >= $maxAttachments) {
                $leftOut[] = new LeftOut($decision->name, \sprintf(LeftOut::TOO_MANY, $maxAttachments));
            } else {
                $parts[] = $decision;
            }

            if ($outlook && self::isMail($type)) {
                foreach (self::descendants($tree, $path) as $inner) {
                    $leftOut[] = new LeftOut(self::nameOf($inner), LeftOut::OUTLOOK_NESTED);
                }
            }
        }

        if ('' === trim($body) && [] !== $htmlBodies) {
            $body = trim(implode("\n\n", array_map('trim', $htmlBodies)));
        }

        return new MailPlan(null, $headers, $body, $parts, $leftOut);
    }

    /**
     * Headers of a mail entry of Tika's list, in the order the text shows them.
     *
     * @param array<string, mixed> $entry
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function headers(array $entry, bool $outlook): array
    {
        $from = self::str($entry['Message-From'] ?? '');
        if ($outlook) {
            $name = self::str($entry['Message:From-Name'] ?? $from);
            $email = self::str($entry['Message:From-Email'] ?? '');
            $from = '' !== $email && $email !== $name ? trim($name.' <'.$email.'>') : $name;
        }

        $rows = [
            ['From', $from],
            ['To', self::addresses($entry['Message-To'] ?? '')],
            ['Cc', self::addresses($entry['Message-Cc'] ?? '')],
            ['Date', self::date(self::str($entry['dcterms:created'] ?? ''))],
            ['Subject', self::str($entry['dc:title'] ?? '')],
        ];

        return array_values(array_filter($rows, static fn (array $row): bool => '' !== $row[1]));
    }

    /**
     * @param array<string, mixed>                 $child
     * @param list<array{name: string, size: int}> $zip
     */
    private static function decide(
        array $child,
        string $type,
        string $rawName,
        ?int $zipIndex,
        array $zip,
        string $subject,
        bool $outlook,
        int $depth,
        int $maxDepth,
    ): PlannedPart|LeftOut {
        if (self::isMail($type)) {
            $title = self::str($child['dc:title'] ?? '');
            $stem = '' !== $title ? $title : pathinfo($rawName, \PATHINFO_FILENAME);
            if ($depth + 1 > $maxDepth) {
                return new LeftOut(AttachmentName::clean($stem.'.eml'), \sprintf(LeftOut::TOO_DEEP, $maxDepth));
            }
            if (null !== $zipIndex) {
                return new PlannedPart(AttachmentName::clean($stem.'.eml'), 'message/rfc822', $zipIndex);
            }
            if ($outlook) {
                $text = MailText::render(
                    self::headers($child, true),
                    self::body(self::str($child['X-TIKA:content'] ?? ''), $title, true, []),
                );

                return new PlannedPart(AttachmentName::clean($stem.'.txt'), 'text/plain', null, $text);
            }

            return new LeftOut(AttachmentName::clean($stem.'.eml'), LeftOut::NOT_HANDED_OUT);
        }

        $zipName = null === $zipIndex ? '' : $zip[$zipIndex]['name'];
        $autoNamed = 1 === preg_match('/^\d+\.[A-Za-z0-9]+$/', basename('' !== $rawName ? $rawName : $zipName));
        $stem = match (true) {
            str_starts_with($type, 'image/') => self::PICTURE,
            '' !== $subject => $subject,
            default => AttachmentName::FALLBACK,
        };
        $name = '' !== $rawName && !$autoNamed
            ? AttachmentName::clean($rawName)
            : AttachmentName::clean($stem.'.'.pathinfo($zipName, \PATHINFO_EXTENSION));

        if (\in_array($type, self::SIGNATURE_TYPES, true)) {
            return new LeftOut($name, LeftOut::SIGNATURE);
        }
        if (null === $zipIndex) {
            return new LeftOut($name, LeftOut::NOT_HANDED_OUT);
        }

        $inline = 'INLINE' === self::str($child['embeddedResourceType'] ?? '') || $autoNamed;
        if ($inline && str_starts_with($type, 'image/') && $zip[$zipIndex]['size'] < MailFilesConfig::INLINE_PICTURE_MAX_BYTES) {
            return new LeftOut($name, LeftOut::INLINE_PICTURE);
        }

        return new PlannedPart($name, $type, $zipIndex);
    }

    /**
     * An encrypted mail is one sealed part and no readable text.
     *
     * @param list<array<string, mixed>> $children
     */
    private static function isEncrypted(array $children, string $body): bool
    {
        if (1 !== \count($children) || '' !== trim($body)) {
            return false;
        }
        $only = $children[0];
        $name = strtolower(self::str($only['resourceName'] ?? ''));

        return \in_array(self::type($only), self::ENCRYPTED_TYPES, true)
            || str_ends_with($name, '.p7m')
            || 'encrypted.asc' === $name;
    }

    /**
     * Tika prints the subject (and for Outlook a header table) before the
     * body, and for Outlook the attachment names after it.
     *
     * @param list<array<string, mixed>> $children
     */
    private static function body(string $text, string $subject, bool $outlook, array $children): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        self::dropBlank($lines);
        for ($i = 0; $i < ($outlook ? 2 : 1); ++$i) {
            if ([] !== $lines && '' !== $subject && trim($lines[0]) === trim($subject)) {
                array_shift($lines);
                self::dropBlank($lines);
            }
        }
        if ($outlook) {
            while ([] !== $lines && str_starts_with($lines[0], "\t")) {
                array_shift($lines);
            }
            $names = array_map(static fn (array $c): string => trim(self::str($c['resourceName'] ?? '')), $children);
            while ([] !== $lines && ('' === trim((string) end($lines)) || \in_array(trim((string) end($lines)), $names, true))) {
                array_pop($lines);
            }
        }

        return trim(implode("\n", $lines));
    }

    /**
     * @param list<string> $lines
     */
    private static function dropBlank(array &$lines): void
    {
        while ([] !== $lines && '' === trim($lines[0])) {
            array_shift($lines);
        }
    }

    /**
     * The zip entry Tika wrote for a part: same last path segment, or the
     * numbered name of a part without one (`/embedded-1` is `0.eml`), or a
     * repeated name that Tika prefixed with a UUID.
     *
     * @param list<array{name: string, size: int}> $zip
     * @param array<int, true>                     $used
     */
    private static function match(string $path, array $zip, array &$used): ?int
    {
        $key = self::lastSegment($path);
        if ('' === $key) {
            return null;
        }
        $numbered = 1 === preg_match('/^embedded-(\d+)$/', $key, $m) ? ((int) $m[1] - 1) : null;

        foreach ([false, true] as $prefixed) {
            foreach ($zip as $index => $entry) {
                if (isset($used[$index])) {
                    continue;
                }
                $base = self::lastSegment($entry['name']);
                $hit = $prefixed
                    ? 1 === preg_match(self::UUID_PREFIX, $base, $p) && $p[1] === $key
                    : $base === $key || (null !== $numbered && 1 === preg_match('/^'.$numbered.'\.[A-Za-z0-9]+$/', $base));
                if ($hit) {
                    $used[$index] = true;

                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $tree
     *
     * @return list<array<string, mixed>>
     */
    private static function descendants(array $tree, string $path): array
    {
        if ('' === $path) {
            return [];
        }

        return array_values(array_filter(
            $tree,
            static fn (array $part): bool => str_starts_with(self::str($part['X-TIKA:embedded_resource_path'] ?? ''), $path.'/'),
        ));
    }

    /**
     * @param array<string, mixed> $part
     */
    private static function nameOf(array $part): string
    {
        $name = self::str($part['resourceName'] ?? '');
        if ('' === $name && self::isMail(self::type($part))) {
            $name = self::str($part['dc:title'] ?? '').'.eml';
        }

        return AttachmentName::clean($name);
    }

    private static function isMail(string $type): bool
    {
        return \in_array($type, self::MAIL_TYPES, true);
    }

    /**
     * @param array<string, mixed> $part
     */
    private static function type(array $part): string
    {
        return strtolower(trim(explode(';', self::str($part['Content-Type'] ?? ''))[0]));
    }

    private static function lastSegment(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $slash = strrpos($path, '/');

        return false === $slash ? $path : substr($path, $slash + 1);
    }

    private static function addresses(mixed $value): string
    {
        $list = \is_array($value) ? $value : [$value];
        $clean = [];
        foreach ($list as $item) {
            $item = trim(self::str($item), " '");
            if ('' !== $item) {
                $clean[] = $item;
            }
        }

        return implode(', ', $clean);
    }

    private static function date(string $value): string
    {
        if ('' === $value) {
            return '';
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i').' UTC';
        } catch (\Exception) {
            return '';
        }
    }

    private static function str(mixed $value): string
    {
        if (\is_array($value)) {
            return implode(', ', array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $value));
        }

        return \is_scalar($value) ? (string) $value : '';
    }
}
