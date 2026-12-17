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
 * a document, a merged PDF and the files of a code run stay as ephemeral as
 * the session.
 *
 * An incognito chat stores no message, so a question step could not wait
 * for its answer: the planner leaves it out ({@see plannable()},
 * {@see withoutQuestions()}), and the question step of an authored Saved
 * Task asks in the reply ({@see Runner\AskUserRunner}).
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

    /**
     * The capabilities a plan may use, $allowed narrowed for an incognito
     * chat. Its answer to a question step would continue the plan stored
     * with the message, and an incognito chat stores no message: the card
     * could not be answered. The planner leaves the question out, and a
     * chat step asks in its reply, which the tab sends back with the next
     * message.
     *
     * @param list<string>|null    $allowed null for every capability
     * @param array<string, mixed> $options the turn's options
     *
     * @return list<string>|null
     */
    public static function plannable(?array $allowed, array $options): ?array
    {
        if (empty($options['incognito'])) {
            return $allowed;
        }

        return array_values(array_diff($allowed ?? Capability::values(), [Capability::AskUser->value]));
    }

    /**
     * An incognito plan without its question steps when no other step reads
     * their answer: the steps that waited on a question run without it. A
     * plan whose steps need the answer keeps the question, and the planner
     * refuses it ({@see plannable()}), so a chat step answers instead.
     *
     * @param array<string, mixed> $payload a decoded plan
     * @param array<string, mixed> $options the turn's options
     *
     * @return array<string, mixed>
     */
    public static function withoutQuestions(array $payload, array $options): array
    {
        $tasks = $payload['tasks'] ?? null;
        if (empty($options['incognito']) || !\is_array($tasks)) {
            return $payload;
        }
        $asks = [];
        $kept = [];
        foreach ($tasks as $task) {
            if (\is_array($task) && Capability::AskUser->value === ($task['capability'] ?? null) && \is_string($task['id'] ?? null)) {
                $asks[] = $task['id'];
            } else {
                $kept[] = $task;
            }
        }
        if ([] === $asks || \in_array($payload['reply_node'] ?? null, $asks, true)) {
            return $payload;
        }
        $rest = json_encode($kept) ?: '';
        foreach ($asks as $id) {
            if (1 === preg_match('/\$'.preg_quote($id, '/').'\b/', $rest)) {
                return $payload;
            }
        }
        foreach ($kept as $i => $task) {
            if (\is_array($task) && \is_array($task['depends_on'] ?? null)) {
                $kept[$i]['depends_on'] = array_values(array_diff($task['depends_on'], $asks));
            }
        }
        $payload['tasks'] = $kept;

        return $payload;
    }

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
