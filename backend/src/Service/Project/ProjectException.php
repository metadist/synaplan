<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * A request about a project that cannot be done. The code is the HTTP status
 * the controller answers with.
 */
final class ProjectException extends \RuntimeException
{
    /** Reasons a page says in its own words, whatever language the person reads. */
    public const PROJECT_FULL = 'project_full';
    public const STORAGE_FULL = 'storage_full';
    public const TEXT_TOO_LONG = 'text_too_long';

    public const NOT_FOUND = 404;
    public const INVALID = 422;
    public const LIMIT = 409;
    public const RATE_LIMITED = 429;
    public const UPSTREAM = 502;

    private function __construct(string $message, int $status, public readonly ?string $reason = null)
    {
        parent::__construct($message, $status);
    }

    public static function notFound(string $what): self
    {
        return new self($what.' not found', self::NOT_FOUND);
    }

    public static function invalid(string $message, ?string $reason = null): self
    {
        return new self($message, self::INVALID, $reason);
    }

    /** A project that holds the most items it can. */
    public static function projectFull(int $max): self
    {
        return new self('This project holds the most items it can ('.$max.')', self::INVALID, self::PROJECT_FULL);
    }

    /** A limit of the project or of the account: `PROJECT_FULL` or `STORAGE_FULL`. */
    public static function limit(string $message, string $reason): self
    {
        return new self($message, self::LIMIT, $reason);
    }

    public static function rateLimited(string $message): self
    {
        return new self($message, self::RATE_LIMITED);
    }

    public static function upstream(string $message): self
    {
        return new self($message, self::UPSTREAM);
    }
}
