<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\DevOnlyHeaderStripper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class DevOnlyHeaderStripperTest extends TestCase
{
    public function testTheFixtureHeaderIsDroppedInProduction(): void
    {
        $request = $this->handle('prod');

        self::assertFalse($request->headers->has('x-fixture'));
        self::assertSame('keep', $request->headers->get('x-other'));
    }

    public function testDevAndTestKeepTheFixtureHeader(): void
    {
        self::assertSame('tool-loop', $this->handle('dev')->headers->get('x-fixture'));
        self::assertSame('tool-loop', $this->handle('test')->headers->get('x-fixture'));
    }

    private function handle(string $environment): Request
    {
        $request = Request::create('/v1/messages', 'POST');
        $request->headers->set('x-fixture', 'tool-loop');
        $request->headers->set('x-other', 'keep');
        $kernel = $this->createStub(HttpKernelInterface::class);

        (new DevOnlyHeaderStripper($environment))->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }
}
