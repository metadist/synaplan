<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalNotFoundException;
use App\Service\Tool\ApprovalRealtimeNotifier;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\ToolsConfig;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ApprovalRowFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApprovalServiceFindForViewerTest extends TestCase
{
    public function testTheOwnerSeesThePreviewAndTheRequestBody(): void
    {
        $row = $this->service()->findForViewer($this->user(7, 'PRO'), 12);

        self::assertSame('Send secret-preview', $row['preview']);
        self::assertSame('secret-body', $row['resolvedRequest']['body']);
        self::assertTrue($row['canAlwaysAllow']);
        self::assertTrue($row['canDecide']);
        self::assertSame([['name' => 'title', 'label' => 'title', 'values' => ['secret-argument']]], $row['fields']);
    }

    public function testAnAdminSeesTheOutcomeWithoutThePreviewOrTheRequest(): void
    {
        $row = $this->service()->findForViewer($this->user(9, 'ADMIN'), 12);
        $encoded = (string) json_encode($row);

        self::assertSame('create_ticket', $row['tool']);
        self::assertSame('pending', $row['status']);
        self::assertNull($row['preview']);
        self::assertNull($row['resolvedRequest']);
        self::assertNull($row['title']);
        self::assertNull($row['fields']);
        self::assertFalse($row['canAlwaysAllow']);
        self::assertFalse($row['canDecide']);
        self::assertStringNotContainsString('secret-preview', $encoded);
        self::assertStringNotContainsString('secret-body', $encoded);
        self::assertStringNotContainsString('secret-argument', $encoded);
    }

    public function testSomeoneElseGetsTheSameAnswerAsAMissingApproval(): void
    {
        $service = $this->service();

        try {
            $service->findForViewer($this->user(8, 'PRO'), 12);
            self::fail('Another person could open the approval');
        } catch (ApprovalNotFoundException $e) {
            self::assertSame('Approval 12 was not found', $e->getMessage());
        }

        $this->expectException(ApprovalNotFoundException::class);
        $service->findForViewer($this->user(9, 'ADMIN'), 99);
    }

    public function testARequestWithoutHeadersKeepsThemAnObject(): void
    {
        $row = $this->service()->findForViewer($this->user(7, 'PRO'), 12);

        self::assertStringContainsString('"headers":{}', (string) json_encode($row));
    }

    public function testASecretHeaderStaysMasked(): void
    {
        $row = $this->service(['Accept' => 'text/plain', 'Authorization' => 'Bearer secret-header'])->findForViewer($this->user(7, 'PRO'), 12);

        self::assertStringContainsString('"headers":{"Accept":"text\/plain","Authorization":"[redacted]"}', (string) json_encode($row));
    }

    /** A tool saved over the API with header lines left such a request on its approvals. */
    public function testHeadersStoredAsAListComeBackAsAnObjectWithTheSecretMasked(): void
    {
        $row = $this->service(['Accept: text/plain', 'X-Api-Key: secret-header'])->findForViewer($this->user(7, 'PRO'), 12);

        self::assertStringContainsString('"headers":{"Accept":"text\/plain","X-Api-Key":"[redacted]"}', (string) json_encode($row));
        self::assertStringNotContainsString('secret-header', (string) json_encode($row));
    }

    /**
     * The person who calls a shared tool sees its approval, not the person who wrote the header into the tool.
     *
     * @param array<array-key, string> $headers
     */
    #[DataProvider('headersThatSignTheCallerIn')]
    public function testAHeaderThatSignsTheCallerInIsMaskedByItsName(array $headers, string $name): void
    {
        $row = $this->service($headers)->findForViewer($this->user(7, 'PRO'), 12);

        self::assertSame('[redacted]', ((array) $row['resolvedRequest']['headers'])[$name] ?? null);
        self::assertStringNotContainsString('secret-header', (string) json_encode($row));
    }

    /** @return iterable<string, array{0: array<array-key, string>, 1: string}> */
    public static function headersThatSignTheCallerIn(): iterable
    {
        yield 'a cookie line' => [['Cookie: session=secret-header'], 'Cookie'];
        yield 'cookie lines that add up' => [['Cookie: a=secret-header', 'Cookie: b=secret-header'], 'Cookie'];
        yield 'a named cookie' => [['cookie' => 'session=secret-header'], 'cookie'];
        yield 'Set-Cookie' => [['Set-Cookie' => 'session=secret-header'], 'Set-Cookie'];
        yield 'Proxy-Authorization' => [['Proxy-Authorization' => 'Basic secret-header'], 'Proxy-Authorization'];
        yield 'X-Auth-Key' => [['X-Auth-Key: secret-header'], 'X-Auth-Key'];
        yield 'a subscription key' => [['Ocp-Apim-Subscription-Key' => 'secret-header'], 'Ocp-Apim-Subscription-Key'];
        yield 'a session id' => [['X-Session-Id' => 'secret-header'], 'X-Session-Id'];
        yield 'a signature' => [['X-Hub-Signature-256' => 'sha256=secret-header'], 'X-Hub-Signature-256'];
        yield 'a password' => [['X-Passwd' => 'secret-header'], 'X-Passwd'];
    }

    public function testAHeaderThatDescribesTheRequestStaysReadable(): void
    {
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'acme/1.0', 'X-Tenant' => 'acme', 'Keep-Alive' => 'timeout=5'];
        $row = $this->service($headers)->findForViewer($this->user(7, 'PRO'), 12);

        self::assertSame($headers, (array) $row['resolvedRequest']['headers']);
    }

    public function testAListThatNamesNoHeaderIsAnEmptyObject(): void
    {
        $row = $this->service(['acme'])->findForViewer($this->user(7, 'PRO'), 12);

        self::assertStringContainsString('"headers":{}', (string) json_encode($row));
    }

    public function testABodyThatIsLongerThanTheCardShowsSaysSo(): void
    {
        self::assertFalse($this->service()->findForViewer($this->user(7, 'PRO'), 12)['resolvedRequest']['bodyCut']);

        $request = $this->service(body: str_repeat('x', 9000))->findForViewer($this->user(7, 'PRO'), 12)['resolvedRequest'];
        self::assertSame([8192, true], [mb_strlen($request['body']), $request['bodyCut']]);
    }

    /** @param array<array-key, string> $headers */
    private function service(array $headers = [], string $body = 'secret-body'): ApprovalService
    {
        $approval = new Approval(7, 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', 'create_ticket', 'write', time() + 3600);
        $approval->setArgs([
            'title' => 'secret-argument',
            'resolvedRequest' => [
                'method' => 'POST',
                'url' => 'https://example.test/tickets',
                'headers' => $headers,
                'body' => $body,
            ],
        ]);
        $approval->setPreview('Send secret-preview');
        (new \ReflectionProperty(Approval::class, 'id'))->setValue($approval, 12);

        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturnCallback(
            static fn (int $id): ?Approval => 12 === $id ? $approval : null,
        );

        return new ApprovalService(
            $approvals,
            new ApprovalArgsRedactor(),
            ApprovalArgsFactory::create(),
            $this->createStub(ToolsConfig::class),
            $this->createStub(ApprovalRealtimeNotifier::class),
            $this->createStub(AuditLogWriter::class),
            ApprovalRowFactory::create(),
        );
    }

    private function user(int $id, string $level): User
    {
        $user = new User();
        $user->setUserLevel($level);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
