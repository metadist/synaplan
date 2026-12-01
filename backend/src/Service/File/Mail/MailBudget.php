<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * How many files one uploaded mail may still add, and which it added,
 * shared by every mail inside it, so a mail of mails cannot unfold into
 * thousands of files.
 */
final class MailBudget
{
    /** @var list<array{int, int}> id and depth of every file the mail added */
    private array $added = [];

    public function __construct(private int $left = MailFilesConfig::TREE_MAX_FILES)
    {
    }

    public function take(): bool
    {
        if ($this->left <= 0) {
            return false;
        }
        --$this->left;

        return true;
    }

    public function left(): int
    {
        return $this->left;
    }

    public function added(int $fileId, int $depth): void
    {
        $this->added[] = [$fileId, $depth];
    }

    /**
     * @return list<int> ids of the files the mail added, the mail's own attachments first
     */
    public function addedFiles(): array
    {
        $added = $this->added;
        usort($added, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        return array_map(static fn (array $file): int => $file[0], $added);
    }
}
