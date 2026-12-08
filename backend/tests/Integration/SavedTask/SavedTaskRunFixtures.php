<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskRunner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A Saved Task with authored steps, run the way "Run now" runs it. The
 * kernel test rolls the rows back; the test model answers every chat step.
 */
trait SavedTaskRunFixtures
{
    private EntityManagerInterface $em;

    /** An account that may run Saved Tasks and gets its mail at a verified address. */
    private function taskOwner(string $name): User
    {
        $user = (new User())
            ->setMail($name.'-'.bin2hex(random_bytes(3)).'@example.org')
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $user->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');

        return $user;
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @param string|null                $replyStep null as the steps editor saves it: the last step answers
     */
    private function taskWithSteps(User $owner, string $name, array $steps, ?string $replyStep): SavedTask
    {
        $prompt = new Prompt();
        $prompt->setOwnerId((int) $owner->getId());
        $prompt->setLanguage('en');
        $prompt->setTopic('task-'.bin2hex(random_bytes(4)));
        $prompt->setShortDescription($name);
        $prompt->setPrompt($name.'.');
        $this->em->persist($prompt);
        $this->em->flush();

        $task = new SavedTask((int) $owner->getId(), (int) $prompt->getId(), $name);
        $graph = ['version' => 1, 'trigger' => ['type' => SavedTask::TRIGGER_MANUAL], 'nodes' => $steps];
        if (null !== $replyStep) {
            $graph['reply_node'] = $replyStep;
        }
        $task->setGraph($graph);
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }

    private function runTask(SavedTask $task): SavedTaskRun
    {
        return static::getContainer()->get(SavedTaskRunner::class)->run($task->getOwnerId(), (int) $task->getId())['run'];
    }

    /** The reply the run left in the task's chat, as the person reads it there. */
    private function replyOf(SavedTask $task): string
    {
        $this->em->clear();
        $chatId = $this->em->find(SavedTask::class, $task->getId())?->getChatId();
        self::assertNotNull($chatId, 'The task has no chat to hold its reply.');
        $reply = $this->em->getRepository(Message::class)->findOneBy(['chatId' => $chatId, 'direction' => 'OUT'], ['id' => 'DESC']);
        self::assertInstanceOf(Message::class, $reply, 'The task chat holds no reply.');

        return $reply->getText();
    }
}
