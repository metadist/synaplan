<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\WebFetchTool;
use App\Entity\Message;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Research\UrlContentService;
use Psr\Log\LoggerInterface;

/**
 * A run in a project chat answers from the project's files before the web
 * ({@see ProjectFilesFirst}), as a planned turn does: it searches the web
 * only when the person asked for the web for this message, and without that
 * it opens only a page whose address the person wrote in the message.
 *
 * A search phrase or an address the model writes can hold what the run read
 * in the files. So the rule is applied at the call, in code. What a prompt
 * asks of the model does not hold it. For the same reason a run that worked
 * in a project keeps to the rule until it ends, also when its chat leaves the
 * project meanwhile ({@see ChatRunState::$filesFirst}).
 *
 * Whether the person asked stands on the answer's message, written before
 * the run starts ({@see WEB_ASKED}). The addresses are read from the
 * person's message at every call. Both rows must be this chat's: whatever
 * cannot be read counts as not asked and not named.
 *
 * A call that is held back is a failed step: the model reads what to do
 * instead, the person reads why in their language.
 */
final readonly class ChatRunFilesFirst
{
    /** Meta of the answer's message: "1" when the person asked for the web for the message the run answers. */
    public const WEB_ASKED = 'web_asked';

    public function __construct(
        private MessageRepository $messages,
        private MessageMetaRepository $meta,
        private UrlContentService $pages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What stands in for a web call the run may not make, or null when it may run.
     *
     * A page the person named is opened at the address as the person wrote
     * it: `$args` is changed to that address, so nothing of the model's own
     * spelling of it reaches the server. A call the person approved stays as
     * its card showed it, and runs only when that is the person's address.
     *
     * @param string               $tool     the web tool of the registry that is called: reading a page, or a search
     * @param array<string, mixed> $args
     * @param bool                 $approved whether the person approved this very call
     *
     * @param-out array<string, mixed> $args
     */
    public function heldBack(ChatRunScope $scope, ChatRunState $state, string $tool, array &$args, bool $approved = false): ?ChatToolResult
    {
        if (null === $scope->project && !$state->filesFirst) {
            return null;
        }
        $answer = $this->row($state, $state->replyMessageId, 'OUT');
        $question = null !== $answer ? $this->row($state, $state->incomingMessageId, 'IN') : null;
        if (null !== $question && $this->asked($state)) {
            return null;
        }
        if (WebFetchTool::NAME !== $tool) {
            $this->logger->info('ChatRunFilesFirst: held back, a project chat searches the web only when the person asked', ['run' => $state->runId]);

            return ChatToolResult::failed(ProjectFilesFirst::NO_SEARCH)->shownAs(ChatRunStepText::WebNotAsked->in($state->locale));
        }
        $page = null !== $question ? $this->page($question, $args['url'] ?? null, $approved) : null;
        if (null !== $page) {
            $args['url'] = $page;

            return null;
        }
        // The address stays out of the log: it can hold what the run read.
        $this->logger->info('ChatRunFilesFirst: held back, a project chat opens only pages the person named', ['run' => $state->runId]);

        return ChatToolResult::failed(ProjectFilesFirst::NO_PAGE)->shownAs(ChatRunStepText::PageNotNamed->in($state->locale));
    }

    private function asked(ChatRunState $state): bool
    {
        return null !== $state->replyMessageId
            && '1' === $this->meta->findByMessageAndKey($state->replyMessageId, self::WEB_ASKED)?->getMetaValue();
    }

    /** The question or the answer of the run, when it is a row of the run's own chat. */
    private function row(ChatRunState $state, ?int $messageId, string $direction): ?Message
    {
        if (null === $messageId) {
            return null;
        }
        $message = $this->messages->find($messageId);

        return $message instanceof Message && $message->getChatId() === $state->chatId && $direction === $message->getDirection()
            ? $message
            : null;
    }

    /**
     * The address the call is sent with, or null when the person wrote no
     * such address. What was read out of an approved address is not what is
     * sent, so the whole of it must be the person's, but for slashes at the end.
     */
    private function page(Message $question, mixed $url, bool $approved): ?string
    {
        $written = $this->written($question, $url);
        if (!$approved || null === $written || !\is_string($url)) {
            return $written;
        }

        return rtrim($written, '/') === rtrim($url, '/') ? $url : null;
    }

    /**
     * The address of the person's message that the model means, as the
     * person wrote it, or null when the person wrote no such address.
     *
     * Both sides are read the way an address is read out of a message (a
     * full stop after it, `&amp;` for `&`), and are compared as a planned
     * turn compares them ({@see ProjectFilesFirst::named()}).
     */
    private function written(Message $question, mixed $url): ?string
    {
        if (!\is_string($url)) {
            return null;
        }
        // One page a call: a second address beside it is not the person's page.
        $meant = array_values($this->pages->extractUrls($url));
        if (1 !== \count($meant)) {
            return null;
        }

        return ProjectFilesFirst::named($meant, array_values($this->pages->extractUrls($question->getText())))[0] ?? null;
    }
}
