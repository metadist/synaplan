<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Service\Api\InvalidRequestField;
use App\Service\Api\RequestFields;
use PHPUnit\Framework\TestCase;

final class RequestFieldsTest extends TestCase
{
    public function testNothingIsCast(): void
    {
        foreach ([['v' => '1'], ['v' => true], ['v' => NAN], ['v' => [1]]] as $body) {
            try {
                RequestFields::number($body, 'v', 0, 2);
                self::fail('accepted '.var_export($body['v'], true));
            } catch (InvalidRequestField $e) {
                self::assertSame('v', $e->param);
            }
        }
    }

    public function testMissingAndNullReadAsNull(): void
    {
        self::assertNull(RequestFields::number([], 'v', 0, 1));
        self::assertNull(RequestFields::integer(['v' => null], 'v', 0, 1));
        self::assertNull(RequestFields::boolean([], 'v'));
        self::assertNull(RequestFields::string(['v' => null], 'v', 3));
    }

    public function testBoundsAreInclusive(): void
    {
        self::assertSame(0.0, RequestFields::number(['v' => 0], 'v', 0, 2));
        self::assertSame(2.0, RequestFields::number(['v' => 2], 'v', 0, 2));
        self::assertSame(5, RequestFields::integer(['v' => 5.0], 'v', 1, 5));
    }

    public function testAHugeFloatIsNotTakenForAnInteger(): void
    {
        $this->expectException(InvalidRequestField::class);

        RequestFields::integer(['v' => 1e300], 'v', 1, PHP_INT_MAX);
    }
}
