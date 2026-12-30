<?php

declare(strict_types=1);

namespace App\Service\Agent\Describe;

use App\Entity\InboundEmailHandler;
use App\Entity\User;
use App\Repository\InboundEmailHandlerRepository;
use App\Service\Agent\AgentService;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskDelivery;

/**
 * Turns one sentence into the draft of an agent: its name, instructions, what
 * starts it and where the result goes. Nothing runs before the person
 * activates it.
 */
final readonly class AgentDescriber
{
    public const TEXT_MAX = 2000;

    public function __construct(
        private AgentDescriptionReader $reader,
        private AgentService $agents,
        private SavedTaskConfig $savedTasks,
        private InboundEmailHandlerRepository $mailboxes,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when there is no text, or too much of it
     */
    public function describe(User $user, string $text, \DateTimeZone $zone): DescribedAgent
    {
        $sentence = trim($text);
        if ('' === $sentence) {
            throw new \InvalidArgumentException('text must not be empty');
        }
        if (mb_strlen($sentence) > self::TEXT_MAX) {
            throw new \InvalidArgumentException('text is longer than '.self::TEXT_MAX.' characters');
        }

        $description = $this->reader->read($user, $sentence);
        [$triggers, $openPoints] = $this->triggers($user, $description, $zone);
        $draft = AgentDefinition::defaults()->toArray();
        $draft['tools']['internet'] = $description->internet;
        // Nobody opens a chat to start an agent that works by itself.
        if (DescribedStart::CHAT === $description->start->kind) {
            $draft['behaviour']['greeting'] = $description->greeting;
            $draft['behaviour']['starterPrompts'] = $description->starters;
        }
        $draft['triggers'] = $triggers;

        $agent = $this->agents->create(
            $user,
            $description->name,
            null,
            $draft,
            $description->description,
            null,
            $description->instructions,
        );

        $start = $description->start;
        $mailboxOpen = [] !== array_intersect($openPoints, [DescribedAgent::CONNECT_MAILBOX, DescribedAgent::CHOOSE_MAILBOX]);

        return new DescribedAgent(
            $agent,
            null === $description->unread ? $openPoints : [$description->unread],
            $mailboxOpen ? ['instruction' => $start->task, 'from' => $start->mailFrom, 'contains' => $start->mailContains] : null,
        );
    }

    /**
     * @return array{array{events: list<array<string, mixed>>, schedules: list<array<string, mixed>>}, list<string>}
     */
    private function triggers(User $user, AgentDescription $description, \DateTimeZone $zone): array
    {
        $none = ['events' => [], 'schedules' => []];
        $start = $description->start;
        if (DescribedStart::CHAT === $start->kind) {
            return [$none, []];
        }
        if (!$this->savedTasks->isEnabled((int) $user->getId())) {
            return [$none, [DescribedAgent::NO_SCHEDULES]];
        }
        if (DescribedStart::SCHEDULE === $start->kind) {
            return [
                ['schedules' => self::schedules($description->name, $start, $zone)] + $none,
                $start->exact ? [] : [DescribedAgent::CLOSEST_TIMES],
            ];
        }

        $open = $start->senderKnown ? [] : [DescribedAgent::ADD_SENDER];
        if (SavedTaskDelivery::EMAIL === $start->delivery) {
            $open[] = DescribedAgent::RESULT_IN_CHAT;
        }
        $mailboxes = $this->mailboxes->findActiveByUser((int) $user->getId());
        if (1 !== count($mailboxes)) {
            return [$none, [[] === $mailboxes ? DescribedAgent::CONNECT_MAILBOX : DescribedAgent::CHOOSE_MAILBOX, ...$open]];
        }

        return [['events' => [self::mailEvent($start, $user, $mailboxes[0])]] + $none, $open];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function schedules(string $name, DescribedStart $start, \DateTimeZone $zone): array
    {
        return array_map(static fn (array $every): array => [
            'id' => self::triggerId('sch'),
            'name' => $name,
            'tz' => $zone->getName(),
            'instruction' => $start->task,
            'allowUnattended' => false,
            'delivery' => $start->delivery,
            'enabled' => true,
            'every' => $every,
        ], $start->schedules);
    }

    /**
     * @return array<string, mixed>
     */
    private static function mailEvent(DescribedStart $start, User $user, InboundEmailHandler $mailbox): array
    {
        return [
            'id' => self::triggerId('mail'),
            'kind' => 'mail',
            'mailbox' => $user->getId().':'.$mailbox->getId(),
            'enabled' => true,
            'instruction' => $start->task,
            'rule' => ['from' => $start->mailFrom, 'contains' => $start->mailContains, 'match' => 'any'],
        ];
    }

    private static function triggerId(string $prefix): string
    {
        return $prefix.'-'.bin2hex(random_bytes(3));
    }
}
