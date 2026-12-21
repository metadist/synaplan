<?php

declare(strict_types=1);

namespace App\Service\Widget;

/**
 * What a saved widget form may change, depending on who saves it.
 *
 * A widget's credentials are the owner's alone. Everyone else sees a mask in
 * their place, and a mask that comes back in a saved form never replaces the
 * stored value. A credential is only safe together with the address it is
 * sent to: someone who may edit the widget but may not see the stored API
 * token cannot point that token at another address. They can set a new
 * address together with a token of their own.
 */
final class WidgetEditorConfig
{
    public const SECRET_MASK = '***';

    /** Config keys that are credentials. */
    public const SECRET_KEYS = ['slackWebhookUrl', 'externalApiToken'];

    /** The address the stored API token is sent to, and the token. */
    private const API_URL = 'externalApiUrl';
    private const API_TOKEN = 'externalApiToken';

    /**
     * The part of a submitted config that may be stored.
     *
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when someone other than the owner moves the stored token to another address
     */
    public static function accept(array $submitted, array $stored, bool $isOwner): array
    {
        foreach (self::SECRET_KEYS as $key) {
            if (self::SECRET_MASK === ($submitted[$key] ?? null)) {
                unset($submitted[$key]);
            }
        }

        if (!$isOwner && self::movesStoredToken($submitted, $stored)) {
            throw new \InvalidArgumentException('Only the owner can change the address the saved API token is sent to. Enter a new token together with the new address, or ask the owner.');
        }

        return $submitted;
    }

    /**
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $stored
     */
    private static function movesStoredToken(array $submitted, array $stored): bool
    {
        if (!array_key_exists(self::API_URL, $submitted) || '' === self::text($stored[self::API_TOKEN] ?? null)) {
            return false;
        }
        if (self::text($submitted[self::API_URL]) === self::text($stored[self::API_URL] ?? null)) {
            return false;
        }

        // A token that comes with the new address replaces the stored one,
        // so the stored one goes nowhere. Anything else keeps it.
        return !array_key_exists(self::API_TOKEN, $submitted) || !is_string($submitted[self::API_TOKEN]);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
