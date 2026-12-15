<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dav;

use App\Service\Dav\DavException;
use App\Service\Dav\DavTarget;
use App\Service\Dav\WebDavClient;
use App\Service\Security\SsrfGuard;
use App\Tests\Support\UploadReceiver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Uploads against a real socket, because the difference between "still
 * sending" and "silent" lies in the HTTP client's own timers. The client's 20
 * seconds are shortened, so a case takes two seconds at most.
 */
final class WebDavSlowUploadTest extends TestCase
{
    private ?UploadReceiver $receiver = null;

    protected function tearDown(): void
    {
        $this->receiver?->stop();
    }

    public function testAnUploadMayTakeLongerThanTheTimeoutWhileBytesAreMoving(): void
    {
        $status = $this->client(1.0)->put($this->target(UploadReceiver::SLOW), 'film.mp4', str_repeat('x', UploadReceiver::FILE_BYTES), 'video/mp4');

        self::assertSame(201, $status);
    }

    public function testAServerThatSaysItIsStillWorkingIsNotSilent(): void
    {
        $status = $this->client(0.6)->put($this->target(UploadReceiver::WORKING), 'film.mp4', str_repeat('x', UploadReceiver::FILE_BYTES), 'video/mp4');

        self::assertSame(201, $status);
    }

    public function testAnUploadThatStopsMovingEndsAfterTheTimeout(): void
    {
        $started = microtime(true);

        try {
            $this->client(0.5)->put($this->target(UploadReceiver::SILENT), 'film.mp4', str_repeat('x', UploadReceiver::FILE_BYTES), 'video/mp4');
            self::fail('Expected a DavException');
        } catch (DavException $e) {
            self::assertSame('127.0.0.1 did not answer in time.', $e->getMessage());
            self::assertLessThan(5.0, microtime(true) - $started);
        }
    }

    public function testAnUploadEndsAtItsLimitEvenWhileBytesAreMoving(): void
    {
        $this->expectException(DavException::class);
        $this->expectExceptionMessage('127.0.0.1 did not answer in time.');

        $this->client(20.0)->put($this->target(UploadReceiver::SLOW), 'film.mp4', str_repeat('x', UploadReceiver::FILE_BYTES), 'video/mp4', [], 1);
    }

    private function client(float $timeoutSeconds): WebDavClient
    {
        return new WebDavClient(HttpClient::create(), new SsrfGuard(), true, 'dev', $timeoutSeconds);
    }

    private function target(string $behaviour): DavTarget
    {
        $this->receiver = UploadReceiver::start($behaviour);

        return new DavTarget($this->receiver->url, 'ada', 'app-password-xyz');
    }
}
