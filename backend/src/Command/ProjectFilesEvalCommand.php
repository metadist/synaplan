<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Eval\ProjectFilesJudge;
use App\Command\Eval\ProjectFilesScore;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\ModelConfigService;
use App\Service\Project\File\ProjectDropSorter;
use App\Service\Project\File\ProjectFileSorter;
use App\Service\Project\File\ProjectSortContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * G27: the project file sorter on the live model, against the made-up
 * files of `tests/Eval/ProjectFiles/corpus.json`. A second model reads the
 * groups each project ended with and judges their names
 * ({@see ProjectFilesJudge}). The bars are measured on the projects marked
 * `held`; the others shaped the sorter's instruction and are reported. Not
 * part of the CI gate, it needs both models; `--record` writes the answers
 * and the verdicts that CI then scores offline (`ProjectFilesRecordedTest`).
 *
 *   php bin/console app:eval:project-files --user=1
 *   php bin/console app:eval:project-files --user=1 --model=42 --judge=7 --record
 */
#[AsCommand(
    name: 'app:eval:project-files',
    description: 'Evaluate the project file sorter against the G27 corpus (live model)',
)]
final class ProjectFilesEvalCommand extends Command
{
    public const CORPUS = 'tests/Eval/ProjectFiles/corpus.json';
    public const RECORDED = 'tests/Eval/ProjectFiles/recorded.json';
    public const RUNS = 5;

    public function __construct(
        private readonly ProjectFileSorter $sorter,
        private readonly ProjectDropSorter $drops,
        private readonly ProjectFilesJudge $judge,
        private readonly ModelConfigService $models,
        private readonly UserRepository $users,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Account whose sort model and budget are used')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Model ID instead of the account\'s sort model')
            ->addOption('judge', null, InputOption::VALUE_REQUIRED, 'Model ID of the second reader that judges the group names; default: the account\'s chat model')
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'Only these projects of the corpus, by ID, comma-separated (for work on the instruction; the bar needs all)')
            ->addOption('runs', null, InputOption::VALUE_REQUIRED, 'How often the corpus is walked; the bar holds for the mean', (string) self::RUNS)
            ->addOption('record', null, InputOption::VALUE_OPTIONAL, 'Write the answers of every run for the CI test, to this path or to '.self::RECORDED, false)
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the scores as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->users->find((int) $input->getOption('user'));
        if (!$user instanceof User) {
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
        $judgeId = null !== $input->getOption('judge') ? (int) $input->getOption('judge') : $this->models->getDefaultModel('CHAT', (int) $user->getId());
        if (null === $judgeId) {
            $io->error('No model for the second reader: pass --judge.');

            return Command::FAILURE;
        }

        $scores = [];
        for ($run = 0, $runs = max(1, (int) $input->getOption('runs')); $run < $runs; ++$run) {
            $scores[] = ProjectFilesScore::run(
                $corpus,
                fn (array $files, ProjectSortContext $context): array => 1 === \count($files)
                    ? [$this->sorter->decide($user, $files[0]['name'], $files[0]['kind'], $files[0]['text'], $context, $modelId)]
                    : $this->drops->decide($user, $files, $context, $modelId),
                fn (array $project, array $groups): array => $this->judge->judge($user, $project, $groups, $judgeId),
            );
        }
        $recorded = array_map(static fn (array $score): array => ['answers' => $score['answers'], 'verdicts' => $score['verdicts']], $scores);

        $record = $input->getOption('record');
        if (false !== $record) {
            file_put_contents(
                \is_string($record) && '' !== $record ? $record : $this->projectDir.'/'.self::RECORDED,
                json_encode(['model' => $modelId, 'judge' => $judgeId, 'runs' => $recorded], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n",
            );
        }
        $live = ProjectFilesScore::mean($scores);
        $parts = [];
        foreach (['held' => true, 'shaped' => false] as $name => $held) {
            $parts[$name] = ProjectFilesScore::mean(array_map(
                static fn (array $run): array => ProjectFilesScore::replay(ProjectFilesScore::part($corpus, $held), $run),
                $recorded,
            ));
        }
        if ($input->getOption('json')) {
            $output->writeln(json_encode($parts + [
                'medianCost' => $live['medianCost'],
                'stability' => ProjectFilesScore::stability($scores),
                'runs' => array_map(static fn (array $score): array => array_diff_key($score, ['answers' => true, 'labels' => true]), $scores),
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $cell = static fn (?float $share): string => null === $share ? 'unknown' : sprintf('%.1f %%', $share * 100);
        $rows = [
            ['Name accepted by the second reader', 'named', sprintf('≥ %d %% (default) / ≥ %d %% (local)', ProjectFilesScore::NAMED_BAR * 100, ProjectFilesScore::NAMED_BAR_LOCAL * 100)],
            ['Stays together what the gold keeps together', 'together', sprintf('floor %d %%', ProjectFilesScore::TOGETHER_FLOOR * 100)],
            ['Later file joins its group', 'lateJoin', sprintf('floor %d %%', ProjectFilesScore::LATE_JOIN_FLOOR * 100)],
            ['Pairs together or apart as the gold', 'pairs', 'reported'],
            ['Projects split exactly as the gold', 'exact', 'reported'],
            ['Second file joins (every file)', 'join', 'reported'],
            ['Gold word or a listed one', 'gold', 'reported'],
        ];
        $io->table(['Metric, mean of '.\count($scores), 'Held projects (measured)', 'Shaped on', 'Bar'], [
            ...array_map(static fn (array $row): array => [$row[0], $cell($parts['held'][$row[1]]), $cell($parts['shaped'][$row[1]]), $row[2]], $rows),
            ['Most groups in a project', (string) $parts['held']['maxGroups'], (string) $parts['shaped']['maxGroups'], '≤ 8'],
            ['Files without group', (string) $parts['held']['noGroup'], (string) $parts['shaped']['noGroup'], '0'],
            ['Same split when walked again, every project', $cell(ProjectFilesScore::stability($scores)), '', 'reported'],
            ['Median cost per file, every project', $live['medianCost'] ?? 'unknown', '', '≤ 0.002'],
        ]);
        foreach ($scores as $i => $score) {
            $io->section(sprintf('Run %d, every project: pairs %.1f %%, exact %.1f %%', $i + 1, $score['pairs'] * 100, $score['exact'] * 100));
            foreach ($score['projects'] as $id => $project) {
                $io->writeln(sprintf('%s: groups: %s', $id, implode(', ', $project['groups'])));
            }
            $io->listing($score['misses']);
        }

        return Command::SUCCESS;
    }
}
