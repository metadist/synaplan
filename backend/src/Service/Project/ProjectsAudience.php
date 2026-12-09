<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * Who the projects switch turns the feature on for.
 */
enum ProjectsAudience
{
    case Off;

    /** Accounts with the admin level only; everyone else gets what Off gives. */
    case Admins;

    case Everyone;
}
