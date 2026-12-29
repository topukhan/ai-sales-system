<?php

declare(strict_types=1);

namespace Tests\Platform;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The advance is information. An order is created and approved under every rule, paid or not, and the approval keeps
 * what had arrived by then. The order is 920.
 */
class AdvanceRuleTest extends ApprovalTestCase
{
    /** @return iterable<string, array{string, ?string, string, string}> */
    public static function cases(): iterable
    {
        // What happened with the money, the state the approval records, and what stays due.
        foreach (['off', 'ask', 'required'] as $rule) {
            foreach (['nothing' => null, 'claim only' => null, 'a part' => '150', 'all' => '200'] as $paid => $amount) {
                $state = match (true) {
                    $rule === 'off' => 'not_asked',
                    $amount === null => 'not_received',
                    $amount === '150' => 'part_received',
                    default => 'received',
                };
                yield "{$rule}, {$paid}" => [$rule, $amount, $paid === 'claim only' ? 'claim' : $state, $state];
            }
        }
    }

    #[DataProvider('cases')]
    public function test_the_order_is_created_and_approved_and_keeps_what_had_arrived(string $rule, ?string $amount, string $how, string $state): void
    {
        $this->a['shop']->policy()->update(['advance_rule' => $rule, 'advance_amount' => $rule === 'off' ? null : '200.00']);
        $order = $this->order();
        $this->assertSame([$rule, $rule === 'off' ? null : '200.00'], [$order->advance_rule, $order->advance_amount]);
        if ($amount !== null) {
            $this->verify($order, $this->claim($order), ['verified_amount' => $amount])->assertOk();
        } elseif ($how === 'claim') {
            $this->claim($order);
        }

        $due = bcsub('920.00', $amount ?? '0', 2);
        $warnings = array_column($this->getJson($this->orderUrl($order))->json('warnings'), 'code');
        $this->assertSame(in_array($state, ['not_received', 'part_received'], true) ? ['advance_not_received'] : [], $warnings);
        $this->approve($order)->assertOk()->assertJsonPath('advance_at_approval', $state)
            ->assertJsonPath('advance_received_at_approval', bcadd($amount ?? '0', '0', 2))->assertJsonPath('due_amount', $due);

        // A later payment lowers what is due; the record of the approval stays.
        $this->verify($order, $this->claim($order, 'LATER'), ['verified_amount' => '20'])->assertOk()
            ->assertJsonPath('advance_at_approval', $state)->assertJsonPath('due_amount', bcsub($due, '20', 2));
    }

    public function test_the_warning_says_what_is_asked_and_what_stays_due(): void
    {
        $this->a['shop']->policy()->update(['advance_rule' => 'required', 'advance_amount' => '200.00']);
        $order = $this->order();

        $this->getJson($this->orderUrl($order))->assertJsonPath('warnings.0.message', 'Advance 200 not received. The full 920 stays due.');
        $this->verify($order, $this->claim($order), ['verified_amount' => '150'])->assertOk();
        $this->getJson($this->orderUrl($order))->assertJsonPath('warnings.0.message', 'Advance 200: 150 received. 770 stays due.');
    }

    public function test_a_prepaid_order_asks_for_the_total(): void
    {
        $order = $this->order(['payment_method' => 'prepaid']);

        $this->approve($order)->assertOk()->assertJsonPath('advance_at_approval', 'not_received')->assertJsonPath('advance_amount', '910.00');
    }
}
