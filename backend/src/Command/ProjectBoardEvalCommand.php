<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Eval\ProjectBoardBench;
use App\Command\Eval\ProjectBoardScore;
use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * G14 to G17: the board's extraction on the live model, against the
 * made-up turns of `tests/Eval/ProjectBoard/corpus.json`. Every turn goes
 * through the real writer and the real undo on a board that is rolled back
 * ({@see ProjectBoardBench}). Not part of the CI gate, it needs the model;
 * `--record` writes the model's answers, which CI then walks offline
 * (`ProjectBoardRecordedTest`).
 *
 *   php bin/console app:eval:project-board --user=1
 *   php bin/console app:eval:project-board --user=1 --model=42 --runs=3 --record
 */
#[AsCommand(
    name: 'app:eval:project-board',
    description: 'Evaluate the board extraction against the G14 to G17 corpus (live model)',
)]
final class ProjectBoardEvalCommand extends Command
{
    public const CORPUS = 'tests/Eval/ProjectBoard/corpus.json';
    public const RECORDED = 'tests/Eval/ProjectBoard/recorded.json';
    public const RUNS = 3;

    public function __construct(
        private readonly ProjectBoardBench $bench,
        private readonly UserRepository $users,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Account whose memory model and budget are used')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Model ID instead of the account\'s memory model')
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'Only these projects of the corpus, by ID, comma-separated (the bar needs all)')
            ->addOption('runs', null, InputOption::VALUE_REQUIRED, 'How often the corpus is walked', (string) self::RUNS)
            ->addOption('record', null, InputOption::VALUE_OPTIONAL, 'Write the model\'s answers of every run for the CI test, to this path or to '.self::RECORDED, false)
            ->addOption('progress', null, InputOption::VALUE_REQUIRED, 'Append every turn\'s answer to this file as it arrives (one JSON line each): a long walk on a local model that dies keeps what it has')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the scores as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = (int) $input->getOption('user');
        if (!$this->users->find($userId) instanceof User) {
            $io->error('Pass --user with an existing account ID.');

            return Command::FAILURE;
        }
        $corpus = json_decode((string) file_get_contents($this->projectDir.'/'.self::CORPUS), true, 32, \JSON_THROW_ON_ERROR);
        $only = array_filter(explode(',', (string) $input->getOption('project')));
        if ([] !== $only) {
            $corpus['projects'] = array_values(array_filter($corpus['projects'], static fn (array $project): bool => \in_array($project['id'], $only, true)));
        }
        $modelOption = $input->getOption('model');
        $modelId = null !== $modelOption ? (int) $modelOption : null;
        $now = new \DateTimeImmutable($corpus['now']);
        $zone = new \DateTimeZone($corpus['zone']);

        $progress = $input->getOption('progress');
        $progress = \is_string($progress) && '' !== $progress ? $progress : null;

        $scores = [];
        for ($run = 0, $runs = max(1, (int) $input->getOption('runs')); $run < $runs; ++$run) {
            $scores[] = ProjectBoardScore::run($corpus, function (array $project, array $turn) use ($userId, $modelId, $now, $zone, $progress, $run): array {
                // The bench clears the entity manager after every turn: the account is read again.
                $user = $this->users->find($userId);
                \assert($user instanceof User);
                $asked = $this->bench->ask($user, $project['name'], $turn, $now, $zone, $modelId);
                if (null !== $progress) {
                    file_put_contents($progress, json_encode(['walk' => $run + 1, 'turn' => $turn['id'], 'reply' => $asked['reply']], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
                }

                return $asked + $this->bench->apply($userId, $project['name'], $turn, $zone, $asked['reply']);
            });
        }

        $record = $input->getOption('record');
        if (false !== $record) {
            file_put_contents(
                \is_string($record) && '' !== $record ? $record : $this->projectDir.'/'.self::RECORDED,
                json_encode(['model' => $modelId, 'runs' => array_column($scores, 'replies')], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n",
            );
        }
        $mean = ProjectBoardScore::mean($scores);
        if ($input->getOption('json')) {
            $output->writeln(json_encode($mean + ['misses' => array_column($scores, 'misses')], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $share = static fn (int $part, int $all): string => 0 === $all ? 'none' : sprintf('%d of %d', $part, $all);
        $io->table(['Metric, over '.$mean['runs'].' walk(s)', 'Measured', 'Bar'], [
            ['G14 changes right (item, action, kind, day, time, amount)', sprintf('%.1f %%', $mean['rightShare'] * 100), sprintf('≥ %d %%', ProjectBoardScore::RIGHT_BAR * 100)],
            ['G14 weakest kind of project', sprintf('%.1f %%', $mean['lowestProject'] * 100), sprintf('≥ %d %%', ProjectBoardScore::RIGHT_BAR * 100)],
            ['Written although the gold only proposes', (string) $mean['unsafe'], '0'],
            ['Written with no gold at all', (string) $mean['strayWritten'], '0'],
            ['Proposed with no gold at all', (string) $mean['strayProposed'], 'reported'],
            ['Turns that must leave the board as it is', $share($mean['silentKept'], $mean['silentTurns']), 'all'],
            ['G15 pasted text lands as a proposal', $share($mean['pastedProposed'], $mean['pastedGold']), 'all'],
            ['G15 pasted text marked "to confirm"', $share($mean['pastedToConfirm'], $mean['pastedGold']), 'reported'],
            ['G16 day and time of day right', $share($mean['dateRight'], $mean['dateGold']), 'reported'],
            ['G16 off by exactly one day', (string) $mean['dateOffByDay'], '0'],
            ['G16 repeat right', $share($mean['repeatRight'], $mean['repeatGold']), 'all'],
            ['G17 "Undo" puts the board back exactly', $share($mean['undoExact'], $mean['undoTurns']), 'all'],
            ['Turns the model gave no answer to', (string) $mean['unanswered'], '0'],
            ['Median cost of one extraction', null === $mean['medianCost'] ? 'unknown' : sprintf('%.6f', $mean['medianCost']), 'reported'],
            ['Cost of one walk', null === $mean['totalCost'] ? 'unknown' : sprintf('%.6f', $mean['totalCost']), 'reported'],
        ]);
        $io->table(['Kind of project', 'Right'], array_map(static fn (string $id, float $right): array => [$id, sprintf('%.1f %%', $right * 100)], array_keys($mean['byProject']), $mean['byProject']));
        foreach ($scores as $i => $score) {
            $io->section(sprintf('Walk %d: %d of %d right', $i + 1, $score['right'], $score['gold']));
            $io->listing($score['misses']);
        }

        return Command::SUCCESS;
    }
}
