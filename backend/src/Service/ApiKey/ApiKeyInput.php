<?php

declare(strict_types=1);

namespace App\Service\ApiKey;

use App\Exception\InvalidApiKeyInputException;
use App\Security\ApiKeyScopeVocabulary;

/**
 * Checks the name and scopes a key request sends, before anything is stored.
 */
final class ApiKeyInput
{
    /** Length of `BAPIKEYS.BNAME`. */
    public const MAX_NAME_LENGTH = 128;

    /** More scopes than the vocabulary holds can only be a mistake. */
    private const MAX_SCOPES = 32;

    private function __construct()
    {
    }

    /**
     * @throws InvalidApiKeyInputException
     */
    public static function name(mixed $raw): string
    {
        $name = \is_string($raw) ? trim($raw) : '';
        if ('' === $name) {
            throw new InvalidApiKeyInputException('Name is required.', 'name');
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidApiKeyInputException(sprintf('Name must be at most %d characters.', self::MAX_NAME_LENGTH), 'name');
        }

        return $name;
    }

    /**
     * A non-empty list of known scopes, trimmed and without duplicates.
     *
     * @return list<string>
     *
     * @throws InvalidApiKeyInputException
     */
    public static function scopes(mixed $raw): array
    {
        if (!\is_array($raw) || !array_is_list($raw)) {
            throw new InvalidApiKeyInputException('Scopes must be a list of strings.', 'scopes');
        }

        if (\count($raw) > self::MAX_SCOPES) {
            throw new InvalidApiKeyInputException(sprintf('At most %d scopes are allowed.', self::MAX_SCOPES), 'scopes');
        }

        $scopes = [];
        foreach ($raw as $scope) {
            if (!\is_string($scope)) {
                throw new InvalidApiKeyInputException('Scopes must be a list of strings.', 'scopes');
            }
            $scope = trim($scope);
            if (!ApiKeyScopeVocabulary::isKnown($scope)) {
                throw new InvalidApiKeyInputException(sprintf('Unknown scope "%s".', mb_substr($scope, 0, 64)), 'scopes');
            }
            $scopes[$scope] = true;
        }

        if ([] === $scopes) {
            throw new InvalidApiKeyInputException('Choose at least one scope.', 'scopes');
        }

        return array_keys($scopes);
    }
}
