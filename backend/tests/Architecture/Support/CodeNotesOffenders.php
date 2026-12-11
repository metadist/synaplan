<?php

declare(strict_types=1);

namespace App\Tests\Architecture\Support;

/**
 * The files under src/ that miss a note, with what each one misses.
 *
 * One scan for the notes ledger ({@see \App\Tests\Architecture\CodeNotesTest}):
 * every PHP file under src/ is read by {@see SourceNotes}. No path is left
 * out, the catalog classes the size ratchet skips included.
 */
final class CodeNotesOffenders
{
    /**
     * The files that miss a note, sorted by path, each with one sentence
     * per missing note, and the number of files read.
     *
     * @param string $root the backend directory
     *
     * @return array{scanned: int, files: array<string, list<string>>} paths are relative to $root
     */
    public static function measure(string $root): array
    {
        $files = [];
        $scanned = 0;

        // Read every PHP file under src/ and keep the ones that miss a note.
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            ++$scanned;

            $code = file_get_contents($file->getPathname());
            if (false === $code) {
                throw new \RuntimeException("Cannot read {$file->getPathname()}");
            }
            $missing = SourceNotes::missingIn($code);
            if ([] !== $missing) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = $missing;
            }
        }

        ksort($files);

        return ['scanned' => $scanned, 'files' => $files];
    }
}
