<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Service\Chat\Erasure\ChatDataEraserInterface;
use App\Service\Chat\Erasure\ChatEraser;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * What the deletion of a chat does with every table of the database. The
 * tables that go with it are named by the erasers
 * ({@see ChatDataEraserInterface::covers()}); the others stand here.
 */
final class ChatTables
{
    /** The table of the chats; {@see ChatEraser} deletes from it last. */
    public const CHATS = 'BCHATS';

    /**
     * Tables that keep something taken from a chat, or that name one: table
     * => why it stays when the chat goes. "Nobody has built it yet" is no reason.
     *
     * @var array<string, string>
     */
    public const KEPT = [
        'BAUDITLOG' => 'who did what and when, for the operator; no text of a chat',
        'BCLOUDDELIVERIES' => 'where a file of the person was put in their cloud; names a task run, no text of a chat',
        'BCLOUDWATCHITEMS' => 'which cloud files a watch has seen; names a task run, no text of a chat',
        'BCOMPUTERUNS' => 'program, time and size of a calculation, for the limits; no text of a chat',
        'BCONTENT_REPORTS' => 'the copy a report was made with is the evidence for the operator',
        'BDOCUMENT_REVISIONS' => 'versions of a file in the library, see BFILES',
        'BFILES' => 'a file belongs to the library of its person, wherever it came from (#1826); it is taken out of the message, and only a session-only file goes',
        'BGUEST_SESSIONS' => 'counts what a visitor without an account may still ask; names the chat, no text',
        'BMODERATION_BLOCKS' => 'that something was blocked, for the operator; no text of a chat',
        'BPROJECTBRIEFS' => 'one note on the whole project; it is written again without the chat right after',
        'BPROJECTFILES' => 'a source of the project; names the chat it came from',
        'BPROJECTITEMLOG' => 'earlier versions of a board item, see BPROJECTITEMS',
        'BPROJECTITEMS' => 'tasks and dates the people see, change and delete on the board',
        'BRAG' => 'the search index of the library, see BFILES',
        'BSAVEDTASKS' => 'names the chat a task writes to; the next run opens a new one',
        'BSAVEDTASK_RUNS' => 'the history of a task, which the person sees and deletes with the task',
        'BTELEGRAMBOT' => 'names the chat a bot writes to; the next message opens a new one',
        'BUSELOG' => 'what an answer cost; the budget and the bill are made of it',
        'BUSERMEMORIES' => 'memories and feedback have their own page, where the person deletes them; only what others noted on answers in the chat goes',
        'BVOICESESSIONS' => 'length and cost of a call; no text of a chat',
        'BWIDGET_EVENTS' => 'live events on their way to an open page, gone after ten minutes',
        'BWIDGET_SUMMARIES' => 'an evaluation of all chats of a widget; it goes with the widget',
        'messenger_messages' => 'jobs on their way in an installation without Redis; a row goes when its job is done',
        'plugin_data' => 'what a plugin keeps for the person; no plugin stores anything of a chat',
    ];

    /**
     * Tables that neither hold anything of a chat nor name one.
     *
     * @var list<string>
     */
    public const UNRELATED = [
        'BAGENTS', 'BAGENTVERSIONS', 'BAI_LITERACY_ACK', 'BAPIKEYS', 'BBILLING_RELOADS', 'BCHANNELNOTICE',
        'BCLOUDPICKUPFILES', 'BCLOUDPICKUPS', 'BCLOUDWATCHES', 'BCLOUDWATCHFEED', 'BCLOUDWATCHTOMBSTONES',
        'BCOMPUTEWORKSPACES', 'BCONFIG', 'BCONNECTIONS', 'BCREDENTIALS', 'BDESKTOPDEVICES', 'BEMAILVERIFICATION',
        'BEXTERNALIDENTITIES', 'BFEDERATIONPARTNER', 'BFILELINKS', 'BGROUPCONFIG', 'BGROUPMEMBERS', 'BGROUPS',
        'BINBOUNDEMAILHANDLER', 'BMCPSERVERS', 'BMODELHEALTH', 'BMODELS', 'BMODEL_PRICE_HISTORY', 'BNOTIONACTIVITY',
        'BNOTIONWATCHES', 'BOAUTHTOKENS', 'BPARTNERCUSTOMERS', 'BPARTNERS', 'BPLATFORMINSTANCES',
        'BPROJECTBOARDOPENS', 'BPROJECTMEMBERFEEDS', 'BPROJECTS', 'BPROMPTMETA', 'BPROMPTS', 'BREVECTORIZE_RUNS',
        'BSAVEDPROMPTS', 'BSESSIONS', 'BSIGNUP_CODES', 'BSIGNUP_CODE_USES', 'BSUBSCRIPTIONS', 'BTOKENS', 'BTOOLS',
        'BURLWATCHES', 'BUSER', 'BUSER_CREDIT_PERIODS', 'BUSER_LEVEL_GRANTS', 'BUSER_TOPUPS', 'BVERIFICATION_TOKENS',
        'BWIDGETS', 'doctrine_migration_versions',
    ];

    /**
     * Tables that still keep text of a deleted chat: table => what is left.
     * This list only gets shorter. A new table is never put here.
     *
     * @var array<string, string>
     */
    public const OPEN = [
        'BAPPROVALS' => 'the preview and the arguments of an action the chat asked for',
        'BDESKTOPJOBS' => 'the task and its result',
        'BMESSAGEDIGESTS' => 'the title of a message; the row is only switched off',
        'BWIDGET_SESSIONS' => 'title, last message and own fields, unless the session is deleted with its chat',
    ];

    /**
     * @return list<string> the tables that hold nothing of a chat once it is deleted
     */
    public static function covered(ContainerInterface $container): array
    {
        /** @var iterable<ChatDataEraserInterface> $erasers */
        $erasers = (new \ReflectionProperty(ChatEraser::class, 'erasers'))->getValue($container->get(ChatEraser::class));
        $covered = [self::CHATS];
        foreach ($erasers as $eraser) {
            array_push($covered, ...$eraser::covers());
        }

        return $covered;
    }
}
