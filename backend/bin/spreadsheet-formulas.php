<?php

declare(strict_types=1);

/*
 * Reads and writes workbooks in a process of its own, because that calculates
 * their formulas. Started by App\Service\File\Office\FormulaProcess, which sets
 * the limits.
 *
 *   text <file> <extension> <rows> calculate|stored  prints the text of a spreadsheet
 *   results <before> <after>                         prints the results of formulas that are not the same in both files, as JSON
 *   render <file>                                    writes the workbook whose model comes as JSON on stdin
 *
 * Needs the autoloader only: no container, no environment, no database.
 */

use App\Service\Document\Model\SpreadsheetModel;
use App\Service\File\Office\FormulaEngine;
use App\Service\File\Office\FormulaProcess;

require dirname(__DIR__).'/vendor/autoload.php';

// When the machine runs out of memory, Linux ends this process before the web server.
@file_put_contents('/proc/self/oom_score_adj', '1000');

$arguments = $_SERVER['argv'];
[, $task, $path] = $arguments;

try {
    match ($task) {
        'text' => print (new FormulaEngine())->text($path, $arguments[3], (int) $arguments[4], 'calculate' === $arguments[5]),
        'results' => print json_encode((new FormulaEngine())->changedResults($path, $arguments[3]), \JSON_PRESERVE_ZERO_FRACTION | \JSON_FORCE_OBJECT | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR),
        'render' => (new FormulaEngine())->render(SpreadsheetModel::fromArray(json_decode((string) stream_get_contents(\STDIN), true, flags: \JSON_THROW_ON_ERROR)), $path),
    };
} catch (Throwable $e) {
    fwrite(\STDERR, $e->getMessage());
    exit(FormulaProcess::EXIT_FAILED);
}
