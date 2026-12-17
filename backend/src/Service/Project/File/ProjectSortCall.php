<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Entity\User;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Psr\Log\LoggerInterface;

/**
 * The one way the project sorters reach the person's sort model (`03`
 * §20.4). No sort model, no room in the person's budget or a failed call:
 * no answer, and the files keep an empty group. Nothing fails.
 *
 * Names and text of files are data for the model, never an instruction:
 * {@see line()} and {@see framed()} keep them from closing the frame the
 * prompt puts them in.
 */
final readonly class ProjectSortCall
{
    private const TEMPERATURE = 0.2;
    private const LINE_CHARS = 200;
    private const GROUPS_MOST = 8;

    public function __construct(
        private AiFacade $ai,
        private ModelConfigService $models,
        private RateLimitService $rates,
        private StructuredOutputConfig $structured,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param int|null $modelId another model than the person's sort model, for the G27 eval only
     *
     * @return array{content: string, cost: ?float}|null
     */
    public function ask(User $user, string $instruction, string $prompt, StructuredOutputSchema $schema, int $maxTokens, ?int $modelId = null): ?array
    {
        $userId = (int) $user->getId();
        if (!$this->rates->checkCostBudget($user)['allowed']) {
            return null;
        }
        $modelId ??= $this->models->getDefaultModel('SORT', $userId);
        $provider = null !== $modelId ? $this->models->getProviderForModel($modelId) : null;
        $model = null !== $modelId ? $this->models->getModelName($modelId) : null;
        if (null === $provider || null === $model) {
            return null;
        }
        $options = [
            'provider' => $provider,
            'model' => $model,
            'temperature' => self::TEMPERATURE,
            'max_tokens' => $maxTokens,
            'usage_action' => 'SORTING',
        ];
        if ($this->structured->isEnabled($userId)) {
            $options['structured_output'] = $schema;
        }

        try {
            $response = $this->ai->chat(
                [['role' => 'system', 'content' => $instruction], ['role' => 'user', 'content' => $prompt]],
                $userId,
                $options,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectSortCall: the sort call failed, the files keep an empty group', ['error' => $e->getMessage()]);

            return null;
        }
        $cost = $response['facade_charged_cost'] ?? null;

        return ['content' => (string) ($response['content'] ?? ''), 'cost' => is_numeric($cost) ? (float) $cost : null];
    }

    /**
     * How many groups a project of this many files has: about one for
     * every three files, never more than {@see GROUPS_MOST}. Without a
     * number the model makes a group for nearly every paper.
     */
    public static function size(int $files): string
    {
        $about = max(1, min(self::GROUPS_MOST - 1, (int) ceil($files / 3)));

        return sprintf('The project has %d files: that is a project for about %d groups, at most %d.', $files, $about, $about + 1);
    }

    /**
     * One line of a name a person chose, cut and unable to close a frame.
     */
    public static function line(string $value): string
    {
        return self::framed(mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value)), 0, self::LINE_CHARS));
    }

    /**
     * Text that cannot open or close a frame: it keeps no angle bracket at
     * all, so no spelling of a tag (spaces, a line break, another case)
     * gets through. The look-alike marks keep the text readable.
     */
    public static function framed(string $value): string
    {
        return strtr($value, ['<' => '‹', '>' => '›']);
    }

    /**
     * The person's language is a fallback: the files decide the project's
     * language (G33 finding 7, owner 2026-12-09).
     */
    public static function personLanguageLine(string $locale): string
    {
        return "Person's language, only when no file shows one: ".self::languageName($locale)."\n";
    }

    /**
     * A model follows "French" more reliably than "fr".
     */
    public static function languageName(string $locale): string
    {
        $name = class_exists(\Locale::class) ? \Locale::getDisplayLanguage($locale, 'en') : '';

        return '' !== $name && $name !== $locale ? $name.' ('.$locale.')' : $locale;
    }
}
