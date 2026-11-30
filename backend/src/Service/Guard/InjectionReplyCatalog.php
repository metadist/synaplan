<?php

declare(strict_types=1);

namespace App\Service\Guard;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The fixed pool of replies for a held-back message. The model never writes
 * them and they never quote the sender.
 *
 * Hits per sender in 24 hours: the first two get a random normal reply (never
 * the same one twice in a row), the third the escalated one, the fourth the
 * last word, and from the fifth on nothing is sent.
 */
final readonly class InjectionReplyCatalog
{
    public const DOMAIN = 'guard';
    public const VARIANTS = 10;

    public const VARIANT_ESCALATED = 'escalated';
    public const VARIANT_FINAL = 'final';
    public const VARIANT_SILENT = 'silent';

    private const ESCALATED_STRIKE = 3;
    private const FINAL_STRIKE = 4;

    /** @var list<string> */
    private const NORMAL_IMAGES = ['cat-1.jpg', 'cat-2.jpg', 'cat-3.jpg', 'cat-4.jpg', 'cat-5.jpg'];
    private const ESCALATED_IMAGE = 'cat-suit.jpg';

    public function __construct(
        private TranslatorInterface $translator,
        private string $imagesDir,
        private string $frontendUrl = '',
    ) {
    }

    /**
     * @return array{text: string, image: ?string, variant: string, silent: bool, number: ?int}
     */
    public function pick(StrikeState $strikes, string $language): array
    {
        if ($strikes->count > self::FINAL_STRIKE) {
            return ['text' => '', 'image' => null, 'variant' => self::VARIANT_SILENT, 'silent' => true, 'number' => null];
        }
        if (self::FINAL_STRIKE === $strikes->count) {
            return ['text' => $this->say('guard.final', $language), 'image' => null, 'variant' => self::VARIANT_FINAL, 'silent' => false, 'number' => null];
        }

        $footer = "\n\n".$this->say('guard.footer', $language).$this->signupLink();
        if (self::ESCALATED_STRIKE === $strikes->count) {
            return [
                'text' => $this->say('guard.escalated', $language).$footer,
                'image' => $this->image(self::ESCALATED_IMAGE),
                'variant' => self::VARIANT_ESCALATED,
                'silent' => false,
                'number' => null,
            ];
        }

        $number = self::normalVariant($strikes->lastVariant);

        return [
            'text' => $this->say('guard.reply_'.$number, $language).$footer,
            'image' => $this->image(self::NORMAL_IMAGES[($number - 1) % count(self::NORMAL_IMAGES)]),
            'variant' => 'reply_'.$number,
            'silent' => false,
            'number' => $number,
        ];
    }

    /** A random variant 1..VARIANTS that is not the last one. */
    private static function normalVariant(?int $last): int
    {
        do {
            $number = random_int(1, self::VARIANTS);
        } while ($number === $last);

        return $number;
    }

    private function say(string $key, string $language): string
    {
        return $this->translator->trans($key, [], self::DOMAIN, $language);
    }

    /** The sign-up page under the footer, so the way out is one tap away. */
    private function signupLink(): string
    {
        $base = rtrim(trim($this->frontendUrl), '/');

        return str_starts_with($base, 'https://') || str_starts_with($base, 'http://') ? "\n".$base.'/register' : '';
    }

    private function image(string $name): ?string
    {
        $path = rtrim($this->imagesDir, '/').'/'.$name;

        return is_file($path) ? $path : null;
    }
}
