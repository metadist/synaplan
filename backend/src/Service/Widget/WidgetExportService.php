<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Message\GeneratedMediaTextRenderer;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Service for exporting widget chat data in various formats.
 *
 * Supports: Excel (primary), CSV, JSON
 *
 * Matches {@see WidgetSessionRepository::findSessionsByWidget()} filter keys.
 *
 * @phpstan-type WidgetSessionExportFilters array{
 *     from?: int,
 *     to?: int,
 *     mode?: string,
 *     sessionIds?: array<string>,
 *     status?: string,
 *     favorite?: bool,
 *     sort?: string,
 *     order?: string
 * }
 */
final readonly class WidgetExportService
{
    /**
     * Max sessions loaded per Excel detail sheet (Conversations, Sessions); matches sort order of the API export.
     */
    private const EXCEL_DETAIL_SHEET_SESSION_LIMIT = 500;

    /**
     * Max sessions loaded per CSV/JSON export iteration (single page).
     */
    private const CSV_JSON_SESSION_LIMIT = 1000;

    public function __construct(
        private WidgetSessionRepository $sessionRepository,
        private ChatRepository $chatRepository,
        private MessageRepository $messageRepository,
        private ?GeneratedMediaTextRenderer $mediaTextRenderer = null,
    ) {
    }

    public static function resolveTimezone(string $timezone): \DateTimeZone
    {
        try {
            return new \DateTimeZone($timezone);
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    private function formatTimestamp(int $timestamp, \DateTimeZone $tz, string $format = 'Y-m-d H:i:s'): string
    {
        $dt = new \DateTime('@'.$timestamp);
        $dt->setTimezone($tz);

        return $dt->format($format);
    }

    private function formatNow(\DateTimeZone $tz, string $format = 'Y-m-d H:i:s'): string
    {
        $dt = new \DateTime('now', $tz);

        return $dt->format($format);
    }

    /**
     * Export widget sessions to Excel format.
     *
     * @param WidgetSessionExportFilters $filters
     */
    public function exportToExcel(Widget $widget, array $filters = [], \DateTimeZone $tz = new \DateTimeZone('UTC')): string
    {
        $spreadsheet = new Spreadsheet();

        // Sheet 1: Overview
        $overviewSheet = $spreadsheet->getActiveSheet();
        $overviewSheet->setTitle('Overview');
        $this->createOverviewSheet($overviewSheet, $widget, $filters, $tz);

        // Sheet 2: Conversations
        $conversationsSheet = $spreadsheet->createSheet();
        $conversationsSheet->setTitle('Conversations');
        $this->createConversationsSheet($conversationsSheet, $widget, $filters, $tz);

        // Sheet 3: Sessions Summary
        $sessionsSheet = $spreadsheet->createSheet();
        $sessionsSheet->setTitle('Sessions');
        $this->createSessionsSheet($sessionsSheet, $widget, $filters, $tz);

        // Generate file
        $tempFile = tempnam(sys_get_temp_dir(), 'widget_export_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);

        return $tempFile;
    }

    /**
     * Export widget sessions to CSV format.
     *
     * @param WidgetSessionExportFilters $filters
     */
    public function exportToCsv(Widget $widget, array $filters = [], \DateTimeZone $tz = new \DateTimeZone('UTC')): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'widget_export_').'.csv';
        $handle = fopen($tempFile, 'w');

        // UTF-8 BOM for Excel compatibility
        fwrite($handle, "\xEF\xBB\xBF");

        $customFields = $widget->getConfig()['customFields'] ?? [];

        // Header
        $headers = [
            'Session ID',
            'Created',
            'Last Activity',
            'Message Count',
            'Mode',
            'Timestamp',
            'Sender',
            'Message',
        ];
        foreach ($customFields as $field) {
            $headers[] = $this->sanitizeCellValue($field['name']);
        }
        fputcsv($handle, $headers);

        // Get sessions
        $result = $this->sessionRepository->findSessionsByWidget(
            $widget->getWidgetId(),
            self::CSV_JSON_SESSION_LIMIT,
            0,
            $filters
        );

        foreach ($result['sessions'] as $session) {
            $messages = $this->getSessionMessages($session);
            $messageCount = count($messages);
            $cfValues = $session->getCustomFieldValues() ?? [];

            foreach ($messages as $message) {
                $row = [
                    $this->sanitizeCellValue($session->getSessionId()),
                    $this->formatTimestamp($session->getCreated(), $tz),
                    $this->formatTimestamp($session->getLastMessage(), $tz),
                    $messageCount,
                    $session->getMode(),
                    $this->formatTimestamp($message['timestamp'], $tz),
                    $message['sender'],
                    $message['text'],
                ];
                foreach ($customFields as $field) {
                    $val = $cfValues[$field['id']] ?? ('boolean' === $field['type'] ? false : '');
                    $row[] = is_bool($val) ? ($val ? 'Yes' : 'No') : $this->sanitizeCellValue((string) $val);
                }
                fputcsv($handle, $row);
            }
        }

        fclose($handle);

        return $tempFile;
    }

    /**
     * Export widget sessions to JSON format.
     *
     * @param WidgetSessionExportFilters $filters
     */
    public function exportToJson(Widget $widget, array $filters = [], string $baseUrl = '', \DateTimeZone $tz = new \DateTimeZone('UTC')): string
    {
        $result = $this->sessionRepository->findSessionsByWidget(
            $widget->getWidgetId(),
            self::CSV_JSON_SESSION_LIMIT,
            0,
            $filters
        );

        $customFields = $widget->getConfig()['customFields'] ?? [];

        $widgetData = [
            'id' => $widget->getWidgetId(),
            'name' => $widget->getName(),
            'exported_at' => $this->formatNow($tz, 'c'),
        ];
        if (!empty($customFields)) {
            $widgetData['custom_fields'] = $customFields;
        }

        $exportData = [
            'widget' => $widgetData,
            'export_range' => [
                'from' => null,
                'to' => null,
            ],
            'sessions' => [],
            'statistics' => [
                'total_sessions' => $result['total'],
                'total_messages' => 0,
                'avg_messages_per_session' => 0,
            ],
        ];

        $totalMessages = 0;
        $totalFiles = 0;
        $earliestCreated = null;
        $latestActivity = null;
        $modeCounts = ['ai' => 0, 'human' => 0, 'waiting' => 0, 'internal' => 0];

        foreach ($result['sessions'] as $session) {
            $messages = $this->getSessionMessages($session);
            $messageCount = count($messages);
            $fileCount = $this->countFilesInMessages($messages);
            $totalMessages += $messageCount;
            $totalFiles += $fileCount;

            // Count modes from exported sessions
            $mode = $session->getMode();
            if (isset($modeCounts[$mode])) {
                ++$modeCounts[$mode];
            } else {
                ++$modeCounts['ai'];
            }

            // Track earliest and latest timestamps
            $created = $session->getCreated();
            $lastMessage = $session->getLastMessage();
            if (null === $earliestCreated || $created < $earliestCreated) {
                $earliestCreated = $created;
            }
            if (null === $latestActivity || $lastMessage > $latestActivity) {
                $latestActivity = $lastMessage;
            }

            $sessionData = [
                'session_id' => $session->getSessionId(),
                'created' => $this->formatTimestamp($session->getCreated(), $tz, 'c'),
                'last_activity' => $this->formatTimestamp($session->getLastMessage(), $tz, 'c'),
                'message_count' => $messageCount,
                'file_count' => $fileCount,
                'mode' => $session->getMode(),
                'messages' => array_map(fn ($m) => [
                    'direction' => $m['direction'],
                    'text' => $m['text'],
                    'timestamp' => $this->formatTimestamp($m['timestamp'], $tz, 'c'),
                    'sender' => $m['sender'],
                    'files' => array_map(fn ($f) => [
                        ...$f,
                        'download_url' => $baseUrl.$f['download_url'],
                    ], $m['files']),
                ], $messages),
            ];

            $cfValues = $session->getCustomFieldValues();
            if (null !== $cfValues && !empty($cfValues)) {
                $sessionData['custom_field_values'] = $cfValues;
            }

            $exportData['sessions'][] = $sessionData;
        }

        // Set actual date range from exported sessions
        $exportData['export_range']['from'] = $earliestCreated ? $this->formatTimestamp($earliestCreated, $tz, 'c') : null;
        $exportData['export_range']['to'] = $latestActivity ? $this->formatTimestamp($latestActivity, $tz, 'c') : null;

        $exportData['statistics']['total_messages'] = $totalMessages;
        $exportData['statistics']['total_files'] = $totalFiles;
        if ($result['total'] > 0) {
            $exportData['statistics']['avg_messages_per_session'] = round($totalMessages / $result['total'], 1);
        }

        // Add mode counts (computed from the actually exported sessions, respecting filters)
        $exportData['statistics']['ai_sessions'] = $modeCounts['ai'];
        $exportData['statistics']['human_sessions'] = $modeCounts['human'];
        $exportData['statistics']['waiting_sessions'] = $modeCounts['waiting'];
        $exportData['statistics']['internal_sessions'] = $modeCounts['internal'];

        $tempFile = tempnam(sys_get_temp_dir(), 'widget_export_').'.json';
        file_put_contents($tempFile, json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $tempFile;
    }

    private function createOverviewSheet(Worksheet $sheet, Widget $widget, array $filters, \DateTimeZone $tz): void
    {
        // Title styling
        $sheet->setCellValue('A1', 'Widget Export Report');
        $sheet->mergeCells('A1:D1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Widget info
        $sheet->setCellValue('A3', 'Widget Name:');
        $sheet->setCellValue('B3', $this->sanitizeCellValue((string) $widget->getName()));
        $sheet->setCellValue('A4', 'Widget ID:');
        $sheet->setCellValue('B4', $widget->getWidgetId());
        $sheet->setCellValue('A5', 'Export Date:');
        $sheet->setCellValue('B5', $this->formatNow($tz));

        // Filter info
        $sheet->setCellValue('A7', 'Export Range:');
        $fromDate = isset($filters['from']) ? $this->formatTimestamp($filters['from'], $tz, 'Y-m-d') : 'All time';
        $toDate = isset($filters['to']) ? $this->formatTimestamp($filters['to'], $tz, 'Y-m-d') : 'Present';
        $sheet->setCellValue('B7', $fromDate.' to '.$toDate);

        $totalSessions = $this->sessionRepository->countSessionsWithFilters($widget->getWidgetId(), $filters);
        $modeStats = $this->sessionRepository->countSessionsByModeWithFilters($widget->getWidgetId(), $filters);
        $totalMessages = $this->sessionRepository->sumMessageCountWithFilters($widget->getWidgetId(), $filters);

        $sheet->setCellValue('A9', 'Statistics');
        $sheet->getStyle('A9')->getFont()->setBold(true)->setSize(12);

        $sheet->setCellValue('A10', 'Total Sessions:');
        $sheet->setCellValue('B10', $totalSessions);
        $sheet->setCellValue('A11', 'Total Messages:');
        $sheet->setCellValue('B11', $totalMessages);

        $sheet->setCellValue('A13', 'Session modes (export scope)');
        $sheet->mergeCells('A13:B13');
        $sheet->getStyle('A13')->getFont()->setBold(true)->setSize(11);

        $sheet->setCellValue('A14', 'Mode');
        $sheet->setCellValue('B14', 'Count');
        foreach (['A14', 'B14'] as $headerCell) {
            $sheet->getStyle($headerCell)->getFont()->setBold(true);
            $sheet->getStyle($headerCell)->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('E2E8F0');
        }

        $sheet->setCellValue('A15', 'AI');
        $sheet->setCellValue('B15', $modeStats[WidgetSession::MODE_AI]);
        $sheet->setCellValue('A16', 'Human');
        $sheet->setCellValue('B16', $modeStats[WidgetSession::MODE_HUMAN]);
        $sheet->setCellValue('A17', 'Waiting');
        $sheet->setCellValue('B17', $modeStats[WidgetSession::MODE_WAITING]);
        $sheet->setCellValue('A18', 'Internal');
        $sheet->setCellValue('B18', $modeStats[WidgetSession::MODE_INTERNAL]);

        $sheet->setCellValue(
            'A20',
            'Note: Conversations and Sessions sheets list at most '.self::EXCEL_DETAIL_SHEET_SESSION_LIMIT.' sessions (last activity, descending). Overview totals include all sessions matching the export filters.'
        );
        $sheet->mergeCells('A20:D22');
        $sheet->getStyle('A20')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);

        // Auto-size columns
        $sheet->getColumnDimension('A')->setWidth(28);
        $sheet->getColumnDimension('B')->setWidth(40);
    }

    private function createConversationsSheet(Worksheet $sheet, Widget $widget, array $filters, \DateTimeZone $tz): void
    {
        $customFields = $widget->getConfig()['customFields'] ?? [];

        // Header: fixed columns end at E (Message); custom fields follow
        $headers = ['Session', 'Date', 'Time', 'From', 'Message'];
        foreach ($customFields as $field) {
            $headers[] = $this->sanitizeCellValue((string) ($field['name'] ?? ''));
        }

        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col.'1', $header);
            $sheet->getStyle($col.'1')->getFont()->setBold(true);
            $sheet->getStyle($col.'1')->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('E2E8F0');
            $col = str_increment($col);
        }

        $lastCol = chr(ord('E') + count($customFields));

        // Get sessions and messages
        $result = $this->sessionRepository->findSessionsByWidget(
            $widget->getWidgetId(),
            self::EXCEL_DETAIL_SHEET_SESSION_LIMIT,
            0,
            $filters
        );

        $row = 2;
        $sessionNum = 1;
        $lastSessionId = null;

        foreach ($result['sessions'] as $session) {
            $messages = $this->getSessionMessages($session);
            $cfValues = $session->getCustomFieldValues() ?? [];

            foreach ($messages as $message) {
                // Add separator between sessions
                if (null !== $lastSessionId && $lastSessionId !== $session->getSessionId()) {
                    foreach (range('A', $lastCol) as $sepCol) {
                        $sheet->setCellValue($sepCol.$row, '---');
                    }
                    $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('999999'));
                    ++$row;
                    ++$sessionNum;
                }

                $sheet->setCellValue('A'.$row, '#'.$sessionNum);
                $sheet->setCellValue('B'.$row, $this->formatTimestamp($message['timestamp'], $tz, 'Y-m-d'));
                $sheet->setCellValue('C'.$row, $this->formatTimestamp($message['timestamp'], $tz, 'H:i:s'));
                $sheet->setCellValue('D'.$row, $message['sender']);
                $sheet->setCellValue('E'.$row, $message['text']);

                if (!empty($customFields)) {
                    $cfCol = chr(ord('E') + 1);
                    foreach ($customFields as $field) {
                        $val = $cfValues[$field['id']] ?? ('boolean' === $field['type'] ? false : '');
                        $displayVal = is_bool($val) ? ($val ? 'Yes' : 'No') : $this->sanitizeCellValue((string) $val);
                        $sheet->setCellValue($cfCol.$row, $displayVal);
                        $cfCol = str_increment($cfCol);
                    }
                }

                // Color coding for sender
                if ('IN' === $message['direction']) {
                    $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F0FDF4');
                }

                $lastSessionId = $session->getSessionId();
                ++$row;
            }
        }

        // Auto-size columns
        $sheet->getColumnDimension('A')->setWidth(10);
        $sheet->getColumnDimension('B')->setWidth(12);
        $sheet->getColumnDimension('C')->setWidth(10);
        $sheet->getColumnDimension('D')->setWidth(14);
        $sheet->getColumnDimension('E')->setWidth(80);
        $cfCol = chr(ord('E') + 1);
        foreach ($customFields as $field) {
            $sheet->getColumnDimension($cfCol)->setAutoSize(true);
            $cfCol = str_increment($cfCol);
        }

        // Wrap text in message column
        $sheet->getStyle('E:E')->getAlignment()->setWrapText(true);
    }

    private function createSessionsSheet(Worksheet $sheet, Widget $widget, array $filters, \DateTimeZone $tz): void
    {
        // Header
        $headers = ['Session ID', 'Created', 'Last Activity', 'Messages', 'Files', 'Mode', 'Duration'];

        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col.'1', $header);
            $sheet->getStyle($col.'1')->getFont()->setBold(true);
            $sheet->getStyle($col.'1')->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('E2E8F0');
            $col = str_increment($col);
        }

        // Get sessions
        $result = $this->sessionRepository->findSessionsByWidget(
            $widget->getWidgetId(),
            self::EXCEL_DETAIL_SHEET_SESSION_LIMIT,
            0,
            $filters
        );

        // Resolve real per-chat message counts in a single bulk query so the export
        // never depends on the cached BMESSAGECOUNT (which historically drifted to
        // zero in human/internal/expired-resume scenarios) and never triggers an
        // N+1 query pattern.
        //
        // This is an all-time, all-direction count of every persisted message on the
        // chat (visitor IN, AI/operator/system/welcome OUT) with status != 'failed' —
        // i.e. the true conversation length, NOT the sliding visitor-quota window
        // computed by WidgetSessionService::checkSessionLimit() (which is IN-only and
        // last-{SESSION_EXPIRY_HOURS}-only). The two views agree on the failed-row
        // exclusion, so a stream error never inflates the export over the cached
        // counter (which is rolled back at the same site — see WidgetPublicController).
        $chatIds = array_values(array_filter(array_map(
            static fn ($session) => $session->getChatId(),
            $result['sessions']
        )));
        $messageCountsByChat = [] !== $chatIds
            ? $this->messageRepository->countByChatIds($chatIds)
            : [];

        $row = 2;
        foreach ($result['sessions'] as $session) {
            $duration = $session->getLastMessage() - $session->getCreated();
            $durationStr = $this->formatDuration($duration);
            $chatId = $session->getChatId();
            $messageCount = null !== $chatId ? ($messageCountsByChat[$chatId] ?? 0) : 0;
            // File counts still derive from the loaded message slice — see
            // getSessionMessages() for the (separate, pre-existing) limit. Tracked as
            // a follow-up; not in scope for the BMESSAGECOUNT data-quality fix.
            $fileCount = $this->countFilesInMessages($this->getSessionMessages($session));

            $sheet->setCellValue('A'.$row, $this->sanitizeCellValue(substr($session->getSessionId(), 0, 12).'...'));
            $sheet->setCellValue('B'.$row, $this->formatTimestamp($session->getCreated(), $tz, 'Y-m-d H:i'));
            $sheet->setCellValue('C'.$row, $this->formatTimestamp($session->getLastMessage(), $tz, 'Y-m-d H:i'));
            $sheet->setCellValue('D'.$row, $messageCount);
            $sheet->setCellValue('E'.$row, $fileCount);
            $sheet->setCellValue('F'.$row, ucfirst($session->getMode()));
            $sheet->setCellValue('G'.$row, $durationStr);

            ++$row;
        }

        // Auto-size columns
        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    /**
     * Get messages for a session.
     *
     * @return array<array{direction: string, text: string, timestamp: int, sender: string, language: string, files: array}>
     */
    private function getSessionMessages(WidgetSession $session): array
    {
        $chatId = $session->getChatId();
        if (!$chatId) {
            return [];
        }

        $chat = $this->chatRepository->find($chatId);
        if (!$chat) {
            return [];
        }

        $messages = $this->messageRepository->findChatHistory(
            $chat->getUserId(),
            $chat->getId(),
            100,
            50000
        );

        return array_map(function ($message) {
            $providerIndex = $message->getProviderIndex();
            if ('IN' === $message->getDirection()) {
                $sender = 'Visitor';
            } elseif ('SYSTEM' === $providerIndex) {
                $sender = 'System';
            } elseif ('HUMAN_OPERATOR' === $providerIndex) {
                $sender = 'Support Agent';
            } else {
                $sender = 'AI Assistant';
            }

            // Extract files from message
            $files = [];
            foreach ($message->getFiles() as $file) {
                $files[] = [
                    'id' => $file->getId(),
                    'filename' => $file->getFileName(),
                    'type' => $file->getFileType(),
                    'mime' => $file->getFileMime(),
                    'size' => $file->getFileSize(),
                    'download_url' => '/api/v1/files/'.$file->getId().'/download',
                ];
            }

            return [
                'direction' => $message->getDirection(),
                'text' => $this->sanitizeCellValue(
                    null !== $this->mediaTextRenderer
                        ? $this->mediaTextRenderer->forUser($message->getText(), $message->getLanguage())
                        : GeneratedMediaTextRenderer::renderModel((string) $message->getText())
                ),
                'timestamp' => $message->getUnixTimestamp(),
                'sender' => $sender,
                'language' => strtoupper($message->getLanguage()),
                'files' => $files,
            ];
        }, $messages);
    }

    /**
     * Count total files in messages.
     */
    private function countFilesInMessages(array $messages): int
    {
        $count = 0;
        foreach ($messages as $message) {
            $count += count($message['files'] ?? []);
        }

        return $count;
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.'s';
        }
        if ($seconds < 3600) {
            return floor($seconds / 60).'m';
        }

        return floor($seconds / 3600).'h '.floor(($seconds % 3600) / 60).'m';
    }

    /**
     * Prevent CSV/formula injection by escaping leading characters
     * that spreadsheet applications interpret as formulas.
     */
    private function sanitizeCellValue(string $value): string
    {
        if ('' !== $value && str_starts_with($value, '=')
            || str_starts_with($value, '+')
            || str_starts_with($value, '-')
            || str_starts_with($value, '@')
            || str_starts_with($value, "\t")
            || str_starts_with($value, "\r")
        ) {
            return "'".$value;
        }

        return $value;
    }
}
