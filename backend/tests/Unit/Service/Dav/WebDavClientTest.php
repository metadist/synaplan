<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dav;

use App\Service\Dav\DavException;
use App\Service\Dav\DavTarget;
use App\Service\Dav\WebDavClient;
use App\Service\Egress\EgressDestination;
use App\Service\Egress\EgressRefusedException;
use App\Service\Security\HostResolver;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WebDavClientTest extends TestCase
{
    /**
     * A literal public IP keeps the SSRF guard's DNS resolution out of the
     * test — deterministic and offline.
     */
    private const BASE_URL = 'https://93.184.216.34/remote.php/dav/files/ada';
    private const PASSWORD = 'app-password-xyz';

    public function testPutUploadsWithBasicAuthAndEncodedPath(): void
    {
        $captured = [];
        $client = $this->client([new MockResponse('', ['http_code' => 201])], $captured);

        $status = $client->put($this->target(), 'Synaplan/Bericht Küche.docx', 'content', 'application/octet-stream');

        self::assertSame(201, $status);
        self::assertSame('PUT', $captured[0]['method']);
        self::assertSame(self::BASE_URL.'/Synaplan/Bericht%20K%C3%BCche.docx', $captured[0]['url']);
    }

    public function testExistsIsTrueOnMultistatusAndFalseOn404(): void
    {
        $client = $this->client([
            new MockResponse('<multistatus/>', ['http_code' => 207]),
            new MockResponse('', ['http_code' => 404]),
        ]);

        self::assertTrue($client->exists($this->target(), 'Synaplan'));
        self::assertFalse($client->exists($this->target(), 'Synaplan'));
    }

    public function testMkcolTreatsAnExistingCollectionAsFine(): void
    {
        $client = $this->client([new MockResponse('', ['http_code' => 405])]);

        $client->mkcol($this->target(), 'Synaplan');
        $this->expectNotToPerformAssertions();
    }

    public function testCreateOnlyPutReports412InsteadOfThrowing(): void
    {
        $client = $this->client([new MockResponse('', ['http_code' => 412])]);

        $status = $client->put($this->target(), 'e1.ics', 'BEGIN:VCALENDAR', 'text/calendar', ['If-None-Match' => '*']);

        self::assertSame(412, $status);
    }

    public function testAuthFailureThrowsWithoutLeakingTheCredential(): void
    {
        $client = $this->client([new MockResponse('', ['http_code' => 401])]);

        try {
            $client->put($this->target(), 'x.txt', 'content', 'text/plain');
            self::fail('Expected a DavException');
        } catch (DavException $e) {
            self::assertSame(401, $e->statusCode);
            self::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }
    }

    public function testPrivateAddressesAreBlockedBeforeAnyRequest(): void
    {
        $client = $this->client([]);
        $target = new DavTarget('https://127.0.0.1/remote.php/dav/files/ada', 'ada', self::PASSWORD);

        $this->expectException(DavException::class);
        $this->expectExceptionMessage('private or reserved network');
        $client->exists($target, '');
    }

    public function testPlainHttpIsRejected(): void
    {
        $client = $this->client([]);
        $target = new DavTarget('http://93.184.216.34/remote.php/dav/files/ada', 'ada', self::PASSWORD);

        $this->expectException(DavException::class);
        $this->expectExceptionMessage('https');
        $client->exists($target, '');
    }

    public function testInsecureLocalIsIgnoredOutsideDev(): void
    {
        $client = $this->client([], allowInsecureLocal: true, environment: 'prod');
        $target = new DavTarget('http://127.0.0.1/remote.php/dav/files/ada', 'ada', self::PASSWORD);

        $this->expectException(DavException::class);
        $this->expectExceptionMessage('https');
        $client->exists($target, '');
    }

    public function testInsecureLocalAllowsHttpAndPrivateHostsInDev(): void
    {
        $captured = [];
        $client = $this->client(
            [new MockResponse('<multistatus/>', ['http_code' => 207])],
            $captured,
            allowInsecureLocal: true,
            environment: 'dev',
        );
        $target = new DavTarget('http://nextcloud/remote.php/dav/files/ada', 'ada', self::PASSWORD);

        self::assertTrue($client->exists($target, ''));
        self::assertSame('http://nextcloud/remote.php/dav/files/ada', $captured[0]['url']);
    }

    public function testListReturnsFilesAndSkipsTheFolderItself(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0"?>
            <d:multistatus xmlns:d="DAV:">
              <d:response>
                <d:href>/remote.php/dav/files/ada/Docs</d:href>
                <d:propstat><d:prop>
                  <d:displayname>Docs</d:displayname>
                  <d:resourcetype><d:collection/></d:resourcetype>
                </d:prop></d:propstat>
              </d:response>
              <d:response>
                <d:href>/remote.php/dav/files/ada/Docs/notes.txt</d:href>
                <d:propstat><d:prop>
                  <d:displayname>notes.txt</d:displayname>
                  <d:getcontentlength>12</d:getcontentlength>
                  <d:resourcetype></d:resourcetype>
                </d:prop></d:propstat>
              </d:response>
            </d:multistatus>
            XML;
        $captured = [];
        $client = $this->client([new MockResponse($xml, ['http_code' => 207])], $captured);

        $rows = $client->list($this->target(), 'Docs');

        self::assertSame('PROPFIND', $captured[0]['method']);
        self::assertSame([['name' => 'notes.txt', 'path' => 'Docs/notes.txt', 'size' => 12]], $rows);
    }

    public function testGetReturnsTheBody(): void
    {
        $client = $this->client([new MockResponse('hello', ['http_code' => 200])]);

        self::assertSame('hello', $client->get($this->target(), 'Docs/notes.txt'));
    }

    public function testGetStopsWhenTheBodyPassesTheCap(): void
    {
        $client = $this->client([new MockResponse('hello', ['http_code' => 200])]);

        $this->expectException(DavException::class);
        $client->get($this->target(), 'Docs/notes.txt', 4);
    }

    /**
     * The HTTP client is lazy: these failures appear when the answer is read,
     * not when the request is made.
     */
    #[DataProvider('transportFailures')]
    public function testAServerThatCannotBeReachedGivesAReadableReason(MockResponse $response, string $reason): void
    {
        $client = $this->client([$response]);

        try {
            $client->exists($this->target(), '');
            self::fail('Expected a DavException');
        } catch (DavException $e) {
            self::assertSame(0, $e->statusCode);
            self::assertSame($reason, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function transportFailures(): iterable
    {
        $for = ' for "'.self::BASE_URL.'".';

        yield 'unknown host' => [
            new MockResponse('', ['error' => 'Could not resolve host: 93.184.216.34'.$for]),
            'No server was found at 93.184.216.34. Check the address for a typo.',
        ];
        yield 'connection refused' => [
            new MockResponse('', ['error' => "Failed to connect to 93.184.216.34 port 443 after 5 ms: Couldn't connect to server".$for]),
            'Could not reach 93.184.216.34. Check the address and that the server is running.',
        ];
        yield 'connect timeout' => [
            new MockResponse('', ['error' => 'Connection timed out after 20001 milliseconds'.$for]),
            '93.184.216.34 did not answer in time.',
        ];
        yield 'silence in the middle of the answer' => [
            new MockResponse(['<multistatus>', ''], ['http_code' => 207]),
            '93.184.216.34 did not answer in time.',
        ];
        yield 'expired certificate' => [
            new MockResponse('', ['error' => 'SSL certificate problem: certificate has expired'.$for]),
            'The security certificate of 93.184.216.34 is not valid.',
        ];
        yield 'certificate for another host' => [
            new MockResponse('', ['error' => "SSL: no alternative certificate subject name matches target host name '93.184.216.34'".$for]),
            'The security certificate of 93.184.216.34 is not valid.',
        ];
        yield 'refused, in a folder whose name looks like a reason' => [
            new MockResponse('', ['error' => "Failed to connect to 93.184.216.34 port 443 after 5 ms: Couldn't connect to server for \"https://93.184.216.34/SSL certificate problem\"."]),
            'Could not reach 93.184.216.34. Check the address and that the server is running.',
        ];
    }

    public function testAServerTheInstallationDoesNotAllowIsNamedAsSuch(): void
    {
        $destination = new EgressDestination('https', '93.184.216.34', 443);
        $http = new MockHttpClient(static fn (): never => throw new EgressRefusedException($destination));

        $this->expectException(DavException::class);
        $this->expectExceptionMessage('This installation does not allow connections to 93.184.216.34.');
        (new WebDavClient($http, new SsrfGuard()))->exists($this->target(), '');
    }

    public function testAnUnknownHostIsNotReportedAsAPrivateNetworkOnly(): void
    {
        $nowhere = new class implements HostResolver {
            public function addresses(string $host): array
            {
                return [];
            }
        };
        $client = new WebDavClient(new MockHttpClient([]), new SsrfGuard($nowhere));

        $this->expectException(DavException::class);
        $this->expectExceptionMessage('No public server was found at cloud.example.com. Check the address for a typo.');
        $client->exists(new DavTarget('https://cloud.example.com/remote.php/webdav', 'ada', self::PASSWORD), '');
    }

    /**
     * A download that breaks off is a failure, never a short file.
     */
    #[DataProvider('downloadCaps')]
    public function testADownloadThatBreaksOffIsNotReturnedAsAFile(int $maxBytes): void
    {
        $client = $this->client([
            new MockResponse(['01234', new TransportException('Transfer closed with 95 bytes remaining to read')], ['http_code' => 200]),
        ]);

        $this->expectException(DavException::class);
        $this->expectExceptionMessage('Could not reach 93.184.216.34');
        $client->get($this->target(), 'Docs/notes.txt', $maxBytes);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function downloadCaps(): iterable
    {
        yield 'with a size cap' => [1000];
        yield 'without a size cap' => [0];
    }

    public function testListUsesTheHrefNameAndIgnoresAFailedPropstat(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0"?>
            <d:multistatus xmlns:d="DAV:">
              <d:response>
                <d:href>/remote.php/dav/files/ada/Docs/MyDocs</d:href>
                <d:propstat><d:status>HTTP/1.1 200 OK</d:status><d:prop>
                  <d:displayname>Annual report</d:displayname>
                  <d:getcontentlength>4</d:getcontentlength>
                </d:prop></d:propstat>
                <d:propstat><d:status>HTTP/1.1 404 Not Found</d:status><d:prop>
                  <d:displayname></d:displayname>
                </d:prop></d:propstat>
              </d:response>
            </d:multistatus>
            XML;
        $client = $this->client([new MockResponse($xml, ['http_code' => 207])]);

        self::assertSame(
            [['name' => 'Annual report', 'path' => 'Docs/MyDocs', 'size' => 4]],
            $client->list($this->target(), 'Docs'),
        );
    }

    private function target(): DavTarget
    {
        return new DavTarget(self::BASE_URL, 'ada', self::PASSWORD);
    }

    /**
     * @param list<MockResponse>                                                   $responses
     * @param list<array{method: string, url: string, options: array<mixed>}>|null $captured
     */
    private function client(
        array $responses,
        ?array &$captured = null,
        bool $allowInsecureLocal = false,
        string $environment = 'prod',
    ): WebDavClient {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses, &$captured) {
            if (null !== $captured) {
                $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            }

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });

        return new WebDavClient($http, new SsrfGuard(), $allowInsecureLocal, $environment);
    }
}
