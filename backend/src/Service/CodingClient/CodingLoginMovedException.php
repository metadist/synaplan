<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

/** The terminal is in another network than the person was told when they allowed its login. */
final class CodingLoginMovedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The terminal is in another network than the person was told.');
    }
}
