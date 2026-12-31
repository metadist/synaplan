<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

/** What came of reading a file for its task. */
enum TaskReading
{
    /** The steps find its text, or that there is none in it. */
    case Read;
    /** No reader answered just now. Another try can help. */
    case NoReader;
    /** The readers answered, and none can open this file. */
    case Unreadable;
}
