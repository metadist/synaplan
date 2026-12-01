<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * How many files one uploaded mail may still add, shared by every mail
 * inside it, so a mail of mails cannot unfold into thousands of files.
 */
final class MailBudget
{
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
}
