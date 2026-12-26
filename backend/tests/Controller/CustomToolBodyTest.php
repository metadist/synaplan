<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The body of a custom HTTP tool over HTTP (#4143): an empty body is no
 * body, and a JSON object stays an object from the editor into the store,
 * back to the editor and onto the wire, also when it is empty and nested.
 */
final class CustomToolBodyTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const URL = 'https://tools.example.com/notes';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setMail('custom-tool-body-'.bin2hex(random_bytes(6)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('custom-tool-body')
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();
        static::getContainer()->get(ConfigRepository::class)
            ->setValue((int) $user->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_CUSTOM_HTTP_ENABLED, '1');
        $this->authenticateClient($this->client, $user);
    }

    /** What the editor sent for a body field nobody touched. */
    public function testAToolSavedWithAnEmptyObjectAsBodyHasNoBody(): void
    {
        $id = $this->create('{"name":"list_notes","sideEffect":"write","spec":{"method":"GET","url":"'.self::URL.'","body":{}}}');
        self::assertStringNotContainsString('"body"', $this->content());

        $this->client->request('GET', '/api/v1/tools/custom/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('"body"', $this->content());

        $this->send('POST', '/api/v1/tools/custom/'.$id.'/try', '{"input":{}}');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"sent":false', $this->content());
        self::assertStringContainsString('"body":null', $this->content());
    }

    public function testTheEditorGetsBackTheBodyItSentAndTheCallSendsIt(): void
    {
        $body = '{"filter":{},"ids":[],"note":{"text":"{{input.text}}","meta":{}}}';
        $id = $this->create('{"name":"find_notes","sideEffect":"write","spec":{"method":"POST","url":"'.self::URL.'","body":'.$body.'}}');
        self::assertStringContainsString('"body":'.$body, $this->content());

        $this->client->request('GET', '/api/v1/tools/custom/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"body":'.$body, $this->content());

        $this->client->request('GET', '/api/v1/tools/custom');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"body":'.$body, $this->content());

        $this->send('POST', '/api/v1/tools/custom/'.$id.'/try', '{"input":{"text":"Call back"}}');
        self::assertResponseIsSuccessful();
        $request = json_decode($this->content(), true)['request'] ?? null;
        self::assertIsArray($request);
        self::assertSame('{"filter":{},"ids":[],"note":{"text":"Call back","meta":{}}}', $request['body']);
    }

    public function testAnUpdateReplacesTheBodyAndAnEmptyOneTakesItAway(): void
    {
        $id = $this->create('{"name":"edit_notes","sideEffect":"write","spec":{"method":"POST","url":"'.self::URL.'","body":{"text":"first"}}}');

        $this->send('PATCH', '/api/v1/tools/custom/'.$id, '{"spec":{"method":"POST","url":"'.self::URL.'","body":{"text":"second","meta":{}}}}');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"body":{"text":"second","meta":{}}', $this->content());

        $this->send('PATCH', '/api/v1/tools/custom/'.$id, '{"title":"Edit notes"}');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"body":{"text":"second","meta":{}}', $this->content(), 'an update without a spec keeps the body');

        $this->send('PATCH', '/api/v1/tools/custom/'.$id, '{"spec":{"method":"POST","url":"'.self::URL.'","body":{}}}');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('"body"', $this->content());
    }

    /**
     * A body that is sent as text may hold a number PHP cannot hold: an id
     * past 64 bits, a number past the range of a float. Such a body is
     * answered as the text it is, and sent digit for digit.
     */
    public function testABodyWithANumberPhpCannotHoldIsAnsweredAndSentAsItsText(): void
    {
        $text = '{"id":18446744073709551615,"big":1e400,"filter":{},"note":"{{input.text}}"}';
        $asJson = json_encode($text, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $id = $this->create('{"name":"find_big_notes","sideEffect":"write","spec":{"method":"POST","url":"'.self::URL.'","body":'.$asJson.'}}');
        self::assertSame($text, json_decode($this->content(), true)['tool']['spec']['body'] ?? null);

        $this->client->request('GET', '/api/v1/tools/custom/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSame($text, json_decode($this->content(), true)['tool']['spec']['body'] ?? null);

        $this->client->request('GET', '/api/v1/tools/custom');
        self::assertResponseIsSuccessful();
        $listed = array_column(json_decode($this->content(), true)['tools'] ?? [], 'spec', 'id');
        self::assertSame($text, $listed[$id]['body'] ?? null);

        $this->send('POST', '/api/v1/tools/custom/'.$id.'/try', '{"input":{"text":"Call back"}}');
        self::assertResponseIsSuccessful();
        $request = json_decode($this->content(), true)['request'] ?? null;
        self::assertIsArray($request);
        self::assertSame('{"id":18446744073709551615,"big":1e400,"filter":{},"note":"Call back"}', $request['body']);
    }

    private function create(string $json): int
    {
        $this->send('POST', '/api/v1/tools/custom', $json);
        self::assertResponseStatusCodeSame(201);
        $id = json_decode($this->content(), true)['tool']['id'] ?? null;
        self::assertIsInt($id);

        return $id;
    }

    private function send(string $method, string $path, string $json): void
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: $json);
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
