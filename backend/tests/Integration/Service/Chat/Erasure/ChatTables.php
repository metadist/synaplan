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
        'BAUDITLOG' => 'who did what and when, for the operator; of what a chat asked for it names a cloud folder at most',
        'BCLOUDDELIVERIES' => 'where a file of the person was put in their cloud, where it still lies; names a task run',
        'BCLOUDPICKUPS' => 'what was read from a cloud of the person, with the folder and the file pattern a chat asked for; the hourly limit is counted from it',
        'BCLOUDWATCHITEMS' => 'which cloud files a watch has seen; names a task run, no text of a chat',
        'BCOMPUTERUNS' => 'program, time and size of a calculation, for the limits; no text of a chat',
        'BCOMPUTEWORKSPACES' => 'names the folder of the person that every chat works in; it belongs to none of them, has a page where the person sees and deletes it, and expires when it is not used',
        'BCONTENT_REPORTS' => 'the copy a report was made with is the evidence for the operator',
        'BDOCUMENT_REVISIONS' => 'versions of a file in the library, see BFILES',
        'BFILES' => 'a file belongs to the library of its person, wherever it came from (#1826); it is taken out of the message, and only a session-only file goes',
        'BGUEST_SESSIONS' => 'counts what a visitor without an account may still ask; names the chat, no text',
        'BMODELHEALTH' => 'the last error of a model, for the operator; a provider can quote a piece of the request in it, and a later check writes over it',
        'BMODERATION_BLOCKS' => 'that something was blocked, for the operator; no text of a chat',
        'BNOTIONACTIVITY' => 'title and address of the Notion pages a chat wrote or changed, the list of what was done there in the name of the person; the pages stay too',
        'BPROJECTBRIEFS' => 'one note on the whole project; it is written again without the chat right after',
        'BPROJECTFILES' => 'a source of the project; names the chat it came from',
        'BPROJECTITEMLOG' => 'earlier versions of a board item, see BPROJECTITEMS',
        'BPROJECTITEMS' => 'tasks and dates the people see, change and delete on the board',
        'BPROJECTS' => 'the status on top of a project is written from its board, see BPROJECTITEMS',
        'BPROMPTS' => 'the topic "Schedule this" makes holds the text of the message; it belongs to the task and goes with it, unless the person edited it or something else uses it',
        'BRAG' => 'the search index of the library, see BFILES',
        'BSAVEDTASKS' => 'a task made in a chat keeps its steps with the text they were given, until the person deletes the task; it also names the chat it writes to, and the next run opens a new one',
        'BSAVEDTASK_RUNS' => 'the history of a task, which the person sees and deletes with the task',
        'BTELEGRAMBOT' => 'names the chat a bot writes to; the next message opens a new one',
        'BURLWATCHES' => 'the last state of a web page that a chat or a task was asked to compare; the person sees and deletes it next to the tasks',
        'BUSELOG' => 'what an answer cost; the budget and the bill are made of it',
        'BUSERMEMORIES' => 'memories and feedback have their own page, where the person deletes them; only what others noted on answers in the chat goes',
        'BVOICESESSIONS' => 'length and cost of a call; no text of a chat',
        'BWIDGET_EVENTS' => 'live events on their way to an open page, gone after ten minutes',
        'BWIDGET_SUMMARIES' => 'an evaluation of all chats of a widget; it goes with the widget',
        'messenger_messages' => 'jobs on their way in an installation without Redis; a row goes when its job is done',
        'plugin_data' => 'what a plugin keeps for the person; no plugin stores anything of a chat',
    ];

    /**
     * Tables that neither hold anything of a chat nor name one. The question
     * for each: can a button, a tool or a step of an answer put text here? A
     * wrong entry hides that text, and no other test finds it.
     *
     * @var list<string>
     */
    public const UNRELATED = [
        'BAGENTS', 'BAGENTVERSIONS', 'BAI_LITERACY_ACK', 'BAPIKEYS', 'BBILLING_RELOADS', 'BCHANNELNOTICE',
        'BCLOUDPICKUPFILES', 'BCLOUDWATCHES', 'BCLOUDWATCHFEED', 'BCLOUDWATCHTOMBSTONES',
        'BCONFIG', 'BCONNECTIONS', 'BCREDENTIALS', 'BDESKTOPDEVICES', 'BEMAILVERIFICATION',
        'BEXTERNALIDENTITIES', 'BFEDERATIONPARTNER', 'BFILELINKS', 'BGROUPCONFIG', 'BGROUPMEMBERS', 'BGROUPS',
        'BINBOUNDEMAILHANDLER', 'BMCPSERVERS', 'BMODELS', 'BMODEL_PRICE_HISTORY',
        'BNOTIONWATCHES', 'BOAUTHTOKENS', 'BPARTNERCUSTOMERS', 'BPARTNERS', 'BPLATFORMINSTANCES',
        'BPROJECTBOARDOPENS', 'BPROJECTMEMBERFEEDS', 'BPROMPTMETA', 'BREVECTORIZE_RUNS',
        'BSAVEDPROMPTS', 'BSESSIONS', 'BSIGNUP_CODES', 'BSIGNUP_CODE_USES', 'BSUBSCRIPTIONS', 'BTOKENS', 'BTOOLS',
        'BUSER', 'BUSER_CREDIT_PERIODS', 'BUSER_LEVEL_GRANTS', 'BUSER_TOPUPS', 'BVERIFICATION_TOKENS',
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
