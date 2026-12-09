<?php

declare(strict_types=1);

namespace App\Service\Setup;

/**
 * Where the person in the setup wizard finds the setup token.
 */
enum SetupTokenSource: string
{
    /** The backend made the token and printed it to its log. */
    case Log = 'log';

    /** The deployment supplied the token in the SETUP_TOKEN variable. */
    case Environment = 'environment';
}
