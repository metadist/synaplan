<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\Service\Office\Assistant\EditorAssistantSession;
use App\Service\Office\Wopi\WopiTokenService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class EditorAssistantSessionTest extends TestCase
{
    /** It lasts as long as the access the page handed to the editor, and ends with the last one. */
    public function testTheMarkEndsWithTheAccessOfTheEditor(): void
    {
        $clock = new MockClock();
        $session = new EditorAssistantSession(new ArrayAdapter(clock: $clock));

        self::assertFalse($session->isOpen(4));

        $session->keepOpen(4);
        self::assertTrue($session->isOpen(4));
        self::assertFalse($session->isOpen(5), 'each person has their own');

        $clock->sleep(WopiTokenService::TTL_SECONDS - 60);
        self::assertTrue($session->isOpen(4));

        $session->keepOpen(4);
        $clock->sleep(WopiTokenService::TTL_SECONDS - 60);
        self::assertTrue($session->isOpen(4), 'the page fetched the next access in time');

        $clock->sleep(120);
        self::assertFalse($session->isOpen(4), 'the editor was closed');
    }
}
