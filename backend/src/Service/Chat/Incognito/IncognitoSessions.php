<?php

declare(strict_types=1);

namespace App\Service\Chat\Incognito;

use App\Service\Run\RunKeys;

/**
 * The incognito session of one browser tab, in Redis only: which account
 * it belongs to, and the runs and files it made. Every key runs out
 * {@see LIFETIME_SECONDS} after the last sign of life; nothing is kept on
 * disk and nothing reaches the database.
 */
final readonly class IncognitoSessions
{
    /** How long a session, its runs and its files outlive the last sign of life of its tab. */
    public const LIFETIME_SECONDS = 1800;

    /** How long a closing tab has to come back (a reload) before its session is deleted. */
    public const LEAVE_SECONDS = 60;

    private const PREFIX = 'incognito:';

    public function __construct(private RunKeys $keys)
    {
    }

    /**
     * Opens the session for $userId or renews it, and calls back a leave a
     * closing tab asked for. False when another account holds it.
     */
    public function keepAlive(int $userId, string $hash): bool
    {
        if ($userId < 1 || !IncognitoSecret::isHash($hash)) {
            return false;
        }
        $owner = $this->keys->get($this->key($hash, 'owner'));
        if (null !== $owner && (string) $userId !== $owner) {
            return false;
        }
        $this->keys->set($this->key($hash, 'owner'), (string) $userId, self::LIFETIME_SECONDS);
        $this->keys->expire($this->key($hash, 'runs'), self::LIFETIME_SECONDS);
        $this->keys->expire($this->key($hash, 'files'), self::LIFETIME_SECONDS);
        $this->keys->expire($this->key($hash, 'starts'), self::LIFETIME_SECONDS);
        $this->keys->delete($this->key($hash, 'left'));

        return true;
    }

    /** Whether the session exists and belongs to $userId. */
    public function owns(int $userId, string $hash): bool
    {
        return $userId > 0 && IncognitoSecret::isHash($hash)
            && (string) $userId === $this->keys->get($this->key($hash, 'owner'));
    }

    public function addRun(string $hash, string $runId): void
    {
        $this->keys->addMember($this->key($hash, 'runs'), $runId);
        $this->keys->expire($this->key($hash, 'runs'), self::LIFETIME_SECONDS);
    }

    /** @return list<string> */
    public function runs(string $hash): array
    {
        return IncognitoSecret::isHash($hash) ? $this->keys->members($this->key($hash, 'runs')) : [];
    }

    public function hasRun(string $hash, string $runId): bool
    {
        return \in_array($runId, $this->runs($hash), true);
    }

    /**
     * Notes the start key a run of the session was opened with, so the end
     * of the session deletes it along with the run.
     */
    public function addStart(string $hash, string $runId, string $idempotencyKey): void
    {
        $this->keys->addMember($this->key($hash, 'starts'), $runId.' '.$idempotencyKey);
        $this->keys->expire($this->key($hash, 'starts'), self::LIFETIME_SECONDS);
    }

    /**
     * The start keys of the session's runs, by run.
     *
     * @return list<array{0: string, 1: string}> pairs of run id and start key
     */
    public function starts(string $hash): array
    {
        if (!IncognitoSecret::isHash($hash)) {
            return [];
        }
        $pairs = [];
        foreach ($this->keys->members($this->key($hash, 'starts')) as $member) {
            $parts = explode(' ', $member, 2);
            if (2 === \count($parts) && '' !== $parts[0] && '' !== $parts[1]) {
                $pairs[] = [$parts[0], $parts[1]];
            }
        }

        return $pairs;
    }

    public function addFile(string $hash, int $fileId): void
    {
        if ($fileId < 1) {
            return;
        }
        $this->keys->addMember($this->key($hash, 'files'), (string) $fileId);
        $this->keys->expire($this->key($hash, 'files'), self::LIFETIME_SECONDS);
    }

    /** @return list<int> */
    public function files(string $hash): array
    {
        if (!IncognitoSecret::isHash($hash)) {
            return [];
        }
        $ids = [];
        foreach ($this->keys->members($this->key($hash, 'files')) as $member) {
            if (ctype_digit($member) && (int) $member > 0) {
                $ids[] = (int) $member;
            }
        }

        return $ids;
    }

    public function hasFile(string $hash, int $fileId): bool
    {
        return \in_array($fileId, $this->files($hash), true);
    }

    /**
     * A closing tab asks to be forgotten: the returned token names this
     * leave, and a sign of life before it is due calls it back.
     */
    public function markLeaving(string $hash): string
    {
        $token = bin2hex(random_bytes(16));
        $this->keys->set($this->key($hash, 'left'), $token, self::LEAVE_SECONDS * 10);

        return $token;
    }

    /** Whether the leave named by $token still stands (no sign of life since). */
    public function stillLeaving(string $hash, string $token): bool
    {
        return IncognitoSecret::isHash($hash) && '' !== $token && $token === $this->keys->get($this->key($hash, 'left'));
    }

    public function drop(string $hash): void
    {
        foreach (['owner', 'runs', 'files', 'starts', 'left'] as $part) {
            $this->keys->delete($this->key($hash, $part));
        }
    }

    private function key(string $hash, string $part): string
    {
        return self::PREFIX.$hash.':'.$part;
    }
}
