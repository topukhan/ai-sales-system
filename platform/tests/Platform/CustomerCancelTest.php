<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Words\ChangeWords;
use App\Domain\Orders\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;

/** The customer cancels a pending order: asked first, cancelled only after their yes. */
class CustomerCancelTest extends OrderedByChatTestCase
{
    /** @return array<string, array{string, string, string, list<string>, string}> */
    public static function languages(): array
    {
        return [
            'Bangla' => ['আমি অর্ডার করতে চাই', 'অর্ডারটা বাতিল করুন', 'হ্যাঁ, বাতিল করুন', ['হ্যাঁ, বাতিল', 'না, থাক'],
                'অর্ডার #:order বাতিল করবেন?|আপনার অর্ডার #:order বাতিল হয়েছে।'],
            'Banglish' => ['Ami order korte chai', 'order ta cancel korte chai', 'ha cancel kore den', ['Ha, cancel', 'Na, thak'],
                'Order #:order cancel korben?|Apnar order #:order cancel hoyeche.'],
            'English' => ['I want to order this please', 'please cancel my order', 'yes, cancel it', ['Yes, cancel', 'No, keep it'],
                'Do you want to cancel order #:order?|Your order #:order has been cancelled.'],
        ];
    }

    /** @param  list<string>  $titles */
    #[DataProvider('languages')]
    public function test_the_server_asks_and_cancels_after_the_yes(string $wish, string $cancel, string $yes, array $titles, string $texts): void
    {
        [$question, $done] = explode('|', $texts);
        $order = $this->placeOrder($wish);

        $this->saysCancel($order, $cancel);

        $number = static fn (string $text): string => str_replace(':order', (string) $order->id, $text);
        $this->assertSame($number($question), $this->lastSent());
        $this->assertSame([
            ['content_type' => 'text', 'title' => $titles[0], 'payload' => "order:{$order->id}:cancel"],
            ['content_type' => 'text', 'title' => $titles[1], 'payload' => "order:{$order->id}:keep"],
        ], $this->lastButtons());
        $this->assertSame('pending', $order->fresh()->status);
        $count = count($this->meta->texts());

        $this->saysCancel($order, $yes);

        $order = $order->fresh();
        $this->assertSame(['cancelled', 'customer', 'customer_request', 2], [$order->status, $order->cancelled_by_type, $order->cancellation_code, $order->version]);
        $this->assertCount($count + 1, $this->meta->texts(), 'Only that it was cancelled: the words of the model are dropped.');
        $this->assertSame($number($done), $this->lastSent());
        $this->assertSame('ai', $this->chatRow()->handling_mode);
    }

    /** @return array<string, array{string}> */
    public static function notAYes(): array
    {
        return [
            'no' => ['no, do not cancel'], 'keep' => ['thak'], 'Banglish no' => ['na cancel korben na'], 'Bangla no' => ['না থাক'],
            'but' => ['yes but later'], 'question' => ['cancel hobe?'], 'a number' => ['cancel 2 pieces'],
        ];
    }

    #[DataProvider('notAYes')]
    public function test_more_than_a_yes_asks_again(string $message): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $count = count($this->meta->texts());

        $this->saysCancel($order, $message);

