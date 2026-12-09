<?php

declare(strict_types=1);

namespace App\Plug\Extraction;

/**
 * Quality-gate outcome for one extraction attempt. Stored in meta.gate.
 *
 * A failed verdict can still be `usable`: real text that leaves most of the
 * document out. The chain keeps looking for a better read and falls back to
 * the best usable one when nothing better comes.
 */
final readonly class GateVerdict
{
    /**
     * @param int|null $substance letters and digits in the text, when it was measured
     * @param int|null $units     pages or slides the document has, when known
     * @param int|null $unread    how many of them gave no text
     */
    public function __construct(
        public bool $passed,
        public string $reason,
        public bool $usable = false,
        public ?int $substance = null,
        public ?int $units = null,
        public ?int $unread = null,
    ) {
    }

    public static function pass(string $reason): self
    {
        return new self(true, $reason);
    }

    public static function fail(string $reason): self
    {
        return new self(false, $reason);
    }

    public static function thin(int $substance, ?int $units = null, ?int $unread = null): self
    {
        return new self(false, 'thin', true, $substance, $units, $unread);
    }

    /**
     * The same verdict with what the sense check measured. A passing verdict
     * that counted pages or slides carries `units`; one that could not count
     * them does not, and the chain will not take its word over a step that did.
     */
    public function withCoverage(int $substance, ?int $units = null, ?int $unread = null): self
    {
        return new self($this->passed, $this->reason, $this->usable, $substance, $units, $unread);
    }

    /**
     * @return array{passed: bool, reason: string, usable?: bool, substance?: int, units?: int, unread?: int}
     */
    public function toArray(): array
    {
        $out = [
            'passed' => $this->passed,
            'reason' => $this->reason,
        ];
        if ($this->usable) {
            $out['usable'] = true;
        }
        foreach (['substance' => $this->substance, 'units' => $this->units, 'unread' => $this->unread] as $key => $value) {
            if (null !== $value) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
