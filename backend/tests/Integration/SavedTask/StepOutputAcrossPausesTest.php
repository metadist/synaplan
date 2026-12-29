<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepOutput;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use App\Service\SavedTask\Graph\StepInputResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A run pauses twice. The third step takes the text, the files and a mapped
 * field of the first one, which finished before the first pause.
 */
final class StepOutputAcrossPausesTest extends KernelTestCase
{
    private const TAKEN = ['subject' => ['from' => 'n1', 'field' => 'ticket.id'], 'body' => ['from' => 'n1'], 'attached' => ['from' => 'n1', 'field' => 'files']];
    private const FILES = [['path' => 'a.pdf', 'type' => 'pdf'], ['path' => 'b.pdf', 'type' => 'pdf']];

    public function testAStepAfterTheSecondPauseGetsWhatTheFirstStepDelivered(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $message = (new Message())->setUserId(1)->setTrackingId(time())->setUnixTimestamp(time())->setDateTime(date('YmdHis'))
            ->setProviderIndex('WEB')->setMessageType('WEB')->setTopic('CHAT')->setText('Go')->setDirection('IN')->setStatus('complete');
        $em->persist($message);
        $em->flush();
        $messageId = (int) $message->getId();
        $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n3', 'tasks' => [
            ['id' => 'n1', 'capability' => 'tool_call', 'params' => ['tool' => 'custom:crm']],
            ['id' => 'n2', 'capability' => 'tool_call', 'depends_on' => ['n1'], 'params' => ['tool' => 'custom:note']],
            ['id' => 'n3', 'capability' => 'tool_call', 'depends_on' => ['n2'], 'params' => ['tool' => 'custom:mail', 'inputs' => self::TAKEN]],
        ]]);
        $store = static::getContainer()->get(TaskPlanStore::class);
        $rehydrator = static::getContainer()->get(NodeContextRehydrator::class);
        $run = (new SavedTaskRun(1, 'manual'))->markWaitingApproval('n2', $messageId);

        $first = new NodeContext($message, [], 1, []);
        $first->setResult('n1', NodeResult::ok('Ticket created', self::FILES, ['ticket' => ['id' => 'T-7'], 'query' => 'CRM · create']));
        $first->setResult('n2', NodeResult::waitingApproval(4));
        $store->persistWithStatuses($messageId, $plan, null, ['n1' => 'done', 'n2' => 'waiting_approval'], results: StepOutput::addTo(['n1' => ['query' => 'CRM · create']], $plan, $first));

        $second = $rehydrator->fromRun($run);
        self::assertSame($this->taken($first), $this->taken($second));

        $before = $second->allResults();
        $second->setResult('n2', NodeResult::ok('Note saved'));
        $second->setResult('n3', NodeResult::waitingApproval(5));
        $store->storeResumed($messageId, $plan, $second, $before);

        self::assertSame(['subject' => 'T-7', 'body' => 'Ticket created', 'attached' => self::FILES], $this->taken($rehydrator->fromRun($run)));
        self::assertArrayNotHasKey('output', $store->loadCards($messageId)[0], 'the card does not carry the answer of the tool');
        self::assertArrayNotHasKey('text', $store->loadCards($messageId)[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function taken(NodeContext $context): array
    {
        return (new StepInputResolver())->resolveAll(self::TAKEN, $context);
    }
}
