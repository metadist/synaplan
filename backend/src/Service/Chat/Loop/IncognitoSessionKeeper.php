<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Message\ForgetIncognitoSession;
use App\Repository\FileRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\File\FileGroupDeletionService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Keeps an incognito session alive while its tab shows signs of life, and
 * deletes all of it when the tab leaves: its runs (state, log, open media),
 * its files (bytes, revisions, index entries, row) and the session itself.
 *
 * A tab that closes asks to be forgotten after {@see IncognitoSessions::LEAVE_SECONDS},
 * so a reload of the same tab keeps the chat. Whatever no leave reaches runs
 * out {@see IncognitoSessions::LIFETIME_SECONDS} after the last sign of life.
 */
final readonly class IncognitoSessionKeeper
{
    public function __construct(
        private IncognitoSessions $sessions,
        private ChatRunStore $store,
        private ChatRunMediaWait $media,
        private FileRepository $files,
        private FileGroupDeletionService $deleter,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A sign of life: the session, its runs and its files live on. False when
     * another account holds the session.
     *
     * @param list<int> $claimed files the tab made in the session; only the caller's own short-lived files join it
     * @param bool      $resume  true when the tab comes back: an ended session is not opened again
     */
    public function touch(int $userId, string $session, array $claimed = [], bool $resume = false): bool
    {
        // A tab that comes back (a reload, a restored tab) finds its session only while it lives.
        if ($resume && !$this->sessions->owns($userId, $session)) {
            return false;
        }
        if (!$this->sessions->keepAlive($userId, $session)) {
            return false;
        }
        $this->claim($userId, $session, $claimed);
        foreach ($this->sessions->runs($session) as $runId) {
            $this->store->runs()->keepAlive($runId, IncognitoSessions::LIFETIME_SECONDS);
        }
        $expires = $this->clock->now()->getTimestamp() + IncognitoSessions::LIFETIME_SECONDS;
        $changed = false;
        foreach ($this->owned($userId, $this->sessions->files($session)) as $file) {
            $file->setExpiresAt($expires);
            $changed = true;
        }
        if ($changed) {
            $this->files->flush();
        }

        return true;
    }

    /**
     * The runs of a session, for the tab that holds it. The caller checked the owner (touch).
     *
     * @return list<string>
     */
    public function runIds(string $session): array
    {
        return $this->sessions->runs($session);
    }

    /**
     * The tab leaves: now (another chat, incognito off, sign-out) or, for a
     * closing tab, after a short delay a reload calls back.
     *
     * @param list<int> $claimed files the tab made since its last sign of life; they go with the session
     */
    public function leave(int $userId, string $session, bool $now, array $claimed = []): void
    {
        if (!$this->sessions->owns($userId, $session)) {
            return;
        }
        $this->claim($userId, $session, $claimed);
        if ($now) {
            $this->forget($userId, $session);

            return;
        }
        $token = $this->sessions->markLeaving($session);
        $this->bus->dispatch(new ForgetIncognitoSession($userId, $session, $token), [new DelayStamp(IncognitoSessions::LEAVE_SECONDS * 1000)]);
    }

    /**
     * Deletes the session and everything it made. With a $token, only when
     * that leave still stands (the tab did not come back).
     */
    public function forget(int $userId, string $session, ?string $token = null): void
    {
        if (!IncognitoSecret::isHash($session) || !$this->sessions->owns($userId, $session)) {
            return;
        }
        if (null !== $token && !$this->sessions->stillLeaving($session, $token)) {
            return;
        }
        $fileIds = $this->sessions->files($session);
        foreach ($this->sessions->runs($session) as $runId) {
            $fileIds = [...$fileIds, ...$this->forgetRun($userId, $session, $runId)];
        }
        foreach ($this->sessions->starts($session) as [$runId, $key]) {
            try {
                $this->store->runs()->forgetStart($userId, $key, $runId);
            } catch (\Throwable $e) {
                // The key names a run that is gone; it runs out on its own.
                $this->logger->warning('IncognitoSessionKeeper: the start key of a run was not deleted', ['run_id' => $runId, 'error' => $e->getMessage()]);
            }
        }
        foreach ($this->owned($userId, array_values(array_unique($fileIds))) as $file) {
            try {
                $this->deleter->deleteFile($userId, $file);
            } catch (\Throwable $e) {
                // The file still runs out with its expiry; the reaper deletes it then.
                $this->logger->warning('IncognitoSessionKeeper: a file of a session was not deleted', ['file_id' => $file->getId(), 'error' => $e->getMessage()]);
            }
        }
        $this->sessions->drop($session);
    }

    /**
     * A turn that did not run on the loop made its files without the session:
     * the tab names them. Only the caller's own short-lived files join.
     *
     * @param list<int> $claimed
     */
    private function claim(int $userId, string $session, array $claimed): void
    {
        foreach ($this->owned($userId, array_values(array_diff($claimed, $this->sessions->files($session)))) as $file) {
            $this->sessions->addFile($session, (int) $file->getId());
        }
    }

    /** @return list<int> the files the run made or showed */
    private function forgetRun(int $userId, string $session, string $runId): array
    {
        $state = $this->store->load($runId);
        if (null === $state || $state->userId !== $userId || null === $state->incognito || !hash_equals($state->incognito, $session)) {
            return [];
        }
        try {
            // A picture or film still being made is not made, and not charged.
            $this->media->cancelOpen($state);
        } catch (\Throwable $e) {
            $this->logger->warning('IncognitoSessionKeeper: open media of a run were not cancelled', ['run_id' => $runId, 'error' => $e->getMessage()]);
        }
        $this->store->runs()->forget($runId);

        return [...$state->made, ...$state->shown];
    }

    /**
     * The files of $ids that belong to $userId and are ephemeral: a file of
     * the account that is kept is never touched here.
     *
     * @param list<int> $ids
     *
     * @return list<File>
     */
    private function owned(int $userId, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $file = $this->files->find($id);
            if ($file instanceof File && $file->getUserId() === $userId && $file->isEphemeral()) {
                $out[] = $file;
            }
        }

        return $out;
    }
}
