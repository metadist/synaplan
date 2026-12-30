<?php

declare(strict_types=1);

namespace App\Service\Agent\Describe;

/**
 * The agent a sentence asks for, as far as it could be read from it.
 *
 * Everything the model answered is checked here. A part that does not fit is
 * left out; without a name or instructions the answer is no answer.
 */
final readonly class AgentDescription
{
    private const NAME_LENGTH = 60;
    private const NAME_WORDS = 5;
    private const LINE_LENGTH = 300;
    private const INSTRUCTIONS_LENGTH = 8000;
    private const MOST_STARTERS = 3;

    /**
     * @param list<string> $starters
     * @param string|null  $unread   why the sentence itself became the instructions, one of
     *                               {@see DescribedAgent::OPEN_POINTS}; null when it was read
     */
    private function __construct(
        public string $name,
        public string $description,
        public string $instructions,
        public string $greeting,
        public array $starters,
        public bool $internet,
        public DescribedStart $start,
        public ?string $unread = null,
    ) {
    }

    /** Null when the answer is not one a draft can be made of. */
    public static function fromReply(string $reply, string $sentence): ?self
    {
        $from = strpos($reply, '{');
        $to = strrpos($reply, '}');
        $data = false === $from || false === $to || $to < $from ? null : json_decode(substr($reply, $from, $to - $from + 1), true, 16);
        if (!is_array($data)) {
            return null;
        }
        $name = trim(ReplyText::line($data['name'] ?? null, self::NAME_LENGTH), " \"'.");
        $instructions = ReplyText::block($data['instructions'] ?? null, self::INSTRUCTIONS_LENGTH);
        if ('' === $name || '' === $instructions) {
            return null;
        }

        return new self(
            $name,
            ReplyText::line($data['description'] ?? null, self::LINE_LENGTH),
            $instructions,
            ReplyText::line($data['greeting'] ?? null, self::LINE_LENGTH),
            ReplyText::lines($data['starters'] ?? null, self::MOST_STARTERS, self::LINE_LENGTH),
            false !== ($data['internet'] ?? true),
            DescribedStart::fromReply($data, $sentence),
        );
    }

    /** What was typed is never lost: it is what the agent is told to do. */
    public static function asTyped(string $sentence, string $why = DescribedAgent::AS_TYPED): self
    {
        $sentence = trim($sentence);
        $words = array_slice(preg_split('/\s+/u', $sentence) ?: [], 0, self::NAME_WORDS);
        $name = rtrim(ReplyText::line(implode(' ', $words), self::NAME_LENGTH), ' ,;:.!?');

        return new self(
            '' !== $name ? $name : ReplyText::line($sentence, self::NAME_LENGTH),
            ReplyText::line($sentence, self::LINE_LENGTH),
            $sentence,
            '',
            [],
            true,
            DescribedStart::byChat(),
            $why,
        );
    }
}
