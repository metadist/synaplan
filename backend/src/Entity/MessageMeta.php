<?php

namespace App\Entity;

use App\Repository\MessageMetaRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MessageMetaRepository::class)]
#[ORM\Table(name: 'BMESSAGEMETA')]
#[ORM\Index(columns: ['BMESSAGEID'], name: 'idx_messagemeta_message')]
#[ORM\Index(columns: ['BMETAKEY'], name: 'idx_messagemeta_key')]
class MessageMeta
{
    /** Set on a message written while its chat was in a project, or in one several people wrote in; the value is the project id, 0 without a project. */
    public const KEY_PROJECT = 'project';

    /** Set on a message written while several people write in its chat: what it asks for may go on there. */
    public const KEY_SHARED = 'shared';

    /** Set on what a person said to the others in a chat several people write in: the AI was not asked and gave no answer. */
    public const KEY_AMONG_PEOPLE = 'among_people';

    /** Set on an incoming message whose person typed a web address in it ({@see \App\Service\Message\TypedAddresses}). */
    public const KEY_TYPED_ADDRESSES = 'typed_addresses';

    /** Set once per chat, on the message whose file found the chat's project full. */
    public const KEY_PROJECT_FULL = 'project_full';

    /** Set on an answer that stopped at the model's output limit, until a continuation finishes it. */
    public const KEY_TRUNCATED = 'truncated';

    /** "true" on a question asked with the web search: the chat's toggle, or `/search`, which its stored text does not show. Asked again, it is asked with it. */
    public const KEY_WEB_SEARCH = 'web_search_enabled';

    /** Set on an answer in a chat several people write in that a new run writes on in ("Keep going"): it stood there before, so it stays when that run is dropped. */
    public const KEY_STOOD_BEFORE = 'stood_before';

    /** Set on the message a memory was taken from, once that memory is changed or deleted, and on a reply that lost the citation of a deleted memory: the message states what no longer holds, so it gets no digest, is not quoted in another chat and is not read for new memories. */
    public const KEY_MEMORY_SUPERSEDED = 'memory_superseded';

    /** Set on a web chat reply whose turn had memories in its prompt: their ids, comma separated. The reply may state what they said without citing them, so it is not quoted in another chat once one of them is deleted. */
    public const KEY_MEMORIES_LOADED = 'memories_loaded';

    /** Set on the answer of a chat run that was sent to the channel its chat comes from: the run, and how many characters of the answer a run that goes on starts with. */
    public const KEY_FORWARDED = 'forwarded';

    /** Set on a reply that was read aloud, whatever the channel: the provider that spoke. Only then is the audio on the message its own and goes with the chat; audio somebody asked for is a file of the person. */
    public const KEY_SPOKEN_BY = 'ai_audio_provider';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BMESSAGEID', type: 'bigint')]
    private ?int $messageId = null;

    #[ORM\ManyToOne(targetEntity: Message::class, inversedBy: 'metadata')]
    #[ORM\JoinColumn(name: 'BMESSAGEID', referencedColumnName: 'BID')]
    private ?Message $message = null;

    #[ORM\Column(name: 'BMETAKEY', length: 64)]
    private string $metaKey;

    #[ORM\Column(name: 'BMETAVALUE', type: 'text')]
    private string $metaValue;

    #[ORM\Column(name: 'BCREATED', type: 'bigint')]
    private int $created;

    public function __construct()
    {
        $this->created = time();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMessageId(): int
    {
        if (null === $this->messageId) {
            throw new \LogicException('Message meta has no message id yet.');
        }

        return $this->messageId;
    }

    public function setMessageId(int $messageId): self
    {
        $this->messageId = $messageId;

        return $this;
    }

    public function getMessage(): ?Message
    {
        return $this->message;
    }

    public function setMessage(?Message $message): self
    {
        $this->message = $message;
        // A transient message (incognito, or not flushed yet) has no id.
        // The meta still has to live on the in-memory collection so routing
        // can read it before the row exists.
        if (null !== $message && null !== $message->getId()) {
            $this->messageId = $message->getId();
        }

        return $this;
    }

    public function getMetaKey(): string
    {
        return $this->metaKey;
    }

    public function setMetaKey(string $metaKey): self
    {
        $this->metaKey = $metaKey;

        return $this;
    }

    public function getMetaValue(): string
    {
        return $this->metaValue;
    }

    public function setMetaValue(string $metaValue): self
    {
        $this->metaValue = $metaValue;

        return $this;
    }

    public function getMetaValueArray(): ?array
    {
        $decoded = json_decode($this->metaValue, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function setMetaValueArray(array $value): self
    {
        $this->metaValue = json_encode($value);

        return $this;
    }

    public function getCreated(): int
    {
        return $this->created;
    }

    public function setCreated(int $created): self
    {
        $this->created = $created;

        return $this;
    }
}
