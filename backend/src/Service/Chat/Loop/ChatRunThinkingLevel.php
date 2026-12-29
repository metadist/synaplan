<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * How much the model of a run thinks: the options that say so, as the turn's
 * first call was sent with them. Every later step and the finish call get the
 * same ones, so a chosen level holds to the end, and a provider that keys its
 * prompt cache on the thinking settings still finds the first call's prefix.
 *
 * `modelFeatures` belongs to them: some providers send a level only for a
 * model whose row names `reasoning`.
 *
 * @phpstan-type Options array{reasoning?: bool, reasoning_effort?: string, disable_thinking?: true, modelFeatures?: list<string>}
 */
final class ChatRunThinkingLevel
{
    /**
     * The thinking options among those of a model call, or in a stored run. A
     * run stored before it kept them has none: its calls leave the level to
     * the provider, as they did.
     *
     * @return Options
     */
    public static function of(mixed $options): array
    {
        if (!\is_array($options)) {
            return [];
        }
        $level = [];
        if (\is_bool($options['reasoning'] ?? null)) {
            $level['reasoning'] = $options['reasoning'];
        }
        if (\is_string($options['reasoning_effort'] ?? null) && '' !== $options['reasoning_effort']) {
            $level['reasoning_effort'] = $options['reasoning_effort'];
        }
        if (true === ($options['disable_thinking'] ?? null)) {
            $level['disable_thinking'] = true;
        }
        if (\is_array($options['modelFeatures'] ?? null)) {
            $level['modelFeatures'] = array_values(array_filter($options['modelFeatures'], \is_string(...)));
        }

        return $level;
    }

    /**
     * The options one call of the run is sent with. The notes and the wrap-up
     * leave the level to the provider: a high one could use up the notes' own
     * limit before a word is written, and the wrap-up is paid from a fixed
     * reserve ({@see ChatRunRates::ANSWER_TOKENS}). Both send no tools, so
     * there is no cached prefix to lose.
     *
     * @param int|null $ownLimit the limit the call names itself, as only the notes do
     *
     * @return Options
     */
    public static function onCall(ChatRunState $state, ?int $ownLimit): array
    {
        $level = $state->thinking;
        if (null !== $ownLimit || ChatRunState::MODE_WRAP_UP === $state->mode) {
            unset($level['reasoning'], $level['reasoning_effort']);
        }

        return $level;
    }
}
