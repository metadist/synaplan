<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Stream\VisibleAnswer;
use App\Entity\File;
use App\Model\ProjectFolder;
use App\Repository\ChatFileRepository;
use App\Service\File\ConversationFile;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\ReadingNote;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Project\Table\TableDates;
use App\Service\Project\Table\TableFileCounts;
use App\Service\Project\Table\TableQuery;
use App\Service\Project\Table\TableQueryRefused;
use App\Service\Project\Table\TableSheet;

/**
 * Files of the chat by ID, for the whole chat (03 §3, §0 #28): `list_files`
 * lists every file of the chat and its project's sources, `read_document`
 * reads one's text, `analyze_image` has the vision model look at one
 * picture, or at up to three together.
 *
 * A file ID resolves only when the file is in this chat or in the project
 * the chat is in now, and belongs to the person. Image data never goes into
 * the transcript, only text about it.
 *
 * A model does not count a table exactly from slices, nor even from all of
 * it (§0 #167). So the first slice of a table carries the server's counts
 * over the whole file, and a file the run does not see whole carries the
 * rule not to count from its parts. The heading of the counts is the
 * server's alone: a line of the file that copies it is marked as the file's.
 */
final readonly class ChatRunFileTools
{
    public const LIST_FILES = 'list_files';
    public const READ_DOCUMENT = 'read_document';
    public const ANALYZE_IMAGE = 'analyze_image';
    public const QUERY_TABLE = 'query_table';
    public const NAMES = [self::LIST_FILES, self::READ_DOCUMENT, self::ANALYZE_IMAGE, self::QUERY_TABLE];

    /** Pictures the vision model may look at in one run; each call also counts against the run's cost limit. */
    public const MAX_PICTURES = 12;

    public const NOT_IN_CHAT = 'There is no file with this file_id in this chat. Use list_files to find it.';
    public const NO_TEXT = 'This file has no readable text. For a picture, use analyze_image.';
    public const NOT_A_PICTURE = 'This file is not a picture. Use read_document for its text.';
    public const PICTURES_USED = 'The pictures for this answer are used up. Work with what you already know about them.';
    public const TOO_MANY = 'Pass at most three pictures in one call. Ask about the rest in another call.';
    public const MISSING = 'The file is no longer stored, so it cannot be looked at.';

    public const COUNTED_TITLE = 'Counted by the server';
    public const COUNTED_HEADING = '## '.self::COUNTED_TITLE;
    public const IN_THE_FILE = '(written in the file, not by the server)';
    public const COUNTED_RULE = 'These numbers were counted by the server over every row of the whole file. For a count or a sum over this table, give these numbers and do not count rows yourself. They count rows: when one row can stand for more than one person or thing, say what the number counts. For a count, a sum or a filter that is not listed here, call query_table: the server computes it over the whole file. Never count rows yourself.';
    public const PARTS_RULE = 'This is a part of the file, not the whole file. Do not count, add up or list everything in this file from its parts: say that you only see parts of it, and give what the parts show. For a table, query_table computes a count, a sum or a filter over the whole file.';
    public const NO_TABLE = 'The server finds no table in this file, so it cannot compute over it. Read it with read_document and say that you counted yourself.';
    public const ONLY_PART = 'The server holds only part of this file, so it cannot compute over all of it. Nothing was computed. Tell the person that the file is too long or was read only in part.';
    public const NOT_CALCULATED = 'The formulas of this file could not be calculated, so the server cannot compute over it. Nothing was computed. Tell the person that results of formulas in this file may be missing or wrong.';
    public const NOT_FOUND = '"%s" does not stand in the text like this. That does not mean the file says nothing about it: try one word of it or another word for it, or read the parts with offset.';
    public const FIND_IS_TEXT = 'Pass "find" as one text. Call read_document once for each thing you look for.';
    public const FOUND_IN_PART = 'The server holds only part of this file, so the rest was not searched.';
    public const WHICH_SHEET = 'This file holds several tables. Pass "sheet" with one of these names: %s. Nothing was computed.';
    public const NO_SUCH_SHEET = 'This file has no table in a sheet named "%s". Pass "sheet" with one of these names: %s. Nothing was computed.';
    public const NO_QUERY = 'Computing over a table is not available here. Nothing was computed.';
    public const COUNTED_FIRST = 'The server counted this table: its numbers come with the first part (offset 0).';

    private const READ_DESCRIPTION = 'Read the text of one file of this chat by its file_id from list_files. Long files come in parts; pass offset to read on. '
        .'To look something up in a long file (a number, a name, a clause), pass find: it searches the whole file and returns the text around each place. Read every part only when the whole text matters, for example for a summary.';
    private const QUERY_DESCRIPTION = 'Compute a question about a table file of this chat over every row of the whole file: how many rows match filters; grouped by up to two columns (a date column by day, week, month, quarter, year or weekday) and ordered by the result to find the most or the fewest; or the number of different values, the sum, average, median, smallest or largest value of a column (on a date column: the earliest, latest or middle date). Use it for every count, sum or filter over a table, instead of counting rows from read_document. Text is compared without case. Dates are read however the file writes them; pass dates as YYYY-MM-DD, a year as 2026, a month as 2026-06. <, <=, >, >= compare numbers, dates, or a text column whose cells are one text and then a number ("Customer 0900") or plain words. For what it cannot compute, use run_code when it is listed.';

    private const PAGE = 20;
    private const SLICE = 8_000;
    private const FIND_CHARS = 200;
    private const DESCRIPTION_CHARS = 120;
    /** Text files a run reads from disk when no text was extracted (a generated report, say). */
    private const PLAIN = ['md', 'txt', 'csv', 'json'];
    private const PLAIN_BYTES = 1_000_000;

    public function __construct(
        private ChatFileRepository $files,
        private ConversationFileCatalog $catalog,
        private AnalyzeImageTool $vision,
        private ?ChatRunPicturesTogether $together = null,
        private ?TableFileCounts $tables = null,
        private ?TableQuery $query = null,
        private ?InputFileText $texts = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function declarations(ChatRunScope $scope): array
    {
        $out = [
            ChatLoopTools::fn(self::LIST_FILES, 'List the files of this chat and of its project: file_id, name, kind, where it came from, date and a short description. Newest first, 20 per page.', [
                'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page to show, from 1.'],
            ], []),
            ChatLoopTools::fn(self::READ_DOCUMENT, self::READ_DESCRIPTION, [
                'file_id' => ['type' => 'integer', 'description' => 'file_id from list_files.'],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Character to start at. Omit to read from the start.'],
                'find' => ['type' => 'string', 'description' => 'Words to look for as they stand in the text, short: one word or two finds more than a sentence. Upper and lower case are the same.'],
            ], ['file_id']),
        ];
        if (null !== $this->tables && null !== $this->query) {
            $out[] = ChatLoopTools::fn(self::QUERY_TABLE, self::QUERY_DESCRIPTION, [
                'file_id' => ['type' => 'integer', 'description' => 'file_id of a table file (CSV, TSV, a spreadsheet) from list_files.'],
                'sheet' => ['type' => 'string', 'description' => 'Name of the sheet, when the file holds more than one table.'],
                'filters' => ['type' => 'array', 'maxItems' => TableQuery::MAX_FILTERS, 'description' => 'Rows must pass every filter.', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'column' => ['type' => 'string', 'description' => 'Column name as in the table.'],
                        'op' => ['type' => 'string', 'enum' => TableQuery::OPERATORS],
                        'value' => ['type' => 'string', 'description' => 'Value to compare with; omit for empty and not_empty.'],
                    ],
                    'required' => ['column', 'op'],
                ]],
                'group_by' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => TableQuery::MAX_GROUP_COLUMNS, 'description' => 'Columns to group the matching rows by.'],
                'date_part' => ['type' => 'string', 'enum' => TableDates::PARTS, 'description' => 'Group a date column of group_by by this part of its dates. Omit to group it by day.'],
                'measure' => ['type' => 'string', 'enum' => TableQuery::MEASURES, 'description' => 'count (default) counts the matching rows; count_distinct counts the different values of column; sum, avg, median, min and max work on the numbers (or for min, max, median the dates) of column.'],
                'column' => ['type' => 'string', 'description' => 'Column for every measure but count.'],
                'order' => ['type' => 'string', 'enum' => TableQuery::ORDERS, 'description' => 'Order the groups by their result: desc for the most or largest first, asc for the fewest or smallest. Needs group_by.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => TableQuery::MAX_GROUPS, 'description' => 'Show only this many groups after order (1 for the single top one); groups that tie with the last are shown too.'],
                'date_order' => ['type' => 'string', 'enum' => TableDates::ORDERS, 'description' => 'Only when the answer asks for it: whether dates like 01/06/2026 put the day or the month first. Ask the person when you do not know.'],
            ], ['file_id']);
        }
        if ($this->vision->isAvailable((int) $scope->user->getId())) {
            $out[] = ChatLoopTools::fn(self::ANALYZE_IMAGE, 'Have the vision model look at pictures of this chat: describe them, read their text, or answer a question about them. Pass file_id for one picture, or file_ids to have it look at up to three pictures together and compare them. Ask again with a sharper prompt when the answer is not enough.', [
                'file_id' => ['type' => 'integer', 'description' => 'file_id of one picture.'],
                'file_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => ChatRunPicturesTogether::MAX, 'description' => 'file_ids of two or three pictures to look at together.'],
                'prompt' => ['type' => 'string', 'description' => 'What to look for, in full: the vision model knows nothing of this chat. Omit for a full description.'],
            ], []);
        }

        return $out;
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, string $name, array $args): ChatToolResult
    {
        return match ($name) {
            self::LIST_FILES => $this->list($scope, $args),
            self::READ_DOCUMENT => $this->read($scope, $args),
            self::QUERY_TABLE => $this->query($scope, $args),
            default => $this->look($scope, $state, $args),
        };
    }

    /** @param array<string, mixed> $args */
    private function list(ChatRunScope $scope, array $args): ChatToolResult
    {
        [$userId, $chatId, $folder] = $this->where($scope);
        $total = $scope->isIncognito()
            ? $this->files->totalIncognito($userId, $scope->incognitoFiles)
            : $this->files->total($userId, $chatId, $folder);
        if (0 === $total) {
            return ChatToolResult::text('This chat has no files.');
        }
        $pages = (int) ceil($total / self::PAGE);
        $page = min($pages, max(1, self::int($args['page'] ?? null) ?? 1));
        $lines = ["Files of this chat (page {$page} of {$pages}, {$total} in all):"];
        $files = $scope->isIncognito()
            ? $this->files->pageIncognito($userId, $scope->incognitoFiles, ($page - 1) * self::PAGE, self::PAGE)
            : $this->files->page($userId, $chatId, $folder, ($page - 1) * self::PAGE, self::PAGE);
        foreach ($files as $file) {
            $lines[] = $this->line($file);
        }

        return ChatToolResult::text(implode("\n", $lines));
    }

    /** @param array<string, mixed> $args */
    private function read(ChatRunScope $scope, array $args): ChatToolResult
    {
        $file = $this->resolve($scope, $args);
        if (null === $file) {
            return ChatToolResult::failed(self::NOT_IN_CHAT);
        }
        [$stored, $whole] = $this->text($file);
        $text = str_replace("\r\n", "\n", $stored);
        $length = mb_strlen($text);
        if ('' === trim($text)) {
            return ChatToolResult::text(self::NO_TEXT);
        }
        $offset = min(max(0, self::int($args['offset'] ?? null) ?? 0), $length);
        $find = $args['find'] ?? '';
        if (!\is_scalar($find)) {
            return ChatToolResult::failed(self::FIND_IS_TEXT);
        }
        $find = mb_substr(trim((string) $find), 0, self::FIND_CHARS);
        if ('' !== $find) {
            return $this->find($file, $text, $find, $offset, $whole);
        }
        $end = min($length, $offset + self::SLICE);
        $head = 'File: '.$this->name($file)."\nfile_id: ".$file->getId()."\nCharacters {$offset}–{$end} of {$length}.";
        if ($end < $length) {
            $head .= " Pass offset {$end} to read on, or find to look for words in the whole file.";
        }

        $slice = self::fileText(mb_substr($text, $offset, $end - $offset));

        return ChatToolResult::text($head."\n\n".$slice.$this->counts($file, $text, $offset, $offset > 0 || $end < $length, $whole));
    }

    /** The places of the file that hold the words, instead of all its parts. */
    private function find(File $file, string $text, string $words, int $offset, bool $whole): ChatToolResult
    {
        $text = mb_scrub($text, 'UTF-8');
        $length = mb_strlen($text);
        $places = TextPlaces::of($text, $words, $offset);
        $shown = TableQuery::shown($words);
        $head = 'File: '.$this->name($file)."\nfile_id: ".$file->getId()."\n".($offset > 0 ? "Searched from character {$offset} to {$length}." : "Searched all {$length} characters.");
        $partly = !$whole || TableFileCounts::partly($text);
        if ($partly) {
            $head .= ' '.self::FOUND_IN_PART;
        }
        if ([] === $places->spans) {
            return ChatToolResult::text($head."\n".sprintf(self::NOT_FOUND, $shown));
        }
        $parts = array_map(
            static fn (array $span): string => "Characters {$span[0]}–{$span[1]}:\n".($span[0] > 0 ? '… ' : '').self::fileText(mb_substr($text, $span[0], $span[1] - $span[0])).($span[1] < $length ? ' …' : ''),
            $places->spans,
        );
        if (null !== $places->next) {
            $parts[] = "There are more places. Pass the same find with offset {$places->next} to see them.";
        }

        if ($partly || [[0, $length]] !== $places->spans) {
            $parts[] = self::PARTS_RULE;
        }

        return ChatToolResult::text($head." Places with \"{$shown}\":\n\n".implode("\n\n", $parts));
    }

    /** @param array<string, mixed> $args */
    private function query(ChatRunScope $scope, array $args): ChatToolResult
    {
        if (null === $this->tables || null === $this->query) {
            return ChatToolResult::failed(self::NO_QUERY);
        }
        $file = $this->resolve($scope, $args);
        if (null === $file) {
            return ChatToolResult::failed(self::NOT_IN_CHAT);
        }
        [$stored, $whole] = $this->text($file);
        $text = str_replace("\r\n", "\n", $stored);
        if (!$whole || TableFileCounts::partly($text)) {
            return ChatToolResult::failed(self::ONLY_PART);
        }
        if (ReadingNote::isUncalculated($text)) {
            return ChatToolResult::failed(self::NOT_CALCULATED);
        }
        $sheets = $this->tables->sheets($file, $text);
        if ([] === $sheets) {
            return ChatToolResult::failed(self::NO_TABLE);
        }
        $wanted = \is_string($args['sheet'] ?? null) ? trim($args['sheet']) : '';
        $sheet = self::sheet($sheets, $wanted);
        if (null === $sheet) {
            $names = implode(', ', array_map(static fn (TableSheet $one): string => '"'.TableQuery::shown($one->name).'"', $sheets));

            return ChatToolResult::failed('' === $wanted ? sprintf(self::WHICH_SHEET, $names) : sprintf(self::NO_SUCH_SHEET, TableQuery::shown($wanted), $names));
        }
        try {
            $answer = $this->query->answer($sheet, $args);
        } catch (TableQueryRefused $refused) {
            return ChatToolResult::failed($refused->getMessage());
        }

        return ChatToolResult::text('File: '.$this->name($file)."\nfile_id: ".$file->getId()."\n\n".self::fileText($answer));
    }

    /**
     * The sheet the model named, or the only one. A plain table (a CSV) has
     * no sheet name, so a name passed for it is not held against the call.
     *
     * @param list<TableSheet> $sheets
     */
    private static function sheet(array $sheets, string $wanted): ?TableSheet
    {
        $only = 1 === \count($sheets) ? $sheets[0] : null;
        if ('' === $wanted || '' === $only?->name) {
            return $only;
        }
        foreach ($sheets as $sheet) {
            if (TableQuery::folded($sheet->name) === TableQuery::folded($wanted)) {
                return $sheet;
            }
        }

        return null;
    }

    /** File text in which no line passes for the heading of the server's counts. */
    public static function fileText(string $text): string
    {
        return preg_replace('/^([ \t>*_]*#*[ \t*_]*)('.preg_quote(self::COUNTED_TITLE, '/').')(?=[ \t*_:#]*$)/mi', '$1'.self::IN_THE_FILE.' $2', $text) ?? $text;
    }

    /**
     * The server's counts on the first slice of a table, and the rule for a file the run does not see whole.
     *
     * @param bool $inParts whether this slice is not the whole text
     * @param bool $whole   whether the text is the whole file, so that its rows can be counted
     */
    private function counts(File $file, string $text, int $offset, bool $inParts, bool $whole): string
    {
        $partly = $inParts || !$whole || TableFileCounts::partly($text);
        $counted = $whole && null !== $this->tables && ($partly || 0 === $offset) ? $this->tables->counted($file, $text) : [];
        $out = '';
        if ([] !== $counted && 0 === $offset) {
            $out .= "\n\n".self::COUNTED_HEADING."\n".implode("\n\n", $counted)."\n\n".self::COUNTED_RULE;
        }
        if ($partly) {
            $out .= "\n\n".self::PARTS_RULE.([] !== $counted && 0 !== $offset ? ' '.self::COUNTED_FIRST : '');
        }

        return $out;
    }

    /** @param array<string, mixed> $args */
    private function look(ChatRunScope $scope, ChatRunState $state, array $args): ChatToolResult
    {
        $ids = self::pictureIds($args);
        if ([] === $ids) {
            return ChatToolResult::failed(self::NOT_IN_CHAT);
        }
        if (\count($ids) > ChatRunPicturesTogether::MAX) {
            return ChatToolResult::failed(self::TOO_MANY);
        }
        $pictures = [];
        foreach ($ids as $id) {
            $file = $scope->file($this->files, $id);
            if (null === $file) {
                return ChatToolResult::failed(self::NOT_IN_CHAT);
            }
            $relative = $this->catalog->normalizeRelativePath($file->getFilePath());
            if (ConversationFile::CATEGORY_IMAGE !== ConversationFile::categoryForPath($relative)) {
                return ChatToolResult::failed(self::NOT_A_PICTURE);
            }
            $pictures[$id] = [$file, $relative];
        }
        $seen = array_values(array_unique([...$state->analyzed, ...$ids]));
        if (\count($seen) > self::MAX_PICTURES) {
            return ChatToolResult::failed(self::PICTURES_USED);
        }
        foreach ($pictures as [$file]) {
            if (null === $this->catalog->absolutePath($file)) {
                return ChatToolResult::failed(self::MISSING);
            }
        }
        $state->analyzed = $seen;

        return 1 === \count($pictures)
            ? $this->lookAtOne($state, $ids[0], ...$pictures[$ids[0]], prompt: $args['prompt'] ?? null)
            : $this->lookAtSeveral($state, $pictures, $args['prompt'] ?? null);
    }

    private function lookAtOne(ChatRunState $state, int $id, File $file, string $relative, mixed $prompt): ChatToolResult
    {
        $result = $this->vision->analyseStored($relative, $prompt, $state->userId, $state->locale);
        $state->costMicro += FacadeChatRunModel::micro($result['chargedCost'] ?? null);

        return $result['isError']
            ? ChatToolResult::failed($result['text'])
            : ChatToolResult::text('Picture: '.$this->name($file)."\nfile_id: {$id}\n\n".self::seen($result['text']));
    }

    /**
     * Several pictures in one call when the vision model takes them, so it
     * can compare them; otherwise each on its own with the same question.
     *
     * @param array<int, array{File, string}> $pictures
     */
    private function lookAtSeveral(ChatRunState $state, array $pictures, mixed $prompt): ChatToolResult
    {
        $names = [];
        foreach ($pictures as $id => [$file]) {
            $names[] = '- Picture '.(\count($names) + 1).': '.$this->name($file).' · file_id '.$id;
        }
        $together = $this->together?->look($state, array_map(static fn (array $picture): string => $picture[1], $pictures), $prompt);
        if (null !== $together) {
            $state->costMicro += $together['costMicro'];
            if ('' !== $together['text']) {
                return ChatToolResult::text("The vision model looked at these pictures together:\n".implode("\n", $names)."\n\n".$together['text']);
            }
        }

        $parts = [];
        $failed = 0;
        foreach ($pictures as $id => [$file, $relative]) {
            $result = $this->vision->analyseStored($relative, $prompt, $state->userId, $state->locale);
            $state->costMicro += FacadeChatRunModel::micro($result['chargedCost'] ?? null);
            $failed += $result['isError'] ? 1 : 0;
            $parts[] = 'Picture: '.$this->name($file)."\nfile_id: {$id}\n\n".($result['isError'] ? 'Not looked at: '.$result['text'] : self::seen($result['text']));
        }
        $text = "The vision model looked at each picture on its own, so compare them from these descriptions:\n\n".implode("\n\n", $parts);

        return $failed === \count($pictures) ? ChatToolResult::failed($text) : ChatToolResult::text($text);
    }

    /**
     * The pictures asked for: `file_ids`, or the one `file_id`.
     *
     * @param array<string, mixed> $args
     *
     * @return list<int>
     */
    private static function pictureIds(array $args): array
    {
        $raw = \is_array($args['file_ids'] ?? null) && [] !== $args['file_ids'] ? $args['file_ids'] : [$args['file_id'] ?? null];
        $ids = [];
        foreach ($raw as $value) {
            $id = self::int($value);
            if (null === $id || $id < 1) {
                return [];
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * The extracted text, or for a plain text file without one, its first megabyte from disk.
     * A document from a folder comes without its text: it is extracted here on first use and kept.
     * A recording is not: transcribing one can outlast the lease of the unit ({@see ChatRunUnitHandler::LEASE_MS}).
     *
     * @return array{string, bool} the text, and whether it is the whole file
     */
    private function text(File $file): array
    {
        $text = $file->getFileText();
        if ('' === trim($text) && null !== $this->texts && File::STATUS_UNREAD === $file->getStatus()
            && ConversationFile::CATEGORY_DOCUMENT === ConversationFile::categoryForPath($file->getFilePath())) {
            $text = $this->texts->ensure($file);
        }
        if ('' !== trim($text) || !\in_array(strtolower(pathinfo($file->getFilePath(), \PATHINFO_EXTENSION)), self::PLAIN, true)) {
            return [$text, true];
        }
        $path = $this->catalog->absolutePath($file);
        $read = null !== $path ? @file_get_contents($path, false, null, 0, self::PLAIN_BYTES + 1) : false;
        if (false === $read) {
            return ['', true];
        }

        return [mb_scrub(substr($read, 0, self::PLAIN_BYTES), 'UTF-8'), \strlen($read) <= self::PLAIN_BYTES];
    }

    /** @param array<string, mixed> $args */
    private function resolve(ChatRunScope $scope, array $args): ?File
    {
        $fileId = self::int($args['file_id'] ?? null);
        if (null === $fileId || $fileId < 1) {
            return null;
        }

        return $scope->file($this->files, $fileId);
    }

    /** A model may send a number as a string; anything else that is not a whole number is null. */
    private static function int(mixed $value): ?int
    {
        if (\is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return \is_int($value) ? $value : null;
    }

    /** @return array{int, int, ?ProjectFolder} */
    private function where(ChatRunScope $scope): array
    {
        return [$scope->accountId(), $scope->chatId(), $scope->folder()];
    }

    private function line(File $file): string
    {
        $kind = ConversationFile::categoryForPath($this->catalog->normalizeRelativePath($file->getFilePath()));
        $from = match (true) {
            'generated' === $file->getSource() => 'made in this chat',
            str_starts_with($file->getSource(), 'project_') => 'project source',
            default => 'uploaded',
        };
        $line = '- file_id '.$file->getId().' · '.$this->name($file).' · '.$kind.' · '.$from;
        if ($file->getCreatedAt() > 0) {
            $line .= ' · '.date('Y-m-d', $file->getCreatedAt());
        }
        $about = trim((string) preg_replace('/\s+/u', ' ', $file->getFileText()));
        if ('' !== $about) {
            $line .= ' · '.(mb_strlen($about) > self::DESCRIPTION_CHARS ? mb_substr($about, 0, self::DESCRIPTION_CHARS).'…' : $about);
        }

        return $line;
    }

    private function name(File $file): string
    {
        $name = trim($file->getFileName());

        return '' !== $name ? $name : basename($file->getFilePath());
    }

    /** What the vision model saw, without a reasoning model's scratchpad. */
    private static function seen(string $text): string
    {
        $seen = VisibleAnswer::withoutReasoning($text);

        return '' !== $seen ? $seen : trim($text);
    }
}
