<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Service\File\UploadRefusal;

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
    public const BUDGET_USED_UP = 'budget_used_up';
    public const EXPORT_TOO_LARGE = 'export_too_large';
    public const EXPORT_RUNNING = 'export_running';
    public const EXPORT_BUSY = 'export_busy';

    /** Nobody was invited, so there is nobody to share something with. */
    public const NOT_SHARED = 'project_not_shared';
    /** A group brings the person in; only leaving it takes them out. */
    public const MEMBER_BY_GROUP = 'member_by_group';

    public const FORBIDDEN = 403;
    public const NOT_FOUND = 404;
    public const INVALID = 422;
    public const LIMIT = 409;
    public const TOO_LARGE = 413;
    public const RATE_LIMITED = 429;
    public const UPSTREAM = 502;
    public const BUSY = 503;

    /**
     * @param ?int $resetAt the Unix time at which a used-up limit frees again
     */
    private function __construct(
        string $message,
        int $status,
        public readonly ?string $reason = null,
        public readonly ?int $resetAt = null,
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(string $what): self
    {
        return new self($what.' not found', self::NOT_FOUND);
    }

    /** Something in a shared project that only somebody else may do; said to its members alone, a stranger hears that there is no such project. */
    public static function forbidden(string $message = 'Only the owner of this project can do this'): self
    {
        return new self($message, self::FORBIDDEN);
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

    public static function exportTooLarge(): self
    {
        return new self('The project is too large for one export. Export one group at a time.', self::TOO_LARGE, self::EXPORT_TOO_LARGE);
    }

    /** One export at a time per person. */
    public static function exportRunning(): self
    {
        return new self('Another export is still running. Wait until it is done.', self::RATE_LIMITED, self::EXPORT_RUNNING);
    }

    /** This server sends as many exports as it may; the person's own is not among them. */
    public static function exportBusy(): self
    {
        return new self('Other exports are running right now. Try again in a few minutes.', self::BUSY, self::EXPORT_BUSY);
    }

    /**
     * The account has used up its limit for reading files. The upload names
     * the same reason for a single file.
     *
     * @param ?int $resetAt null when the limit never frees again by itself
     */
    public static function rateLimited(?int $resetAt = null): self
    {
        return new self('Your limit for reading files is used up', self::RATE_LIMITED, UploadRefusal::RATE, $resetAt);
    }

    public static function budgetUsedUp(): self
    {
        return new self('Your budget for this month is used up', self::RATE_LIMITED, self::BUDGET_USED_UP);
    }

    public static function upstream(string $message): self
    {
        return new self($message, self::UPSTREAM);
    }
}
