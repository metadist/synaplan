<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Eval\ProjectFilesScore;
use App\Entity\User;
use App\Repository\UserRepository;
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
 * G27: the project file sorter on the live model, against the 60 made-up
 * files of `tests/Eval/ProjectFiles/corpus.json`. Not part of the CI gate,
 * it needs a model; `--record` writes the answers that CI then scores
 * offline (`ProjectFilesRecordedTest`).
 *
 *   php bin/console app:eval:project-files --user=1
 *   php bin/console app:eval:project-files --user=1 --model=42 --record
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
        $modelOption = $input->getOption('model');
        $modelId = null !== $modelOption ? (int) $modelOption : null;

        $scores = [];
        for ($run = 0, $runs = max(1, (int) $input->getOption('runs')); $run < $runs; ++$run) {
            $scores[] = ProjectFilesScore::run($corpus, fn (array $files, ProjectSortContext $context): array => 1 === \count($files)
                ? [$this->sorter->decide($user, $files[0]['name'], $files[0]['kind'], $files[0]['text'], $context, $modelId)]
                : $this->drops->decide($user, $files, $context, $modelId));
        }

        $record = $input->getOption('record');
        if (false !== $record) {
            file_put_contents(
                \is_string($record) && '' !== $record ? $record : $this->projectDir.'/'.self::RECORDED,
                json_encode(['model' => $modelId, 'runs' => array_column($scores, 'answers')], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n",
            );
        }
        $mean = ProjectFilesScore::mean($scores);
        if ($input->getOption('json')) {
            $output->writeln(json_encode([
                'mean' => $mean,
                'runs' => array_map(static fn (array $score): array => array_diff_key($score, ['answers' => true]), $scores),
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $io->table(['Metric', 'Mean of '.\count($scores), 'Bar'], [
            ['Gold group or an accepted name', sprintf('%.1f %%', $mean['gold'] * 100), '≥ 85 % (default) / ≥ 75 % (local)'],
            ['Pairs together or apart as the gold', sprintf('%.1f %%', $mean['pairs'] * 100), '≥ 95 %'],
            ['Later file joins its group', sprintf('%.1f %%', $mean['lateJoin'] * 100), '≥ 95 %'],
            ['Second file joins (every file)', sprintf('%.1f %%', $mean['join'] * 100), 'reported'],
            ['Most groups in a project', (string) $mean['maxGroups'], '≤ 8'],
            ['Files without group', (string) $mean['noGroup'], '0'],
            ['Median cost per file', null === $mean['medianCost'] ? 'unknown' : sprintf('%.5f', $mean['medianCost']), '≤ 0.002'],
        ]);
        foreach ($scores as $i => $score) {
            $io->section(sprintf('Run %d: gold %.1f %%, pairs %.1f %%, join %.1f %%', $i + 1, $score['gold'] * 100, $score['pairs'] * 100, $score['join'] * 100));
            foreach ($score['projects'] as $id => $project) {
                $io->writeln(sprintf('%s: %d/%d gold, groups: %s', $id, $project['gold'], $project['files'], implode(', ', $project['groups'])));
            }
            $io->listing($score['misses']);
        }

        return Command::SUCCESS;
    }
}
