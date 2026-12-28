<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMeta;

/** Meta stops accepting the access token of a page. */
class BrokenChannelTest extends MessagingTestCase
{
    public function test_messages_wait_without_locking_the_chats_and_go_out_after_the_reconnection(): void
    {
        $this->tokenExpires();
        foreach (['ann', 'bob'] as $customer) {
            $this->messenger(self::says($customer, "mid.{$customer}"))->assertOk()->assertJsonPath('saved', 1);
        }

        $this->timePasses(5);
        // One request found it out. No other one was sent with a token that is known to be refused.
        $this->assertSame([1, ['pending', 'pending']], [count($this->meta->texts()), $this->states()]);
        $this->assertSame([0, 0], MessageDelivery::query()->orderBy('id')->pluck('attempts')->all());
        $this->assertSame(['ai', 'open', null], $this->summary());
        $this->assertStringContainsString('waits until the channel is connected again', (string) $this->labels()[1]);

        $this->assertSame(['Page msg: reconnect needed. Meta does not accept the access token any more. Messages to customers wait. Enter a new one. The access token has expired or was withdrawn. (Meta error 190/463)'], $this->inbox()['channel_problems']);
        $this->assertSame('Reconnect needed', $this->setupChannel()['connection_label']);
        $this->artisan('messages:check')->expectsOutputToContain('Meta error 190/463')->assertFailed();
        $this->assertCount(1, $this->audit('channel.needs_reconnect'));

        $this->reconnect();
        $this->timePasses(1);
        $this->assertSame([['sent', 'sent'], 3], [$this->states(), count($this->meta->texts())]);
        $this->assertSame(['fake-token-msg', 'fake-token-new-1', 'fake-token-new-1'], array_column($this->meta->requests('/messages'), 'token'));
        $this->assertSame([], $this->inbox()['channel_problems']);
    }

    public function test_after_the_reconnection_every_message_is_checked_again(): void
    {
        $this->tokenExpires();
        foreach (['ann', 'bob', 'cid'] as $customer) {
            $this->messenger(self::says($customer, "mid.{$customer}"))->assertOk();
        }
        [$ann, $bob, $cid] = Conversation::query()->orderBy('id')->get()->all();
        $this->setChat('human', (int) $ann->id);
        $bob->update(['last_customer_message_at' => now()->subHours(25)]);

        $this->reconnect();
        $this->timePasses(1);
        $this->assertSame(['skipped', 'skipped', 'sent'], $this->states());
        $this->assertSame(['human_takeover', 'window_closed', null], MessageDelivery::query()->orderBy('id')->pluck('reason')->all());
        $this->assertSame('waiting_merchant', $bob->fresh()->inbox_status);
        $this->assertSame('cid', $this->meta->requests('/messages')[1]['body']['recipient']['id']);
        $this->assertSame((int) $cid->id, (int) MessageDelivery::query()->latest('id')->value('conversation_id'));
    }

    public function test_a_new_token_that_is_refused_changes_nothing(): void
    {
        $this->tokenExpires();
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();

        $this->patchChannel(['access_token' => 'fake-token-unknown'])->assertUnprocessable()->assertJsonValidationErrorFor('access_token');
        // Saving the rest of the form still works, and does not make the channel look new.
        $this->patchChannel(['name' => 'Renamed'])->assertOk()->assertJsonPath('connection', 'needs_reconnect')->assertJsonPath('status', 'active');
        $this->messenger(self::says('ann', 'mid.2'))->assertOk()->assertJsonPath('saved', 1);
    }

    /** The answer to a request with the old token comes after the merchant entered the new one. */
    public function test_the_refusal_of_a_replaced_token_does_not_stop_the_new_one(): void
    {
        $this->meta->plan(FakeMeta::refuse(190, 463, 401));
        MessageDelivery::updating(function (MessageDelivery $delivery): void {
            if ($delivery->isDirty('claim') && $delivery->claim !== null && Channel::query()->sole()->encrypted_credentials === 'fake-token-msg') {
                $this->meta->knowsPage($this->page, 'fake-token-new-1');
                MessageDelivery::saved(static fn () => Channel::query()->sole()->update(['encrypted_credentials' => 'fake-token-new-1']));
            }
        });
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();

        $this->assertSame([['sent'], 'confirmed'], [$this->states(), Channel::query()->sole()->connection->value]);
        $this->assertSame(['fake-token-msg', 'fake-token-new-1'], array_column($this->meta->requests('/messages'), 'token'));
    }

    private function tokenExpires(): void
    {
        $this->meta->knowsPage($this->page, 'fake-token-msg', ['is_expired' => true]);
    }

    private function reconnect(): void
    {
        $this->meta->knowsPage($this->page, 'fake-token-new-1');
        $this->patchChannel(['access_token' => 'fake-token-new-1'])->assertOk()->assertJsonPath('connection_label', 'Connected');
    }

    /** @param  array<string, mixed>  $change */
    private function patchChannel(array $change): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->patchJson("/merchant/shops/{$this->a['shop']->id}/channels/{$this->a['channel']->id}", $change);
    }

    /** @return array<string, mixed> */
    private function setupChannel(): array
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->getJson("/merchant/shops/{$this->a['shop']->id}/setup")->assertOk()->json('channels.0');
    }
}
