<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/** How far the reading of a file came, and what the rest of it waits for. */
enum ProjectBoardFileReading: string
{
    /** Read to its end, or there is nothing to read. */
    case Done = 'done';
    /** The person's budget is used up. */
    case NoBudget = 'budget';
    /** The board holds as many items as a project may have. */
    case Full = 'full';
    /** The model gave no answer. */
    case NoAnswer = 'model';
}
