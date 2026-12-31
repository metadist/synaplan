<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Tests\Support\ApprovalRowFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ApprovalRowTest extends TestCase
{
    #[TestWith(['custom:crm', 'A tool'])]
    #[TestWith(['mcp:17:search-flight', 'A tool'])]
    #[TestWith(['skill:email_me', 'Send a mail'])]
    public function testAnApprovalOfADeletedChatIsStillNamed(string $tool, string $name): void
    {
        $approval = new Approval(7, 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', $tool, 'write', time() + 3600);
        $approval->setArgs(null);
        $approval->setPreview(null);

        $row = ApprovalRowFactory::create()->of($approval, 'en');

        self::assertSame([$name, null, null, null], [$row['title'], $row['preview'], $row['fields'], $row['resolvedRequest']]);
    }

    public function testATitleDoesNotStandAloneWhereThePreviewSaysMore(): void
    {
        $approval = new Approval(7, 'chat:12', 'custom:crm', 'write', time() + 3600);
        $approval->setArgs(null);
        $approval->setPreview('Create a ticket — title: Printer');

        $row = ApprovalRowFactory::create()->of($approval, 'en');

        self::assertSame([null, 'Create a ticket — title: Printer'], [$row['title'], $row['preview']]);
    }
}
