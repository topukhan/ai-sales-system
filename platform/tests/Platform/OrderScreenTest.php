<?php

declare(strict_types=1);

namespace Tests\Platform;

/** What the order screens are given, beside what the order rules already test. */
class OrderScreenTest extends ApprovalTestCase
{
    public function test_the_page_tells_the_screen_who_may_see_pictures(): void
    {
        $url = "/merchant/shops/{$this->a['shop']->id}/order-list";
        $this->get($url)->assertOk()->assertSee('data-page="merchant-orders"', false)->assertSee('"isOwnerOrAdmin":true', false);

        $this->signIn($this->member($this->a['tenant']->id, 'clerk', 'staff')->user, $this->a['tenant']->id);
        $this->get($url)->assertOk()->assertSee('"isOwnerOrAdmin":false', false);
    }

    public function test_one_order_comes_with_the_yes_and_the_names(): void
    {
        $order = $this->order();
        $this->getJson($this->orderUrl($order))->assertOk()
            ->assertJsonPath('yes.source', 'member')->assertJsonPath('yes.member', $this->a['user']->name)
            ->assertJsonPath('yes.note', 'by phone')->assertJsonPath('total_sent', null)->assertJsonPath('claims', []);

        $this->approve($order)->assertOk();
        $this->getJson($this->orderUrl($order))->assertOk()->assertJsonPath('approved_by', $this->a['user']->name);
    }

    public function test_a_total_filled_in_later_says_whether_it_arrived(): void
    {
        $order = $this->order(['delivery_zone_id' => null]);
        $this->getJson($this->orderUrl($order))->assertOk()
            ->assertJsonPath('yes.total_was_unknown', true)->assertJsonPath('delivery_charge', null)->assertJsonPath('total_sent', null);

        $this->setCharges($order, ['delivery_charge' => '60'])->assertOk();
        $this->getJson($this->orderUrl($order))->assertOk()->assertJsonPath('total_sent.arrived', true)->assertJsonPath('total_sent.label', 'Sent');
    }

    public function test_the_order_form_and_the_inbox_know_the_orders_of_the_chat(): void
    {
        $order = $this->order();

        $this->getJson($this->chatUrl($this->customerChat).'/order-draft')->assertOk()
            ->assertJsonPath('orders.0.id', $order->id)->assertJsonPath('zones.0.name', 'Inside Dhaka');
        $this->getJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations")->assertOk()
            ->assertJsonPath('data.0.pending_orders', 1);
    }
}
