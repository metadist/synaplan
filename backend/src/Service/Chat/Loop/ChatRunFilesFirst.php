<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\WebFetchTool;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Research\UrlContentService;
use Psr\Log\LoggerInterface;

/**
 * A run in a project chat answers from the project's files before the web
 * ({@see ProjectFilesFirst}), as a planned turn does: it searches the web
 * only when the person turned the web on for this message, and without that
 * it opens only a page whose address the person wrote in the message.
 *
 * A search phrase or an address the model writes can hold what the run read
 * in the files. So the rule is applied at the call, in code. What a prompt
 * asks of the model does not hold it. For the same reason a run that worked
 * in a project keeps to the rule until it ends, also when its chat leaves the
 * project meanwhile ({@see ChatRunState::$filesFirst}).
 *
 * Whether the person turned it on stands on the answer's message, written
 * before the run starts ({@see WEB_ASKED}), and with the question. The
 * addresses are read from the question at every call. Both rows must be
 * this chat's: whatever cannot be read counts as not asked and not named.
 *
 * A call that is held back is a failed step: the model reads what to do
 * instead, the person reads why in their language.
 */
final readonly class ChatRunFilesFirst
{
    /** Meta of the answer's message: "1" when the person turned the web on for the message the run answers. */
    public const WEB_ASKED = 'web_asked';

    public function __construct(
        private MessageRepository $messages,
        private MessageMetaRepository $meta,
        private UrlContentService $pages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The arguments a page is asked for with: where the model means a page
     * the person named, its address as the person wrote it, so nothing of the
     * model's own spelling of it reaches the server. Anything else stays as
     * the model wrote it, and {@see heldBack()} says whether it runs.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function asWritten(ChatRunScope $scope, ChatRunState $state, array $args): array
    {
        $question = self::holds($scope, $state) ? $this->question($state) : null;
        if (null === $question || $this->turnedOn($state, $question)) {
            return $args;
        }
        $page = $this->meant($question, $args['url'] ?? null);

        return null === $page ? $args : [...$args, 'url' => $page];
    }

    /**
     * What stands in for a web call the run may not make, or null when it may
     * run. A page is opened only at an address of the person's message to the
     * letter, also when the person approved the call: the card may have shown
     * another one before the chat came into the project.
     *
     * @param string               $tool the web tool of the registry that is called: reading a page, or a search
     * @param array<string, mixed> $args what the call is sent with
     */
    public function heldBack(ChatRunScope $scope, ChatRunState $state, string $tool, array $args): ?ChatToolResult
    {
        if (!self::holds($scope, $state)) {
            return null;
        }
        $question = $this->question($state);
        if (null !== $question && $this->turnedOn($state, $question)) {
            return null;
        }
        if (WebFetchTool::NAME !== $tool) {
            $this->logger->info('ChatRunFilesFirst: held back, a project chat searches the web only when the person turned it on', ['run' => $state->runId]);

            return ChatToolResult::failed(ProjectFilesFirst::NO_SEARCH)->shownAs(ChatRunStepText::WebNotAsked->in($state->locale));
        }
        if (null !== $question && \in_array($args['url'] ?? null, $this->addresses($question->getText()), true)) {
            return null;
        }
        // The address stays out of the log: it can hold what the run read.
        $this->logger->info('ChatRunFilesFirst: held back, a project chat opens only pages the person named', ['run' => $state->runId]);

        return ChatToolResult::failed(ProjectFilesFirst::NO_PAGE)->shownAs(ChatRunStepText::PageNotNamed->in($state->locale));
    }

    /** Whether the chat of the run is in a project, or was while the run worked. */
    private static function holds(ChatRunScope $scope, ChatRunState $state): bool
    {
        return null !== $scope->project || $state->filesFirst;
    }

    /**
     * Whether the person turned the web on for this message: the turn wrote
     * it on the answer, or the question says it, by its stored web choice or
     * by the `/search` in its text. A run that an earlier release started has
     * the question alone.
     */
    private function turnedOn(ChatRunState $state, Message $question): bool
    {
        return '1' === $this->stored($state->replyMessageId, self::WEB_ASKED)
            || ProjectFilesFirst::turnedOn(['web_search' => 'true' === $this->stored($state->incomingMessageId, MessageMeta::KEY_WEB_SEARCH)], messageText: $question->getText());
    }

    private function stored(?int $messageId, string $key): ?string
    {
        return null === $messageId ? null : $this->meta->findByMessageAndKey($messageId, $key)?->getMetaValue();
    }

    /** The person's message the run answers, when it and the answer are rows of the run's own chat. */
    private function question(ChatRunState $state): ?Message
    {
        return null === $this->row($state, $state->replyMessageId, 'OUT') ? null : $this->row($state, $state->incomingMessageId, 'IN');
    }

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
     * The address of the person's message that the model means, as the
     * person wrote it, or null when the person wrote no such address.
     *
     * Both sides are read the way an address is read out of a message (a
     * full stop after it, `&amp;` for `&`), and are compared as a planned
     * turn compares them ({@see ProjectFilesFirst::named()}).
     */
    private function meant(Message $question, mixed $url): ?string
    {
        $meant = \is_string($url) ? $this->addresses($url) : [];

        // One page a call: a second address beside it is not the person's page.
        return 1 === \count($meant) ? ProjectFilesFirst::named($meant, $this->addresses($question->getText()))[0] ?? null : null;
    }

    /** @return list<string> */
    private function addresses(string $text): array
    {
        return array_values($this->pages->extractUrls($text));
    }
}
