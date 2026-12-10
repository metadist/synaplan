<?php

declare(strict_types=1);

namespace App\AI\Provider\OpenRouter;

/**
 * Finds `usage.cost` in the body of one chat completion as it arrives.
 *
 * A stream is read line by line, so only an unfinished line is held. A plain
 * answer is one JSON document, held whole until the end. OpenRouter pads a
 * slow answer with blank lines and `: OPENROUTER PROCESSING` comments; they
 * are skipped.
 */
final class ChargedCostBody
{
    private string $unfinishedLine = '';
    private string $document = '';
    private bool $isStream = false;
    private ?float $cost = null;

    public function add(string $bytes): void
    {
        $this->unfinishedLine .= $bytes;
        while (false !== $end = strpos($this->unfinishedLine, "\n")) {
            $this->line(substr($this->unfinishedLine, 0, $end));
            $this->unfinishedLine = substr($this->unfinishedLine, $end + 1);
        }
    }

    /**
     * US dollars charged, or null when the body named no amount.
     */
    public function end(): ?float
    {
        $this->line($this->unfinishedLine);
        $this->unfinishedLine = '';
        if (!$this->isStream && '' !== $this->document) {
            $this->read($this->document);
        }

        return $this->cost;
    }

    private function line(string $line): void
    {
        $line = trim($line);
        if ('' === $line || ':' === $line[0]) {
            return;
        }

        if (str_starts_with($line, 'data:')) {
            $this->isStream = true;
            $this->document = '';
            // Only the chunk that carries the usage is worth decoding.
            if (str_contains($line, '"cost"')) {
                $this->read(ltrim(substr($line, 5)));
            }

            return;
        }

        if (!$this->isStream) {
            $this->document .= $line;
        }
    }

    private function read(string $json): void
    {
        $data = json_decode($json, true);
        $usage = \is_array($data) && \is_array($data['usage'] ?? null) ? $data['usage'] : null;
        $cost = $usage['cost'] ?? null;
        if (!\is_int($cost) && !\is_float($cost)) {
            return;
        }

        $details = \is_array($usage['cost_details'] ?? null) ? $usage['cost_details'] : [];
        $upstream = $details['upstream_inference_cost'] ?? null;
        if (true === ($usage['is_byok'] ?? false) && (\is_int($upstream) || \is_float($upstream))) {
            $cost += $upstream;
        }

        if ($cost >= 0) {
            $this->cost = (float) $cost;
        }
    }
}