        $this->assertSame('pending', $order->fresh()->status);
        // Asked again, in the language of the answer.
        $this->assertCount($count + 1, $this->meta->texts());
        $this->assertSame("order:{$order->id}:cancel", $this->lastButtons()[0]['payload']);
    }

    public function test_the_order_number_does_not_stop_a_yes(): void
    {
        $this->assertFalse(ChangeWords::stopsCancel('yes cancel order 12', 12));
        $this->assertTrue(ChangeWords::stopsCancel('yes cancel order 13', 12));
    }

    /** @return array<string, array{string}> */
    public static function notSent(): array
    {
        return ['still waiting' => ['pending'], 'skipped' => ['skipped'], 'failed' => ['failed_permanent'], 'unknown' => ['unknown']];
    }

    #[DataProvider('notSent')]
    public function test_a_yes_to_a_question_that_was_not_sent_asks_again(string $state): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $this->lastDeliveryBecomes($state);

        $this->saysCancel($order, 'yes');

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_yes_written_before_the_question_was_sent_does_not_count(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);

        $this->says2('yes', [[['cancelPendingOrder', ['order_id' => $order->id]]]], atMs: now()->subMinute()->getTimestampMs());

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_after_other_talk_the_question_is_asked_again(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $this->says2('what is your name', reply: 'I am the assistant.');

        $this->saysCancel($order, 'cancel it');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame("Do you want to cancel order #{$order->id}?", $this->lastSent());
    }

    public function test_the_model_cannot_ask_and_cancel_in_one_turn(): void
    {
        $order = $this->placeOrder();
        $call = ['cancelPendingOrder', ['order_id' => $order->id]];

        $this->says2('cancel it', [[$call], [$call]]);

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_the_button_cancels_without_the_ai(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $requests = count($this->gemini->requests());
        $count = count($this->meta->texts());

        $this->pressCancel($order);

        $this->assertSame(['cancelled', 'customer_request'], [$order->fresh()->status, $order->fresh()->cancellation_code]);
        $this->assertCount($requests, $this->gemini->requests());
        $this->assertCount($count + 1, $this->meta->texts());
        $this->assertSame("Your order #{$order->id} has been cancelled.", $this->lastSent());
        $this->pressCancel($order);
        $this->assertCount($count + 1, $this->meta->texts());
    }

    public function test_keeping_the_order_takes_the_question_back(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);

        $this->pressCancel($order, 'keep');

        $this->assertSame("Our team has not confirmed order #{$order->id} yet.", $this->lastSent());
        $this->assertNull($order->fresh()->cancel_requested_message_id);
        $this->pressCancel($order);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_press_for_an_order_that_nobody_asked_about_cancels_nothing(): void
    {
        $order = $this->placeOrder();

        $this->pressCancel($order);

        $this->assertSame('pending', $order->fresh()->status);
    }

    /** @return array<string, array{string, string}> */
    public static function goesToAPerson(): array
    {
        return ['approved' => ['approve', 'order_not_pending'], 'a payment is claimed' => ['claim', 'order_has_payment']];
    }

    #[DataProvider('goesToAPerson')]
    public function test_an_approved_or_paid_order_is_cancelled_by_a_person_only(string $done, string $reason): void
    {
        $order = $this->placeOrder();
        $done === 'approve' ? $this->approveByMember($order)->assertOk() : $this->claimPayment($order);

        $this->saysCancel($order);

        $this->assertNotSame('cancelled', $order->fresh()->status);
        $this->assertSame(['human', $reason], [$this->chatRow()->handling_mode, $this->chat()['conversation']['handoff_reason']]);
        $this->assertStringStartsWith('Okay, a person', $this->lastSent());
    }

    public function test_an_order_approved_after_the_question_is_not_cancelled_and_one_message_tells_what_won(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $this->approveByMember($order)->assertOk();
        $count = count($this->meta->texts());

        $this->pressCancel($order);

        $this->assertSame(['confirmed', 'order_already_handled'], [$order->fresh()->status, $this->chat()['conversation']['handoff_reason']]);
        $this->assertCount($count, $this->meta->texts());
    }

    public function test_a_yes_after_a_member_cancelled_is_not_answered_again(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $this->signIn($this->a['user'], $this->a['tenant']->id)->postJson(
            "/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/cancel", ['version' => 1, 'cancellation_reason' => 'No stock'],
        )->assertOk();
        $count = count($this->meta->texts());

        $this->saysCancel($order, 'yes');

        $this->assertCount($count, $this->meta->texts());
    }

    public function test_cancelling_the_order_that_the_draft_replaces_ends_the_change(): void
    {
        $order = $this->placeOrder();
        $this->changesTo($order, 2);
        $quote = $this->newestQuote();
        $this->saysCancel($order);
        $this->saysCancel($order, 'yes');

        $this->press('confirm', $quote->id);

        $this->assertSame(1, Order::query()->count());
    }

    public function test_an_approval_after_the_customer_cancelled_is_told_what_happened(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);
        $this->pressCancel($order);

        $error = $this->approveByMember($order)->assertStatus(422)->json('error');

        $this->assertMatchesRegularExpression('/^The customer cancelled this order at \d\d:\d\d\. It was not approved\.$/', $error);
    }
}
