<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The shape a caller asks a generated picture to have: an exact pixel size,
 * an aspect ratio, or "auto" (the model picks it from the prompt).
 *
 * Image providers do not share one vocabulary. One takes WIDTHxHEIGHT, the
 * next a fixed list of ratios, a third a fixed list of sizes. The caller's
 * value is checked once here and then travels as provider options
 * ({@see options()}); each provider maps it onto the nearest value its API
 * accepts ({@see nearestRatio()}, {@see nearestSize()}, {@see fitted()}).
 * A caller's raw string never reaches a provider.
 */
final readonly class ImageFrame
{
    public const AUTO = 'auto';
    public const MIN_SIDE = 256;
    public const MAX_SIDE = 4096;
    /** The widest shape any wired provider renders is 8:1. */
    public const MAX_RATIO = 8.0;
    /** Far more steps than rounding can ever need; a bound, not a tuning knob. */
    private const MAX_FIT_STEPS = 64;

    private const SQUARE = '1024x1024';
    private const PORTRAIT = '1024x1536';
    private const LANDSCAPE = '1536x1024';
    private const DEFAULT_PIXELS = 1024 * 1024;
    private const PIXEL_STEP = 16;
    private const MAX_RATIO_TERM = 99;

    private function __construct(
        public bool $auto,
        public int $width,
        public int $height,
        private string $ratio,
    ) {
    }

    /**
     * The frame of a request body, or null when the request names none.
     *
     * @throws \InvalidArgumentException when a value is malformed or both are given
     */
    public static function fromRequest(mixed $size, mixed $aspectRatio): ?self
    {
        if (null !== $size && null !== $aspectRatio) {
            throw new \InvalidArgumentException('Pass either "size" or "aspect_ratio", not both.');
        }
        if (null !== $size) {
            return self::ofSize($size);
        }

        return null !== $aspectRatio ? self::ofAspectRatio($aspectRatio) : null;
    }

    /**
     * For values that were not checked at the door, such as the options of a
     * chat turn: the size when it is one, otherwise the ratio when it is one.
     * A value that is neither counts as none; nothing is thrown.
     */
    public static function preferring(mixed $size, mixed $aspectRatio): ?self
    {
        foreach ([[$size, null], [null, $aspectRatio]] as [$candidateSize, $candidateRatio]) {
            try {
                $frame = self::fromRequest($candidateSize, $candidateRatio);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (null !== $frame) {
                return $frame;
            }
        }

        return null;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function ofSize(mixed $size): self
    {
        if (self::AUTO === $size) {
            return new self(true, 0, 0, '');
        }
        $sides = \is_string($size) ? self::sides($size) : null;
        if (null === $sides) {
            throw new \InvalidArgumentException(sprintf('size must be "auto" or WIDTHxHEIGHT with each side between %d and %d and a shape between 1:8 and 8:1, e.g. "1024x1536".', self::MIN_SIDE, self::MAX_SIDE));
        }

        return new self(false, $sides[0], $sides[1], self::reduced($sides[0], $sides[1]));
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function ofAspectRatio(mixed $aspectRatio): self
    {
        if (!\is_string($aspectRatio) || 1 !== preg_match('/^([1-9]\d?):([1-9]\d?)$/D', $aspectRatio, $m)) {
            throw new \InvalidArgumentException(sprintf('aspect_ratio must be WIDTH:HEIGHT with whole numbers from 1 to %d, e.g. "3:4".', self::MAX_RATIO_TERM));
        }
        $shape = (int) $m[1] / (int) $m[2];
        if ($shape > self::MAX_RATIO || $shape < 1 / self::MAX_RATIO) {
            throw new \InvalidArgumentException('aspect_ratio must be between 1:8 and 8:1.');
        }
        [$width, $height] = self::sidesOfShape($shape);

        return new self(false, $width, $height, self::reduced((int) $m[1], (int) $m[2]));
    }

    /**
     * The frame provider options carry, or null when they carry none: the
     * options a caller built from {@see options()}, read back by a provider.
     * Values that are not a frame are ignored, never thrown.
     *
     * @param array<mixed> $options
     */
    public static function fromOptions(array $options): ?self
    {
        $size = $options['size'] ?? null;
        if (self::AUTO === $size) {
            return new self(true, 0, 0, '');
        }
        $ratio = $options['aspect_ratio'] ?? null;
        if (!\is_string($ratio) || '' === $ratio) {
            return null;
        }
        // Looser than a request: a reduced size such as 2528x3264 is "79:102".
        if (1 !== preg_match('/^([1-9]\d{0,3}):([1-9]\d{0,3})$/D', $ratio, $m)) {
            return null;
        }
        $shape = (int) $m[1] / (int) $m[2];
        if ($shape > self::MAX_RATIO || $shape < 1 / self::MAX_RATIO) {
            return null;
        }
        $sides = (\is_string($size) ? self::sides($size) : null) ?? self::sidesOfShape($shape);

        return new self(false, $sides[0], $sides[1], $ratio);
    }

    /**
     * The provider options of this frame. `aspect_ratio` marks a shape the
     * caller asked for; without it a provider keeps its own default.
     *
     * @return array{size: string, aspect_ratio?: string}
     */
    public function options(): array
    {
        return $this->auto
            ? ['size' => self::AUTO]
            : ['size' => $this->size(), 'aspect_ratio' => $this->ratio];
    }

    /** "auto" or WIDTHxHEIGHT. */
    public function size(): string
    {
        return $this->auto ? self::AUTO : $this->width.'x'.$this->height;
    }

    /** The ratio in lowest terms, e.g. "2:3"; empty for "auto". */
    public function aspectRatio(): string
    {
        return $this->ratio;
    }

    /**
     * The ratio of the list closest in shape to this frame. Terms may be
     * decimal ("19.5:9"). The list's first entry for "auto" or an empty match.
     *
     * @param non-empty-list<string> $allowed
     */
    public function nearestRatio(array $allowed): string
    {
        $best = $allowed[0];
        if ($this->auto) {
            return $best;
        }
        $distance = \INF;
        foreach ($allowed as $candidate) {
            $terms = explode(':', $candidate);
            if (2 !== \count($terms) || (float) $terms[0] <= 0 || (float) $terms[1] <= 0) {
                continue;
            }
            $d = abs(log(((float) $terms[0] / (float) $terms[1]) / $this->shape()));
            if ($d < $distance) {
                $distance = $d;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * The WIDTHxHEIGHT of the list closest in shape to this frame; among
     * equal shapes the one closest in pixel count. The list's first entry
     * for "auto".
     *
     * @param non-empty-list<string> $allowed
     */
    public function nearestSize(array $allowed): string
    {
        $best = $allowed[0];
        if ($this->auto) {
            return $best;
        }
        $bestDistance = [\INF, \INF];
        foreach ($allowed as $candidate) {
            if (1 !== preg_match('/^(\d+)x(\d+)$/D', $candidate, $m) || 0 === (int) $m[1] || 0 === (int) $m[2]) {
                continue;
            }
            $distance = [
                round(abs(log(((int) $m[1] / (int) $m[2]) / $this->shape())), 6),
                abs(log(((int) $m[1] * (int) $m[2]) / ($this->width * $this->height))),
            ];
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * This frame as a WIDTHxHEIGHT inside a provider's free-size rules: both
     * sides a multiple of $multiple, no side above $maxEdge, a shape between
     * 1:$maxRatio and $maxRatio:1, and a pixel count inside the bounds.
     * The shape is kept as closely as those rules allow. "auto" stays "auto".
     */
    public function fitted(int $multiple, int $maxEdge, float $maxRatio, int $minPixels, int $maxPixels): string
    {
        if ($this->auto) {
            return self::AUTO;
        }
        $shape = max(1 / $maxRatio, min($maxRatio, $this->shape()));
        $pixels = max($minPixels, min($maxPixels, $this->width * $this->height));
        $width = sqrt($pixels * $shape);
        $height = sqrt($pixels / $shape);
        $scale = min(1.0, $maxEdge / max($width, $height));
        $w = max($multiple, (int) round($width * $scale / $multiple) * $multiple);
        $h = max($multiple, (int) round($height * $scale / $multiple) * $multiple);

        // Rounding can leave the size just outside a rule. One step at a
        // time: too many pixels shortens the longer side, too long a shape
        // widens the shorter one, too few pixels lengthens the longer side
        // while the shape and the edge allow it.
        for ($step = 0; $step < self::MAX_FIT_STEPS; ++$step) {
            $wide = $w >= $h;
            $long = $wide ? $w : $h;
            $short = $wide ? $h : $w;
            if ($long * $short > $maxPixels) {
                $long -= $multiple;
            } elseif ($long / $short > $maxRatio) {
                $short += $multiple;
            } elseif ($long * $short < $minPixels) {
                if ($long + $multiple <= $maxEdge && ($long + $multiple) / $short <= $maxRatio) {
                    $long += $multiple;
                } else {
                    $short += $multiple;
                }
            } else {
                break;
            }
            [$w, $h] = $wide ? [$long, $short] : [$short, $long];
        }

        return $w.'x'.$h;
    }

    private function shape(): float
    {
        return $this->width / $this->height;
    }

    /**
     * @return array{int, int}|null
     */
    private static function sides(string $size): ?array
    {
        if (1 !== preg_match('/^(\d{3,4})x(\d{3,4})$/D', $size, $m)) {
            return null;
        }
        $width = (int) $m[1];
        $height = (int) $m[2];
        if (min($width, $height) < self::MIN_SIDE || max($width, $height) > self::MAX_SIDE) {
            return null;
        }
        $shape = $width / $height;

        return $shape > self::MAX_RATIO || $shape < 1 / self::MAX_RATIO ? null : [$width, $height];
    }

    /**
     * A pixel size for a bare ratio: the three sizes image prices are authored
     * under where they match, otherwise about one megapixel in that shape.
     *
     * @return array{int, int}
     */
    private static function sidesOfShape(float $shape): array
    {
        foreach ([self::SQUARE, self::PORTRAIT, self::LANDSCAPE] as $standard) {
            [$width, $height] = array_map('intval', explode('x', $standard));
            if (abs($width / $height - $shape) < 0.001) {
                return [$width, $height];
            }
        }
        $round = static fn (float $side): int => max(self::MIN_SIDE, min(self::MAX_SIDE, (int) round($side / self::PIXEL_STEP) * self::PIXEL_STEP));

        return [$round(sqrt(self::DEFAULT_PIXELS * $shape)), $round(sqrt(self::DEFAULT_PIXELS / $shape))];
    }

    private static function reduced(int $width, int $height): string
    {
        $a = $width;
        $b = $height;
        while (0 !== $b) {
            [$a, $b] = [$b, $a % $b];
        }

        return intdiv($width, $a).':'.intdiv($height, $a);
    }
}
