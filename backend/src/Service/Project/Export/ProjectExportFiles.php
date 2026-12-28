<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Entity\File;
use App\Repository\ProjectExportQuery;
use App\Service\File\FileHelper;
use App\Service\Project\ProjectSourceService;

/**
 * The files in the export, each in the folder of its group. An uploaded or
 * made file goes along byte by byte. A stored link or text has no file; it
 * goes along as Markdown, and so does the text of a file that was lost on
 * disk.
 */
final readonly class ProjectExportFiles
{
    public function __construct(
        private ProjectExportQuery $query,
        private string $uploadDir,
    ) {
    }

    /**
     * @param list<string> $groups every group of the project, so a folder keeps its name whatever a file is called
     */
    public function write(ProjectExportScope $scope, array $groups, ProjectExportSpool $spool, ProjectExportList $list): void
    {
        $names = new ProjectExportNames();
        array_walk($groups, $names->group(...));
        $project = $scope->project;
        foreach ($this->query->files($project->getUserId(), $project->getGroupKey(), $scope->viewerId, $scope->group) as $row) {
            [$path, $size] = $this->file($row, $names, $spool);
            $list->add([
                'id' => (int) $row['BID'],
                'path' => $path,
                'name' => (string) $row['BFILENAME'],
                'group' => self::text($row['BGROUP']),
                'line' => self::text($row['BSUMMARY']),
                'origin' => self::text($row['BORIGIN']),
                'url' => ProjectSourceService::SOURCE_LINK === $row['BSOURCE'] ? self::text($row['BSOURCEID']) : null,
                'size' => $size,
                'missing' => null === $path,
                'addedAt' => (new \DateTimeImmutable('@'.(int) $row['BCREATEDAT']))->format(\DateTimeInterface::ATOM),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{0: string|null, 1: int} the path in the ZIP and the size there; null for a file that is lost
     */
    private function file(array $row, ProjectExportNames $names, ProjectExportSpool $spool): array
    {
        $folder = $names->group((string) $row['BGROUP']);
        $name = (string) $row['BFILENAME'];
        $isText = \in_array($row['BSOURCE'], [ProjectSourceService::SOURCE_LINK, ProjectSourceService::SOURCE_TEXT], true);

        $onDisk = $isText ? null : $this->onDisk((string) $row['BFILEPATH']);
        if (null !== $onDisk) {
            $path = $names->path($folder, $name, 'file');
            $spool->addFile($path, $onDisk[0], $onDisk[1], (int) $row['BID']);

            return [$path, $onDisk[1]];
        }

        // The text of a file that could not be read is the reason, not its content.
        $text = File::couldNotBeRead((string) $row['BSTATUS'], (string) $row['BVECTORSTATE']) ? '' : $this->query->fileText((int) $row['BID']);
        if (!$isText && '' === trim($text)) {
            return [null, 0];
        }
        if (ProjectSourceService::SOURCE_LINK === $row['BSOURCE']) {
            $text = trim('<'.$row['BSOURCEID'].">\n\n".$text)."\n";
        }
        $path = $names->path($folder, $name, 'text', str_ends_with(strtolower($name), '.md') ? '' : '.md');
        $spool->addText($path, $text);

        return [$path, \strlen($text)];
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function onDisk(string $path): ?array
    {
        if ('' === $path) {
            return null;
        }
        $resolved = FileHelper::resolvePathNfs($this->uploadDir.'/'.$path, $this->uploadDir);
        if (false === $resolved || !is_file($resolved) || !$this->isInside($resolved)) {
            return null;
        }
        $size = filesize($resolved);

        return false === $size ? null : [$resolved, $size];
    }

    /** A link on the disk can lead out of the uploads where the path itself does not. */
    private function isInside(string $path): bool
    {
        $root = realpath($this->uploadDir);
        $real = realpath($path);

        return false !== $root && false !== $real && str_starts_with($real, $root.'/');
    }

    private static function text(mixed $value): ?string
    {
        return null === $value || '' === $value ? null : (string) $value;
    }
}
