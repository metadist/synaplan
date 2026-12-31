<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\User;

/**
 * One admitted chat completion on its way to the model: what is sent, who
 * sent it, and what the answer is recorded as.
 */
final readonly class OpenAiChatTurn
{
    public string $id;
    public int $created;

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options   provider options
     * @param string                     $model     the model id the client sees
     * @param bool                       $isStep    a step of a turn that was counted before ({@see OpenAiGatewayAdmission::admitTurn()})
     * @param bool                       $incognito nothing is noted in a session chat
     */
    public function __construct(
        public User $user,
        public array $messages,
        public array $options,
        public string $model,
        public ?int $modelId,
        public OpenAiChatCaller $caller,
        public bool $isStep = false,
        public bool $incognito = false,
        ?string $id = null,
        ?int $created = null,
    ) {
        $this->id = $id ?? 'chatcmpl-synaplan-'.bin2hex(random_bytes(12));
        $this->created = $created ?? time();
    }
}
