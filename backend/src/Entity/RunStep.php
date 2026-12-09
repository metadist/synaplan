<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RunStepRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One step a chat run keeps in the chat: an event of its log that the step
 * list shows, with the details it had when it happened. The pair of run and
 * seq is unique, so a unit that runs twice writes its steps once.
 */
#[ORM\Entity(repositoryClass: RunStepRepository::class)]
#[ORM\Table(name: 'BRUNSTEPS')]
#[ORM\UniqueConstraint(name: 'uniq_run_step', columns: ['BRUNID', 'BSEQ'])]
class RunStep
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BRUNID', type: 'string', length: 26, options: ['fixed' => true])]
    private string $runId;

    #[ORM\Column(name: 'BSEQ', type: 'integer')]
    private int $seq;

    #[ORM\Column(name: 'BEVENT', type: 'string', length: 24)]
    private string $event;

    /** @var array<string, mixed> */
    #[ORM\Column(name: 'BDATA', type: 'json')]
    private array $data;

    /** When the step happened, in Unix milliseconds. */
    #[ORM\Column(name: 'BAT', type: 'bigint')]
    private int $at;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(string $runId, int $seq, string $event, array $data, int $at)
    {
        $this->runId = $runId;
        $this->seq = $seq;
        $this->event = $event;
        $this->data = $data;
        $this->at = $at;
    }

    public function getId(): ?int
    {
        return null === $this->id ? null : (int) $this->id;
    }

    public function getRunId(): string
    {
        return $this->runId;
    }

    public function getSeq(): int
    {
        return $this->seq;
    }

    public function getEvent(): string
    {
        return $this->event;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    public function getAt(): int
    {
        return (int) $this->at;
    }
}
