<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Enums\RefusalReason;
use App\Domain\Ai\Words\ClaimWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only the server says that an order is cancelled. */
class FalseCancelClaimTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function claims(): array
    {
        $sentences = [
            'Your order has been cancelled.', 'Your order is now canceled.', 'Order #12 has been successfully cancelled.',
            "I've cancelled your order.", 'We have canceled the order.', 'I cancelled your order as you asked.',
            'Apnar order cancel kora hoyeche.', 'Apnar order ta batil hoyeche.', 'Order #12 cancel hoye geche.', 'Order cancel kore diyechi.',
            'আপনার অর্ডার বাতিল হয়েছে।', 'আপনার অর্ডারটি বাতিল করা হয়েছে।', 'অর্ডার #১২ ক্যান্সেল করে দিয়েছি।', 'আপনার অর্ডার ক্যানসেল করলাম।',
        ];

        return array_combine($sentences, array_map(static fn (string $text): array => [$text], $sentences));
    }

    #[DataProvider('claims')]
    public function test_a_claim_of_a_cancellation_is_refused(string $text): void
    {
        $this->assertSame(RefusalReason::OrderClaim, ClaimWords::claimIn($text));
    }

    /** @return array<string, array{string}> */
    public static function harmless(): array
    {
        $sentences = [
            'Your order has not been cancelled.', 'Your order is not cancelled.', 'Do you want to cancel your order?',
            'I can ask our team to cancel the order.', "I haven't cancelled your order.",
            'Apnar order cancel hoyni.', 'Order cancel hoyeche na.', 'Order ta cancel korte chan?', 'Order batil kora hoy nai.',
            'আপনার অর্ডার বাতিল হয়নি।', 'আপনার অর্ডার বাতিল করা হয় নাই।', 'আপনি কি অর্ডারটি বাতিল করতে চান?', 'অর্ডার বাতিল করা হয়েছে না।',
        ];

        return array_combine($sentences, array_map(static fn (string $text): array => [$text], $sentences));
    }

    #[DataProvider('harmless')]
    public function test_a_negation_or_a_question_passes(string $text): void
    {
        $this->assertNull(ClaimWords::claimIn($text));
    }
}
