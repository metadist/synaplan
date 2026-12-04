<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use PHPUnit\Framework\TestCase;
use Plugin\SynaScriber\Service\PartnerSetup;

final class PartnerSetupTest extends TestCase
{
    public function testTheBearerAudienceWinsOverTheClientId(): void
    {
        $setup = new PartnerSetup('https://id.example.com/realms/main/', 'synaplan', 'synaplan-api', '6.1.0');

        self::assertSame(
            ['issuer' => 'https://id.example.com/realms/main', 'audience' => 'synaplan-api', 'release' => '6.1.0'],
            $setup->view(),
        );
    }

    public function testADiscoveryDocumentUrlBecomesItsIssuer(): void
    {
        foreach ([
            'https://id.example.com/realms/main/.well-known/openid-configuration',
            'https://id.example.com/realms/main/.well-known/openid-configuration/',
            'https://id.example.com/realms/main',
        ] as $url) {
            self::assertSame('https://id.example.com/realms/main', (new PartnerSetup($url, '', '', ''))->view()['issuer'], $url);
        }
    }

    public function testWithoutABearerAudienceTheClientIdIsTheAudience(): void
    {
        self::assertSame('synaplan', (new PartnerSetup('', 'synaplan', ' ', '6.1.0'))->view()['audience']);
    }

    public function testADevelopmentBuildNamesNoRelease(): void
    {
        foreach (['dev', 'latest', '6.1', 'v6.1.0', '6.1.0-rc1'] as $version) {
            self::assertNull((new PartnerSetup('', '', '', $version))->view()['release'], $version);
        }
    }
}
