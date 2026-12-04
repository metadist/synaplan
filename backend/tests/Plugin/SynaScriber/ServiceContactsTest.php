<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use Plugin\SynaScriber\Service\ServiceContacts;

final class ServiceContactsTest extends PluginTestCase
{
    public function testContactsStayEmptyUntilAServiceReportsIn(): void
    {
        $this->settings();
        $contacts = new ServiceContacts($this->configRepository());

        self::assertSame(['jitsi' => null, 'opentalk' => null], $contacts->all());

        $contacts->note('jitsi', new \DateTimeImmutable('2026-12-03T15:00:00+01:00'));
        $contacts->note('bigbluebutton', new \DateTimeImmutable('2026-12-03T15:00:00+01:00'));

        self::assertSame(['jitsi' => '2026-12-03T15:00:00+01:00', 'opentalk' => null], $contacts->all());
    }
}
