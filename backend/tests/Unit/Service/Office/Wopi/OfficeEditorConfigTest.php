<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Wopi;

use App\Module\Sidecar\OfficeEditorModule;
use App\Service\Office\Wopi\OfficeEditorConfig;
use App\Service\Office\Wopi\WopiDiscoveryParser;
use App\Tests\Unit\Module\Fixture\FakeSidecarHealthProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where the backend asks Collabora for its discovery document. The editor
 * and the converter are not always one server, and discovery describes the
 * editor.
 */
final class OfficeEditorConfigTest extends TestCase
{
    private const string SIDECAR = 'http://collabora:9980';

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function setups(): iterable
    {
        yield 'dev compose: the browser uses a published port, the backend asks the sidecar' => [
            'http://localhost:9981', self::SIDECAR, '', self::SIDECAR,
        ];
        yield 'dev compose on 127.0.0.1' => [
            'http://127.0.0.1:9981/', self::SIDECAR, '', self::SIDECAR,
        ];
        yield 'dev compose on IPv6 loopback' => [
            'http://[::1]:9981', self::SIDECAR, '', self::SIDECAR,
        ];
        yield 'a name under .localhost is this machine too' => [
            'http://office.localhost:9981', self::SIDECAR, '', self::SIDECAR,
        ];
        yield 'an office server of its own, the sidecar only converts' => [
            'https://office.example.com', self::SIDECAR, '', 'https://office.example.com',
        ];
        yield 'the Collabora of a Nextcloud, without a sidecar' => [
            'https://cloud.example.com/collabora/', '', '', 'https://cloud.example.com/collabora',
        ];
        yield 'the sidecar is switched off' => [
            'http://localhost:9981', 'disabled', '', 'http://localhost:9981',
        ];
        yield 'a name that only starts like a loopback address is not one' => [
            'https://127.0.0.1.example.com', self::SIDECAR, '', 'https://127.0.0.1.example.com',
        ];
        yield 'the operator names the source: a backend that cannot reach the public address' => [
            'https://office.example.com', self::SIDECAR, ' http://office-internal:9980/ ', 'http://office-internal:9980',
        ];
        yield 'the named source wins over the loopback rule' => [
            'http://localhost:9981', self::SIDECAR, 'http://other:9980', 'http://other:9980',
        ];
        yield 'a disabled source counts as not set' => [
            'https://office.example.com', self::SIDECAR, 'disabled', 'https://office.example.com',
        ];
    }

    #[DataProvider('setups')]
    public function testDiscoveryComesFromTheEditor(string $publicUrl, string $convertUrl, string $discoveryUrl, string $expected): void
    {
        $config = new OfficeEditorConfig($publicUrl, 'http://backend:80', $convertUrl, 'http://localhost:5173', $discoveryUrl);

        $this->assertSame($expected, $config->discoverySource());
    }

    public function testTheModuleProbesTheSameAddressTheBackendReads(): void
    {
        $config = new OfficeEditorConfig('https://office.example.com/', 'https://app.example.com', self::SIDECAR, 'https://app.example.com');
        $probe = new FakeSidecarHealthProbe(reachable: ['https://office.example.com/hosting/discovery' => true]);

        $status = (new OfficeEditorModule($probe, $config))->status();

        $this->assertSame(['https://office.example.com/hosting/discovery'], $probe->reachableCalls);
        $this->assertTrue($status->healthy);
        $this->assertSame(['url' => 'https://office.example.com', 'discovery_url' => 'https://office.example.com'], $status->details);
    }

    public function testAnEditorThatDoesNotAnswerSaysWhereTheBackendLooked(): void
    {
        $config = new OfficeEditorConfig('https://office.example.com', 'https://app.example.com', self::SIDECAR, 'https://app.example.com', 'http://office-internal:9980');

        $status = (new OfficeEditorModule(new FakeSidecarHealthProbe(), $config))->status();

        $this->assertTrue($status->configured);
        $this->assertFalse($status->healthy);
        $this->assertSame('needs_setup', $status->state());
        $this->assertSame('http://office-internal:9980', $status->details['discovery_url']);
    }

    public function testWithoutBothAddressesTheModuleIsAbsentAndAsksNobody(): void
    {
        $probe = new FakeSidecarHealthProbe();
        $module = new OfficeEditorModule($probe, new OfficeEditorConfig('https://office.example.com', '', self::SIDECAR, ''));

        $this->assertFalse($module->isConfigured());
        $this->assertSame('absent', $module->status()->state());
        $this->assertSame([], $probe->reachableCalls);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function editorPages(): iterable
    {
        yield 'a server of its own' => [
            'https://office.example.com', '/browser/abc/cool.html?', 'https://office.example.com/browser/abc/cool.html?',
        ];
        yield 'behind a path prefix, asked under its public address: the prefix is in the path already' => [
            'https://cloud.example.com/collabora/', '/collabora/browser/abc/cool.html?', 'https://cloud.example.com/collabora/browser/abc/cool.html?',
        ];
        yield 'behind a path prefix, asked under its service name: the path has no prefix' => [
            'https://cloud.example.com/collabora', '/browser/abc/cool.html?', 'https://cloud.example.com/collabora/browser/abc/cool.html?',
        ];
        yield 'a path that only starts like the prefix keeps it' => [
            'https://cloud.example.com/collabora', '/collabora2/browser/abc/cool.html?', 'https://cloud.example.com/collabora/collabora2/browser/abc/cool.html?',
        ];
    }

    #[DataProvider('editorPages')]
    public function testEditorPageCarriesThePublicPrefixOnce(string $publicUrl, string $path, string $expected): void
    {
        $config = new OfficeEditorConfig($publicUrl, 'http://backend:80', '', 'https://app.example.com');

        $this->assertSame(
            $expected.'WOPISrc='.rawurlencode('http://backend:80/api/v1/wopi/files/9'),
            $config->editorUrl($path, $config->wopiSrc(9)),
        );
    }

    public function testDiscoveryOfAPrefixedEditorLeadsToOnePrefix(): void
    {
        $discovery = <<<'XML'
            <wopi-discovery>
              <net-zone name="external-https">
                <app name="writer">
                  <action default="true" ext="docx" name="edit" urlsrc="https://cloud.example.com/collabora/browser/abc/cool.html?"/>
                </app>
              </net-zone>
            </wopi-discovery>
            XML;
        $config = new OfficeEditorConfig('https://cloud.example.com/collabora', 'https://app.example.com', '', 'https://app.example.com');

        $action = WopiDiscoveryParser::parse($discovery)['docx'];

        $this->assertSame(
            'https://cloud.example.com/collabora/browser/abc/cool.html?WOPISrc='.rawurlencode('https://app.example.com/api/v1/wopi/files/4'),
            $config->editorUrl($action['path'], $config->wopiSrc(4)),
        );
    }
}
