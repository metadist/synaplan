<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Service\Document\Model\SpreadsheetModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

/**
 * Reads and writes workbooks in a process of their own, with a limit on memory
 * and time, because that calculates their formulas. When a formula exceeds the
 * limit, only that process ends, and the workbook is read or written again
 * without calculating.
 */
final readonly class FormulaProcess
{
    /** The process ends with this code when the task failed with an error that has a message, for example an invalid formula. */
    public const EXIT_FAILED = 3;

    private const SCRIPT = __DIR__.'/../../../../bin/spreadsheet-formulas.php';

    private const TIMEOUT_SECONDS = 120;

    /** Where the process that asks has no limit of its own, as some commands do. */
    private const MEMORY_LIMIT = '512M';

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The text of a spreadsheet, see {@see StructuredTextExtractor::readSpreadsheet()}.
     *
     * @throws \RuntimeException when the file cannot be read
     */
    public function text(string $path, string $extension, int $maxRows): string
    {
        return $this->run(['text', $path, $extension, (string) $maxRows, 'calculate'])
            ?? $this->run(['text', $path, $extension, (string) $maxRows, 'stored'])
            ?? throw new \RuntimeException('The file needs more memory or time than allowed.');
    }

    /**
     * Writes the workbook together with the results of its formulas.
     *
     * @return bool false when that exceeded the limit; then there is no file
     *
     * @throws \RuntimeException when the workbook cannot be written
     */
    public function render(SpreadsheetModel $model, string $path): bool
    {
        $json = json_encode($model->toArray(), \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
        $unfinished = $path.'.'.bin2hex(random_bytes(4)).'.part';
        try {
            return null !== $this->run(['render', $unfinished], $json) && rename($unfinished, $path);
        } finally {
            if (is_file($unfinished)) {
                unlink($unfinished);
            }
        }
    }

    /**
     * The results of the formulas that are not the same in both files.
     *
     * @return array<string, array<string, string|float|int|bool|null>>|null by sheet and address, without a value for a function
     *                                                                       this does not know; null when nothing could be calculated
     */
    public function changedResults(string $before, string $after): ?array
    {
        try {
            $results = json_decode($this->run(['results', $before, $after]) ?? '', true, flags: \JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->warning('FormulaProcess: the results of a changed workbook are missing', ['error' => $e->getMessage()]);

            return null;
        }

        return \is_array($results) ? $results : null;
    }

    /**
     * @param list<string> $arguments
     *
     * @return string|null what the process printed; null when it exceeded a limit or did not start
     */
    private function run(array $arguments, ?string $input = null): ?string
    {
        $memoryLimit = (string) ini_get('memory_limit');
        $process = new Process(
            [
                'php',
                '-d', 'memory_limit='.('-1' === $memoryLimit ? self::MEMORY_LIMIT : $memoryLimit),
                // Ends the process also when the one that asked is gone and no longer stops it.
                '-d', 'max_execution_time='.(self::TIMEOUT_SECONDS + 10),
                '-d', 'display_errors=stderr', '-d', 'error_reporting='.\E_ERROR, '-d', 'log_errors=0',
                self::SCRIPT, ...$arguments,
            ],
            input: $input,
            timeout: self::TIMEOUT_SECONDS,
        );

        try {
            $exitCode = $process->run();
            $error = trim($process->getErrorOutput());
        } catch (\Throwable $e) {
            $exitCode = null;
            $error = $e->getMessage();
        }

        if (self::EXIT_FAILED === $exitCode) {
            throw new \RuntimeException($error);
        }
        if (0 !== $exitCode) {
            $this->logger->warning('FormulaProcess: the process ended early', [
                'task' => $arguments[0],
                'file' => basename($arguments[1]),
                'exit_code' => $exitCode,
                'error' => mb_substr($error, 0, 300),
            ]);

            return null;
        }

        return $process->getOutput();
    }
}
