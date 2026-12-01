<?php

namespace App\Service\Message;

use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileProcessor;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\TikaClient;
use App\Service\File\UploadOptions;
use App\Service\RateLimitService;
use App\Service\Stt\SpeechLanguageContext;
use App\Service\Stt\TranscriptionLanguageDecider;
use App\Service\Stt\WhisperService;
use Psr\Log\LoggerInterface;

/**
 * PreProcessor für eingehende Nachrichten.
 *
 * Tasks:
 * - File Download (von WhatsApp, Upload, etc.)
 * - File Parsing (Tika, Whisper, Vision AI)
 * - Message Metadata extraction
 */
final readonly class MessagePreProcessor
{
    // Supported file types for preprocessing.
    //
    // Issue #954: 'md', 'csv', and 'ppt' were missing here even though they
    // are accepted uploads (FileStorageService::ALLOWED_EXTENSIONS) and are
    // fully handled by FileProcessor::extractText() — 'md'/'csv' as native
    // plain text and 'ppt' via Tika using OFFICE_EXT_TO_MIME. Without these
    // entries the chat preprocessor silently skipped the file, leaving
    // BFILETEXT empty and FileAnalysisHandler reporting "unsupported file
    // type" for legitimately uploaded documents.
    //
    // Issue #1907: the same gap for OpenDocument, RTF, Apple iWork, and
    // iCalendar — they are in ALLOWED_EXTENSIONS but were never extracted on
    // the chat path, so FileTypeResolver returned '' and the turn never
    // force-routed to file_analysis.
    public const DOCUMENT_EXTENSIONS = [
        'pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'txt', 'md', 'csv', 'ocnote',
        'odt', 'ods', 'odp', 'odg', 'odf', 'rtf', 'pages', 'numbers', 'key', 'ics',
    ];
    public const AUDIO_EXTENSIONS = ['ogg', 'mp3', 'wav', 'm4a', 'opus', 'flac', 'webm', 'amr'];
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    // Issue #722/#983: video uploads (e.g. an MP4 the user wants summarised)
    // were never converted to text on the chat path, so FileAnalysisHandler
    // reported "This file type cannot be analyzed". FileProcessor::extractText()
    // analyses them by transcribing their audio track via Whisper AND describing
    // a representative key frame via Vision AI, keeping the result in BFILETEXT.
    // 'webm' deliberately stays in AUDIO_EXTENSIONS (browser/WhatsApp voice notes
    // use it) — listing it here too would make the membership checks ambiguous.
    public const VIDEO_EXTENSIONS = ['mp4', 'mov', 'avi', 'mkv', 'mpeg', 'mpg'];

    private const OFFICE_EXT_TO_MIME = [
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'rtf' => 'application/rtf',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'odg' => 'application/vnd.oasis.opendocument.graphics',
        'odf' => 'application/vnd.oasis.opendocument.formula',
        'ics' => 'text/calendar',
        'pages' => 'application/vnd.apple.pages',
        'numbers' => 'application/vnd.apple.numbers',
        'key' => 'application/vnd.apple.keynote',
    ];

    public function __construct(
        private MessageRepository $messageRepository,
        private TikaClient $tikaClient,
        private WhisperService $whisperService,
        private AiFacade $aiFacade,
        private LoggerInterface $logger,
        private string $uploadsDir,
        private RateLimitService $rateLimitService,
        private UserRepository $userRepository,
        private FileProcessor $fileProcessor,
        private ?MailFileIntake $mailFiles = null,
    ) {
    }

    /**
     * Prozessiert Message (Files downloaden, parsen, etc.).
     */
    public function process(Message $message, ?callable $progressCallback = null): Message
    {
        // Check for legacy single file
        $hasLegacyFile = $message->getFile() > 0 && $message->getFilePath();

        // Check for new multiple files (File entities)
        $messageFiles = $message->getFiles();
        $hasNewFiles = $messageFiles->count() > 0;

        $this->logger->info('PreProcessor: Starting processing', [
            'message_id' => $message->getId(),
            'has_legacy_file' => $hasLegacyFile,
            'new_files_count' => $messageFiles->count(),
        ]);

        if ($hasLegacyFile) {
            ProgressCallback::notify($progressCallback, 'preprocessing', 'Processing file...');
            $this->processFile($message);
            ProgressCallback::notify($progressCallback, 'preprocessing', 'File processing complete.');
        }

        // Process new multiple files (File entities)
        if ($hasNewFiles) {
            $this->logger->info('PreProcessor: Processing multiple files', [
                'count' => $messageFiles->count(),
            ]);

            ProgressCallback::notify($progressCallback, 'preprocessing', "Processing {$messageFiles->count()} file(s)...");
            [$processed, $total] = [0, $messageFiles->count()];
            // A mail adds its attachments to the message; they were read on upload, so the loop runs over the files sent.
            foreach ($messageFiles->toArray() as $messageFile) {
                $this->logger->info('PreProcessor: Processing file', [
                    'file_id' => $messageFile->getId(),
                    'filename' => $messageFile->getFileName(),
                ]);

                if (!$this->readMail($messageFile, $message)) {
                    $this->processMessageFile($messageFile, $message);
                }
                ++$processed;
                ProgressCallback::notify($progressCallback, 'preprocessing', "Processed $processed/$total files");
            }
            ProgressCallback::notify($progressCallback, 'preprocessing', 'All files processed.');

            // CRITICAL: Persist changes to File entities!
            // Incognito/transient messages (id === null) must NEVER be
            // persisted — flush only the managed File entities (status/text
            // updates on already-persisted, ephemeral-flagged files are fine).
            if (null !== $message->getId()) {
                $this->messageRepository->save($message);
            } else {
                $this->messageRepository->flush();
            }
        } else {
            $this->logger->warning('PreProcessor: No files to process', [
                'message_id' => $message->getId(),
            ]);
        }

        if (null !== $message->getId()) {
            $this->messageRepository->save($message);
        }

        return $message;
    }

    /**
     * Process a File entity (NEW: multiple files support).
     */
    private function processMessageFile(File $messageFile, Message $message): void
    {
        $filePath = $messageFile->getFilePath();
        $fileType = strtolower($messageFile->getFileType());

        // File existiert lokal?
        $fullPath = $this->uploadsDir.'/'.$filePath;
        if (!file_exists($fullPath)) {
            // Issue #1190: a chat-generated file (OfficeMaker path) can lose its
            // on-disk binary (e.g. a Docker rebuild) while BFILETEXT survives in
            // the DB. Such a file is still fully usable for chat/analysis and the
            // binary is regenerable on download, so it must NOT be flagged as
            // 'error'. Only mark missing files without recoverable text as errors.
            if (!empty($messageFile->getFileText())) {
                $this->logger->warning('File binary missing on disk but BFILETEXT present; keeping status', [
                    'file_id' => $messageFile->getId(),
                    'path' => $fullPath,
                    'status' => $messageFile->getStatus(),
                ]);

                return;
            }

            $this->logger->warning("File not found: {$fullPath}");
            $messageFile->setStatus('error');

            return;
        }

        // Skip if upload already ran FileProcessor. Empty OCR on a photo is a
        // real result (status=extracted, fileText='') — do not Vision twice.
        if (!empty($messageFile->getFileText()) || 'extracted' === $messageFile->getStatus()) {
            $this->logger->info('PreProcessor: File text already extracted, skipping re-extraction', [
                'file_id' => $messageFile->getId(),
                'type' => $fileType,
                'text_length' => strlen($messageFile->getFileText()),
            ]);
            // Issue #1191: re-attaching an already-vectorized file must NOT
            // downgrade its status to 'processed' — the Qdrant vectors are
            // still valid, so the DB status would become inconsistent. Only
            // promote files that have not already reached a terminal state.
            if (!in_array($messageFile->getStatus(), ['vectorized', 'processed'], true)) {
                $messageFile->setStatus('processed');
            }

            // Issue #887: even when extraction was already done at upload
            // time, the analysis-billing event fires HERE (the message is
            // actually being sent / consumed). The dedup helper makes this
            // safe across re-runs of the preprocessor.
            $this->billFileAnalysis($messageFile, $message, 'reuse_extracted');

            return;
        }

        $this->logger->info('PreProcessor: Processing File', [
            'file_id' => $messageFile->getId(),
            'type' => $fileType,
            'size' => $messageFile->getFileSize(),
        ]);

        // Parse File mit FileProcessor (Tika + Vision-Fallback für PDFs).
        //
        // Issue #729: this used to call parseWithTika() directly, which has no
        // vision fallback and no MIME normalisation. When Tika reported the
        // DOCX as application/zip or returned an empty body, the file was
        // marked `processed` with empty BFILETEXT and the chat surfaced a
        // generic "Document text extraction failed" error. The shared
        // FileProcessor::extractText() pipeline (Tika -> PDF rasterise +
        // Vision AI fallback for low-quality output) is the same strategy
        // the /api/v1/files upload path already uses, so we get one
        // consistent extraction behaviour across upload entry points.
        // Documents and video files share the same extraction pipeline:
        // FileProcessor::extractText() runs Tika for documents and, for video,
        // transcribes the audio track AND describes a representative key frame
        // (issues #722 + #983), returning plain text we store in BFILETEXT so
        // the chat model can reason about it. This is the single canonical
        // video path — do NOT add a second video branch below.
        if (in_array($fileType, self::DOCUMENT_EXTENSIONS) || in_array($fileType, self::VIDEO_EXTENSIONS)) {
            $isVideo = in_array($fileType, self::VIDEO_EXTENSIONS, true);
            $messageFile->setStatus('extracting');

            try {
                [$text, $extractMeta] = $this->fileProcessor->extractText(
                    $filePath,
                    $fileType,
                    $messageFile->getUserId(),
                );
                $this->persistTranscriptionUsage($message, $extractMeta);

                if ('' !== trim((string) $text)) {
                    $messageFile->setFileText($text);
                    $messageFile->setStatus('processed');
                    $this->logger->info($isVideo ? 'PreProcessor: Video transcribed' : 'PreProcessor: Document parsed', [
                        'file_id' => $messageFile->getId(),
                        'text_length' => strlen($text),
                        'strategy' => $extractMeta['strategy'] ?? 'unknown',
                    ]);
                } else {
                    $messageFile->setStatus('error');
                    $this->logger->warning($isVideo ? 'PreProcessor: Video transcription produced empty text' : 'PreProcessor: Document extraction produced empty text', [
                        'file_id' => $messageFile->getId(),
                        'strategy' => $extractMeta['strategy'] ?? 'unknown',
                    ]);
                }
            } catch (\Throwable $e) {
                $messageFile->setStatus('error');
                $this->logger->error($isVideo ? 'PreProcessor: Video transcription failed' : 'PreProcessor: Document extraction failed', [
                    'file_id' => $messageFile->getId(),
                    'error' => $e->getMessage(),
                ]);
            }

            $this->billFileAnalysis($messageFile, $message, $isVideo ? 'video' : 'document');
        }

        // Audio mit Whisper (or external STT if user configured one)
        elseif (in_array($fileType, self::AUDIO_EXTENSIONS)) {
            $userId = $messageFile->getUserId();
            $useExternal = $this->aiFacade->hasConfiguredSttProvider($userId);

            if (!$useExternal && !$this->whisperService->isAvailable()) {
                // Issue #1908: a missing STT backend is a failure, not success.
                // Downstream treats `processed` as "extraction finished", so an
                // empty BFILETEXT would look like a silent skip (UX contract U8).
                $this->logger->warning('PreProcessor: Whisper not available and no external STT configured, skipping', [
                    'file' => basename($fullPath),
                    'file_id' => $messageFile->getId(),
                ]);
                $messageFile->setStatus('error');

                return;
            }

            try {
                $result = $useExternal
                    ? $this->aiFacade->transcribe($fullPath, $userId, [
                        'channel_language' => $message->getLanguage(),
                    ])
                    : $this->transcribeLocal($fullPath, $message->getLanguage());
                $this->persistTranscriptionUsage($message, $result);
                $transcribedText = $this->transcribedText($result);
                if ('' !== $transcribedText) {
                    $messageFile->setFileText($transcribedText);
                    $messageFile->setStatus('processed');

                    // A voice note with no caption becomes the message text and
                    // is routed like typed text. A caption is left alone.
                    SpokenInput::applyTranscript($message, $transcribedText);
                    $this->rememberDetectedLanguage($message, $result);

                    $this->logger->info('PreProcessor: Audio transcribed', [
                        'file_id' => $messageFile->getId(),
                        'text_length' => strlen($transcribedText),
                        'language' => $result['language'],
                    ]);

                    $this->billFileAnalysis($messageFile, $message, 'audio');
                } else {
                    $messageFile->setStatus('error');
                    $this->logger->warning('PreProcessor: Audio transcription produced empty text', [
                        'file_id' => $messageFile->getId(),
                    ]);
                }
            } catch (\Exception $e) {
                $this->logger->error('PreProcessor: Audio transcription failed', [
                    'file_id' => $messageFile->getId(),
                    'error' => $e->getMessage(),
                ]);
                $messageFile->setStatus('error');
            }
        }

        // Image: same FileProcessor chain as chat upload (issue #1792 / #1793).
        elseif (in_array($fileType, self::IMAGE_EXTENSIONS)) {
            try {
                $userId = $messageFile->getUserId() ?? 0;
                [$text, $extractMeta] = $this->fileProcessor->extractText(
                    $messageFile->getFilePath(),
                    $fileType,
                    $userId,
                );
                $messageFile->setFileText($text);
                $messageFile->setStatus('processed');
                $this->logger->info('PreProcessor: Image processed with Vision AI', [
                    'file_id' => $messageFile->getId(),
                    'text_length' => strlen($text),
                    'strategy' => $extractMeta['strategy'] ?? 'unknown',
                ]);

                $this->billFileAnalysis($messageFile, $message, 'image');
            } catch (\Exception $e) {
                $this->logger->error('PreProcessor: Vision AI failed', [
                    'file_id' => $messageFile->getId(),
                    'error' => $e->getMessage(),
                ]);
                $messageFile->setStatus('error');
            }
        }
    }

    /**
     * A mail not read yet is read as on upload: its own text, and each
     * attachment a file of its own in the user's library. A mail read before
     * is not read again (that would store its attachments twice). Either way
     * its stored attachments the chat can read join the message. False for
     * every other file and for a mail read before, so the usual path runs.
     */
    private function readMail(File $messageFile, Message $message): bool
    {
        if (null === $this->mailFiles || !$this->mailFiles->handles(strtolower($messageFile->getFileType()))) {
            return false;
        }
        if ('' !== trim($messageFile->getFileText())) {
            $this->joinAttachments($messageFile, $message);

            return false;
        }

        $user = $this->userRepository->find((int) $messageFile->getUserId());
        [$text, $meta] = ['', []];
        try {
            if (null !== $user) {
                [$text, $meta] = $this->mailFiles->extract($messageFile, $user, 'vectorize', new UploadOptions());
            }
        } catch (\Throwable $e) {
            $this->logger->error('PreProcessor: Mail could not be read', ['file_id' => $messageFile->getId(), 'error' => $e->getMessage()]);
        }
        $this->joinAttachments($messageFile, $message);
        $messageFile->setFileText($text);
        $messageFile->setStatus('' === trim($text) ? 'error' : 'processed');
        if ('' === trim($text)) {
            $messageFile->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::of($meta['failure'] ?? null, false));
        }
        $this->billFileAnalysis($messageFile, $message, 'document');

        return true;
    }

    private function joinAttachments(File $mail, Message $message): void
    {
        foreach ($this->mailFiles?->chatFiles($mail) ?? [] as $attachment) {
            $message->addFile($attachment);
        }
    }

    /**
     * Bill exactly one FILE_ANALYSIS event per file the user actually used.
     *
     * Issue #887: the chat upload no longer writes a BUSELOG row up front,
     * so the moment of analysis (here, during the streamed message turn)
     * is the correct billing event. RateLimitService::recordFileAnalysisOnce
     * is idempotent on (user_id, file_id) — re-runs of the preprocessor
     * (chunked stream retries, Vue HMR replays in dev, etc.) are no-ops.
     *
     * Failures here MUST NOT block the message from completing — usage
     * recording is best-effort accounting, not a hard prerequisite. We log
     * and swallow.
     */
    private function billFileAnalysis(File $messageFile, Message $message, string $stage): void
    {
        $fileId = $messageFile->getId();
        if (null === $fileId) {
            return;
        }

        $userId = $messageFile->getUserId() ?: $message->getUserId();
        if ($userId <= 0) {
            return;
        }

        $user = $this->userRepository->find($userId);
        if (null === $user) {
            return;
        }

        try {
            $this->rateLimitService->recordFileAnalysisOnce($user, $fileId, [
                'filename' => $messageFile->getFileName(),
                'source' => 'WEB',
                'stage' => $stage,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('PreProcessor: FILE_ANALYSIS recording failed (non-fatal)', [
                'file_id' => $fileId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Legacy: Process file attached directly to Message (OLD format).
     */
    private function processFile(Message $message): void
    {
        $filePath = $message->getFilePath();
        $fileType = strtolower($message->getFileType());

        // File existiert lokal?
        $fullPath = $this->uploadsDir.'/'.$filePath;
        if (!file_exists($fullPath)) {
            $this->logger->warning("File not found: {$fullPath}");

            return;
        }

        // Skip extraction if text already exists (e.g., from WhatsApp FileProcessor)
        // This prevents overwriting robust extraction (with vision fallback) with simple Tika-only extraction
        if (!empty($message->getFileText())) {
            $this->logger->info('PreProcessor: File text already extracted, skipping re-extraction', [
                'file' => basename($fullPath),
                'type' => $fileType,
                'text_length' => strlen($message->getFileText()),
            ]);

            return;
        }

        // Parse File mit Tika (für PDFs, DOCX, etc.)
        if (in_array($fileType, self::DOCUMENT_EXTENSIONS)) {
            $this->logger->info('PreProcessor: Parsing document with Tika', [
                'file' => basename($fullPath),
                'type' => $fileType,
            ]);

            $text = $this->parseWithTika($fullPath);
            if ($text) {
                $message->setFileText($text);
                $this->logger->info('PreProcessor: Document parsed successfully', [
                    'text_length' => strlen($text),
                ]);
            }
        }

        // Audio mit Whisper (or external STT if user configured one)
        if (in_array($fileType, self::AUDIO_EXTENSIONS)) {
            $userId = $message->getUserId();
            $useExternal = $this->aiFacade->hasConfiguredSttProvider($userId);

            if (!$useExternal && !$this->whisperService->isAvailable()) {
                $this->logger->warning('PreProcessor: Whisper not available and no external STT configured, skipping', [
                    'file' => basename($fullPath),
                ]);

                return;
            }

            $this->logger->info('PreProcessor: Transcribing audio', [
                'file' => basename($fullPath),
                'type' => $fileType,
                'strategy' => $useExternal ? 'external_api' : 'whisper_local',
            ]);

            try {
                $result = $useExternal
                    ? $this->aiFacade->transcribe($fullPath, $userId, [
                        'channel_language' => $message->getLanguage(),
                    ])
                    : $this->transcribeLocal($fullPath, $message->getLanguage());
                $this->persistTranscriptionUsage($message, $result);
                $transcribedText = $this->transcribedText($result);
                if ('' !== $transcribedText) {
                    $message->setFileText($transcribedText);

                    // A voice note with no caption becomes the message text and
                    // is routed like typed text. A caption is left alone.
                    SpokenInput::applyTranscript($message, $transcribedText);
                    $this->rememberDetectedLanguage($message, $result);

                    $this->logger->info('PreProcessor: Audio transcribed successfully', [
                        'text_length' => strlen($transcribedText),
                        'detected_language' => $result['language'],
                        'duration' => $result['duration'].'s',
                    ]);
                }
            } catch (\Exception $e) {
                $this->logger->error('PreProcessor: Audio transcription failed', [
                    'file' => basename($fullPath),
                    'error' => $e->getMessage(),
                ]);
                // Don't fail the entire process, just skip transcription
            }
        }

        // Video: transcribe the audio track AND describe a representative key
        // frame (issues #722 + #983). FileProcessor::extractText() owns the
        // combined ffmpeg + Whisper + Vision pipeline, so the legacy single-file
        // path reuses it instead of duplicating logic. This is the single
        // canonical video path — do NOT add a second video branch below.
        if (in_array($fileType, self::VIDEO_EXTENSIONS)) {
            $this->logger->info('PreProcessor: Transcribing video', [
                'file' => basename($fullPath),
                'type' => $fileType,
            ]);

            try {
                [$text, $extractMeta] = $this->fileProcessor->extractText(
                    $filePath,
                    $fileType,
                    $message->getUserId(),
                );
                $this->persistTranscriptionUsage($message, $extractMeta);

                if ('' !== trim((string) $text)) {
                    $message->setFileText($text);

                    $currentText = $message->getText();
                    if (empty($currentText) || '[Video message]' === $currentText || '[Video]' === $currentText) {
                        $message->setText($text);
                    }

                    $this->logger->info('PreProcessor: Video transcribed successfully', [
                        'text_length' => strlen($text),
                    ]);
                }
            } catch (\Exception $e) {
                $this->logger->error('PreProcessor: Video transcription failed', [
                    'file' => basename($fullPath),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Image: FileProcessor so the configured image chain runs (issue #1792).
        if (in_array($fileType, self::IMAGE_EXTENSIONS)) {
            $this->logger->info('PreProcessor: Processing image with Vision AI', [
                'file' => basename($fullPath),
                'type' => $fileType,
            ]);

            try {
                [$text] = $this->fileProcessor->extractText(
                    $filePath,
                    $fileType,
                    $message->getUserId(),
                );
                $message->setFileText($text);
                $this->logger->info('PreProcessor: Image processed successfully', [
                    'text_length' => strlen($text),
                ]);
            } catch (\Exception $e) {
                $this->logger->error('PreProcessor: Vision AI failed', [
                    'file' => basename($fullPath),
                    'error' => $e->getMessage(),
                ]);
                // Don't fail the entire process, just skip vision analysis
            }
        }
    }

    /**
     * Parse File mit Apache Tika (via TikaClient with correct MIME type).
     */
    private function parseWithTika(string $filePath): ?string
    {
        try {
            $mime = mime_content_type($filePath) ?: null;
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

            if (isset(self::OFFICE_EXT_TO_MIME[$ext])) {
                if (!$mime || 'application/zip' === $mime || 'application/octet-stream' === $mime) {
                    $mime = self::OFFICE_EXT_TO_MIME[$ext];
                }
            }

            [$text, $meta] = $this->tikaClient->extractText($filePath, $mime);

            if ($text) {
                return trim($text);
            }

            if (!empty($meta['error'])) {
                $this->logger->warning('Tika extraction returned no text', ['meta' => $meta]);
            }
        } catch (\Exception $e) {
            $this->logger->error("Tika parsing failed: {$e->getMessage()}");
        }

        return null;
    }

    /**
     * `!empty()` treats whitespace-only strings as present; routeFiles() later
     * trims and reports a failure. Trim here so every empty transcript is error.
     *
     * @param array<string, mixed>|null $result
     */
    private function transcribedText(?array $result): string
    {
        if (null === $result || !isset($result['text']) || !is_string($result['text'])) {
            return '';
        }

        return trim($result['text']);
    }

    /**
     * Local whisper.cpp, with the same unhinted-then-hinted rule as the
     * external path. Only the channel language is known here; the external
     * path also sees the account and recent messages.
     *
     * @return array<string, mixed>|null
     */
    private function transcribeLocal(string $filePath, string $channelLanguage): ?array
    {
        $speech = SpeechLanguageContext::fromSignals(
            ['channel_language' => $channelLanguage],
            null,
            null,
            [],
        );
        if ([] === $speech['expected']) {
            return $this->transcribeWithWhisper($filePath, null);
        }

        return (new TranscriptionLanguageDecider())->transcribe(
            function (?string $hint) use ($filePath): array {
                return $this->transcribeWithWhisper($filePath, $hint) ?? [
                    'text' => '',
                    'language' => 'unknown',
                    'duration' => 0,
                ];
            },
            $speech['expected'],
            $speech['hint'],
        );
    }

    /**
     * @param array<string, mixed>|null $result
     */
    private function rememberDetectedLanguage(Message $message, ?array $result): void
    {
        $language = $result['language'] ?? null;
        if (!is_string($language) || 1 !== preg_match('/^[a-z]{2}$/', $language)) {
            return;
        }
        if ($language !== $message->getLanguage()) {
            $message->setLanguage($language);
        }
    }

    /**
     * Transcribe audio file with Whisper.
     */
    private function transcribeWithWhisper(string $filePath, ?string $languageHint = null): ?array
    {
        try {
            $options = [];

            // Use language hint if available (speeds up transcription)
            if ($languageHint && 2 === strlen($languageHint)) {
                $options['language'] = $languageHint;
            }

            return $this->whisperService->transcribe($filePath, $options);
        } catch (\Exception $e) {
            $this->logger->error("Whisper transcription failed: {$e->getMessage()}", [
                'file' => basename($filePath),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Keep the billed external STT call attached to the incoming turn so the
     * eventual assistant message can expose it in its complete usage details.
     *
     * @param array<string, mixed>|null $result
     */
    private function persistTranscriptionUsage(Message $message, ?array $result): void
    {
        $usage = $result['transcription_usage'] ?? null;
        if (null === $message->getId() || !is_array($usage)) {
            return;
        }

        $message->setMeta('ai_transcription_usage', (string) json_encode($usage));
    }
}
