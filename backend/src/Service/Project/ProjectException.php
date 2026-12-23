<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * A request about a project that cannot be done. The code is the HTTP status
 * the controller answers with.
 */
final class ProjectException extends \RuntimeException
{
    /** The reason a full project gives, for a page that says it in its own words. */
    public const PROJECT_FULL = 'project_full';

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

    public static function invalid(string $message): self
    {
        return new self($message, self::INVALID);
    }

    /** A project that holds the most items it can. */
    public static function projectFull(int $max): self
    {
        return new self('This project holds the most items it can ('.$max.')', self::INVALID, self::PROJECT_FULL);
    }

    public static function limit(string $message): self
    {
        return new self($message, self::LIMIT);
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
