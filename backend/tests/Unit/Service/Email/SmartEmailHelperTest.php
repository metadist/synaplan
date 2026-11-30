<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Email;

use App\Service\Email\SmartEmailHelper;
use App\Service\Email\SmartMailboxConfig;
use PHPUnit\Framework\TestCase;

final class SmartEmailHelperTest extends TestCase
{
    public function testWithoutSettingsItAcceptsTheSynaplanDomains(): void
    {
        $helper = new SmartEmailHelper();

        self::assertTrue($helper->isValidSmartAddress('smart@synaplan.net'));
        self::assertTrue($helper->isValidSmartAddress(' Smart+Project@Synaplan.COM '));
        self::assertFalse($helper->isValidSmartAddress('smart@example.org'));
        self::assertSame('smart@synaplan.net', $helper->getBaseAddress());
        self::assertSame(['smart@synaplan.net', 'smart@synaplan.com'], $helper->baseAddresses());
    }

    public function testItUsesTheConfiguredDomains(): void
    {
        $helper = new SmartEmailHelper(new SmartMailboxConfig(domains: 'example.org,example.com'));

        self::assertTrue($helper->isValidSmartAddress('smart@example.org'));
        self::assertTrue($helper->isValidSmartAddress('smart+support@example.com'));
        self::assertFalse($helper->isValidSmartAddress('smart@synaplan.net'));
        self::assertFalse($helper->isValidSmartAddress('smart@sub.example.org'));
        self::assertFalse($helper->isValidSmartAddress('smart@exampleXorg'));
        self::assertFalse($helper->isValidSmartAddress('notsmart@example.org'));
        self::assertSame('support', $helper->extractKeyword('smart+Support@Example.com'));
        self::assertNull($helper->extractKeyword('smart@example.org'));
        self::assertNull($helper->extractKeyword('smart+support@synaplan.net'));
        self::assertSame('smart@example.org', $helper->getBaseAddress());
        self::assertSame('smart+my-topic@example.org', $helper->buildAddress('My-Topic!'));
        self::assertSame('smart@example.org', $helper->buildAddress('!!!'));
        self::assertSame(['smart@example.org', 'smart@example.com'], $helper->baseAddresses());
    }
}
