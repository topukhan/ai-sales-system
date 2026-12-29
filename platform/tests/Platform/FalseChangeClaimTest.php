<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Enums\RefusalReason;
use App\Domain\Ai\Words\ClaimWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only the server says that an order was changed. */
class FalseChangeClaimTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function claims(): array
    {
        $sentences = [
            'Your order has been updated.', 'Your order is now changed to 2 pieces.', 'Order #12 has been successfully modified.',
            "I've updated your order.", 'We have changed the order as you asked.', 'I updated your order.', 'Order updated!',
            'Apnar order update kora hoyeche.', 'Apnar order ta change hoye geche.', 'Order #12 update kore diyechi.', 'Order change korlam.',
            'আপনার অর্ডার আপডেট করা হয়েছে।', 'আপনার অর্ডারটি পরিবর্তন করা হয়েছে।', 'অর্ডার #১২ চেঞ্জ করে দিয়েছি।', 'আপনার অর্ডার আপডেট করলাম।', 'আপনার অর্ডার বদলে দিয়েছি।',
        ];

        return array_combine($sentences, array_map(static fn (string $text): array => [$text], $sentences));
    }

    #[DataProvider('claims')]
    public function test_a_claim_of_a_change_is_refused(string $text): void
    {
        $this->assertSame(RefusalReason::OrderClaim, ClaimWords::claimIn($text));
    }

    /** @return array<string, array{string}> */
    public static function harmless(): array
    {
        $sentences = [
            'Your order has not been updated.', 'Your order is not changed.', "I haven't changed your order.", 'Do you want to change your order?',
            'I can ask our team to update your order.', 'If you want your order changed, tell me what to change.',
            'Apnar order update hoyni.', 'Order change hoyeche na.', 'Order ta change korte chan?', 'Order update kora hoy nai.',
            'আপনার অর্ডার আপডেট হয়নি।', 'আপনার অর্ডার পরিবর্তন করা হয় নাই।', 'আপনি কি অর্ডারটি পরিবর্তন করতে চান?', 'অর্ডার আপডেট করা হয়েছে না।',
        ];

        return array_combine($sentences, array_map(static fn (string $text): array => [$text], $sentences));
    }

    #[DataProvider('harmless')]
    public function test_a_negation_or_a_question_passes(string $text): void
    {
        $this->assertNull(ClaimWords::claimIn($text));
    }
}
