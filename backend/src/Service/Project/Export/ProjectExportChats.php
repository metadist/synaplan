<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Repository\ProjectExportQuery;
use App\Service\Chat\ChatTranscriptExporter;
use App\Service\Chat\Shared\WriterNames;

/** The chats in the export, each as the Markdown file a single chat is downloaded as. */
final readonly class ProjectExportChats
{
    private const FOLDER = 'chats';

    public function __construct(
        private ProjectExportQuery $query,
        private ChatTranscriptExporter $transcripts,
        private WriterNames $people,
    ) {
    }

    public function write(ProjectExportScope $scope, ProjectExportSpool $spool, ProjectExportList $list): void
    {
        $names = new ProjectExportNames();
        foreach ($this->query->chats($scope->projectId(), $scope->viewerId()) as $chat) {
            $stream = ProjectExportSpool::temporary();
            $parts = 0;
            foreach ($this->transcripts->markdownParts($chat['title'], $this->query->messages($chat['id']), $scope->viewerId(), $this->people->inFile(...)) as $part) {
                ProjectExportSpool::put($stream, $part);
                ++$parts;
            }
            // The title alone: a chat that was opened and never written in.
            if (1 === $parts) {
                fclose($stream);
                continue;
            }
            $path = $names->path(self::FOLDER, (string) $chat['title'], 'Chat', '.md');
            $spool->add($path, $stream);
            $list->add(['id' => $chat['id'], 'path' => $path, 'title' => $chat['title']]);
        }
    }
}
