<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Service\Auth\Provider\OidcPartnerEnvironment;
use Psr\Log\LoggerInterface;

/**
 * Partners from the `PARTNERS` variable: a JSON list of objects with
 * `slug`, `name` and, optionally, `distributor` (the email of an account),
 * `status` (`active` or `paused`), `affiliateRef` and `managers` (a list of
 * emails).
 *
 * A slug follows the rule of a sign-in partner's slug, so a partner and its
 * sign-in share it. An entry that breaks a rule is refused alone, with a log
 * line that names its index, its slug and the reason: it never takes another
 * partner or a sign-in down. The variable is read once per process.
 */
final class PartnerEnvironment
{
    public const VARIABLE = 'PARTNERS';

    public const AFFILIATE_REF_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';

    public const MANAGERS_MAX = 50;

    private const FIELDS = ['slug', 'name', 'distributor', 'status', 'affiliateRef', 'managers'];

    /** The length of `BUSER.BMAIL`. */
    private const MAIL_MAX_LENGTH = 128;

    /** @var array<string, PartnerEntry>|null by slug */
    private ?array $entries = null;

    public function __construct(
        private readonly string $partners,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function entry(string $slug): ?PartnerEntry
    {
        return $this->entries()[$slug] ?? null;
    }

    /**
     * @return array<string, PartnerEntry> by slug
     */
    public function entries(): array
    {
        return $this->entries ??= $this->read();
    }

    /**
     * @return array<string, PartnerEntry>
     */
    private function read(): array
    {
        if ('' === trim($this->partners)) {
            return [];
        }

        try {
            $list = json_decode($this->partners, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('PARTNERS is not valid JSON; no partner is read from it', ['error' => $e->getMessage()]);

            return [];
        }
        if (!is_array($list) || !array_is_list($list)) {
            $this->logger->error('PARTNERS must be a JSON list of objects; no partner is read from it');

            return [];
        }

        $entries = [];
        foreach ($list as $index => $entry) {
            $isObject = is_array($entry) && [] !== $entry && !array_is_list($entry);
            $slug = $isObject && is_string($entry['slug'] ?? null) ? $entry['slug'] : null;
            $reason = $isObject ? $this->refusal($entry, $entries) : 'the entry is not an object';
            if (null !== $reason) {
                $this->logger->error('Partner entry refused', ['index' => $index, 'slug' => $slug, 'reason' => $reason]);
                continue;
            }

            /* @var array<string, mixed> $entry */
            $entries[(string) $slug] = $this->entryOf($entry);
        }

        return $entries;
    }

    /**
     * Why an entry is refused, or null when it is usable.
     *
     * @param array<mixed>                $entry
     * @param array<string, PartnerEntry> $accepted the earlier entries
     */
    private function refusal(array $entry, array $accepted): ?string
    {
        $unknown = array_diff(array_map('strval', array_keys($entry)), self::FIELDS);
        if ([] !== $unknown) {
            return 'unknown field: '.implode(', ', $unknown);
        }

        $slug = $entry['slug'] ?? null;
        if (!is_string($slug) || 1 !== preg_match('/^'.OidcPartnerEnvironment::SLUG_PATTERN.'$/', $slug)) {
            return 'slug must be 1 to 32 lowercase letters, digits or hyphens, starting and ending with a letter or digit';
        }
        if (in_array($slug, OidcPartnerEnvironment::RESERVED_SLUGS, true)) {
            return 'slug is reserved';
        }
        if (isset($accepted[$slug])) {
            return 'slug appears more than once';
        }

        $name = $entry['name'] ?? null;
        if (!is_string($name) || '' === trim($name) || mb_strlen(trim($name)) > Partner::NAME_MAX_LENGTH) {
            return 'name is required, at most '.Partner::NAME_MAX_LENGTH.' characters';
        }
        if (array_key_exists('status', $entry) && !in_array($entry['status'], Partner::STATUSES, true)) {
            return 'status must be '.implode(' or ', Partner::STATUSES).', or left out';
        }
        if (array_key_exists('distributor', $entry) && !self::isEmail($entry['distributor'])) {
            return 'distributor must be the email of an account, or left out';
        }
        $affiliateRef = $entry['affiliateRef'] ?? null;
        if (array_key_exists('affiliateRef', $entry) && (!is_string($affiliateRef) || 1 !== preg_match(self::AFFILIATE_REF_PATTERN, $affiliateRef))) {
            return 'affiliateRef must be 1 to 64 letters, digits, dots, colons, underscores or hyphens, or left out';
        }
        foreach ($accepted as $other) {
            if (null !== $affiliateRef && $affiliateRef === $other->affiliateRef) {
                return 'affiliateRef is the one of '.$other->slug;
            }
        }

        return $this->managersRefusal($entry);
    }

    /**
     * @param array<mixed> $entry
     */
    private function managersRefusal(array $entry): ?string
    {
        if (!array_key_exists('managers', $entry)) {
            return null;
        }
        $managers = $entry['managers'];
        if (!is_array($managers) || !array_is_list($managers) || count($managers) > self::MANAGERS_MAX) {
            return 'managers must be a list of at most '.self::MANAGERS_MAX.' emails, or left out';
        }
        foreach ($managers as $manager) {
            if (!self::isEmail($manager)) {
                return 'managers must hold emails only';
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry an entry {@see refusal()} accepted
     */
    private function entryOf(array $entry): PartnerEntry
    {
        /** @var list<string> $managers */
        $managers = $entry['managers'] ?? [];

        return new PartnerEntry(
            slug: (string) $entry['slug'],
            name: trim((string) $entry['name']),
            distributor: isset($entry['distributor']) ? self::folded((string) $entry['distributor']) : null,
            status: (string) ($entry['status'] ?? Partner::STATUS_ACTIVE),
            affiliateRef: isset($entry['affiliateRef']) ? (string) $entry['affiliateRef'] : null,
            managers: array_values(array_unique(array_map(self::folded(...), $managers))),
        );
    }

    private static function isEmail(mixed $value): bool
    {
        return is_string($value)
            && mb_strlen(trim($value)) <= self::MAIL_MAX_LENGTH
            && false !== filter_var(trim($value), FILTER_VALIDATE_EMAIL);
    }

    /** An address the way two spellings of it compare: trimmed, lower case. */
    public static function folded(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
