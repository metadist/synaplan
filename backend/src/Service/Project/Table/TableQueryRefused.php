<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * A question about a table that the server does not compute, with one
 * sentence for the model on why and what to do instead.
 */
final class TableQueryRefused extends \DomainException
{
}
