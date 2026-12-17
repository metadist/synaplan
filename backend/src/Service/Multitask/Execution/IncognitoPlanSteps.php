<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Service\Chat\Loop\ChatRunCalendar;
use App\Service\Chat\Loop\ChatRunCode;
use App\Service\Chat\Loop\ChatRunDocuments;
use App\Service\Chat\Loop\ChatRunFileTools;
use App\Service\Chat\Loop\ChatRunFolderFetch;
use App\Service\Chat\Loop\ChatRunFolders;
use App\Service\Chat\Loop\ChatRunIncognitoTools;
use App\Service\Chat\Loop\ChatRunMail;
use App\Service\Chat\Loop\ChatRunMailSearch;
use App\Service\Chat\Loop\ChatRunMedia;
use App\Service\Chat\Loop\ChatRunNotion;
use App\Service\Chat\Loop\ChatRunPdfs;
use App\Service\Chat\Loop\ConnectedToolCatalog;
use App\Service\Multitask\Execution\Runner\SaveToFolderRunner;
use App\Service\Multitask\Plan\Capability;

/**
 * The plan steps an incognito chat runs: the ones whose work the loop lets
 * an incognito run do ({@see ChatRunIncognitoTools::NAMES}), so one list
 * decides both paths.
 *
 * A step that writes for the person or reads what they stored does not run:
 * mail, calendar, folders, Notion, knowledge, the mailbox, their own HTTP
 * and MCP tools, webhooks, and research over their files. Its card and a
 * reply step that depends on it say why, in the person's language.
 *
 * An allowed step keeps the rest of the promise in its runner: a page is
 * read without a stored snapshot, code runs without the lasting folder, and
 * a document stays as ephemeral as the session.
 */
final class IncognitoPlanSteps
{
    /** Short enough for the step's card, which shows at most 240 characters. */
    private const REFUSED = [
        'de' => 'Dieser Schritt lief nicht: Ein Inkognito-Chat nutzt keine Mail, keinen Kalender, kein Notion, keine Ordner, kein Wissen und keine verbundenen Werkzeuge. Dafür brauchst du einen normalen Chat.',
        'es' => 'Este paso no se ha ejecutado: un chat de incógnito no usa tu correo, calendario, Notion, carpetas, conocimiento ni herramientas conectadas. Para eso, usa un chat normal.',
        'fr' => 'Cette étape n’a pas été exécutée : un chat incognito n’utilise ni votre e-mail, ni votre agenda, ni Notion, ni vos dossiers, ni vos connaissances, ni vos outils connectés. Utilisez un chat normal pour cela.',
        'tr' => 'Bu adım çalıştırılmadı: Gizli sohbet e-postanızı, takviminizi, Notion’u, klasörlerinizi, bilgi tabanınızı ve bağlı araçlarınızı kullanmaz. Bunun için normal bir sohbet kullanın.',
        'en' => 'This step did not run: an incognito chat does not use your mail, calendar, Notion, folders, knowledge or connected tools. Use a normal chat for that.',
    ];

    public static function allows(Capability $capability): bool
    {
        $tool = self::loopTool($capability);

        return null === $tool || \in_array($tool, ChatRunIncognitoTools::NAMES, true);
    }

    /**
     * The failed result of a step an incognito chat does not run, or null
     * when the step may run. The folder step keeps its own sentence.
     */
    public static function refusal(Capability $capability, NodeContext $context): ?NodeResult
    {
        if (empty($context->options['incognito']) || self::allows($capability)) {
            return null;
        }
        $language = $context->classification['language'] ?? null;

        return NodeResult::explainedFailure(Capability::SaveToFolder === $capability ? SaveToFolderRunner::inIncognito($language) : self::sentence($language));
    }

    public static function sentence(mixed $language): string
    {
        return self::REFUSED[\is_string($language) ? $language : 'en'] ?? self::REFUSED['en'];
    }

    /**
     * The loop tool that does the same work, or null for a step that works
     * only on this turn's text and the answers to it.
     */
    private static function loopTool(Capability $capability): ?string
    {
        return match ($capability) {
            Capability::Chat,
            Capability::Summarize,
            Capability::Translate,
            Capability::ComposeReply,
            Capability::Condition,
            Capability::AskUser => null,
            Capability::ExtractText => ChatRunFileTools::READ_DOCUMENT,
            Capability::FileAnalysis => ChatRunFileTools::ANALYZE_IMAGE,
            Capability::WebSearch => WebSearchTool::NAME,
            Capability::UrlFetch => WebFetchTool::NAME,
            Capability::ImageGeneration => ChatRunMedia::IMAGE,
            Capability::VideoGeneration => ChatRunMedia::VIDEO,
            Capability::Text2Sound => ChatRunMedia::SPEECH,
            Capability::DocumentGeneration => ChatRunDocuments::NAME,
            Capability::DocumentExport => ChatRunPdfs::EXPORT,
            Capability::DocumentCombine => ChatRunPdfs::COMBINE,
            Capability::CodeRun => ChatRunCode::NAME,
            // Research reads the person's files as well as the web.
            Capability::RagQuery, Capability::Research => KnowledgeSearchTool::NAME,
            Capability::EmailSearch => ChatRunMailSearch::NAME,
            Capability::EmailMe => ChatRunMail::NAME,
            Capability::CalendarEvent => ChatRunCalendar::NAME,
            Capability::SaveToFolder => ChatRunFolders::NAME,
            Capability::FolderFetch => ChatRunFolderFetch::NAME,
            Capability::SaveToNotion => ChatRunNotion::NAME,
            // The loop reaches the person's HTTP and MCP tools only through
            // this catalog; a webhook posts to an address they configured.
            Capability::McpFetch,
            Capability::McpAction,
            Capability::ToolCall,
            Capability::OutboundWebhook => ConnectedToolCatalog::NAME,
        };
    }
}
