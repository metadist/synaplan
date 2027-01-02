<?php

declare(strict_types=1);

namespace App\Tests\Architecture\Support;

use App\Service\Chat\Erasure\ChatApiSessionEraser;
use App\Service\Chat\Erasure\ChatDataEraserInterface;
use App\Service\Chat\Erasure\ChatDigestEraser;
use App\Service\Chat\Erasure\ChatFileEraser;
use App\Service\Chat\Erasure\ChatShareEraser;
use App\Service\Chat\Erasure\ChatSummaryEraser;
use App\Tests\Integration\Service\Chat\Erasure\ChatTables;

/**
 * What the deletion of a chat does with everything that is put down outside
 * the database: in Redis or the cache, in a file, in a collection of Qdrant.
 * {@see ChatTables} does the same for the tables.
 *
 * Every class that {@see StoreFinder} finds stands on exactly one list, by its
 * path below `src/`. The lists do not see
 * - a new key or folder in a class that already stands here,
 * - who stores through a class that stands here,
 * - the names of locks: they can name a chat or a message, for minutes,
 * - what is sent to an open page: Centrifugo repeats it for up to ten minutes
 *   (`_docker/centrifugo/config.json`),
 * - the log of the server,
 * - the queue `failed`: a job that failed keeps its text there until an
 *   operator empties it.
 */
final class ChatStores
{
    /**
     * Goes with the chat: class => the eraser that sees to it.
     *
     * @var array<string, class-string<ChatDataEraserInterface>>
     */
    public const GOES = [
        // A reply that was read aloud and carries the mark for it
        // (MessageMeta::KEY_SPOKEN_BY). Audio that somebody ordered comes from
        // the same classes and is a file of the library.
        'AI/Provider/Google/GoogleSpeech' => ChatFileEraser::class,
        'AI/Provider/MistralProvider' => ChatFileEraser::class,
        'AI/Provider/OpenAI/OpenAISpeech' => ChatFileEraser::class,
        'AI/Provider/PiperProvider' => ChatFileEraser::class,
        'AI/Provider/TestProvider' => ChatFileEraser::class,
        'AI/Provider/XaiProvider' => ChatFileEraser::class,
        'AI/Service/AiFacade' => ChatFileEraser::class,
        // The preview picture of a chat that was shared.
        'Service/File/OgImageService' => ChatShareEraser::class,
        'Service/Message/ConversationSummaryService' => ChatSummaryEraser::class,
        'Service/MessagesGateway/ApiSessionStates' => ChatApiSessionEraser::class,
    ];

