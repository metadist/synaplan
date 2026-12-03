<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Routing\RouteCollection;

/**
 * A test that calls routes as an account that does not own what the path
 * names, and asserts it is refused. RouteIsolationLedgerTest counts the
 * routes it names as covered.
 */
interface RouteAccessProbe
{
    /**
     * @return list<string> route names this test calls as someone other than the owner
     */
    public static function probedRoutes(RouteCollection $routes): array;
}
