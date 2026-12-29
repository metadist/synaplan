<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Repository\FileRepository;
use App\Service\Media\MediaJob;
use App\Service\Message\StoredAdminDiagnostics;
use App\Service\Tool\Execution\ToolLimits;
use Psr\Clock\ClockInterface;

/**
 * Reads how the media a run started stands, and answers `wait_for_media`:
 * the files once they are done, or a wait. A file counts as done only once
 * it is in the run's chat, so the file_id it gives works in every tool.
 * However many a run started, each one is handed over: a long list comes in
 * parts, and the next call gives the next part.
 */
final readonly class ChatRunMediaWait
{
    public const NOTHING = 'No picture, film or speech of this run is being made, so there is nothing to wait for.';
    public const UNKNOWN = 'Unknown media name. Use the names the media tools gave you, such as m1.';
    public const GONE = 'It is no longer known; it was not made.';
    public const STOPPED = 'It was stopped. Make it again only if the person still wants it.';
    public const NOT_DELIVERED = 'It was made but could not be added to this chat.';
    /** A failed start with the same input fails again: only a passing cause is worth another try. */
    public const RETRY = 'Start one again only when its line says so or its error may pass (busy, timed out, rate limit). With the same input any other error comes back the same: do not retry it, say what failed.';
    public const ALL_TOLD = 'Every picture, film and speech of this run has ended and was handed to you. To get one again, pass its name in media_ids.';
    public const MORE = '%d more are not listed here: call wait_for_media again for them before you answer.';

    /** How long a finished job may take to put its file into the chat before the run stops waiting for it. */
    public const DELIVERY_SECONDS = 120;

    /** What one answer lists, so that no line is cut off; the rest comes with the next call. */
    private const REPORT_CHARS = ToolLimits::RESULT_CHARS - 1_000;

    private const PREFIX = '/api/v1/files/uploads/';
    private const KIND_WORDS = [MediaJob::TYPE_IMAGE => 'picture', MediaJob::TYPE_VIDEO => 'film', MediaJob::TYPE_AUDIO => 'speech'];

    public function __construct(
        private ChatRunMediaRoom $room,
        private FileRepository $files,
        private ChatFileRepository $chatFiles,
        private ClockInterface $clock,
        private ChatRunReplyFiles $reply,
    ) {
    }

    /** @param array<string, mixed> $args */
    public function run(ChatRunScope $scope, ChatRunState $state, array $args): ChatToolResult
    {
        if ([] === $state->media) {
            return ChatToolResult::failed(self::NOTHING);
        }
        $wanted = $this->wanted($state, $args);
        if (null === $wanted) {
            return ChatToolResult::failed(self::UNKNOWN);
        }
        if ([] === $wanted) {
            return ChatToolResult::text(self::ALL_TOLD);
        }
        $this->refresh($scope, $state);
        foreach ($wanted as $index) {
            if (!ChatRunMediaBook::ended($state->media[$index])) {
                return ChatToolResult::waitsForMedia();
            }
        }

        return ChatToolResult::text($this->report($state, $wanted));
    }

    /**
     * Whether the call a run waits on can go on now: every media it waits
     * for has ended, or the account has room for the job it wants to start.
     * Any other call never waits here.
     */
    public function ready(ChatRunScope $scope, ChatRunState $state): bool
    {
        $call = $state->pending[0] ?? null;
        if (null === $call) {
            return true;
        }
        if (ChatRunMedia::WAIT !== $call['name']) {
            $kind = ChatRunMedia::kind($call['name']);

            return null === $kind || $this->room->free($scope->user, $kind);
        }
        $wanted = $this->wanted($state, $call['args']) ?? [];
        $this->refresh($scope, $state);
        foreach ($wanted as $index) {
            if (!ChatRunMediaBook::ended($state->media[$index])) {
                return false;
            }
        }

        return true;
    }

    /** Stops every job of the run that has not ended; their entries end as stopped. */
    public function cancelOpen(ChatRunState $state): void
    {
        foreach (ChatRunMediaBook::open($state) as $index) {
            $this->room->cancel($state->userId, $state->media[$index]['job']);
            $state->media[$index]['error'] = self::STOPPED;
        }
    }

    /**
     * The entries a call waits for: the names it gives, or every open one
     * and every one the model was not told about yet.
     *
     * @param array<string, mixed> $args
     *
     * @return list<int>|null null when a name is unknown
     */
    private function wanted(ChatRunState $state, array $args): ?array
    {
        $names = \is_array($args['media_ids'] ?? null) ? $args['media_ids'] : [];
        if ([] === $names) {
            return array_values(array_unique([...ChatRunMediaBook::open($state), ...ChatRunMediaBook::untold($state)]));
        }
        $out = [];
        foreach ($names as $name) {
            $index = ChatRunMediaBook::index($state, $name);
            if (null === $index) {
                return null;
            }
            $out[] = $index;
        }

        return array_values(array_unique($out));
    }

    /** Ends the entries whose job ended: with the file in this chat, or with the reason. */
    private function refresh(ChatRunScope $scope, ChatRunState $state): void
    {
        foreach (ChatRunMediaBook::open($state) as $index) {
            $entry = $state->media[$index];
            $job = $this->room->job($state->userId, $entry['job']);
            if (null === $job) {
                $state->media[$index]['error'] = self::GONE;
                continue;
            }
            if (!$job->isTerminal()) {
                continue;
            }
            if (MediaJob::STATUS_COMPLETED !== $job->getStatus()) {
                $state->media[$index]['error'] = MediaJob::STATUS_CANCELLED === $job->getStatus()
                    ? self::STOPPED
                    : ChatRunMediaBook::error(StoredAdminDiagnostics::userText((string) $job->getError()));
                continue;
            }
            $file = $this->file($scope, $state, $job);
            if (null !== $file) {
                $state->media[$index]['file'] = (int) $file->getId();
            } elseif ($this->clock->now()->getTimestamp() - ($job->getFinishedAt() ?? $job->getUpdated()) > self::DELIVERY_SECONDS) {
                // The job's delivery puts the file into the chat right after it ends. One that never arrives must not hold the run.
                $state->media[$index]['error'] = self::NOT_DELIVERED;
            }
        }
    }

    private function file(ChatRunScope $scope, ChatRunState $state, MediaJob $job): ?File
    {
        $result = $job->getResult();
        $url = \is_array($result['file'] ?? null) && \is_string($result['file']['url'] ?? null) ? $result['file']['url'] : '';
        if (!str_starts_with($url, self::PREFIX)) {
            return null;
        }
        $file = $this->files->findOneBy(['userId' => $job->getUserId(), 'filePath' => substr($url, \strlen(self::PREFIX))]);
        if (!$file instanceof File) {
            return null;
        }
        if ($scope->isIncognito()) {
            // The job is this run's own ({@see ChatRunMediaBook}): its ephemeral file joins the session.
            if (!$file->isEphemeral() || $file->getUserId() !== $state->userId) {
                return null;
            }
            $this->reply->attach($state, $file);

            return $file;
        }

        return $scope->file($this->chatFiles, (int) $file->getId());
    }

    /** @param list<int> $indexes */
    private function report(ChatRunState $state, array $indexes): string
    {
        $done = [];
        $failed = [];
        $room = self::REPORT_CHARS;
        $listed = 0;
        foreach ($indexes as $index) {
            $entry = $state->media[$index];
            $what = sprintf('%s %s "%s"', ChatRunMediaBook::name($index), self::KIND_WORDS[$entry['kind']] ?? 'media', $entry['label']);
            $line = isset($entry['file']) ? sprintf('- %s · file_id %d', $what, $entry['file']) : sprintf('- %s: %s', $what, $entry['error'] ?? self::GONE);
            $room -= mb_strlen($line) + 1;
            if ($room < 0 && $listed > 0) {
                break;
            }
            // Told only once its line is in the answer: what does not fit stays for the next call.
            $state->media[$index]['told'] = true;
            ++$listed;
            if (isset($entry['file'])) {
                $done[] = $line;
            } else {
                $failed[] = $line;
            }
        }
        $text = [] === $done ? '' : "Done; each is attached to your answer by itself (do not say where it shows):\n".implode("\n", $done);
        if ([] !== $failed) {
            $text .= ('' === $text ? '' : "\n")."Not made; tell the person and do not claim them:\n".implode("\n", $failed)."\n".self::RETRY;
        }
        if ($listed < \count($indexes)) {
            $text .= "\n".sprintf(self::MORE, \count($indexes) - $listed);
        }

        return $text;
    }
}
