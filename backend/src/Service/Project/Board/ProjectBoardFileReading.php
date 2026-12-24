<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/** How far the board came with a file. */
enum ProjectBoardFileReading
{
    /** It is read, or it is not for the board. */
    case Done;

    /** The person's budget is used up or the board is full: the rest is read when there is room again. */
    case Waits;

    /** The model gave no answer. */
    case Failed;
}
