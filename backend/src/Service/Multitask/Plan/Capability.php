<?php

declare(strict_types=1);

namespace App\Service\Multitask\Plan;

/**
 * The v1 task-plan capability vocabulary (see planning doc §3.2).
 *
 * DESIGN RULE: every capability maps to code that ALREADY runs in production —
 * v1 adds no new model integrations or generation services. A capability is a
 * thin adapter over an existing handler/service. This keeps the blast radius
 * small and protects every existing tool.
 *
 * The capability is what the planner DECIDES. The model that runs it is resolved
 * later by the existing capability → PromptMeta.aiModel → DEFAULTMODEL chain
 * (the migration principle: the planner never picks models).
 */
enum Capability: string
{
    /** Tika/Whisper text extraction from attached files (runs in MessagePreProcessor). */
    case ExtractText = 'extract_text';

    /** Plain chat answer (ChatHandler). Carries an optional topic/prompt id for custom user topics. */
    case Chat = 'chat';

    /** Summarization (ChatHandler with summary prompt). */
    case Summarize = 'summarize';

    /** Translation (ChatHandler). */
    case Translate = 'translate';

    /** Retrieval-augmented answer (ChatHandler + VectorSearchService). */
    case RagQuery = 'rag_query';

    /** Web search (BraveSearchService + SearchQueryGenerator). */
    case WebSearch = 'web_search';

    /** Fetch + read the content of specific URL(s) named in the request (UrlContentService). */
    case UrlFetch = 'url_fetch';

    /** Pull data from one of the user's connected external MCP servers (McpClient, read-only v1). */
    case McpFetch = 'mcp_fetch';

    /** Perform a WRITE action (create/update) on a connected external MCP server that opted in to writes (McpClient). */
    case McpAction = 'mcp_action';

    /** Live read-only IMAP search over the user's connected mailboxes (InboundEmailHandler accounts). */
    case EmailSearch = 'email_search';

    /** Vision / OCR / document Q&A (FileAnalysisHandler). */
    case FileAnalysis = 'file_analysis';

    /** Image generation / edit (MediaGenerationHandler). */
    case ImageGeneration = 'image_generation';

    /** Video generation (MediaGenerationHandler). */
    case VideoGeneration = 'video_generation';

    /** Text-to-speech (AiFacade::synthesize). */
    case Text2Sound = 'text2sound';

    /** Office document generation (ChatHandler officemaker + DocumentGeneratorService). */
    case DocumentGeneration = 'document_generation';

    /**
     * Convert an office file that already exists in the conversation to PDF with
     * the office engine (DocumentExportService, no model) — the same conversion
     * as the file chip's "Download as PDF", so the original layout survives
     * instead of being re-authored from a text extract (#1691).
     */
    case DocumentExport = 'document_export';

    /**
     * Merge two or more office/PDF files that already exist in the conversation
     * into one PDF (DocumentCombineService, no model) — the same merge as the
     * file chip's Combine action (#1694).
     */
    case DocumentCombine = 'document_combine';

    /** Calendar event / meeting invite as a downloadable .ics file (CalendarEventService, no model). */
    case CalendarEvent = 'calendar_event';

    /** Mail the assembled results to the account owner as one multi-MIME email (InternalEmailService, no model). */
    case EmailMe = 'email_me';

    /** Put generated files into a connected WebDAV/Nextcloud folder (FileSendService / WebDavDestinationProvider). */
    case SaveToFolder = 'save_to_folder';

    /** Put a step's text and files on a new Notion page (NotionGateway / NotionFileUpload). */
    case SaveToNotion = 'save_to_notion';

    /** Final assembly of text + N file attachments into one OUT message (ResultAssembler, no model). */
    case ComposeReply = 'compose_reply';

    /**
     * Call a registered tool (custom HTTP or MCP) from an authored Saved Task.
     * Hidden from the planner catalog ({@see SkillDescriptor::$available}).
     */
    case ToolCall = 'tool_call';

    /**
     * HMAC-signed HTTPS POST of a step result to an external URL.
     * Hidden from the planner catalog.
     */
    case OutboundWebhook = 'outbound_webhook';

