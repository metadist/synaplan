<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Service\Auth\TurnstileHostnames;
use PHPUnit\Framework\TestCase;

final class TurnstileHostnamesTest extends TestCase
{
    public function testTheAppsOwnTwoAddressesCount(): void
    {
        $names = new TurnstileHostnames('https://chat.example.com', 'https://api.example.com:8443/base', '');

        $this->assertSame(['chat.example.com', 'api.example.com'], $names->all());
        $this->assertTrue($names->allows('chat.example.com'));
        $this->assertTrue($names->allows('api.example.com'), 'The phone app solves its check on a page of the API host');
    }

    public function testOneNameForBothAddressesIsListedOnce(): void
    {
        $names = new TurnstileHostnames('https://web.example.com', 'https://web.example.com', 'web.example.com');

        $this->assertSame(['web.example.com'], $names->all());
    }

    public function testNothingElseCounts(): void
    {
        $names = new TurnstileHostnames('https://web.example.com', 'https://web.example.com', '');

        $this->assertFalse($names->allows('www.example.com'), 'Another page under the same widget');
        $this->assertFalse($names->allows('example.com'), 'The parent domain is not the app');
        $this->assertFalse($names->allows('web.example.com.evil.test'));
        $this->assertFalse($names->allows('evil-web.example.com'));
        $this->assertFalse($names->allows(''));
        $this->assertFalse($names->allows(null), 'An answer that names no host proves nothing');
    }

    public function testTheSettingAddsNames(): void
    {
        $names = new TurnstileHostnames('https://web.example.com', 'https://web.example.com', ' app.example.com , https://Chat.Example.ORG/login,,alias.example.net:8443 ');

        $this->assertSame(['web.example.com', 'app.example.com', 'chat.example.org', 'alias.example.net'], $names->all());
        $this->assertTrue($names->allows('app.example.com'));
        $this->assertTrue($names->allows('chat.example.org'), 'An address in the setting counts by its host');
        $this->assertTrue($names->allows('alias.example.net'), 'A port in the setting is dropped: Cloudflare reports the name alone');
    }

    public function testNamesCompareWithoutCaseAndWithoutATrailingDot(): void
    {
        $names = new TurnstileHostnames('https://Web.Example.com', 'https://web.example.com', '');

        $this->assertTrue($names->allows('WEB.example.COM'));
        $this->assertTrue($names->allows('web.example.com.'));
    }

    public function testAnInternationalNameCountsInTheFormTheBrowserReports(): void
    {
        $hostnames = new TurnstileHostnames('https://bücher.example', 'https://api.bücher.example:8443/', 'Straße.example');

        self::assertSame(['xn--bcher-kva.example', 'api.xn--bcher-kva.example', 'xn--strae-oqa.example'], $hostnames->all());
        self::assertTrue($hostnames->allows('xn--bcher-kva.example'), 'What the browser and Cloudflare report');
        self::assertTrue($hostnames->allows('bücher.example'));
        self::assertTrue($hostnames->allows('BÜCHER.example.'));
        self::assertTrue($hostnames->allows('xn--strae-oqa.example'));
        self::assertFalse($hostnames->allows('bucher.example'), 'The look-alike without the umlaut is another name');
        self::assertFalse($hostnames->allows('xn--bcher-kva.example.evil.test'));
    }

    public function testANameWithNoAsciiFormIsNoName(): void
    {
        $hostnames = new TurnstileHostnames('https://bü cher.example', '', "b\u{fc}\x00cher.example");

        self::assertSame([], $hostnames->all());
        self::assertFalse($hostnames->allows('bü cher.example'));
        self::assertFalse($hostnames->allows("\xff\xfe.example"));
    }

    public function testAStarInTheSettingSwitchesTheComparisonOff(): void
    {
        $names = new TurnstileHostnames('https://web.example.com', 'https://web.example.com', 'app.example.com, *');

        $this->assertTrue($names->allows('tenant-17.example.org'));
        $this->assertTrue($names->allows(null), 'Off is off: an answer that names no host passes too');
        $this->assertSame(['*'], $names->all(), 'The log line says that every name counts');
    }

    public function testAStarInsideANameIsNoSwitch(): void
    {
        $names = new TurnstileHostnames('https://web.example.com', 'https://web.example.com', '*.example.com');

        $this->assertFalse($names->allows('app.example.com'), 'Only a lone * switches the comparison off; a pattern is no name');
        $this->assertSame(['web.example.com'], $names->all());
    }

    public function testAddressesThatNameNoHostGiveAnEmptyList(): void
    {
        $names = new TurnstileHostnames('', 'not an address', ' , ');

        $this->assertSame([], $names->all());
        $this->assertFalse($names->allows('web.example.com'), 'Nothing is accepted when the installation does not say where it lives');
    }
}