    /**
     * Holds something taken from a chat, or may do so, and does not go with
     * it: why => classes. "It expires" is a reason up to one hour.
     *
     * @var array<string, list<string>>
     */
    public const KEPT = [
        'a file of the library: it belongs to its person, wherever it came from (#1826), and only a session-only file goes with the chat' => [
            'MessageHandler/AdvanceMediaJobCommandHandler',
            'Service/Compute/ComputeArtefactStore',
            'Service/Document/DocumentCopyStore',
            'Service/Document/DocumentOfficeMergeService',
            'Service/Document/InFile/OfficePackage',
            'Service/Document/InFile/OfficeText',
            'Service/Document/Persist/DocumentRevisionService',
            'Service/Document/Render/DocxRenderer',
            'Service/Document/Render/PptxRendererAdapter',
            'Service/Document/Render/XlsxRenderer',
            'Service/File/DocumentGeneratorService',
            'Service/File/FileStorageService',
            'Service/File/GeneratedDocumentStore',
            'Service/File/GeneratedFileWriter',
            'Service/File/Office/DocumentCombineService',
            'Service/File/Office/FormulaProcess',
            'Service/File/Presentation/PptxRenderer',
            'Service/Media/ContentCredentialsMark',
            'Service/Media/SyncMediaJobGenerator',
            'Service/Office/Wopi/WopiFileUpdate',
            'Service/WhatsApp/WhatsAppService',
        ],
        'made from a file of the library and deleted with it (FileStorageService::deleteFile())' => [
            'Service/File/Index/IndexSpool',
            'Service/File/Office/DocumentExportService',
            'Service/File/Office/DocumentThumbnailGenerator',
            'Service/File/Office/EditedFileMarks',
            'Service/File/ThumbnailService',
        ],
        'a working file, deleted when the work is done; one can stay in the temporary folder when the work breaks off' => [
            'AI/Messages/Tools/AnalyzeImageTool',
            'AI/Provider/MetaProvider',
            'AI/Provider/OpenAI/OpenAIImageGeneration',
            'Controller/AudioTranscriptionController',
            'Controller/FileController',
            'Plug/Extraction/ExtractionProbeService',
            'Service/Destination/WorkspaceFolderPushService',
            'Service/File/FileProcessor',
            'Service/File/HeicConverter',
            'Service/File/Mail/MailFileReader',
            'Service/File/Office/DocxMarkdown',
            'Service/File/Office/OfficeConverterClient',
            'Service/File/PdfRasterizer',
            'Service/File/TikaClient',
            'Service/File/WebpPicture',
            'Service/Mcp/Notion/NotionPageIndexer',
            'Service/Research/Export/ResearchReplyExporter',
            'Service/Research/Run/Source/GuardedDocumentDownload',
            'Service/Stt/WhisperService',
            'Service/Telegram/TelegramVoiceConverter',
            'Service/Widget/WidgetExportService',
            'plugins/synascriber/backend/Service/TranscriptWriter',
        ],
        'expires within the hour: an answer that is being written, for a page that is opened again, for 30 minutes' => [
            'Service/Chat/Run/ChatRunBuffer',
            'Service/Chat/Run/StreamRedis',
        ],
        'expires within the hour: the messages of an album until all of them have come in, for ten minutes' => [
            'Service/Telegram/TelegramAlbumBuffer',
        ],
        'expires within the hour: which message was received, asked about or cancelled, by its number, without its text' => [
            'Service/Media/MediaCancellationStore',
            'Service/Telegram/TelegramWebhookAcceptor',
            'Service/WhatsApp/Turn/WhatsAppIntake',
        ],
        'expires within the hour: tokens, costs and model of a turn or a run, by its number, without text' => [
            'Service/Usage/TurnUsageLedger',
        ],
        'what a media job cost, by its number, without text, for two hours, so that nobody pays twice' => [
            'Service/Media/MediaJobBillingReceipt',
        ],
        'which tools an API session has and that it was told about its budget, under a hash of the session, for two hours; no text' => [
            'AI/Messages/MessagesGateway',
            'AI/Messages/Tools/GatewayToolCatalog',
        ],
        'the number of the answer a person is asked about, for 15 minutes, and that an update was handled, for two days; no text' => [
            'Service/Telegram/TelegramState',
        ],
        'expires within the hour: what an MCP client and this server have open between them' => [
            'Mcp/McpServerFactory',
        ],
        'the vectors of a text, without the text, under a hash of it, for seven days' => [
            'AI/Service/AiEmbeddingExecutor',
        ],
        'what the first question of an API session found in the library and in the memories, for two hours; both stay anyway' => [
            'AI/Messages/MessagesContextInjector',
        ],
        'the last errors, for the operator: a provider can quote a piece of the request in one, and later ones take its place' => [
            'AI/Health/ModelHealthRecorder',
            'Observability/EventRingStore',
        ],
        'a picture a chat made is kept (DeletedMessageFiles::pathsOutsideTheLibrary()); this one stood in the message itself' => [
            'Service/File/DataUrlFixer',
        ],
        'pictures and videos ordered on their own, not in a chat; the files are in the library' => [
            'Service/Media/MediaGenerationService',
        ],
        'speech that a program with an API key had written down; it belongs to no chat' => [
            'Service/Stt/SttAudioAssembler',
            'Service/Stt/SttSessionStore',
        ],
        'the note of a meeting, from another program; it belongs to no chat' => [
            'Service/Opendesk/MeetingNoteStore',
        ],
        'the forms of the plugin, with their documents and pictures; its page deletes them' => [
            'plugins/synaform/backend/Controller/SynaformController',
        ],
        'stores what it is given; who gives it stands on these lists, on the lists of the tables, or names a collection below' => [
            'Service/File/FileBefore',
            'Service/File/FileHelper',
            'Service/Infrastructure/RedisService',
            'Service/VectorSearch/LegacyPointIdMigrator',
            'Service/VectorSearch/QdrantClientDirect',
            'Service/VectorSearch/QdrantCollectionSetup',
        ],
    ];

    /**
     * Not settled yet: class => what it holds. The list only shrinks, so a new
     * class has no place here.
     *
     * @var array<string, string>
     */
    public const OPEN = [
        'Service/Media/MediaJobStore' => 'the prompt of a picture, video or audio that is being made, for six hours, and for one hour after it is done',
        'Service/Media/OutboundChannelMedia' => 'a file on its way to a channel',
        'Service/Message/Handler/Media/MediaUploadStore' => 'an input picture on its way to a provider; the pictures and videos of an answer are files of the library',
        'Service/Research/Run/RedisResearchRunKeys' => 'the state, the sources and the events of a research',
        'Service/Run/RedisRunKeys' => 'the state of a run goes with its chat; the one of another chat can name this chat by its title, for three days',
    ];

    /** How many classes OPEN may hold. Lower it when the list shrinks; never raise it. */
    public const OPEN_CEILING = 5;