    /**
     * Gate: on false the run stops and dependents are skipped (not failed).
     * Hidden from the planner catalog.
     */
    case Condition = 'condition';

    /**
     * Run a short Python or Node script on attached files (secure compute).
     * Planner-visible only when {@see \App\Service\Compute\ComputeConfig::isEnabled()}.
     */
    case CodeRun = 'code_run';

    /**
     * Pause the run and ask the person a question. The answer is the node's text
     * for later steps. Hidden from installs that have not turned the step on —
     * the runner is always available to an authored plan.
     */
    case AskUser = 'ask_user';

    /**
     * Read files from a connected folder into this run.
     */
    case FolderFetch = 'folder_fetch';

    /**
     * Start a quick or standard research and wait for its report.
     * The planner only sees it when MULTITASK.RESEARCH_ENABLED is on.
     */
    case Research = 'research';

    /**
     * Capabilities that exist only for the Steps editor (flag-gated at validate).
     *
     * @return list<string>
     */
    public static function builderOnlyValues(): array
    {
        return [
            self::ToolCall->value,
            self::OutboundWebhook->value,
            self::Condition->value,
        ];
    }

    /**
     * @return list<string> all capability string values
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }

    /**
     * The UI card kind for this capability (drives the frontend task-card body).
     * `compose_reply` returns 'hidden' — it is the assembler, not a visible card.
     */
    public function uiKind(): string
    {
        return match ($this) {
            self::ExtractText => 'extract',
            self::Chat, self::Summarize, self::Translate, self::RagQuery, self::FileAnalysis => 'text',
            self::WebSearch, self::UrlFetch, self::McpFetch, self::McpAction, self::EmailSearch => 'search',
            self::ImageGeneration => 'image',
            self::VideoGeneration => 'video',
            self::Text2Sound => 'audio',
            self::DocumentGeneration, self::DocumentExport, self::DocumentCombine => 'document',
            self::CalendarEvent => 'document',
            self::EmailMe => 'email',
            self::SaveToFolder, self::SaveToNotion => 'folder',
            self::ComposeReply => 'hidden',
            self::ToolCall => 'search',
            self::OutboundWebhook => 'email',
            self::Condition => 'text',
            self::CodeRun => 'compute',
            self::AskUser => 'text',
            self::FolderFetch => 'search',
            self::Research => 'text',
        };
    }

    /**
     * Whether the step calls a tool of a connected system. That tool names its
     * arguments, so they stay in the step's inputs: among the step's settings,
     * one called `tool` would replace the tool.
     */
    public function callsConnectedTool(): bool
    {
        return in_array($this, [self::ToolCall, self::McpAction, self::McpFetch], true);
    }

    /**
     * Legacy message-router handler name (`app.message.handler`), or null when
     * a TaskRunner executes this capability and the message router must not
     * answer it.
     *
     * Null is an explicit arm, not a default: a new case that is left out of
     * this match fails at runtime instead of becoming a chat turn (#1915).
     */
    public function messageHandlerName(): ?string
    {
        return match ($this) {
            // ChatHandler, including officemaker (document_generation is topic-based inside that handler).
            self::Chat, self::Summarize, self::Translate, self::RagQuery, self::DocumentGeneration => 'chat',
            self::FileAnalysis => 'file_analysis',
            // MediaGenerationHandler is registered under the legacy name image_generation
            // and also covers video and speech aliases.
            self::ImageGeneration, self::VideoGeneration, self::Text2Sound => 'image_generation',
            // Planner-only. Mapping these to chat is the defect this match exists to stop:
            // the router would answer with a turn that only claims the work was done.
            self::ExtractText,
            self::WebSearch,
            self::UrlFetch,
            self::McpFetch,
            self::McpAction,
            self::EmailSearch,
            self::DocumentExport,
            self::DocumentCombine,
            self::CalendarEvent,
            self::EmailMe,
            self::SaveToFolder,
            self::SaveToNotion,
            self::ComposeReply,
            self::ToolCall,
            self::OutboundWebhook,
            self::Condition,
            self::CodeRun,
            self::AskUser,
            self::FolderFetch,
            self::Research => null,
        };
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom($value);
    }
}
