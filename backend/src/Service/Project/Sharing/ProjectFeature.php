<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

/** The parts of a project that have a switch of their own. */
enum ProjectFeature
{
    case Projects;
    case Board;
    case Calendar;
    case Export;
    case Sharing;
}
