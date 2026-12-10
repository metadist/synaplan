<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/** The answers sent for a run's questions do not fit them. */
final class ChatRunInvalidAnswers extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('answers must hold one entry per question: an option of that question, a text where it allows one, or skipped.');
    }
}
