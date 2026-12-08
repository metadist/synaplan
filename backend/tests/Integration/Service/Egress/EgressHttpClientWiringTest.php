<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Egress;

use App\Service\Egress\EgressConfig;
use App\Service\Egress\EgressMetrics;
use App\Service\Egress\EgressMode;
use App\Service\Egress\EgressRefusedException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The container's `http_client` is the egress filter, and the filter decides
 * before a real socket opens. A local web server on 127.0.0.1 counts what
 * arrives; both host names are pinned to it, so nothing leaves the machine.
 */
final class EgressHttpClientWiringTest extends KernelTestCase
{
    private const LISTED = 'listed.egress-wiring.test';
    private const UNLISTED = 'unlisted.egress-wiring.test';

    private static string $root = '';
    private static int $port = 0;
    /** @var resource|null */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir().'/egress-wiring-'.bin2hex(random_bytes(4));
        mkdir(self::$root);
        file_put_contents(self::$root.'/router.php', sprintf(<<<'PHP'
            <?php
            $host = strtolower((string) parse_url('http://'.($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
            file_put_contents(__DIR__.'/hits.log', $host.PHP_EOL, FILE_APPEND | LOCK_EX);
            if ('/hop' === parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
                header('Location: http://%s:'.$_SERVER['SERVER_PORT'].'/', true, 302);

                return true;
            }
            echo 'ok';

            return true;
            PHP, self::UNLISTED));

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $server = proc_open(
            [\PHP_BINARY, '-S', '127.0.0.1:'.self::$port, self::$root.'/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        self::$server = $server;

        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errorCode, $errorMessage, 0.1);
            if (false !== $probe) {
                fclose($probe);

                return;
            }
            usleep(100_000);
        }
        self::fail('The local web server did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        foreach (glob(self::$root.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir(self::$root);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$root.'/hits.log', '');
        EgressConfig::setAllowOverride([self::LISTED]);
    }

    protected function tearDown(): void
    {
        EgressConfig::setModeOverride(null);
        EgressConfig::setAllowOverride(null);
        parent::tearDown();
    }

    public function testEnforceRefusesAnUnlistedHostBeforeItConnects(): void
    {
        EgressConfig::setModeOverride(EgressMode::Enforce);

        $refused = $this->refusal(fn (): ResponseInterface => $this->get(self::UNLISTED));

        self::assertSame(self::UNLISTED, $refused->destination->host);
        self::assertSame([], $this->hits(), 'no connection reached the server');
    }

    public function testEnforceLetsAListedHostThrough(): void
    {
        EgressConfig::setModeOverride(EgressMode::Enforce);

        $response = $this->get(self::LISTED);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', $response->getContent());
        self::assertSame([self::LISTED], $this->hits());
    }

    public function testReportLetsAnUnlistedHostThroughAndCountsIt(): void
    {
        EgressConfig::setModeOverride(EgressMode::Report);
        $metrics = static::getContainer()->get(EgressMetrics::class);
        self::assertInstanceOf(EgressMetrics::class, $metrics);
        $before = $metrics->count('other', 'would_block');

        $response = $this->get(self::UNLISTED);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([self::UNLISTED], $this->hits());
        self::assertSame($before + 1, $metrics->count('other', 'would_block'));
    }

    public function testEnforceRefusesARedirectToAnUnlistedHostBeforeTheSecondHop(): void
    {
        EgressConfig::setModeOverride(EgressMode::Enforce);

        $refused = $this->refusal(fn (): int => $this->get(self::LISTED, '/hop')->getStatusCode());

        self::assertSame(self::UNLISTED, $refused->destination->host);
        self::assertSame([self::LISTED], $this->hits(), 'only the listed first hop connected');
    }

    private function get(string $host, string $path = '/'): ResponseInterface
    {
        $client = static::getContainer()->get(HttpClientInterface::class);
        self::assertInstanceOf(HttpClientInterface::class, $client);

        return $client->request('GET', 'http://'.$host.':'.self::$port.$path, [
            'resolve' => [self::LISTED => '127.0.0.1', self::UNLISTED => '127.0.0.1'],
            // A developer proxy (HTTP_PROXY, EGRESS_PROXY) must not take the local server away.
            'no_proxy' => '*',
            'timeout' => 5,
        ]);
    }

    private function refusal(callable $call): EgressRefusedException
    {
        try {
            $call();
        } catch (EgressRefusedException $e) {
            return $e;
        }
        self::fail('The call was not refused.');
    }

    /**
     * @return list<string>
     */
    private function hits(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$root.'/hits.log'))));
    }
}
