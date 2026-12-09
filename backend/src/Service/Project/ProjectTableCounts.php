<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Repository\FileRepository;
use App\Service\Project\Table\TableCounter;
use App\Service\Project\Table\TableTextReader;

/**
 * The server's count of the tables a project chat was handed.
 *
 * A model that reads a table of 400 rows does not count it exactly, even
 * when it sees every row once. So for each table of the project that the
 * search found, the server counts over the whole stored file and the chat
 * gets the numbers, whatever the size of the table and however few of its
 * pieces the search returned.
 */
final readonly class ProjectTableCounts
{
    /** Tables of this many files are counted for one answer, the best found first. */
    public const MAX_FILES = 3;

    public const HEADING = '## Tables counted by the server';
    public const RULE = 'These numbers were counted by the server over every row of the whole file, also where you only see a part of it. For a count or a sum over one of these tables, give these numbers and do not count rows yourself. They count rows: when one row can stand for more than one person or thing, say what the number counts. For a count that is not listed here, count from a source marked "the whole file" and say that it is your own count; without such a source, say that you cannot count it.';

    private const MAX_SHEETS = 5;

    /** File types kept as their own text, where separated text is a table. */
    private const SEPARATED = ['csv', 'tsv', 'tab', 'txt'];

    public function __construct(
        private FileRepository $files,
        private TableTextReader $reader,
        private TableCounter $counter,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $passages the search's result rows
     *
     * @return string the block for the chat's context, or '' when no table was found
     */
    public function block(int $userId, ?string $groupKey, array $passages): string
    {
        if (null === $groupKey || !Project::isGroupKey($groupKey)) {
            return '';
        }
        $best = ProjectPassage::bestByFile($passages, $userId, $groupKey);
        if ([] === $best) {
            return '';
        }
        $found = [];
        foreach ($this->files->findByUserAndIds($userId, array_keys($best)) as $file) {
            if ($file->getUserId() === $userId && $file->getGroupKey() === $groupKey) {
                $found[(int) $file->getId()] = $file;
            }
        }

        $tables = [];
        foreach (array_keys($best) as $fileId) {
            $counted = isset($found[$fileId]) ? $this->counted($found[$fileId]) : [];
            if ([] !== $counted) {
                $tables[] = implode("\n\n", $counted);
            }
            if (\count($tables) >= self::MAX_FILES) {
                break;
            }
        }

        return [] === $tables ? '' : "\n\n".self::HEADING."\n".implode("\n\n", $tables)."\n\n".self::RULE."\n";
    }

    /**
     * @return list<string> one counted table per sheet of the file
     */
    private function counted(File $file): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $file->getFileName()));
        $type = strtolower('' !== $file->getFileType() ? $file->getFileType() : pathinfo($name, \PATHINFO_EXTENSION));

        $out = [];
        foreach (\array_slice($this->reader->sheets($file->getFileText(), \in_array($type, self::SEPARATED, true)), 0, self::MAX_SHEETS) as $sheet) {
            $title = '### '.('' !== $name ? $name : 'File '.$file->getId()).('' !== $sheet->name ? ', sheet '.$sheet->name : '');
            $out[] = $title."\n".implode("\n", $this->counter->lines($sheet));
        }

        return $out;
    }
}
