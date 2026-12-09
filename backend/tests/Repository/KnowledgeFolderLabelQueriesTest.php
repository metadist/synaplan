<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Agent;
use App\Entity\Prompt;
use App\Entity\User;
use App\Entity\Widget;
use App\Repository\AgentRepository;
use App\Repository\PromptRepository;
use App\Repository\WidgetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The batch lookups behind knowledge folder labels, against the database:
 * one query per owner kind, scoped to the owner.
 */
final class KnowledgeFolderLabelQueriesTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $owner;
    /** @var list<object> */
    private array $created = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->owner = new User();
        $this->owner->setMail('folder-labels-'.bin2hex(random_bytes(4)).'@test.example');
        $this->owner->setPw('not-used');
        $this->owner->setProviderId('TEST');
        $this->owner->setUserLevel('NEW');
        $this->persist($this->owner);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $entity) {
            $this->em->remove($entity);
        }
        $this->em->flush();
        parent::tearDown();
    }

    public function testAgentNamesComeBySlugForTheOwnerOnly(): void
    {
        $slug = 'offer-writer-'.bin2hex(random_bytes(3));
        $this->persist(new Agent($this->ownerId(), 1, $slug, 'Offer writer', ['schema' => 'agent.v1']));
        $this->persist(new Agent($this->ownerId() + 100000, 1, $slug, 'Someone else', ['schema' => 'agent.v1']));

        $names = $this->agents()->findNamesBySlugs($this->ownerId(), [$slug, 'missing']);

        self::assertSame([$slug => 'Offer writer'], $names);
    }

    public function testWidgetNamesComeByTopicUnlessTwoWidgetsShareIt(): void
    {
        $own = 'w_'.bin2hex(random_bytes(7));
        $shared = 'shared-'.bin2hex(random_bytes(3));
        $this->widget('Support widget', $own);
        $this->widget('First', $shared);
        $this->widget('Second', $shared);

        $names = $this->widgets()->findNamesByTaskPromptTopics($this->ownerId(), [$own, $shared]);

        self::assertSame([$own => 'Support widget'], $names);
    }

    public function testWidgetNamesComeByPublicId(): void
    {
        $widget = $this->widget('Support widget', 'general');

        $names = $this->widgets()->findNamesByWidgetIds($this->ownerId(), [$widget->getWidgetId(), 'wdg_missing']);

        self::assertSame([$widget->getWidgetId() => 'Support widget'], $names);
    }

    public function testTopicDescriptionsPreferTheOwnersPromptAndSkipEmptyOnes(): void
    {
        $topic = 'labels-'.bin2hex(random_bytes(4));
        $blank = 'blank-'.bin2hex(random_bytes(4));
        $systemOnly = 'system-'.bin2hex(random_bytes(4));
        $this->prompt(0, $topic, 'The system text');
        $this->prompt($this->ownerId(), $topic, 'My own text');
        $this->prompt($this->ownerId(), $blank, '   ');
        $this->prompt(0, $systemOnly, 'Shipped with Synaplan');

        $descriptions = $this->prompts()
            ->findShortDescriptionsByTopics($this->ownerId(), [$topic, $blank, $systemOnly]);

        self::assertSame([$topic => 'My own text', $systemOnly => 'Shipped with Synaplan'], $descriptions);
    }

    private function widget(string $name, string $topic): Widget
    {
        $widget = new Widget();
        $widget->setOwnerId($this->ownerId());
        $widget->setOwner($this->owner);
        $widget->setName($name);
        $widget->setTaskPromptTopic($topic);
        $widget->setConfig([]);
        $this->persist($widget);

        return $widget;
    }

    private function prompt(int $ownerId, string $topic, string $description): void
    {
        $prompt = new Prompt();
        $prompt->setOwnerId($ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic($topic);
        $prompt->setShortDescription($description);
        $prompt->setPrompt('Answer briefly.');
        $this->persist($prompt);
    }

    private function persist(object $entity): void
    {
        $this->em->persist($entity);
        $this->em->flush();
        $this->created[] = $entity;
    }

    private function ownerId(): int
    {
        return (int) $this->owner->getId();
    }

    private function agents(): AgentRepository
    {
        $repository = self::getContainer()->get(AgentRepository::class);
        self::assertInstanceOf(AgentRepository::class, $repository);

        return $repository;
    }

    private function widgets(): WidgetRepository
    {
        $repository = self::getContainer()->get(WidgetRepository::class);
        self::assertInstanceOf(WidgetRepository::class, $repository);

        return $repository;
    }

    private function prompts(): PromptRepository
    {
        $repository = self::getContainer()->get(PromptRepository::class);
        self::assertInstanceOf(PromptRepository::class, $repository);

        return $repository;
    }
}