    /**
     * Holds nothing of a chat and names none: counters, locks, keys, the state
     * of a service, settings, files of the program. The question for each: can
     * something a person or the AI wrote in a chat get here? A wrong entry
     * hides it, and no other test finds it. In doubt it belongs to KEPT.
     *
     * @var list<string>
     */
    public const UNRELATED = [
        'AI/Catalog/Scaffold/ProviderScaffolder',
        'AI/Credential/ChatReadinessService',
        'AI/Credential/ProviderDefaultsService',
        'AI/Health/ModelHealthAlerter',
        'AI/Health/ModelHealthEvaluator',
        'AI/Health/ModelUnavailabilityWindow',
        'AI/Library/SourceListingCache',
        'AI/Service/OllamaModelInventory',
        'Bundle/BundleRateLimiter',
        'Command/ProjectBoardEvalCommand',
        'Command/ProjectFilesEvalCommand',
        'Command/RagRerankEvalCommand',
        'Command/ResearchSpikeCommand',
        'Controller/DesktopController',
        'Controller/HealthController',
        'Controller/StripeWebhookController',
        'Controller/SubscriptionController',
        'Controller/WidgetController',
        'Observability/RequestTimelineStore',
        'Security/LegacyApiKeyUsageSubscriber',
        'Service/Admin/SystemConfig/EnvSettings',
        'Service/Admin/SystemConfig/SystemConfigWriter',
        'Service/Api/IssuedToolCalls',
        'Service/Auth/AppleIdentityTokenVerifier',
        'Service/Auth/CodeSignup',
        'Service/Auth/JwtValidator',
        'Service/Auth/LoginThrottle',
        'Service/Auth/NativeAuthHandoffService',
        'Service/Auth/OidcLoginState',
        'Service/Auth/SignupAnomalyAlert',
        'Service/Chat/Run/PumpHeartbeat',
        'Service/CloudWatch/ReadingSlots',
        'Service/CodingClient/CodingLogin',
        'Service/CodingClient/CodingLoginHolder',
        'Service/Compute/ComputeConfig',
        'Service/Compute/ComputeFeatureStatusBuilder',
        'Service/Config/FeatureStatusReporter',
        'Service/Config/Readiness/ServiceReadinessReporter',
        'Service/Config/Readiness/ServiceStateTracker',
        'Service/Desktop/PairingCodeService',
        'Service/Egress/EgressMetrics',
        'Service/Egress/RedisEgressCache',
        'Service/Federation/FederationLinkService',
        'Service/File/CloudFileStatus',
        'Service/File/CloudFileStatusCache',
        'Service/FreeApi/FreeApiStatusReader',
        'Service/Guard/GuardCatImage',
        'Service/Guard/InjectionStrikes',
        'Service/Iam/ResourceKind/WidgetKind',
        'Service/Infrastructure/CircuitBreaker',
        'Service/MarketingNews/MarketingNewsFeedService',
        'Service/Mcp/McpOAuthConsentService',
        'Service/Mcp/McpOAuthTokenProvider',
        'Service/Mcp/McpToolRegistry',
        'Service/Mcp/Notion/NotionAccountReader',
        'Service/Message/ChatErrorNotifier',
        'Service/ModelConfigService',
        'Service/OAuth/OAuthConsentService',
        'Service/OAuth/Server/AuthorizationRequestStore',
        'Service/Observability/CapacityService',
        'Service/Office/Assistant/EditorAssistantSession',
        'Service/Office/NewOfficeDocument',
        'Service/Office/Wopi/WopiDiscovery',
        'Service/Office/Wopi/WopiLockStore',
        'Service/PlatformLink/CloudDeliveryService',
        'Service/PlatformLink/NotifyKeyStore',
        'Service/PlatformLink/PickupService',
        'Service/PlatformLink/PlatformLinkRateLimiter',
        'Service/Plugin/PluginManager',
        'Service/Research/Eval/AnswerFile',
        'Service/Research/Eval/CitationReport',
        'Service/Research/Eval/EvalReportWriter',
        'Service/Research/Eval/FrozenStore',
        'Service/Research/Eval/SyntheticDocumentGenerator',
        'Service/Scheduler/ScheduledJobStatusStore',
        'Service/SelfAware/CachedPlatformCapabilityInventory',
        'Service/SmartSearch/Index/BackfillTracker',
        'Service/SmartSearch/Index/CatalogSync',
        'Service/Tool/Execution/ToolMetrics',
        'Service/Update/UpdateManifestClient',
        'Service/Voice/VoiceLiveConcurrency',
        'Service/Voice/VoiceLiveSessionService',
        'Service/Voice/VoiceLiveTicketService',
        'Service/Widget/WidgetAgentRuntime',
    ];

    /**
     * The collections of Qdrant: name => the eraser it goes with, or why it stays.
     *
     * @var array<string, string>
     */
    public const COLLECTIONS = [
        'user_message_digests' => ChatDigestEraser::class,
        'user_memories' => 'memories have their own page, where the person deletes them; what others noted on answers in the chat goes (ChatFeedbackEraser)',
        'user_documents' => 'the search index of the library; the vectors of a session-only file go with it',
        'routing_anchors' => 'example sentences of the topics; nothing of a chat',
    ];

    /**
     * @return list<string> every class on the lists, as often as it stands there
     */
    public static function listed(): array
    {
        return [...array_keys(self::GOES), ...array_merge(...array_values(self::KEPT)), ...array_keys(self::OPEN), ...self::UNRELATED];
    }
}
