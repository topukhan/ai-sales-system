<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;

/**
 * The two automatic messages of a handover. The database refuses a second one of the same kind for the same handover.
 * The caller holds the lock on the conversation.
 */
final class HandoffMessages
{
    private const NOTICE = [
        CustomerLanguage::Bangla->value => 'ঠিক আছে, দোকানের একজন মানুষ এখন থেকে reply দেবেন। একটু অপেক্ষা করুন।',
        CustomerLanguage::Banglish->value => 'Thik ache, dokaner ekjon manush ekhon theke reply diben. Ektu opekkha korun.',
        CustomerLanguage::English->value => 'Okay, a person from the shop will reply from now on. Please wait a moment.',
    ];

    private const APOLOGY = [
        CustomerLanguage::Bangla->value => 'অপেক্ষার জন্য দুঃখিত। আপনার মেসেজ আমরা পেয়েছি, যত দ্রুত সম্ভব একজন reply দেবেন।',
        CustomerLanguage::Banglish->value => 'Opekkhar jonno dukkhito. Apnar message amra peyechi, joto druto shombhob ekjon reply diben.',
        CustomerLanguage::English->value => 'Sorry for the wait. Our team has your message and will reply as soon as possible.',
    ];

    /** How many messages of the customer are read to find the language. */
    private const READ = 5;

    public function __construct(private readonly Outbox $outbox) {}

    public function notice(Conversation $conversation, HandoffEpisode $episode): Message
    {
        return $this->write($conversation, $episode, 'handoff_ack', self::NOTICE);
    }

    public function apology(Conversation $conversation, HandoffEpisode $episode): Message
    {
        return $this->write($conversation, $episode, HandoffEpisode::APOLOGY, self::APOLOGY);
    }

    /** @param  array<string, string>  $texts */
    private function write(Conversation $conversation, HandoffEpisode $episode, string $kind, array $texts): Message
    {
        return $this->outbox->add($conversation, MessageOrigin::System, $texts[$this->language($conversation)->value], [
            'client_message_id' => $episode->messageKey($kind),
            'metadata' => ['kind' => $kind, 'episode_id' => $episode->episode_id],
        ]);
    }

    private function language(Conversation $conversation): CustomerLanguage
    {
        return CustomerLanguage::of(Message::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->where('role', 'customer')->orderByDesc('sent_at_ms')->orderByDesc('id')->limit(self::READ)->pluck('body')->all());
    }
}
