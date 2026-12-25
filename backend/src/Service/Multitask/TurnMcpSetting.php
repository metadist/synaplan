<?php

declare(strict_types=1);

namespace App\Service\Multitask;

use App\Service\Runtime\RuntimeProfile;

/**
 * Whether a turn may use the MCP servers of its owner, and which ones.
 *
 * A turn that carries an agent's profile follows the agent's tool settings:
 * an agent with MCP servers says so in its profile, and that beats the
 * switches of the prompt the turn was routed to. Every other turn reads the
 * prompt's own switches (`tool_mcp`, `mcp_servers`). An agent without MCP
 * servers leaves the flag out; its turn is kept from MCP steps by the
 * capability filter, and the prompt's switches are read as before.
 *
 * An agent names its servers as a list of ids, a prompt as a comma-separated
 * string. A list is exact, so an empty one allows no server; a blank string
 * allows every connected server.
 */
final readonly class TurnMcpSetting
{
    private const FLAG = 'tool_mcp';
    private const SERVERS = 'mcp_servers';

    /**
     * @param list<int>|null $servers the only servers the turn may call; null allows every connected server
     */
    private function __construct(
        public bool $allowed,
        public ?array $servers,
    ) {
    }

    /** Whether the profile of the turn decides, so the prompt need not be loaded. */
    public static function readsProfile(mixed $profile): bool
    {
        return $profile instanceof RuntimeProfile && array_key_exists(self::FLAG, $profile->toolFlags);
    }

    /**
     * @param array<string, mixed> $promptMetadata the switches of the prompt the turn was routed to
     * @param mixed                $profile        the `runtime_profile` of the turn, if it carries one
     */
    public static function of(array $promptMetadata, mixed $profile): self
    {
        $source = $promptMetadata;
        if ($profile instanceof RuntimeProfile && self::readsProfile($profile)) {
            $source = [self::FLAG => $profile->toolFlags[self::FLAG], self::SERVERS => $profile->toolFlags[self::SERVERS] ?? null];
        }
        $flag = $source[self::FLAG] ?? null;
        if (!is_scalar($flag) || !$flag) {
            return new self(false, null);
        }

        return new self(true, self::serverList($source[self::SERVERS] ?? null));
    }

    /**
     * The setting of a turn as its classification describes it.
     *
     * A turn carries its profile in its options, in its classification, or in
     * both; the planner reads the options first, and so does this.
     *
     * @param array<string, mixed>                   $classification
     * @param callable(string): array<string, mixed> $promptMetadata loads the switches of a prompt by its topic; called only when the profile does not decide
     * @param mixed                                  $profile        the `runtime_profile` of the turn's options, if they carry one
     */
    public static function forTurn(array $classification, callable $promptMetadata, mixed $profile = null): self
    {
        $profile = $profile instanceof RuntimeProfile ? $profile : ($classification['runtime_profile'] ?? null);
        if (self::readsProfile($profile)) {
            return self::of([], $profile);
        }
        $topic = $classification['topic'] ?? null;

        return is_string($topic) && '' !== $topic ? self::of($promptMetadata($topic), null) : new self(false, null);
    }

    public function allowsServer(int $serverId): bool
    {
        return $this->allowed && (null === $this->servers || in_array($serverId, $this->servers, true));
    }

    /**
     * @return list<int>|null
     */
    private static function serverList(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw) && '' !== trim($raw)) {
            $parts = explode(',', $raw);
        } else {
            return null;
        }

        $ids = [];
        foreach ($parts as $part) {
            $part = is_string($part) ? trim($part) : $part;
            if (is_numeric($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        // A prompt whose string holds no id at all restricts nothing, as before.
        return [] === $ids && !is_array($raw) ? null : $ids;
    }
}
