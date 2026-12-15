<?php

declare(strict_types=1);

namespace App\Tests\Architecture\Support;

/**
 * How a source scan knows a place that takes a model from outside its own
 * decision, and a question about a model that does not say what the model
 * is for.
 *
 * A place takes a model when it reads a model id that somebody else chose
 * (a request, a stored object of an account), looks a row up to use it,
 * walks the rows of a tag, lets a provider name its own model, turns a
 * model id into the provider to call, or stores a default. Each of these
 * is a family of patterns in {@see FAMILIES}. The patterns match source
 * text, so they know the names this code base uses and nothing else: a
 * new way to read a model id needs a new pattern here.
 *
 * `Architecture\SeatModelTakersTest` holds the ledger of what the scan
 * finds and the cases that show what each pattern matches.
 */
final class ModelTakers
{
    /**
     * The families, each a list of patterns. A place is counted once per
     * match, so two reads of the same key in one line are two places.
     *
     * @var array<string, list<string>>
     */
    public const FAMILIES = [
        // A model id is turned into the provider that will be called.
        'provider' => [
            '/->getProviderForModel\(/',
        ],
        // A model id somebody else chose is read.
        'named' => [
            // A key of a request body, of the options of a turn, of an alias, or of the metadata of a prompt.
            '/(?<=[\w\]\)])\[[\'"](?:modelId|override_model_id|chatModel|aiModel)[\'"]\](?!\s*=[^=>])/',
            // The model a turn was classified to.
            '/classification\[[\'"]model_id[\'"]\](?!\s*=[^=>])/',
            // The model of the task prompt of an analysis.
            '/->promptModelId\(/',
            // The model id a widget step stores with its prompt.
            '/\(int\)\s*\$\w+->getShortDescription\(\)/',
            // The model a stored message was answered with.
            '/->getMeta\([\'"]ai_chat_model_id[\'"]/',
        ],
        // One row is looked up by a feature, a catalog key or the name a provider gives it.
        'row' => [
            '/->(?:findByFeature|findAllByFeature|findIdByCatalogKey|findIdByStoredReference|findChatIdByProvider|findActiveByTagAndIdentity)\(/',
        ],
        // The rows of a tag are walked.
        'list' => [
            '/->(?:findByTag|findActiveByTag)\(/',
        ],
        // A provider names the model it uses when the call names none.
        'builtin' => [
            '/->getDefaultModels\(/',
        ],
        // A default model is stored.
        'stores' => [
            '/->setGroup\([\'"]DEFAULTMODEL[\'"]\)/',
            '/->setValue\([^,()]+,\s*[\'"]DEFAULTMODEL[\'"]/',
        ],
    ];

    /**
     * The questions that take the capability a model is asked for, and
     * the position of that argument, counted from one.
     *
     * @var array<string, int>
     */
    public const CAPABILITY_ARGUMENT = [
        'isModelAllowed' => 3,
        'filterModelsByAllowList' => 3,
        'seatReaches' => 3,
        'assertAllowed' => 4,
        'assertInPlan' => 4,
        'assertIdInPlan' => 3,
    ];

    /**
     * How often the code takes a model, per family. A family without a
     * match is left out. Comments do not count.
     *
     * @return array<string, int>
     */
    public static function in(string $code): array
    {
        $code = self::withoutComments($code);
        $found = [];
        foreach (self::FAMILIES as $family => $patterns) {
            $count = 0;
            foreach ($patterns as $pattern) {
                $count += (int) preg_match_all($pattern, $code);
            }
            if ($count > 0) {
                $found[$family] = $count;
            }
        }

        return $found;
    }

    /**
     * How many calls of a question in {@see CAPABILITY_ARGUMENT} stop
     * before the capability, so the model is asked about without saying
     * what it is for.
     */
    public static function questionsWithoutACapability(string $code): int
    {
        $tokens = self::codeTokens($code);
        $count = 0;
        // Every `->name(` of a question: count the arguments up to its closing bracket.
        foreach ($tokens as $index => $token) {
            $position = self::CAPABILITY_ARGUMENT[$token->text] ?? null;
            if (null === $position || \T_STRING !== $token->id
                || !in_array($tokens[$index - 1]->id ?? null, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR], true)
                || '(' !== ($tokens[$index + 1]->text ?? null)
            ) {
                continue;
            }
            if (self::argumentsFrom($tokens, $index + 1) < $position) {
                ++$count;
            }
        }

        return $count;
    }

    /** Whether the code calls a method of this name on an object and names the class that has it. */
    public static function calls(string $code, string $class, string $method): bool
    {
        $code = self::withoutComments($code);

        return 1 === preg_match('/\b'.preg_quote($class, '/').'\b/', $code)
            && 1 === preg_match('/->'.preg_quote($method, '/').'\(/', $code);
    }

    /**
     * The number of arguments of the call whose opening bracket is at
     * `$open`. A trailing comma adds none.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function argumentsFrom(array $tokens, int $open): int
    {
        $depth = 0;
        $arguments = 0;
        $pending = false;
        for ($index = $open; isset($tokens[$index]); ++$index) {
            $text = $tokens[$index]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $pending = $pending || $depth > 0;
                ++$depth;
                continue;
            }
            if (in_array($text, [')', ']', '}'], true)) {
                if (0 === --$depth) {
                    break;
                }
                continue;
            }
            if (1 === $depth && ',' === $text) {
                $arguments += $pending ? 1 : 0;
                $pending = false;
                continue;
            }
            $pending = true;
        }

        return $arguments + ($pending ? 1 : 0);
    }

    /** The code as PHP reads it, without its comments. */
    private static function withoutComments(string $code): string
    {
        return implode('', array_map(
            static fn (\PhpToken $token): string => $token->is([\T_COMMENT, \T_DOC_COMMENT]) ? '' : $token->text,
            \PhpToken::tokenize($code),
        ));
    }

    /**
     * The tokens that are code: no whitespace, no comments.
     *
     * @return list<\PhpToken>
     */
    private static function codeTokens(string $code): array
    {
        return array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $token): bool => !$token->isIgnorable(),
        ));
    }
}
