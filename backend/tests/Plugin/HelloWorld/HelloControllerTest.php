<?php

declare(strict_types=1);

namespace App\Tests\Plugin\HelloWorld;

use PHPUnit\Framework\TestCase;
use Plugin\HelloWorld\Controller\HelloController;

final class HelloControllerTest extends TestCase
{
    public function testTheSampleRouteGreetsTheAccountItWasCalledFor(): void
    {
        $response = (new HelloController())->hello(7);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['message' => 'Hello from plugin!', 'userId' => 7, 'plugin' => 'hello_world'],
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR),
        );
    }
}
