<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Notification\SlackNotificationService;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/v1/widget/{widgetId}/human-handoff: the person who is paged reads
 * what was said last.
 */
final class WidgetHumanHandoffTest extends WebTestCase
{
    use CreatesTestEntities;
    use CreatesWidgetTests;

    private KernelBrowser $client;
    /** @var list<string|null> */
    private array $paged = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $slack = $this->createStub(SlackNotificationService::class);
        $slack->method('notifyHumanHandoff')->willReturnCallback(function (Widget $widget, WidgetSession $session, string $webhookUrl, string $takeoverUrl, ?string $lastUserMessage): bool {
            $this->paged[] = $lastUserMessage;

            return true;
        });
        static::getContainer()->set(SlackNotificationService::class, $slack);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testThePageCarriesTheLastMessage(): void
    {
        $owner = $this->createUser('widget-handoff');
        $widget = $this->widgetOf($owner)->setConfig(['slackWebhookUrl' => 'https://hooks.slack.com/services/not-a-real-one']);
        $this->sessionOn($widget, 'sess_named', null, time());
        $this->sessionOn($widget, 'sess_chat', $this->chatOf($owner), time());
        $this->sessionOn($widget, 'sess_empty', null, time());

        $this->request($widget, ['sessionId' => 'sess_named', 'lastMessage' => ' Where is my order? ']);
        $this->request($widget, ['sessionId' => 'sess_chat']);
        $this->request($widget, ['sessionId' => 'sess_empty']);

        self::assertSame(['Where is my order?', 'Question', null], $this->paged);
    }

    /**
     * @param array<string, string> $body
     */
    private function request(Widget $widget, array $body): void
    {
        $this->client->disableReboot();
        $this->client->request('POST', '/api/v1/widget/'.$widget->getWidgetId().'/human-handoff', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));
        self::assertResponseIsSuccessful();
    }
}
